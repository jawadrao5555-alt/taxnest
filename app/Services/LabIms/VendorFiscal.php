<?php

namespace App\Services\LabIms;

use App\Models\AdminUser;
use App\Models\Company;
use App\Services\LabImsAcknowledgement;
use App\Services\LabImsOnboarding;
use App\Services\LabImsTransport;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

final class VendorFiscal
{
    private const GRANTS = 'lab_ims_fiscal_vendor_grants';

    private const INVOICES = 'lab_ims_fiscal_vendor_invoices';

    public function credential(int $companyId, int $branchId, string $environment, string $action): ?string
    {
        $this->requireDependencies();
        abort_if(session('impersonation.readonly'), 403);
        $actor = AdminUser::requireSuperAdministrator();
        abort_unless(in_array($action, ['issue', 'rotate', 'revoke'], true) && $this->validEnvironment($environment), 404);

        return DB::transaction(function () use ($companyId, $branchId, $environment, $action, $actor) {
            // Hold the company first everywhere; the shared broker takes the
            // same company lock. This serializes invoice creation with grant changes.
            $company = Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            if ($action !== 'revoke') {
                abort_unless(LabImsOnboarding::eligible($company) && $this->branchExists($companyId, $branchId), 404);
                $this->requireDispatchAndMapping($companyId, $branchId, $environment);
            }
            $scope = ['company_id' => $companyId, 'branch_id' => $branchId, 'environment' => $environment];
            $query = DB::table(self::GRANTS)->where($scope);
            $grant = $query->lockForUpdate()->first();
            $active = $grant && $grant->token_hash !== null;
            abort_if($action === 'issue' ? $active : ! $active, 409, 'Credential state does not permit this action.');

            $secret = $action === 'revoke' ? null : 'labims_'.bin2hex(random_bytes(32));
            $fields = ['token_hash' => $secret ? hash('sha256', $secret) : null,
                'generation' => ($grant?->generation ?? 0) + 1, 'updated_at' => now()];
            if ($grant) {
                $query->update($fields);
                $grantId = $grant->id;
            } else {
                $grantId = DB::table(self::GRANTS)->insertGetId($scope + $fields + ['created_at' => now()]);
            }

            $this->audit($scope, $grantId, $fields['generation'], $action, $actor->id);

            return $secret;
        }, 3);
    }

    public function authenticate(?string $secret, bool $lock = false): stdClass
    {
        $this->requireDependencies();
        abort_unless($secret !== null && preg_match('/\Alabims_[a-f0-9]{64}\z/', $secret), 401);
        $query = DB::table(self::GRANTS)->where('token_hash', hash('sha256', $secret));
        $grant = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($grant && $this->validEnvironment($grant->environment), 401);
        $company = Company::find($grant->company_id);
        abort_unless($company && $company->status === 'approved' && $company->isActive()
            && LabImsOnboarding::eligible($company)
            && $this->branchExists($grant->company_id, $grant->branch_id, activeOnly: true), 401);

        return $grant;
    }

    public function submit(string $secret, array $invoice): array
    {
        $grant = $this->authenticate($secret);
        $payload = VendorInvoice::normalize($invoice);
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $payloadHash = hash('sha256', $payloadJson);

        return DB::transaction(function () use ($secret, $grant, $payload, $payloadJson, $payloadHash) {
            Company::whereKey($grant->company_id)->lockForUpdate()->firstOrFail();
            $grant = $this->authenticate($secret, lock: true);
            $scope = $this->scope($grant);
            $identity = $scope + ['external_id_hash' => hash('sha256', $payload['external_invoice_id'])];
            $existing = DB::table(self::INVOICES)->where($identity)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->payload_hash, $payloadHash), 409,
                    'External invoice ID already has a different payload.');

                return [$this->statusForRecord($existing), false];
            }

