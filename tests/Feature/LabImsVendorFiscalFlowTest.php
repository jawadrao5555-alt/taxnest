<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\HealthAccessService;
use App\Services\LabImsTransport;
use App\Support\QrImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LabImsVendorFiscalFlowTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/lab-ims/fiscal/v1/invoices';

    public static function environments(): array
    {
        return [['sandbox'], ['production']];
    }

    #[DataProvider('environments')]
    public function test_vendor_and_existing_agent_share_one_scope_bound_fiscal_identity(string $environment): void
    {
        // Production mode in this test is a local synthetic fixture, never an outbound request.
        Http::fake();
        $this->withoutVite();
        $this->assertTrue(class_exists(LabImsTransport::class), 'Run this test on the combined #450 + #452 candidate.');

        $device = 'synthetic-device-452';
        $agentSecret = 'synthetic-agent-key-452-not-live';
        $company = Company::create([
            'name' => 'Synthetic Vendor Lab', 'ntn' => '9990452', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'health_modules' => json_encode(['lab', 'accounts']),
            'print_paper_size' => $environment === 'sandbox' ? 'thermal58' : 'thermal',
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
        $this->actingAs($owner, 'admin');
        $grantUrl = "/admin/companies/{$company->id}/branches/{$branch}/lab-ims-fiscal/{$environment}/vendor-credential/";
        $this->postJson($grantUrl.'issue')->assertConflict();
        config(["lab-ims.{$environment}_enabled" => true, "lab-ims-vendor.fiscal.{$environment}_enabled" => true]);
        $this->postJson($grantUrl.'issue')->assertConflict(); // missing approved map
        config(['lab-ims-vendor.fiscal.service_maps' => [
            $environment => [$company->id => [$branch => [
                'QA-SVC' => ['pct' => '12345678', 'rate' => '16.00', 'name' => 'Test Service'],
            ]]],
        ]]);
        $vendorSecret = $this->postJson($grantUrl.'issue')->assertOk()->json('token');
        $vendor = ['Authorization' => 'Bearer '.$vendorSecret];
        $qaVendor = ['Authorization' => 'Bearer labqa_'.str_repeat('1', 64)];
        $agent = ['Authorization' => 'Bearer '.$agentSecret];
        $this->postJson(self::API, $this->invoice(), $qaVendor)->assertUnauthorized();
        $ref = $this->postJson(self::API, $this->invoice(), $vendor)->assertStatus(202)
            ->assertJsonPath('status', 'pending')->assertJsonPath('qr_payload', null)
            ->assertJsonPath('environment', $environment)->json('reference');
        $this->assertDatabaseCount('lab_ims_dispatch_links', 1);
        $this->assertDatabaseCount('fbr_pos_transactions', 1);
        $this->assertDatabaseCount('lab_ims_vendor_invoices', 0);
        $this->postJson(self::API, $this->invoice(), $vendor)->assertOk()->assertJsonPath('reference', $ref);
        $this->postJson(self::API, [...$this->invoice(), 'payment_method' => 'card'], $vendor)->assertConflict();
        $rotated = $this->postJson($grantUrl.'rotate')->assertOk()->json('token');
        $this->getJson(self::API.'/'.$ref, $vendor)->assertUnauthorized();
        $vendor = ['Authorization' => 'Bearer '.$rotated];
        $this->postJson(self::API, $this->invoice(), $vendor)->assertOk()->assertJsonPath('reference', $ref);

        $otherEnvironment = $environment === 'sandbox' ? 'production' : 'sandbox';
        $otherToken = 'labims_'.str_repeat('9', 64);
        DB::table('lab_ims_fiscal_vendor_grants')->insert([
            'company_id' => $company->id, 'branch_id' => $branch, 'environment' => $otherEnvironment,
            'token_hash' => hash('sha256', $otherToken), 'generation' => 1,
        ]);
        $this->getJson(self::API.'/'.$ref, ['Authorization' => 'Bearer '.$otherToken])->assertNotFound();

        $pollUrl = '/api/agent/pending-invoices?device_uid='.$device;
        $poll = $this->getJson($pollUrl, $agent)->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('invoices.0.payload.TotalBillAmount', 116);
        $callbackUrl = '/api/agent/submit-result';
        $callback = [
            'transaction_id' => $poll->json('invoices.0.transaction_id'),
            'device_uid' => $device,
            'submission_claim' => $poll->json('invoices.0.submission_claim'),
        ];
        $this->postJson($callbackUrl, $callback + ['success' => false, 'outcome_unknown' => true, 'error' => 'Synthetic timeout'], $agent)
            ->assertOk()->assertJsonPath('verification_pending', true);
        $this->getJson(self::API.'/'.$ref, $vendor)->assertOk()->assertJsonPath('status', 'verification_pending')->assertJsonPath('qr_payload', null);
        $this->getJson($pollUrl, $agent)->assertJsonPath('count', 0);

        $operator = $this->labUser($company, HealthAccessService::ROLE_OWNER);
        $receiptUrl = route('health.lab.ims-receipts.show', $ref);
        $searchUrl = route('health.lab.ims-receipts', ['bill' => 'QA-452-001']);
        $this->actingAs($operator, 'health')->get($searchUrl)
            ->assertOk()->assertSee($ref)->assertSee('IMS verification pending')->assertDontSee('Open receipt');
        $this->get($receiptUrl)->assertConflict();

        $number = '9999992611301234564520';
        $this->postJson($callbackUrl, $callback + [
            'success' => true, 'pra_invoice_number' => $number, 'response' => ['Code' => '100', 'InvoiceNumber' => $number],
        ], $agent)->assertOk();
        $this->getJson(self::API.'/'.$ref, $vendor)->assertOk()->assertJsonPath('fiscal_number', $number)
            ->assertJsonPath('qr_payload', $number)->assertJsonPath('central_verification', 'unknown');

        $ops = app(\App\Services\LiveOps\ConnectInboxDiagnostics::class)->read($company->id, $branch, now(), now());
        self::assertSame(['local_accepted' => 1, 'local_rejected' => 0, 'unverified' => 0], $ops['native_lab_proof'][$environment]);
        $ims = collect($ops['routes'])->first(fn ($row) => $row['service'] === 'IMS' && $row['environment'] === 'sandbox');
        self::assertSame(0, $ims['connect_lab_proof']['local_accepted']);
        self::assertStringNotContainsString($number, json_encode($ops, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($ref, json_encode($ops, JSON_THROW_ON_ERROR));
        config(["lab-ims-vendor.fiscal.{$environment}_enabled" => false]);
        $this->actingAs($operator, 'health')->get(route('health.lab'))->assertOk()->assertSee('Lab IMS receipts');
        $this->get($searchUrl)->assertOk()->assertSee('Open receipt');
        $qr = QrImage::dataUri($number, 4, 4);
        $this->assertNotEmpty($qr);
        $receipt = $this->get($receiptUrl)->assertOk()->assertSee('QA-452-001')
            ->assertSee('FBR: '.$number)->assertSee('src="'.$qr.'" alt="FBR QR Code"', false);
        if ($environment === 'sandbox') {
            $receipt->assertSee('Sandbox test receipt')->assertSee('name="taxnest-print-paper" content="58mm"', false);
        } else {
            $receipt->assertDontSee('Sandbox test receipt')->assertSee('name="taxnest-print-paper" content="80mm"', false);
        }
        $this->get($receiptUrl)->assertOk()->assertSee('FBR: '.$number);
        $this->getJson($pollUrl, $agent)->assertJsonPath('count', 0);
        $this->assertDatabaseCount('lab_ims_dispatch_links', 1);

        $otherBranch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Other Branch', 'code' => 'QA452-OTHER', 'is_active' => true,
        ]);
        $receptionist = $this->labUser($company, 'health_receptionist');
        DB::table('branch_user')->insert(['branch_id' => $otherBranch, 'user_id' => $receptionist->id]);
        $this->actingAs($receptionist, 'health')->get($searchUrl)->assertOk()->assertDontSee($ref);
        $this->getJson($receiptUrl)->assertNotFound();
        $this->actingAs($this->labUser($company, 'health_lab_tech'), 'health')->getJson($receiptUrl)->assertForbidden();

        $foreignLab = Company::create([
            'name' => 'Other Synthetic Lab', 'ntn' => '9990453', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'company_status' => 'active', 'health_modules' => json_encode(['lab', 'accounts']),
        ]);
        Subscription::create([
            'company_id' => $foreignLab->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $this->actingAs($this->labUser($foreignLab, HealthAccessService::ROLE_OWNER), 'health')
            ->get($searchUrl)->assertOk()->assertDontSee($ref);
        $this->getJson($receiptUrl)->assertNotFound();

        $this->actingAs($owner, 'admin');
        $this->postJson(self::API, $this->invoice(), $vendor)->assertOk()->assertJsonPath('reference', $ref);
        $this->postJson(self::API, [...$this->invoice(), 'external_invoice_id' => 'QA-NEW'], $vendor)->assertConflict();
        $this->assertDatabaseCount('fbr_pos_transactions', 1);
        $this->postJson($grantUrl.'revoke')->assertOk();
        $this->getJson(self::API.'/'.$ref, $vendor)->assertUnauthorized();
        Http::assertNothingSent();
    }

    private function labUser(Company $company, string $role): User
    {
        return User::create([
            'company_id' => $company->id,
            'name' => 'Synthetic Lab operator',
            'email' => Str::uuid().'@example.test',
            'password' => 'local-only',
            'language' => 'en',
            'health_role' => $role,
            'is_active' => true,
        ]);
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
