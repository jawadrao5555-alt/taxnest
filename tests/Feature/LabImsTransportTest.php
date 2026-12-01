<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Services\LabImsAcknowledgement;
use App\Services\LabImsTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LabImsTransportTest extends TestCase
{
    use RefreshDatabase;

    public static function environments(): array
    {
        return [['sandbox'], ['production']];
    }

    #[DataProvider('environments')]
    public function test_original_invoice_uses_existing_ims_agent_and_correlated_status(string $environment): void
    {
        // Both environment modes are simulated; no network calls or real keys.
        $company = Company::create([
            'name' => 'Synthetic Transport Lab', 'ntn' => '9990052', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'company_status' => 'active', 'fbr_pos_enabled' => false, 'fbr_reporting_enabled' => false,
            'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => $environment, 'agent_enabled' => true,
        ]);
        $key = 'synthetic-Lab-key-not-live';
        DB::table('companies')->where('id', $company->id)->update(['agent_api_key' => $key, 'agent_api_key_hash' => hash('sha256', $key)]);
        $company->refresh();
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic East', 'code' => 'QA-52', 'is_active' => true,
        ]);
        $device = 'qa-ims-fake-device';
        DB::table('lab_ims_onboarding_requests')->insert(['company_id' => $company->id, 'branch_id' => $branch, 'setup_case' => 'LAB-52']);
        $actor = AdminUser::create(['name' => 'Synthetic Lab Admin', 'email' => 'qa-transport@example.test', 'password' => 'synthetic-only-value', 'role' => 'super_admin']);
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device]);
        DB::table('reviewed_device_proofs')->insert([
            'company_id' => $company->id, 'device_uid' => $device, 'pos_id' => '999999', 'environment' => $environment,
            'action' => 'approve', 'actor_id' => $actor->id, 'evidence_reference' => 'SYNTHETIC-ONLY',
            'evidence_sha256' => str_repeat('a', 64), 'review_note' => 'Synthetic functional fixture only.', 'created_at' => now(),
        ]);

        $digest = hash('sha256', 'synthetic invoice sample');
        $header = ['subtotal' => 100, 'tax_amount' => 16, 'discount_amount' => 0, 'total_amount' => 116, 'payment_method' => 'cash', 'cash_received' => 116, 'created_at' => now()];
        $items = [[
            'item_name' => 'Synthetic lab service', 'hs_code' => '12345678', 'uom' => 'U', 'quantity' => 1,
            'unit_price' => 100, 'item_discount' => 0, 'tax_rate' => 16, 'tax_amount' => 16,
            'subtotal' => 100, 'total' => 116, 'is_tax_exempt' => false,
        ]];
        $transport = app(LabImsTransport::class);
        $queue = fn (string $fingerprint = '') => $transport->queue(
            $company->id, $branch, $environment, 'vendor', 'EXT-52001', $fingerprint ?: $digest, $header, $items
        );
        $this->assertNull(LabImsTransport::profile($company, $branch, $environment));
        $adminRoute = route('saas.admin.lab-ims-onboarding.route', $company);
        $this->actingAs($actor, 'admin');
        $activation = ['branch_id' => $branch, 'route' => $environment, 'pos_id' => '999999', 'device_uid' => $device];
        $this->postJson($adminRoute, $activation)->assertConflict();
        config(["lab-ims.{$environment}_enabled" => true]);
        $this->postJson($adminRoute, array_replace($activation, ['pos_id' => '888888']))->assertConflict();
        $this->post($adminRoute, $activation)->assertRedirect(route('saas.admin.lab-ims-onboarding', $company));
        $first = $queue();
        $this->assertSame($first->transaction_id, $queue()->transaction_id);
        try {
            $queue(hash('sha256', 'changed invoice'));
            $this->fail('A different payload replaced the initial fiscal identity.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('lab_ims_dispatch_links', 1);
        $this->assertDatabaseCount('fbr_pos_transactions', 1);

        $agent = ['/api/agent/pending-invoices', '/api/agent/submit-result'];
        $auth = ['Authorization' => 'Bearer '.$key];
        $this->getJson($agent[0].'?device_uid=wrong-device', $auth)->assertOk()->assertJsonPath('count', 0);
        $poll = $this->getJson($agent[0].'?device_uid='.$device, $auth)->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('invoices.0.requested_environment', $environment)
            ->assertJsonPath('invoices.0.payload.TotalBillAmount', 116)
            ->assertJsonPath('invoices.0.payload.Items.0.PCTCode', '12345678');
        $this->getJson($agent[0].'?device_uid='.$device, $auth)->assertOk()->assertJsonPath('count', 0);
        $callback = ['transaction_id' => $first->transaction_id, 'device_uid' => $device, 'submission_claim' => $poll->json('invoices.0.submission_claim')];
        $this->postJson($agent[1], array_replace($callback, ['device_uid' => 'wrong-device']) + ['success' => false], $auth)->assertNotFound();
        $this->postJson($agent[1], array_replace($callback, ['submission_claim' => str_repeat('0', 64)]) + ['success' => false], $auth)->assertConflict();
        $this->postJson($agent[1], $callback + ['success' => false, 'outcome_unknown' => true, 'error' => 'Synthetic timeout'], $auth)
            ->assertOk()->assertJsonPath('verification_pending', true);
        $this->getJson($agent[0].'?device_uid='.$device, $auth)->assertOk()->assertJsonPath('count', 0);
        $this->assertSame($first->transaction_id, $queue()->transaction_id);

        $bill = FbrPosTransaction::findOrFail($first->transaction_id);
        $read = fn () => app(LabImsAcknowledgement::class)->lookup($company->id, $branch, $bill->id, $bill->invoice_number, $environment);
        $this->assertSame('verification_pending', $read()['status']);
        $this->assertNull($read()['qr_payload']);

        // This matches the original claim after recovery, not a second submission.
        $number = '9999992611301234560001';
        $this->postJson($agent[1], $callback + [
            'success' => true, 'pra_invoice_number' => $number,
            'response' => ['Code' => '100', 'InvoiceNumber' => $number],
        ], $auth)->assertOk();
        $this->assertSame($number, $read()['fiscal_number']);
        $this->assertSame($number, $read()['qr_payload']);
        $this->assertSame('unknown', $read()['central_verification']);
        $this->post($adminRoute, ['branch_id' => $branch, 'route' => 'off'])->assertRedirect();
        $this->assertFalse((bool) $company->fresh()->fbr_reporting_enabled);
        $this->assertSame($first->transaction_id, $queue()->transaction_id);
        $this->assertSame($number, $read()['fiscal_number']);
        $this->assertDatabaseCount('fbr_pos_transactions', 1);
    }
}
