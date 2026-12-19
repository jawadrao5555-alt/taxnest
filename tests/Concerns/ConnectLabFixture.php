<?php

namespace Tests\Concerns;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PricingPlan;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

trait ConnectLabFixture
{
    use ConnectPaidFixture, ConnectGrantReviewFixture;

    public function fixture(): array
    {
        $environment = 'production';
        Http::fake();

        $device = 'synthetic-device-452';
        $agentSecret = 'synthetic-agent-key-452-not-live';
        $company = Company::create([
            'name' => 'Synthetic Vendor Lab', 'ntn' => '9990452', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'health_modules' => json_encode(['lab', 'accounts']),
            'print_paper_size' => 'thermal',
            'company_status' => 'active', 'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => true,
            'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => $environment, 'agent_enabled' => true,
        ]);
        $plan = PricingPlan::create([
            'name' => 'Synthetic Lab IMS plan', 'product_type' => 'erps', 'erps_vertical' => 'health',
            'price' => 50000, 'invoice_limit' => -1, 'health_modules' => json_encode(['lab', 'accounts']),
        ]);
        Subscription::create([
            'company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic Branch', 'code' => 'QA452', 'is_active' => true,
        ]);
        DB::table('companies')->where('id', $company->id)->update([
            'agent_api_key' => $agentSecret, 'agent_api_key_hash' => hash('sha256', $agentSecret),
        ]);
        DB::table('lab_ims_onboarding_requests')->insert(['company_id' => $company->id, 'branch_id' => $branch, 'setup_case' => 'SYNTHETIC-TRACKER', 'authorized_environment' => $environment]);
        DB::table('fbr_pos_identities')->insert([
            'company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0, 'pos_id' => '999999', 'device_uid' => $device,
        ]);
        $owner = AdminUser::create(['name' => 'Test Owner', 'email' => 'qa-fiscal-452@example.test', 'password' => 'synthetic-only', 'role' => 'super_admin']);
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device]);
        DB::table('reviewed_device_proofs')->insert([
            'company_id' => $company->id, 'device_uid' => $device, 'pos_id' => '999999', 'environment' => $environment,
            'action' => 'approve', 'actor_id' => $owner->id, 'evidence_reference' => 'QA ONLY',
            'evidence_sha256' => str_repeat('a', 64), 'review_note' => 'Synthetic route test only.', 'created_at' => now(),
        ]);

        config(["lab-ims.{$environment}_enabled" => true, "lab-ims-vendor.fiscal.{$environment}_enabled" => true]);

        config(['lab-ims-vendor.fiscal.service_maps' => [
            $environment => [$company->id => [$branch => [
                'QA-SVC' => ['pct' => '12345678', 'rate' => '16.00', 'name' => 'Test Service'],
            ]]],
        ]]);
        $this->paidConnectTerm($company, 'fbr_pos_ims');
        app()->instance('env', 'production');
        config(['connect-developer.production_management' => true,
            'taxnest-connect.ims_production_dispatch' => true,
            'taxnest-connect-billing.production_purchase_enabled' => true,
            'taxnest-connect-billing.production_usage_enabled' => true,
            'taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id]);
        $token = 'tn_live_'.str_repeat('c', 64);
        DB::table('connect_api_grants')->insert(['company_id' => $company->id, 'branch_id' => $branch,
            'service' => 'fbr_pos', 'environment' => 'production', 'token_hash' => hash('sha256', $token), 'generation' => 1]);
        $this->reviewConnectGrant($company->id, $branch, 'fbr_pos');
        $invoice = $this->invoice();
        $invoice['schema_version'] = 'connect-ims-v1';
        $invoice['lines'][0] += ['item_code' => 'QA-SVC', 'item_name' => 'Test Service', 'item_type' => 'service',
            'tax_rate' => '16.00', 'pct_code' => '12345678'];
        unset($invoice['lines'][0]['service_code']);
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Connect-Mode' => 'production-submit'];
        $agent = ['Authorization' => 'Bearer '.$agentSecret];
        $poll = '/api/agent/pending-invoices?device_uid='.$device;

        return compact('company', 'branch', 'invoice', 'headers', 'agent', 'device', 'poll');
    }

    private function invoice(): array
    {
        return [
            'external_invoice_id' => 'QA-452-001',
            'issued_at' => '2026-11-30T18:00:00+05:00',
            'currency' => 'PKR',
            'lines' => [['service_code' => 'QA-SVC', 'quantity' => '1.000', 'unit_price' => '100.00',
                'discount_amount' => '0.00', 'tax_amount' => '16.00', 'line_total' => '116.00']],
            'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '16.00',
            'invoice_total' => '116.00', 'received_amount' => '116.00', 'payment_method' => 'cash',
        ];
    }
}
