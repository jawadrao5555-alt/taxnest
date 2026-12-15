<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\TaxNestConnect\CommercialRehearsal;
use App\Services\TaxNestConnect\ProductionPurchaseAdmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ConnectProductionPurchaseAdmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_requires_explicit_switch_active_enrollment_and_matching_service(): void
    {
        $company = $this->company('9020001');
        $other = $this->company('9020002');
        config([
            'taxnest-connect-billing.enabled' => true,
            'taxnest-connect-billing.production_purchase_enabled' => true,
            'taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id,
        ]);
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_di'));

        $this->app->instance('env', 'production');
        self::assertFalse(CommercialRehearsal::enabled());
        config(['taxnest-connect-billing.production_purchase_enabled' => false]);
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_di'));

        config(['taxnest-connect-billing.production_purchase_enabled' => true]);
        self::assertTrue(ProductionPurchaseAdmission::permits($company, 'fbr_di'));
        self::assertFalse(ProductionPurchaseAdmission::permits($other, 'fbr_di'));
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_pos_ims'));
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'pra_eims'));
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'white_label'));

        $company->forceFill(['company_status' => 'suspended']);
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_di'));
        $company->forceFill(['company_status' => 'active', 'status' => 'pending']);
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_di'));
        $company->forceFill(['status' => 'approved', 'deleted_at' => now()]);
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_di'));
    }

    public function test_ambiguous_configuration_and_delegated_view_stay_closed(): void
    {
        $company = $this->company('9020003');
        $this->app->instance('env', 'production');
        config(['taxnest-connect-billing.production_purchase_enabled' => true]);

        foreach (['', '*', '0,'.$company->id, '0'.$company->id, $company->id.',bad', $company->id.','] as $invalid) {
            config(['taxnest-connect-billing.production_purchase_company_ids' => $invalid]);
            self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_di'));
        }

        config(['taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id]);
        $this->withSession(['impersonation.readonly' => true]);
        self::assertFalse(ProductionPurchaseAdmission::permits($company, 'fbr_di'));
    }

    private function company(string $ntn): Company
    {
        return Company::create(['name' => 'Fictional Connect company', 'ntn' => $ntn,
            'product_type' => 'di', 'status' => 'approved', 'company_status' => 'active', 'onboarding_completed' => true]);
    }
}
