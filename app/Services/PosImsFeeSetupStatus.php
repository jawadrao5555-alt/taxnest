<?php

namespace App\Services;

use App\Models\Company;
use App\Models\PosImsProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Status for the IMS setup page, deliberately independent of checkout. */
final class PosImsFeeSetupStatus
{
    public function __construct(private readonly PosImsRegistrationEvidence $evidence) {}

    public function forCompany(Company $company, ?PosImsProfile $profile): string
    {
        if (! $profile || (int) $profile->company_id !== (int) $company->getKey()
            || ! $profile->enabled || $profile->environment !== 'production'
            || ! $profile->production_confirmed_at || ! Schema::hasTable('branches')) {
            return 'not_verified';
        }

        // The current company-wide IMS profile cannot safely identify an
        // outlet registration when multiple active locations are present.
        $outlets = DB::table('branches')->where('company_id', $company->getKey())
            ->where('is_active', true)->limit(2)->pluck('id');
        if ($outlets->count() !== 1) {
            return 'not_verified';
        }

        $strn = (string) ($company->fbr_sales_tax_registration_number ?? '');
        $identity = $strn !== '' ? 'STRN:'.$strn : 'NTN:'.($company->ntn ?? '');
        $finding = $this->evidence->currentFeeFinding(
            (int) $company->getKey(), (int) $outlets->first(), $identity,
            (string) $profile->production_pos_id, 'retail_bill', now(),
        );

        return $finding === null ? 'not_verified' : ($finding['applicable'] ? 'on' : 'off');
    }
}
