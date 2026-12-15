<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only, registration-scoped facts. No checkout, installer, or public
 * entry point. A future caller must supply server-verified route identity,
 * not lookup keys taken from a request, receipt, or Agent payload.
 */
final class PosImsRegistrationEvidence
{
    public const INCOME_TAX_REPORTING = 'income_tax_reporting';
    public const TIER1_POS_FEE = 'tier1_pos_fee';

    public static function productionScopeHash(int $companyId, int $branchId, string $taxpayerIdentity, string $posId): ?string
    {
        // Canonical evidence keys; avoid permissive normalization that could
        // silently turn different registration identifiers into the same key.
        if ($companyId < 1 || $branchId < 1
            || ! preg_match('/\A(?:NTN|STRN):[0-9]{1,20}\z/', $taxpayerIdentity)
            || ! preg_match('/\A[1-9][0-9]{0,19}\z/', $posId)) {
            return null;
        }

        return hash('sha256', json_encode(['ims_registration_v1', 'production', $companyId, $branchId, $taxpayerIdentity, $posId], JSON_THROW_ON_ERROR));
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
        $unknown = [self::INCOME_TAX_REPORTING => null, self::TIER1_POS_FEE => null];
        $scopeHash = self::productionScopeHash($companyId, $branchId, $taxpayerIdentity, $posId);
        if ($scopeHash === null || ! preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $invoiceScope)
            || ! Schema::hasTable('pos_ims_registration_bindings')
            || ! Schema::hasTable('pos_ims_registration_facts')
            || ! Schema::hasTable('branches')
            || ! DB::table('branches')->where('id', $branchId)->where('company_id', $companyId)->where('is_active', true)->exists()) {
            return $unknown;
        }

        $at = DateTimeImmutable::createFromInterface($asOf)
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $binding = DB::table('pos_ims_registration_bindings')->where('company_id', $companyId)
            ->where('branch_id', $branchId)->where('scope_hash', $scopeHash)
            ->where('reviewed_at_utc', '<=', $at)->first();
        if (! $binding || ! hash_equals($scopeHash, (string) $binding->scope_hash)
            || (int) $binding->reviewed_by < 1 || trim((string) $binding->evidence_reference) === '') {
            return $unknown;
        }

        foreach (array_keys($unknown) as $fact) {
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
                || (int) $row->reviewed_by < 1 || trim((string) $row->authority_reference) === ''
                || trim((string) $row->evidence_reference) === ''
                || ! in_array($row->applicable, [true, false, 1, 0, '1', '0'], true)) {
                continue;
            }
            $unknown[$fact] = (bool) $row->applicable;
        }

        return $unknown;
    }
}
