<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only, registration-scoped facts. Callers supply verified route identity,
 * not lookup keys taken from a request, receipt, or Agent payload.
 */
final class PosImsRegistrationEvidence
{
    public const INCOME_TAX_REPORTING = 'income_tax_reporting';
    public const TIER1_POS_FEE = 'tier1_pos_fee';

    /** The review page exposes only these results, never the registration inputs. */
    public static function productionScopeChecks(int $companyId, ?int $branchId, string $taxpayerIdentity, ?string $posId): array
    {
        return [
            'company_key' => $companyId > 0,
            'outlet' => $branchId !== null && $branchId >= PosImsOutlet::COMPANY_DEFAULT,
            'taxpayer_format' => preg_match('/\A(?:NTN|STRN):[0-9]{1,20}\z/', $taxpayerIdentity) === 1,
            'pos_format' => $posId === null ? null : preg_match('/\A[1-9][0-9]{0,19}\z/', $posId) === 1,
        ];
    }

    public static function productionScopeHash(int $companyId, int $branchId, string $taxpayerIdentity, string $posId): ?string
    {
        // Do not normalize registration identifiers into a different evidence key.
        $checks = self::productionScopeChecks($companyId, $branchId, $taxpayerIdentity, $posId);
        if (in_array(false, $checks, true) || in_array(null, $checks, true)) {
            return null;
        }

        return hash('sha256', json_encode(['ims_registration_v1', 'production', $companyId,
            $branchId === PosImsOutlet::COMPANY_DEFAULT ? 'company_default' : $branchId, $taxpayerIdentity, $posId], JSON_THROW_ON_ERROR));
    }

    /** @return array{income_tax_reporting: ?bool, tier1_pos_fee: ?bool} */
    public function factsForReviewedRoute(
        int $companyId,
        int $branchId,
        string $taxpayerIdentity,
        string $posId,
        string $invoiceScope,
        DateTimeInterface $asOf,
    ): array {
        $revisions = $this->reviewedRevisions($companyId, $branchId, $taxpayerIdentity, $posId, $invoiceScope, $asOf);

        return [
            self::INCOME_TAX_REPORTING => $revisions[self::INCOME_TAX_REPORTING]['applicable'] ?? null,
            self::TIER1_POS_FEE => $revisions[self::TIER1_POS_FEE]['applicable'] ?? null,
        ];
    }