            // Serialize both paths on the existing company lock, including after cutover.
            if ($grant->environment === 'production' && Schema::hasTable('connect_invoice_inbox')) {
                $connect = new \App\Services\TaxNestConnect\InvoiceIdentity(
                    $grant->company_id, $grant->branch_id, 'production', 'fbr_pos', $payload['external_invoice_id']
                );
                abort_if(DB::table('connect_invoice_inbox')->where('identity_hash', $connect->key())
                    ->lockForUpdate()->first(), 409, 'Reconcile the original Connect invoice.');
            }
            $map = $this->requireDispatchAndMapping($grant->company_id, $grant->branch_id, $grant->environment);
            $retainedMap = [];
            foreach ($payload['lines'] as $line) {
                $code = $line['service_code'];
                if (is_array($map[$code] ?? null)) {
                    $retainedMap[$code] = [
                        'pct' => $map[$code]['pct'] ?? null,
                        'rate' => $map[$code]['rate'] ?? null,
                        'name' => $map[$code]['name'] ?? null,
                    ];
                }
            }
            $reference = (string) Str::uuid();
            $plan = app(VendorFbrMirrorPlan::class)->fromInvoice($reference, $payload, $retainedMap);
            $mappingJson = json_encode($retainedMap, JSON_THROW_ON_ERROR);
            $digest = hash('sha256', $grant->environment.':'.$payloadHash.':'.hash('sha256', $mappingJson));
            $link = app(LabImsTransport::class)->queue(
                $grant->company_id, $grant->branch_id, $grant->environment, 'vendor', $reference,
                $digest, $plan['transaction'], $plan['items']
            );
            $mirror = DB::table('fbr_pos_transactions')->where('company_id', $grant->company_id)
                ->where('branch_id', $grant->branch_id)->where('id', $link->transaction_id)->first();
            abort_unless($mirror && $link->environment === $grant->environment, 409, 'IMS mirror identity did not match.');

            $values = $identity + [
                'reference' => $reference,
                'payload_hash' => $payloadHash,
                'frozen_digest' => $digest,
                'payload_encrypted' => Crypt::encryptString($payloadJson),
                'mapping_encrypted' => Crypt::encryptString($mappingJson),
                'dispatch_link_id' => $link->id,
                'mirror_transaction_id' => $link->transaction_id,
                'mirror_invoice_number' => $mirror->invoice_number,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            DB::table(self::INVOICES)->insert($values);
            $this->audit($scope, $grant->id, $grant->generation, 'queued', invoiceReference: $reference);

            return [$this->statusForRecord((object) $values), true];
        }, 3);
    }

    public function lookup(?string $secret, string $reference): array
    {
        $grant = $this->authenticate($secret);
        $record = DB::table(self::INVOICES)->where($this->scope($grant))->where('reference', $reference)->first();
        abort_unless($record, 404);

        return $this->statusForRecord($record);
    }

    /** Reads the acknowledgement for a stored invoice already scoped by the caller. */
    public function statusForRecord(stdClass $record): array
    {
        $link = DB::table('lab_ims_dispatch_links')->where($this->scope($record))
            ->where('id', $record->dispatch_link_id)->where('source', 'vendor')
            ->where('source_hash', hash('sha256', $record->reference))
            ->where('transaction_id', $record->mirror_transaction_id)->where('payload_hash', $record->frozen_digest)
            ->first();
        $result = $link ? app(LabImsAcknowledgement::class)->lookup(
            $record->company_id, $record->branch_id, $record->mirror_transaction_id,
            $record->mirror_invoice_number, $record->environment
        ) : ['status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null, 'central_verification' => 'unknown'];

        return ['reference' => $record->reference, 'environment' => $record->environment] + $result;
    }

    private function requireDispatchAndMapping(int $companyId, int $branchId, string $environment): array
    {
        abort_unless(config("lab-ims-vendor.fiscal.{$environment}_enabled") === true
            && LabImsOnboarding::canDispatch($companyId, $branchId, $environment), 409, 'IMS reporting is OFF or not verified for this branch.');
        $maps = config('lab-ims-vendor.fiscal.service_maps');
        $map = is_array($maps) ? ($maps[$environment][$companyId][$branchId] ?? null) : null;
        abort_unless(is_array($map) && $map !== [], 409, 'An approved Lab service mapping is required.');

        return $map;
    }

    private function requireDependencies(): void
    {
        abort_unless(class_exists(LabImsTransport::class) && class_exists(LabImsOnboarding::class)
            && class_exists(LabImsAcknowledgement::class) && Schema::hasTable('lab_ims_dispatch_links')
            && Schema::hasTable(self::GRANTS) && Schema::hasTable(self::INVOICES), 503, 'Lab IMS setup dependencies are not available.');
    }

    private function branchExists(int $companyId, int $branchId, bool $activeOnly = false): bool
    {
        return DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)
            ->when($activeOnly, fn ($query) => $query->where('is_active', true))->exists();
    }

    private function validEnvironment(string $environment): bool
    {
        return in_array($environment, ['sandbox', 'production'], true);
    }

    private function scope(stdClass $record): array
    {
        return ['company_id' => $record->company_id, 'branch_id' => $record->branch_id, 'environment' => $record->environment];
    }

    private function audit(array $scope, int $grantId, int $generation, string $event, ?int $actorId = null, ?string $invoiceReference = null): void
    {
        DB::table('lab_ims_fiscal_vendor_audit')->insert($scope + [
            'grant_id' => $grantId, 'grant_generation' => $generation, 'event' => $event,
            'admin_actor_id' => $actorId, 'invoice_reference' => $invoiceReference, 'created_at' => now(),
        ]);
    }
}
