<?php

namespace App\Services\TaxNestConnect;

use App\Models\Branch;
use App\Models\Company;
use App\Services\FbrService;

/** Checks the operator's reviewed setup locally, without granting dispatch authority. */
final class ProductionDiProfile
{
    public function matches(Company $company, Branch $branch): bool
    {
        if ((int) $branch->company_id !== (int) $company->id || ! $branch->is_active) {
            return false;
        }

        $profiles = config('taxnest-connect.di_production_profiles', []);
        $profile = $profiles[$company->id][$branch->id] ?? null;
        $reference = $profile['review_reference'] ?? null;
        if (! is_string($reference) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}\z/', $reference) !== 1
            || ! $this->matchesSeller($company, $branch, $profile)) {
            return false;
        }

        $items = $profile['items'] ?? null;
        $rate = $company->getStandardTaxRateValue();
        if (! is_array($items) || $items === [] || $rate <= 0 || $rate > 100) {
            return false;
        }
        $standardRate = number_format($rate, 2, '.', '');
        foreach ($items as $code => $approved) {
            if (preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', (string) $code) !== 1
                || ! NativeDiStandardSale::acceptsMapping($approved, $standardRate)) {
                return false;
            }
        }

        return true;
    }

    private function matchesSeller(Company $company, Branch $branch, array $profile): bool
    {
        $registration = $company->fbr_registration_no ?: $company->ntn;
        $origin = $branch->province ?: $company->province;
        if (! is_string($registration) || preg_match('/\A(?:[0-9]{7}|[A-Z][0-9]{6}|[0-9]{13})\z/', $registration) !== 1
            || ! is_string($origin) || trim($origin) === '') {
            return false;
        }

        $text = static fn (?string $value): string => trim(preg_replace('/\s+/', ' ', $value ?? ''));
        $province = app(FbrService::class)->normalizeProvince($origin);
        $expected = [
            'seller_tax_id' => $registration,
            'seller_name' => $text($company->fbr_business_name ?: $company->name),
            'seller_address' => $text($company->address),
            'seller_province' => $province,
        ];
        foreach ($expected as $key => $value) {
            if ($value === '' || ($profile[$key] ?? null) !== $value) {
                return false;
            }
        }

        return in_array($province, DiSandboxInvoice::PROVINCES, true);
    }
}
