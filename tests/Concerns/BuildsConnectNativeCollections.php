<?php

namespace Tests\Concerns;

use App\Models\{AdminUser, Company, PricingPlan, Subscription, User};
use App\Services\BranchContextService;
use App\Services\TaxNestConnect\NativeCollectionBinding;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait BuildsConnectNativeCollections
{
    protected function fixture(string $purpose): array
    {
        Http::preventStrayRequests();
        Http::fake();
        $school = $purpose === NativeCollectionBinding::SCHOOL;
        $type = $school ? 'education' : 'hospital';
        $head = $school ? 'tuition' : 'consultation';
        $company = Company::create([
            'name' => 'Synthetic Native Facility', 'product_type' => 'fbrpos', 'pos_type' => $type,
            'business_category' => $type, 'ntn' => '9990155', 'status' => 'approved', 'company_status' => 'active',
            'agent_enabled' => true, 'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => true, 'fbr_pos_id' => '765432',
            'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => 'sandbox',
        ]);
        $plan = PricingPlan::create(['name' => 'Synthetic payment collection', 'price' => 100, 'product_type' => 'fbrpos', 'invoice_limit' => -1]);
        Subscription::create(['company_id' => $company->id, 'pricing_plan_id' => $plan->id,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(), 'active' => true, 'override_type' => 'lifetime']);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Synthetic Campus', 'code' => 'Q155', 'is_active' => true]);
        $admin = AdminUser::create(['name' => 'Synthetic Reviewer', 'email' => 'native-review@example.test', 'password' => 'synthetic', 'role' => 'super_admin']);
        $owner = User::create(['company_id' => $company->id, 'name' => 'Synthetic Owner', 'email' => 'native-owner@example.test',
            'password' => 'synthetic', 'role' => 'company_admin', 'pos_role' => 'pos_admin', 'is_active' => true]);
        $device = 'synthetic-receipt-counter';
        $nativeToken = bin2hex(random_bytes(24));
        DB::table('companies')->where('id', $company->id)->update(['agent_api_key' => $nativeToken, 'agent_api_key_hash' => hash('sha256', $nativeToken)]);
        $agent = ['Authorization' => 'Bearer '.$nativeToken];
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device]);
        DB::table('fbr_pos_identities')->insert(['company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0, 'pos_id' => '765432', 'device_uid' => $device]);
        $proof = DB::table('reviewed_device_proofs')->insertGetId(['company_id' => $company->id, 'device_uid' => $device, 'pos_id' => '765432',
            'environment' => 'sandbox', 'action' => 'approve', 'actor_id' => $admin->id, 'evidence_reference' => 'TEST-ONLY',
            'evidence_sha256' => str_repeat('a', 64), 'review_note' => 'Synthetic profile', 'created_at' => now()]);
        $profile = ['purpose' => $purpose, 'settlement' => 'single_full_payment', 'approval_reference' => 'SYNTHETIC-MAPPING',
            'proof_id' => $proof, 'pos_id' => '765432', 'device_uid' => $device, 'heads' => [$head => ['pct' => '12345678', 'rate' => '16.00']]];
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-native-collection.enabled' => true,
            'taxnest-connect-native-collection.profiles' => [$company->id.':'.$branch => $profile]]);
        $catalogue = $school ? 'school_fee_heads' : 'hospital_services';
        DB::table($catalogue)->insert(['company_id' => $company->id, 'code' => $head, 'label' => 'Private Catalogue Label',
            'active' => true, 'ims_pct_code' => '12345678', 'ims_tax_rate' => '16.00'] + ($school ? [] : ['service_head' => $head, 'rate_paisa' => 11600]));
        $this->actingAs($admin, 'admin');
        $token = $this->postJson("/admin/companies/{$company->id}/branches/{$branch}/connect/sandbox/credential/issue")->assertOk()->json('token');
        $vendor = ['Authorization' => 'Bearer '.$token];
        return compact('company', 'branch', 'device', 'admin', 'owner', 'vendor', 'agent', 'profile', 'purpose', 'head', 'catalogue');
    }

    protected function reserveInput(string $purpose): array
    {
        return ['native_request_key' => (string) Str::uuid(), 'external_invoice_id' => 'SYNTH-EXT-'.Str::random(12), 'purpose' => $purpose];
    }

    protected function nativeForm(string $purpose, int $branch, array $input, ?string $binding = null): array
    {
        return ['request_key' => $input['native_request_key'], 'expected_branch_key' => $branch, 'amount' => '116.00', 'payment_method' => 'cash']
            + ($binding === null ? [] : ['connect_binding_reference' => $binding])
            + ($purpose === NativeCollectionBinding::SCHOOL
                ? ['student_reference' => 'PRIVATE-STUDENT-REF', 'student_name' => 'PRIVATE PERSON', 'fee_period' => '2026-12', 'fee_head' => 'tuition',
                    'fee_lines' => [['fee_head' => 'tuition', 'amount' => '116.00']], 'cash_confirmed' => true]
                : ['patient_reference' => 'PRIVATE-PATIENT-REF', 'patient_name' => 'PRIVATE PERSON', 'service_head' => 'consultation', 'total_amount' => '116.00',
                    'service_lines' => [['service_head' => 'consultation', 'amount' => '116.00']], 'payment_confirmed' => true]);
    }

    protected function postNative(array $fixture, array $form): TestResponse
    {
        $this->actingAs($fixture['owner'], 'fbrpos')->withSession([BranchContextService::SESSION_KEY => $fixture['branch']]);
        return $this->postJson($fixture['purpose'] === NativeCollectionBinding::SCHOOL ? '/fbr-pos/school-fees' : '/fbr-pos/hospital', $form);
    }
}
