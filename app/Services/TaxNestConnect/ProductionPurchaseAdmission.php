<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;

/**
 * Production DI purchase eligibility, independent of rehearsal/write-path gates.
 *
 * A positive result is not actor authorization, proof verification, a grant, or
 * permission to dispatch. Apply it to the canonical locked company in each write.
 */
final class ProductionPurchaseAdmission
{
    public static function permits(Company $company, string $service): bool
    {
        if (! app()->environment('production')
            || config('taxnest-connect-billing.production_purchase_enabled') !== true
            || $service !== 'fbr_di'
            || ! $company->exists
            || $company->product_type !== 'di'
            || $company->status !== 'approved'
            || ! $company->isActive()
            || $company->trashed()
            || ConnectOwner::delegatedSession()
            || session('impersonation.readonly')) {
            return false;
        }

        $id = (string) $company->getKey();
        $configured = config('taxnest-connect-billing.production_purchase_company_ids');
        if (! is_string($configured) || ! preg_match('/\A[1-9][0-9]*\z/', $id)) {
            return false;
        }

        // Reject malformed configuration, including a wildcard or partial ID,
        // rather than silently commissioning a subset of companies.
        $ids = array_map('trim', explode(',', $configured));
        foreach ($ids as $allowed) {
            if (! preg_match('/\A[1-9][0-9]*\z/', $allowed)) {
                return false;
            }
        }

        return in_array($id, $ids, true);
    }
}
