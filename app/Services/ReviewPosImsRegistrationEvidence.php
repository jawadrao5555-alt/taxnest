<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Append-only staff evidence ingestion for direct Super Admin review. No
 * installer or checkout entry point. This records a human review, never fetches or infers legal
 * applicability and never publishes or changes a charge.
 */
final class ReviewPosImsRegistrationEvidence
{
    /** Record the first binding and the retail fee finding atomically. */
    public function recordRetailFee(int $companyId, int $branchId, array $evidence): int
    {
        $actorId = $this->requireDirectSuperAdmin();
        $input = $this->validatedEvidence($evidence);
        $evidence = array_replace($evidence, ['fact' => PosImsRegistrationEvidence::TIER1_POS_FEE, 'invoice_scope' => 'retail_bill']);

        return DB::transaction(function () use ($companyId, $branchId, $input, $evidence, $actorId): int {
            $this->lockReviewer($actorId);
            $scope = $this->lockProductionScope($companyId, $branchId);
            abort_unless(hash_equals($scope, $input['expected_scope_hash']), 409, 'The production registration changed after review.');
            $bindingId = DB::table('pos_ims_registration_bindings')->where('company_id', $companyId)
                ->where('branch_id', $branchId)->where('scope_hash', $scope)->lockForUpdate()->value('id');
            if ($bindingId === null) {
                $bindingId = $this->recordBinding($companyId, $branchId, $evidence);
            }

            return $this->recordFact($companyId, $branchId, (int) $bindingId, $evidence);
        });
    }

    public function recordBinding(int $companyId, int $branchId, array $evidence): int
    {
        $actorId = $this->requireDirectSuperAdmin();
        $input = $this->validatedEvidence($evidence);

        return DB::transaction(function () use ($companyId, $branchId, $input, $actorId): int {
            $this->lockReviewer($actorId);
            $scope = $this->lockProductionScope($companyId, $branchId);
            abort_unless(hash_equals($scope, $input['expected_scope_hash']), 409, 'The production registration changed after review.');
            abort_if(DB::table('pos_ims_registration_bindings')->where('scope_hash', $scope)->exists(), 409, 'A reviewed registration binding already exists.');
            $id = DB::table('pos_ims_registration_bindings')->insertGetId([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'scope_hash' => $scope,
                'reviewed_by' => $actorId,
                'evidence_reference' => $input['evidence_reference'],
                'reviewed_at_utc' => $this->utcNow(),
            ]);
            $this->audit($actorId, $companyId, 'IMS registration evidence bound', [
                'branch_id' => $branchId, 'binding_id' => $id,
            ], $input);

            return $id;
        });
    }

    public function recordFact(int $companyId, int $branchId, int $bindingId, array $evidence): int
    {
        $actorId = $this->requireDirectSuperAdmin();
        $input = $this->validatedEvidence($evidence, [
            'invoice_scope' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,39}\z/'],
            'fact' => ['required', 'in:'.PosImsRegistrationEvidence::INCOME_TAX_REPORTING.','.PosImsRegistrationEvidence::TIER1_POS_FEE],
            'finding' => ['required', 'in:applicable,not_applicable'],
            'authority_reference' => ['required', 'string', 'min:3', 'max:191', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\/-]*\z/'],
            'effective_from_utc' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            'effective_until_utc' => ['required', 'date_format:Y-m-d\TH:i:s\Z', 'after:effective_from_utc'],
        ]);