    /**
     * Read-only preflight: capture the intent to use one reviewed production
     * fee finding at a server-owned finalization time. Accept only trusted
     * server route data and a server-derived finalized sale identity hash.
     * Neither request data nor saved company profile alone proves that route.
     * Null means review required. It must never mean a free fee or override
     * existing checkout. This is not stored, exposed or wired to checkout.
     */
    public function proposedFinalizationSnapshotForVerifiedRoute(
        int $companyId,
        int $branchId,
        string $taxpayerIdentity,
        string $posId,
        string $invoiceScope,
        string $finalizedSaleHash,
        DateTimeInterface $finalizedAt,
    ): ?PosImsFeeDecisionPreview {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $finalizedSaleHash)) {
            return null;
        }

        $fee = $this->currentFeeFinding($companyId, $branchId, $taxpayerIdentity, $posId, $invoiceScope, $finalizedAt);
        if ($fee === null) {
            return null;
        }

        $scope = self::productionScopeHash($companyId, $branchId, $taxpayerIdentity, $posId);
        return new PosImsFeeDecisionPreview(
            companyId: $companyId,
            branchId: $branchId,
            registrationScopeHash: $scope,
            invoiceScope: $invoiceScope,
            finalizedSaleHash: $finalizedSaleHash,
            finalizedAtUtc: DateTimeImmutable::createFromInterface($finalizedAt)
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            bindingRevisionId: $fee['binding_id'],
            factRevisionId: $fee['fact_id'],
            proposedRupees: $fee['applicable'] ? 1 : 0,
        );
    }

    /** Read-only finding; not a fee quote and never an authorization to charge.
     * @return array{binding_id: int, fact_id: int, applicable: bool}|null
     */
    public function currentFeeFinding(
        int $companyId,
        int $branchId,
        string $taxpayerIdentity,
        string $posId,
        string $invoiceScope,
        DateTimeInterface $asOf,
    ): ?array {
        if ($asOf > now() || ! Schema::hasTable('pos_ims_registration_fact_revocations')) {
            return null;
        }
        $scope = self::productionScopeHash($companyId, $branchId, $taxpayerIdentity, $posId);
        if ($scope === null) {
            return null;
        }

        $fee = $this->reviewedRevisions($companyId, $branchId, $taxpayerIdentity, $posId, $invoiceScope, $asOf, feeOnly: true)[self::TIER1_POS_FEE] ?? null;
        if ($fee === null) {
            return null;
        }

        // Corrupt/imported legacy evidence may hold the exact registration
        // under multiple outlets even though the current writer rejects it.
        // A new proposal must not choose one; do not reinterpret past records.
        $siblings = DB::table('pos_ims_registration_bindings')->where('company_id', $companyId)
            ->where('branch_id', '!=', $branchId)->cursor();
        foreach ($siblings as $prior) {
            $priorScope = self::productionScopeHash($companyId, (int) $prior->branch_id, $taxpayerIdentity, $posId);
            if ($priorScope !== null && hash_equals((string) $prior->scope_hash, $priorScope)) {
                return null;
            }
        }

        return $fee;
    }

    /** @return array<string, array{binding_id: int, fact_id: int, applicable: bool}> */
    private function reviewedRevisions(
        int $companyId,
        int $branchId,
        string $taxpayerIdentity,
        string $posId,
        string $invoiceScope,
        DateTimeInterface $asOf,
        bool $feeOnly = false,
    ): array {
        $revisions = [];
        $scopeHash = self::productionScopeHash($companyId, $branchId, $taxpayerIdentity, $posId);
        if ($scopeHash === null || ! preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $invoiceScope)
            || ! Schema::hasTable('pos_ims_registration_bindings')
            || ! Schema::hasTable('pos_ims_registration_facts')
            || ! Schema::hasTable('branches')
            || ($branchId === PosImsOutlet::COMPANY_DEFAULT
                ? DB::table('branches')->where('company_id', $companyId)->exists()
                : ! DB::table('branches')->where('id', $branchId)->where('company_id', $companyId)->where('is_active', true)->exists())) {
            return $revisions;
        }

        $at = DateTimeImmutable::createFromInterface($asOf)
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $binding = DB::table('pos_ims_registration_bindings')->where('company_id', $companyId)
            ->where('branch_id', $branchId)->where('scope_hash', $scopeHash)
            ->where('reviewed_at_utc', '<=', $at)->first();
        if (! $binding || ! hash_equals($scopeHash, (string) $binding->scope_hash)
            || (int) $binding->reviewed_by < 1 || trim((string) $binding->evidence_reference) === '') {
            return $revisions;
        }

        foreach ($feeOnly ? [self::TIER1_POS_FEE] : [self::INCOME_TAX_REPORTING, self::TIER1_POS_FEE] as $fact) {
            $matches = DB::table('pos_ims_registration_facts')->where('binding_id', $binding->id)
                ->where('invoice_scope', $invoiceScope)->where('fact', $fact)
                ->where('reviewed_at_utc', '<=', $at)->where('effective_from_utc', '<=', $at)
                ->where(fn ($query) => $query->whereNull('effective_until_utc')->orWhere('effective_until_utc', '>', $at))
                ->when(Schema::hasTable('pos_ims_registration_fact_revocations'), fn ($query) =>
                    $query->whereNotExists(fn ($withdrawn) => $withdrawn->selectRaw('1')->from('pos_ims_registration_fact_revocations')
                        ->whereColumn('fact_id', 'pos_ims_registration_facts.id')->where('effective_at_utc', '<=', $at)))
                ->limit(2)->get();
            $row = $matches->first();
            // No precedence on overlap. Avoid case-insensitive cross-scope
            // matches on MariaDB and fallback to Unknown on malformed rows.
            if ($matches->count() !== 1 || $row->fact !== $fact || $row->invoice_scope !== $invoiceScope
                // Historical reads may include imported rows; a current fee
                // finding must follow the prospective writer's review order.
                || ($feeOnly && ($row->effective_until_utc === null
                    || $row->reviewed_at_utc < $binding->reviewed_at_utc
                    || $row->effective_from_utc < $row->reviewed_at_utc))
                || (int) $row->reviewed_by < 1 || trim((string) $row->authority_reference) === ''
                || trim((string) $row->evidence_reference) === ''
                || ! in_array($row->applicable, [true, false, 1, 0, '1', '0'], true)) {
                continue;
            }
            $revisions[$fact] = ['binding_id' => (int) $binding->id, 'fact_id' => (int) $row->id, 'applicable' => (bool) $row->applicable];
        }

        return $revisions;
    }
}
