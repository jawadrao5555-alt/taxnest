<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;

/** Production opt-ins never inherit the sandbox rehearsal switches. */
final class ProductionPurchaseAdmission
{
    public static function module(Company $company): ?string
    {
        // DI can purchase before its provider profile is ready. Dispatch still requires the production profile.
        if ($company->product_type === 'di') {
            return 'fbr_di';
        }

        return match (ProductionGrant::serviceFor($company)) {
            'fbr_pos' => 'fbr_pos_ims',
            'pra_eims' => 'pra_eims',
            default => null,
        };
    }

    public static function permits(Company $company, string $service): bool
    {
        return $company->exists && $company->status === 'approved' && $company->isActive()
            && ! $company->trashed() && ! ConnectOwner::delegatedSession() && ! session('impersonation.readonly')
            && self::enrolled((int) $company->getKey()) && $service === self::module($company);
    }

    public static function usageEnabled(int $companyId): bool
    {
        return self::enrolled($companyId) && config('taxnest-connect-billing.production_usage_enabled') === true;
    }

    public static function enrolled(int $companyId): bool
    {
        if (! app()->environment('production') || config('taxnest-connect-billing.production_purchase_enabled') !== true || $companyId < 1) {
            return false;
        }
        $configured = config('taxnest-connect-billing.production_purchase_company_ids');
        if (! is_string($configured)) {
            return false;
        }

        // Reject the entire malformed configuration, including wildcards or partial IDs.
        $ids = array_map('trim', explode(',', $configured));
        foreach ($ids as $allowed) {
            if (! preg_match('/\A[1-9][0-9]*\z/', $allowed)) {
                return false;
            }
        }

        return in_array((string) $companyId, $ids, true);
    }
}