        return DB::transaction(function () use ($companyId, $branchId, $bindingId, $input, $actorId): int {
            $this->lockReviewer($actorId);
            $scope = $this->lockProductionScope($companyId, $branchId);
            abort_unless(hash_equals($scope, $input['expected_scope_hash']), 409, 'The production registration changed after review.');
            $binding = DB::table('pos_ims_registration_bindings')->where('id', $bindingId)
                ->where('company_id', $companyId)->where('branch_id', $branchId)->lockForUpdate()->first();
            abort_unless($binding && hash_equals($scope, $binding->scope_hash), 409, 'Review must match the existing exact production registration binding.');
            $reviewedAt = $this->utcNow();
            $from = $this->normalizedUtc($input['effective_from_utc']);
            $until = $this->normalizedUtc($input['effective_until_utc']);
            // For now only bounded prospective reviews; immutable corrections
            // or revocation need a separate audited design before any use.
            abort_unless($from >= $reviewedAt && $until > $from, 422, 'Review windows must be prospective and bounded.');
            $overlap = DB::table('pos_ims_registration_facts')->where('binding_id', $bindingId)
                ->where('fact', $input['fact'])->where('invoice_scope', $input['invoice_scope'])
                ->where('effective_from_utc', '<', $until)
                ->where(fn ($query) => $query->whereNull('effective_until_utc')->orWhere('effective_until_utc', '>', $from))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('pos_ims_registration_fact_revocations')
                    ->whereColumn('fact_id', 'pos_ims_registration_facts.id')->where('effective_at_utc', '<=', $from))
                ->exists();
            abort_if($overlap, 409, 'A verified fact already covers part of this window.');

            $id = DB::table('pos_ims_registration_facts')->insertGetId([
                'binding_id' => $bindingId,
                'invoice_scope' => $input['invoice_scope'],
                'fact' => $input['fact'],
                'applicable' => $input['finding'] === 'applicable',
                'reviewed_by' => $actorId,
                'authority_reference' => $input['authority_reference'],
                'evidence_reference' => $input['evidence_reference'],
                'reviewed_at_utc' => $reviewedAt,
                'effective_from_utc' => $from,
                'effective_until_utc' => $until,
            ]);
            $this->audit($actorId, $companyId, 'IMS registration fact reviewed', [
                'binding_id' => $bindingId, 'branch_id' => $branchId, 'fact_id' => $id,
                'invoice_scope' => $input['invoice_scope'], 'fact' => $input['fact'], 'finding' => $input['finding'],
                'authority_reference' => $input['authority_reference'], 'from_utc' => $from, 'until_utc' => $until,
            ], $input);

            return $id;
        });
    }

    /**
     * Append prospective withdrawal; the original finding remains visible
     * before its withdrawal. A replacement review begins at or after cutoff.
     */
    public function revokeFact(int $companyId, int $branchId, int $bindingId, int $factId, array $evidence): int
    {
        $actorId = $this->requireDirectSuperAdmin();
        $input = $this->validatedEvidence($evidence, [
            'effective_at_utc' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
        ]);

        return DB::transaction(function () use ($companyId, $branchId, $bindingId, $factId, $input, $actorId): int {
            $this->lockReviewer($actorId);
            // Lock the same parent rows as the reviewer, but allow safe
            // withdrawal of a retained registration after a route changes.
            abort_unless(DB::table('companies')->where('id', $companyId)->lockForUpdate()->first(), 404);
            $binding = DB::table('pos_ims_registration_bindings')->where('company_id', $companyId)
                ->where('branch_id', $branchId)->where('id', $bindingId)->lockForUpdate()->first();
            abort_unless($binding && hash_equals($binding->scope_hash, $input['expected_scope_hash']),
                409, 'Review must match the retained registration binding.');
            $fact = DB::table('pos_ims_registration_facts')->where('binding_id', $bindingId)->where('id', $factId)->first();
            abort_unless($fact, 404);
            $reviewedAt = $this->utcNow();
            $at = $this->normalizedUtc($input['effective_at_utc']);
            abort_unless($at >= $reviewedAt && ($fact->effective_until_utc === null || $at < $fact->effective_until_utc),
                422, 'Withdrawal must be prospective and before the existing review expires.');
            abort_if(DB::table('pos_ims_registration_fact_revocations')->where('fact_id', $factId)->exists(),
                409, 'A withdrawal already exists for this finding.');
            $id = DB::table('pos_ims_registration_fact_revocations')->insertGetId([
                'fact_id' => $factId,
                'reviewed_by' => $actorId,
                'evidence_reference' => $input['evidence_reference'],
                'reviewed_at_utc' => $reviewedAt,
                'effective_at_utc' => $at,
            ]);
            $this->audit($actorId, $companyId, 'IMS registration fact withdrawn', [
                'binding_id' => $bindingId, 'branch_id' => $branchId, 'fact_id' => $factId,
                'revocation_id' => $id, 'effective_at_utc' => $at,
            ], $input);

            return $id;
        });
    }

    /** A grant is separate from the append-only evidence and can be removed after route changes. */
    public function setOnlineActivation(int $companyId, int $branchId, int $factId, string $expectedScope, string $selectedPos, bool $enable): void
    {
        $actor = $this->requireDirectSuperAdmin();
        DB::transaction(function () use ($actor, $companyId, $branchId, $factId, $expectedScope, $selectedPos, $enable) {
            $this->lockReviewer($actor);
            $company = DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
            abort_unless($company, 404);
            $key = ['company_id' => $companyId, 'branch_id' => $branchId, 'fact_id' => $factId,
                'scope_hash' => $expectedScope, 'production_pos_id' => $selectedPos];
            if ($enable) {
                abort_if(config('pra_di_sandbox.reviewed_online_fee') === true, 409, 'Global checkout review is already enabled.');
                $scope = $this->lockProductionScope($companyId, $branchId);
                abort_unless(hash_equals($scope, $expectedScope), 409, 'Registration changed. Review again.');
                $pos = (string) DB::table('pos_ims_profiles')->where('company_id', $companyId)->value('production_pos_id');
                abort_unless(hash_equals($pos, $selectedPos), 409, 'Select the current production POS.');
                $finding = app(PosImsRegistrationEvidence::class)->currentFeeFinding($companyId, $branchId,
                    PosImsOutlet::taxpayer($company), $pos, 'retail_bill', now()->utc());
                abort_unless($finding && $finding['fact_id'] === $factId && $finding['applicable'] === false,
                    409, 'An effective, independently reviewed fee non-applicability finding is required.');
                abort_if(DB::table('pos_ims_fee_activations')->where('company_id', $companyId)->exists(),
                    409, 'Remove the prior outlet activation first.');
                DB::table('pos_ims_fee_activations')->insert($key + [
                    'binding_id' => $finding['binding_id'],
                    'activated_by' => $actor, 'activated_at_utc' => $this->utcNow(),
                ]);
            } else {
                abort_unless(DB::table('pos_ims_fee_activations')->where($key)->delete() === 1, 409);
            }
            AdminAuditLog::log($actor, $enable ? 'ims_fee_outlet_activated' : 'ims_fee_outlet_stopped', 'Company', $companyId, $key);
        });
    }

    private function requireDirectSuperAdmin(): int
    {
        abort_if(session()->has('impersonation'), 403, 'End impersonation before reviewing registration evidence.');
        return (int) AdminUser::requireSuperAdministrator()->getKey();
    }

    private function lockReviewer(int $id): void
    {
        $reviewer = AdminUser::whereKey($id)->lockForUpdate()->first();
        abort_unless($reviewer?->isSuperAdmin() && ! session()->has('impersonation'), 403);
    }

    private function lockProductionScope(int $companyId, int $branchId): string
    {
        // Same durable company row lock as settings/profile changes; branch
        // scope is checked explicitly instead of inheriting company status.
        $company = DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
        // The legacy profile has no outlet identity. Never reuse it to
        // create new evidence when two active outlets could own the route.
        // This write-side guard leaves historical reads and withdrawals intact.
        $inventory = PosImsOutlet::inventory($companyId, true);
        abort_unless($inventory['key'] === $branchId, 409, 'Review requires an unambiguous outlet.');
        $profiles = DB::table('pos_ims_profiles')->where('company_id', $companyId)->lockForUpdate()->limit(2)->get();
        $profile = $profiles->count() === 1 ? $profiles->first() : null;
        abort_unless($company && ! ($company->deleted_at ?? null) && $company->status === 'approved'
            && $company->company_status === 'active' && $company->product_type === 'pos'
            && $profile && $profile->enabled
            && $profile->environment === 'production' && $profile->production_confirmed_at,
            409, 'Review requires an active outlet and an already confirmed production IMS setup.');
        $strn = (string) ($company->fbr_sales_tax_registration_number ?? '');
        $taxpayer = $strn !== '' ? 'STRN:'.$strn : 'NTN:'.($company->ntn ?? '');
        $scope = PosImsRegistrationEvidence::productionScopeHash($companyId, $branchId, $taxpayer, (string) $profile->production_pos_id);
        abort_unless($scope !== null, 409, 'The saved taxpayer and production POS identifiers must be canonical before review.');

        // The existing binding key includes branch, so uniqueness alone
        // cannot stop the same taxpayer/POS pair being rebound to a sibling.
        // The durable company lock above serializes these same-tenant reviews.
        // Deliberately include inactive or deleted outlet IDs retained in
        // evidence; a branch status change is not registration transfer proof.
        $siblingBindings = DB::table('pos_ims_registration_bindings')
            ->where('company_id', $companyId)->where('branch_id', '!=', $branchId)
            ->orderBy('id')->lockForUpdate()->get(['branch_id', 'scope_hash']);
        foreach ($siblingBindings as $prior) {
            $priorScope = PosImsRegistrationEvidence::productionScopeHash(
                $companyId, (int) $prior->branch_id, $taxpayer, (string) $profile->production_pos_id,
            );
            abort_if($priorScope !== null && hash_equals((string) $prior->scope_hash, $priorScope),
                409, 'This production registration has retained evidence for another outlet. An outlet transfer cannot be inferred.');
        }

        return $scope;
    }

    private function validatedEvidence(array $input, array $extraRules = []): array
    {
        return Validator::make($input, $extraRules + [
            'fbr_service_charge' => ['prohibited'],
            'fee_amount' => ['prohibited'],
            'expected_scope_hash' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            'evidence_reference' => ['required', 'string', 'min:3', 'max:191', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\/-]*\z/'],
            'evidence_sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            'review_note' => ['required', 'string', 'min:10', 'max:400'],
            'independent_evidence_reviewed' => ['accepted'],
        ])->validate();
    }

    private function audit(int $actorId, int $companyId, string $action, array $metadata, array $input): void
    {
        AdminAuditLog::log($actorId, $action, 'Company', $companyId, $metadata + [
            'evidence_reference' => $input['evidence_reference'],
            'evidence_sha256' => $input['evidence_sha256'],
            'review_note' => $input['review_note'],
        ]);
    }

    private function utcNow(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    private function normalizedUtc(string $text): string
    {
        return DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $text, new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
