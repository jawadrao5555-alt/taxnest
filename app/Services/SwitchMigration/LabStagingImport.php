<?php

namespace App\Services\SwitchMigration;

use App\Models\Company;
use App\Models\User;
use App\Services\HealthAccessService;
use App\Services\HealthModuleService;
use App\Support\NestErps;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class LabStagingImport
{
    public function __construct(private LabExtract $extract) {}

    public function run(
        string $bytes,
        int $company,
        int $branch,
        string $source,
        string $authorization,
        string $dataset,
        array $mapping,
        string $delimiter,
        int $expectedCount,
        ?int $expectedTotal,
        ?string $approval,
        ?int $actorId = null,
    ): array {
        if (! app()->environment(['local', 'testing'])) {
            throw new InvalidArgumentException('Lab migration staging is available only in local or testing environments.');
        }
        foreach ([$source, $authorization] as $code) {
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,95}\z/', $code) !== 1) {
                throw new InvalidArgumentException('Use opaque reference codes for source and authorization; do not enter patient data.');
            }
        }
        $this->validateScope($company, $branch);
        $sourceKey = $this->key(['source', $source]);
        if ($expectedCount < 1 || $expectedCount > CsvSourcePreview::MAX_RECORDS) {
            throw new InvalidArgumentException('Provide the independent source count for this batch.');
        }
        if (($expectedTotal !== null) !== in_array($dataset, LabExtract::RECONCILE_MONEY, true) || $expectedTotal < 0) {
            throw new InvalidArgumentException('Provide an independent total in paisa for invoices, payments and balances only.');
        }
        $parsed = $this->extract->parse($bytes, $dataset, $mapping, $delimiter);
        $digest = $this->key(['lab-import-v1', $company, $branch, $source, $authorization, $dataset, $delimiter, $parsed['indexes'],
            $expectedCount, $expectedTotal, hash('sha256', $bytes), ...($actorId === null ? [] : ['actor', $actorId])]);
        if ($approval !== null && ! hash_equals($digest, $approval)) {
            throw new InvalidArgumentException('Approval digest does not match the exact extract and settings. Preview again.');
        }

        return DB::transaction(function () use ($company, $branch, $sourceKey, $dataset, $authorization, $parsed, $digest, $expectedCount, $expectedTotal, $approval, $actorId) {
            $scopeFilter = ['company_id' => $company, 'branch_id' => $branch, 'source_key' => $sourceKey];
            $scope = null;
            $issues = $parsed['issues'];
            if ($parsed['source_count'] !== $expectedCount) {
                $issues[] = ['record' => null, 'code' => 'source_count_mismatch'];
            }
            if ($expectedTotal !== null && $parsed['total_paisa'] !== $expectedTotal) {
                $issues[] = ['record' => null, 'code' => 'source_total_mismatch'];
            }
            // The branch row already exists and serializes applies before the scope exists;
            // all later reads happen after that lock, preventing a stale concurrent plan.
            if ($approval !== null && $issues === []) {
                $activeBranch = DB::table('branches')->where(['company_id' => $company, 'id' => $branch, 'is_active' => true])
                    ->lockForUpdate()->first();
                if (! $activeBranch) {
                    throw new InvalidArgumentException('Branch availability changed; no records were applied.');
                }
                $scope = DB::table('switch_lab_scopes')->where($scopeFilter)->lockForUpdate()->first();
            } else {
                $scope = DB::table('switch_lab_scopes')->where($scopeFilter)->first();
            }

            if ($scope !== null && $approval !== null && $issues === []) {
                $previous = DB::table('switch_lab_batches')->where(['scope_id' => $scope->id, 'approval_digest' => $digest])
                    ->lockForUpdate()->value('summary');
                if ($previous !== null) {
                    return [...array_diff_key(json_decode($previous, true, flags: JSON_THROW_ON_ERROR), ['authorized_actor_user_id' => true, 'catalogue_digest' => true]), 'status' => 'already_applied'];
                }
            }

            $plan = [];
            $counts = ['insert' => 0, 'update' => 0, 'unchanged' => 0];
            foreach ($parsed['rows'] as $line => $record) {
                foreach (LabExtract::REFERENCES[$dataset] ?? [] as $field => $target) {
                    if ($scope === null || ! $this->records($scope->id, $target)
                        ->where('source_key', $this->key(['record', $record[$field]]))->lockForUpdate()->first()) {
                        $issues[] = ['record' => $line, 'code' => 'missing_'.$field];
                    }
                }
                $recordKey = $this->key(['record', $record['source_id']]);
                $old = $scope === null ? null : $this->records($scope->id, $dataset)->where('source_key', $recordKey)->lockForUpdate()->first();
                $businessField = LabExtract::BUSINESS_KEYS[$dataset] ?? null;
                $businessKey = $businessField === null ? null : $this->key(['business', mb_strtolower($record[$businessField])]);
                if ($scope !== null && $businessKey !== null) {
                    $owner = $this->records($scope->id, $dataset)->where('business_key', $businessKey)->lockForUpdate()->first();
                    if ($owner !== null && $owner->source_key !== $recordKey) {
                        $issues[] = ['record' => $line, 'code' => 'ambiguous_existing_business_id'];

                        continue;
                    }
                }
                $previous = $old === null ? null : $this->decode($old->payload);
                if ($previous !== null) {
                    $stableFields = ['source_date', ...array_keys(LabExtract::REFERENCES[$dataset] ?? []), ...($businessField === null ? [] : [$businessField])];
                    foreach ($stableFields as $field) {
                        if ($previous[$field] !== $record[$field]) {
                            $issues[] = ['record' => $line, 'code' => 'historic_identity_changed'];

                            continue 2;
                        }
                    }
                    if (($previous['fiscal_reference'] ?? '') !== '' && $previous['fiscal_reference'] !== ($record['fiscal_reference'] ?? '')) {
                        $issues[] = ['record' => $line, 'code' => 'historic_fiscal_reference_changed'];

                        continue;
                    }
                    if ($previous === $record) {
                        $counts['unchanged']++;

                        continue;
                    }
                    if ((int) $previous['source_revision'] >= (int) $record['source_revision']) {
                        $issues[] = ['record' => $line, 'code' => 'stale_or_conflicting_revision'];

                        continue;
                    }
                }

                $plan[] = [$recordKey, $businessKey, $record, $old];
                $counts[$old === null ? 'insert' : 'update']++;
            }

            $summary = [
                'status' => $issues === [] ? 'valid_preview' : 'blocked',
                'dataset' => $dataset,
                'source_records' => $parsed['source_count'],
                'batch_total_paisa' => $expectedTotal === null ? null : $parsed['total_paisa'],
                'planned' => $counts,
                'issues' => $issues,
                'approval_digest' => $issues === [] ? $digest : null,
                'native_records_written' => false,
                'fiscal_dispatch' => false,
            ];
            if ($approval === null && $dataset === 'patients' && $parsed['rows'] !== []) {
                $summary['patient_mrn_review'] = $this->reviewPatientMrns($company, $parsed['rows']);
            }
            if ($approval === null || $issues !== []) {
                return $summary;
            }

            $scopeId = $scope->id ?? DB::table('switch_lab_scopes')->insertGetId($scopeFilter);
            $summary['status'] = 'staged';
            $binding = [];
            if ($dataset === 'tests' && $actorId && $expectedCount === 1 && $counts['insert'] === 1) {
                $binding['catalogue_digest'] = $this->key(['inactive-test-v1', $company, $branch, $actorId, $digest, $plan[0][2]]);
            }
            $batch = DB::table('switch_lab_batches')->insertGetId([
                'scope_id' => $scopeId, 'dataset' => $dataset, 'authorization_reference' => $authorization,
                'approval_digest' => $digest, 'summary' => json_encode($summary + $binding + ['authorized_actor_user_id' => $actorId], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            foreach ($plan as [$recordKey, $businessKey, $record, $old]) {
                $data = ['batch_id' => $batch, 'business_key' => $businessKey,
                    'payload' => Crypt::encryptString(json_encode($record, JSON_THROW_ON_ERROR))];
                if ($old === null) {
                    $this->records($scopeId, $dataset)->insert($data + ['scope_id' => $scopeId, 'dataset' => $dataset, 'source_key' => $recordKey]);
                } else {
                    DB::table('switch_lab_revisions')->insert([
                        'record_id' => $old->id, 'batch_id' => $batch, 'previous_payload' => $old->payload,
                    ]);
                    $this->records($scopeId, $dataset)->where('id', $old->id)->update($data);
                }
            }

            return $summary;
        }, 3);
    }

    public function rehearseCatalogue(int $company, int $branch, string $digest): string
    {
        $actor = auth('health')->user();
        abort_unless(app()->environment(['testing', 'local']) && config('switch.lab_rehearsal_browser') === true
            && $actor && (int) $actor->company_id === $company && HealthAccessService::isOwner($actor), 403);

        $actorId = $actor->id;
        return DB::transaction(function () use ($actorId, $company, $branch, $digest) {
            // The authenticated model and enabled modules may predate a revocation.
            // Recheck the same owner and route permissions before both write and replay.
            $tenant = Company::whereKey($company)->lockForUpdate()->first();
            $actor = User::whereKey($actorId)->where('company_id', $company)->lockForUpdate()->first();
            HealthModuleService::forget($company);
            if (! $tenant || ! $actor?->is_active || ! HealthAccessService::isOwner($actor)
                || ! HealthModuleService::isEnabled($tenant, 'lab')
                || ! HealthAccessService::can($actor, 'lab.view', $tenant)
                || ! HealthAccessService::can($actor, 'lab.catalogue.manage', $tenant)) {
                throw new AuthorizationException();
            }

            $this->validateScope($company, $branch);
            $this->checkCatalogue(DB::table('branches')->where(['id' => $branch, 'company_id' => $company, 'is_active' => true])
                ->lockForUpdate()->first() !== null);
            $batch = DB::table('switch_lab_batches')->where(['approval_digest' => $digest, 'dataset' => 'tests'])
                ->lockForUpdate()->sole();
            $scope = DB::table('switch_lab_scopes')->where(['id' => $batch->scope_id, 'company_id' => $company,
                'branch_id' => $branch])->lockForUpdate()->sole();
            $summary = json_decode($batch->summary, true, flags: JSON_THROW_ON_ERROR);
            $this->checkCatalogue(($summary['authorized_actor_user_id'] ?? null) === $actor->id
                && isset($summary['catalogue_digest']) && hash_equals($batch->approval_digest, $digest));
            $record = $this->records($scope->id, 'tests')->where('batch_id', $batch->id)->lockForUpdate()->sole();
            $row = $this->decode($record->payload);
            $proof = $this->key(['inactive-test-v1', $company, $branch, $actor->id, $digest, $row]);
            $this->checkCatalogue(hash_equals($summary['catalogue_digest'], $proof)
                && hash_equals($record->source_key, $this->key(['record', $row['source_id']]))
                && hash_equals($record->business_key, $this->key(['business', mb_strtolower($row['test_code'])]))
                && preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,31}\z/', $row['test_code']) === 1
                && trim($row['name']) !== '' && mb_strlen($row['name']) <= 120 && (int) $row['amount_paisa'] <= 9999999999);
            $tests = DB::table('health_lab_tests')->where('company_id', $company)->where('code', $row['test_code']);
            $receipt = DB::table('switch_catalogue_receipts')->where('batch_id', $batch->id)->lockForUpdate()->first();
            if ($receipt) {
                $this->checkCatalogue(hash_equals($receipt->catalogue_digest, $proof) && $receipt->record_id == $record->id);
                $status = 'catalogue_replayed';
                $testId = $receipt->test_id;
            } else {
                $this->checkCatalogue((clone $tests)->lockForUpdate()->first() === null);
                $testId = \App\Models\HealthLabTest::create([
                    'company_id' => $company, 'code' => $row['test_code'], 'name' => $row['name'],
                    'price_paisa' => (int) $row['amount_paisa'], 'is_active' => false,
                ])->id;
                DB::table('switch_catalogue_receipts')->insert([
                    'company_id' => $company, 'branch_id' => $branch, 'actor_id' => $actor->id,
                    'batch_id' => $batch->id, 'record_id' => $record->id, 'test_id' => $testId,
                    'approval_digest' => $digest, 'catalogue_digest' => $proof, 'created_at' => now(),
                ]);
                $status = 'catalogue_created';
            }
            $saved = $tests->where('id', $testId)->lockForUpdate()->sole();
            $this->checkCatalogue(! $saved->is_active && $saved->name === $row['name']
                && $saved->code === $row['test_code'] && (string) $saved->price_paisa === $row['amount_paisa']);
            return $status;
        }, 3);
    }

    private function checkCatalogue(bool $ok): void
    {
        if (! $ok) {
            throw new InvalidArgumentException('Review the exact staged reference and native catalogue before continuing.');
        }
    }

    private function reviewPatientMrns(int $company, array $rows): array
    {
        $review = [];
        $candidates = [];
        foreach ($rows as $line => $record) {
            if (mb_strlen($record['mrn'], 'UTF-8') > 32) {
                $review[$line] = 'exceeds_erp_mrn_length';

                continue;
            }
            // MRNs are identifiers rather than numbers. Preserve leading zeroes.
            $candidates[mb_strtolower($record['mrn'], 'UTF-8')] = $line;
        }

        if ($candidates !== []) {
            // Native MRNs are company-unique. Occupied MRNs at other branches and
            // on archived files still need manual review before any future import.
            $patients = DB::table('health_patients')->where('company_id', $company)->select('id', 'mrn')->lazyById(500);
            foreach ($patients as $patient) {
                $line = $candidates[mb_strtolower($patient->mrn, 'UTF-8')] ?? null;
                if ($line !== null) {
                    $review[$line] = 'existing_erp_mrn';
                }
            }
        }

        ksort($review);

        return $review;
    }

    public function reconcile(int $company, int $branch, string $source): array
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new InvalidArgumentException('Lab migration staging is available only in local or testing environments.');
        }
        $this->validateScope($company, $branch);

        return DB::transaction(function () use ($company, $branch, $source) {
            $scope = DB::table('switch_lab_scopes')->where([
                'company_id' => $company, 'branch_id' => $branch, 'source_key' => $this->key(['source', $source]),
            ])->lockForUpdate()->first();
            if ($scope === null) {
                throw new InvalidArgumentException('No staging scope found.');
            }

            $counts = $totals = $invoices = $paid = $balances = [];
            foreach (array_keys(LabExtract::REQUIRED) as $dataset) {
                $counts[$dataset] = $this->records($scope->id, $dataset)->count();
                if (! in_array($dataset, LabExtract::RECONCILE_MONEY, true)) {
                    continue;
                }
                $totals[$dataset] = 0;
                foreach ($this->records($scope->id, $dataset)->select(['id', 'payload'])->lazyById(500) as $record) {
                    $row = $this->decode($record->payload);
                    $amount = (int) $row['amount_paisa'];
                    $totals[$dataset] += $amount;
                    $id = $this->key(['record', $row['invoice_id'] ?? $row['source_id']]);
                    match ($dataset) {
                        'invoices' => $invoices[$id] = $amount,
                        'payments' => $paid[$id] = ($paid[$id] ?? 0) + $amount,
                        'balances' => $balances[$id] = $amount,
                    };
                }
            }

            $mismatches = 0;
            foreach ($invoices as $id => $amount) {
                if (! array_key_exists($id, $balances) || $amount - ($paid[$id] ?? 0) !== $balances[$id]) {
                    $mismatches++;
                }
            }

            return [
                'status' => $invoices !== [] && $mismatches === 0 ? 'financial_totals_match' : 'unreconciled',
                'dataset_counts' => $counts,
                'totals_paisa' => $totals,
                'invoice_balance_mismatches' => $mismatches,
                'cutover_approved' => false,
            ];
        });
    }

    private function validateScope(int $company, int $branch): void
    {
        $health = DB::table('companies')->where('id', $company)->where(function ($query) {
            $query->where('product_type', 'health')
                ->orWhere(['product_type' => NestErps::PRODUCT_TYPE, NestErps::VERTICAL_COLUMN => NestErps::HEALTH]);
        });
        if (! $health->exists() || ! DB::table('branches')->where([
            'company_id' => $company, 'id' => $branch, 'is_active' => true,
        ])->exists()) {
            throw new InvalidArgumentException('The selected branch is not active in the specified healthcare company.');
        }
    }

    private function records(int $scope, string $dataset)
    {
        return DB::table('switch_lab_records')->where(['scope_id' => $scope, 'dataset' => $dataset]);
    }

    private function decode(string $payload): array
    {
        return json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
    }

    private function key(array $parts): string
    {
        return hash_hmac('sha256', json_encode($parts, JSON_THROW_ON_ERROR), app('encrypter')->getKey());
    }
}
