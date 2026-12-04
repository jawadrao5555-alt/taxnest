<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Services\FbrPosAgentClaim;
use App\Services\FbrService;
use App\Services\TaxNestConnect\ReceiptBrand;
use chillerlan\QRCode\QRCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TaxNestConnectSettledSaleTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsPrivateReceiptIngress;

    public function test_reviewed_external_sale_uses_scoped_native_agent_and_read_only_recovery(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $device = 'synthetic-ims-counter-1';
        $company = Company::create([
            'name' => 'Synthetic Store', 'product_type' => 'fbrpos', 'ntn' => '9990525',
            'status' => 'approved', 'company_status' => 'active', 'fbr_pos_enabled' => true,
            'agent_enabled' => true, 'fbr_reporting_enabled' => true,
            'fbr_pos_environment' => 'sandbox', 'fbr_connection_mode' => 'fiscal_device',
        ]);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Synthetic Store', 'code' => 'T525', 'is_active' => true]);
        $owner = AdminUser::create(['name' => 'QA', 'email' => 'qa-525@example.test', 'password' => 'synthetic', 'role' => 'super_admin']);
        $this->actingAs($owner, 'admin');
        $agentKey = 'synthetic-ims-sale-key';
        DB::table('companies')->where('id', $company->id)->update(['agent_api_key' => $agentKey, 'agent_api_key_hash' => hash('sha256', $agentKey)]);
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device]);
        DB::table('fbr_pos_identities')->insert(['company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0, 'pos_id' => '765432', 'device_uid' => $device]);
        $proof = DB::table('reviewed_device_proofs')->insertGetId([
            'company_id' => $company->id, 'device_uid' => $device, 'pos_id' => '765432', 'environment' => 'sandbox', 'action' => 'approve',
            'actor_id' => $owner->id, 'evidence_reference' => 'TEST-ONLY', 'evidence_sha256' => str_repeat('a', 64),
            'review_note' => 'Synthetic enrollment', 'created_at' => now(),
        ]);
        config(['taxnest-connect.enabled' => true, 'taxnest-connect.lab_ims_pilot' => false]);
        $token = $this->postJson("/admin/companies/{$company->id}/branches/{$branch}/connect/sandbox/credential/issue")->assertOk()->json('token');
        $vendor = ['Authorization' => 'Bearer '.$token];
        $headers = $vendor + ['X-Connect-Mode' => 'ims-submit', 'X-Connect-Device-Uid' => $device, 'X-Connect-Company-Id' => (string) $company->id];
        $agent = ['Authorization' => 'Bearer '.$agentKey];
        $profile = [
            'event' => 'settled_walk_in_sale', 'approval_reference' => 'QA-POLICY-SETTLED-SALE',
            'reviewed_device_proof_id' => $proof, 'pos_id' => '765432', 'device_uid' => $device,
            'items' => [
                'A' => ['type' => 'goods', 'pct' => '12345678', 'rate' => '16.00', 'name' => 'Approved item'],
                'B' => ['type' => 'service', 'pct' => '87654321', 'rate' => '0.00', 'name' => 'Approved service'],
            ],
        ];
        $configure = fn (array $policy) => config(['taxnest-connect.ims_sale_profiles' => [$company->id => [$branch => $policy]]]);
        $invoice = [
            'schema_version' => 'connect-ims-v1', 'external_invoice_id' => 'TEST-525-A',
            'issued_at' => '2026-12-01T23:15:00+00:00', 'currency' => 'PKR',
            'lines' => [
                ['item_type' => 'goods', 'item_code' => 'A', 'item_name' => 'ERP description', 'tax_rate' => '16.00',
                    'quantity' => '1.000', 'unit_price' => '110.00', 'discount_amount' => '10.00', 'tax_amount' => '16.00', 'line_total' => '116.00'],
                ['item_type' => 'service', 'item_code' => 'B', 'item_name' => 'More text', 'tax_rate' => '0.00',
                    'quantity' => '1.000', 'unit_price' => '50.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'line_total' => '50.00'],
            ],
            'subtotal' => '160.00', 'discount_amount' => '10.00', 'tax_amount' => '16.00', 'invoice_total' => '166.00', 'received_amount' => '166.00', 'payment_method' => 'cash',
        ];
        $api = '/api/connect/v1/invoices';
        $caps = '/api/connect/v1/capabilities';
        $this->postJson($api, $invoice, $headers)->assertConflict();
        foreach ([['event' => 'installment'], ['reviewed_device_proof_id' => $proof+1], ['approval_reference' => '']] as $invalid) {
            $configure(array_replace($profile, $invalid));
            $this->getJson($caps, $vendor)->assertOk()->assertJsonPath('ims_submission_supported', false);
            $this->postJson($api, $invoice, $headers)->assertConflict();
        }
        $configure($profile);
        foreach (['hospital', 'education'] as $otherPurpose) {
            DB::table('companies')->where('id', $company->id)->update(['business_category' => $otherPurpose]);
            $this->postJson($api, $invoice, $headers)->assertConflict();
        }
        DB::table('companies')->where('id', $company->id)->update(['business_category' => 'retail']);
        $this->getJson($caps, $vendor)->assertOk()->assertJsonPath('ims_submission_supported', true);
        $this->postJson($api, $invoice, array_replace($headers, ['X-Connect-Company-Id' => (string)($company->id + 1)]))->assertConflict();
        $wrong = $invoice;
        $wrong['lines'][0]['pct_code'] = '00000000';
        $this->postJson($api, $wrong, $headers)->assertUnprocessable();
        $this->postJson($api, array_replace($invoice, ['received_amount' => '100.00']), $headers)->assertUnprocessable();
        $this->postJson($api, $invoice, $vendor)->assertUnprocessable();
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        config(['taxnest-connect-branding.receipts_enabled' => true]);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'fixture-store-art',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
        $logo = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKAQMAAACOm+ylAAAAA1BMVEU4esm6amKaAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12NgIA4AAAAoAAHkd23bAAAAAElFTkSuQmCC');
        ReceiptBrand::stage($company->id, $branch, 1, 'Reviewed counter', '#112233', $logo);
        ReceiptBrand::review($company->id, $branch, $owner->id, DB::table(ReceiptBrand::TABLE)->sole()->id, 'approve');
        $reference = $this->postJson($api, $invoice, $headers)->assertStatus(202)->assertJsonPath('status', 'pending')->assertJsonMissingPath('receipt_brand')->json('reference');
        $this->postJson($api, $invoice, $headers)->assertStatus(202)->assertJsonPath('reference', $reference);
        $receipt = '/api/connect/v1/fbr_pos/invoices/receipt';
        $original = $vendor + ['X-Connect-External-Invoice-Id' => $invoice['external_invoice_id']];
        $this->get($receipt, $original)->assertConflict()->assertDontSee('Sandbox fiscal number QR code');
        $this->get($receipt, $agent + ['X-Connect-External-Invoice-Id' => $invoice['external_invoice_id']])->assertUnauthorized();
        $this->get($receipt.'?external_invoice_id=TEST-525-A', $original)->assertUnprocessable();
        $bill = FbrPosTransaction::sole();
        $this->assertSame('connect', $bill->invoice_mode);
        $this->assertSame('blocked', app(FbrService::class)->submitFbrPosTransaction($bill)['status']);
        $this->assertFalse(FbrPosAgentClaim::prepareRetry($bill));
        $poll = '/api/agent/pending-invoices?device_uid='.$device;
        $this->getJson('/api/agent/pending-invoices?device_uid=other', $agent)->assertOk()->assertJsonPath('count', 0);
        config(['taxnest-connect.ims_sale_profiles' => []]);
        $this->getJson($poll, $agent)->assertOk()->assertJsonPath('count', 0);
        $configure(array_replace($profile, ['approval_reference' => 'ANOTHER PROFILE']));
        $this->getJson($poll, $agent)->assertOk()->assertJsonPath('count', 0);
        $configure($profile);
        $bill->items()->where('hs_code', '12345678')->update(['hs_code' => '00000000']);
        $this->getJson($poll, $agent)->assertOk()->assertJsonPath('count', 0);
        $bill->items()->where('hs_code', '00000000')->update(['hs_code' => '12345678']);
        $result = $this->getJson($poll, $agent)->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('invoices.0.payload.Items.0.ItemName', 'Approved item')
            ->assertJsonPath('invoices.0.payload.Items.1.PCTCode', '87654321')
            ->assertJsonPath('invoices.0.payload.DateTime', '2026-12-02 04:15:00');
        $this->assertEquals(166, $result->json('invoices.0.payload.TotalBillAmount'));
        $this->getJson($poll, $agent)->assertOk()->assertJsonPath('count', 0);
        $claim = $result->json('invoices.0.submission_claim');
        $callback = ['transaction_id' => $bill->id, 'device_uid' => $device, 'submission_claim' => $claim];
        $number = '7654322612021234567890';
        $ack = ['success' => true, 'pra_invoice_number' => $number, 'response' => ['Code' => '100', 'InvoiceNumber' => $number]];
        $cb = '/api/agent/submit-result';
        $this->postJson($cb, array_replace($callback, ['submission_claim' => str_repeat('0', 64)]) + $ack, $agent)->assertConflict();
        $this->postJson($cb, array_replace($callback, ['device_uid' => 'other']) + $ack, $agent)->assertNotFound();
        $this->postJson($cb, $callback + ['success' => false, 'offline' => true, 'error' => 'Connection lost'], $agent)
            ->assertOk()->assertJsonPath('verification_pending', true);
        $this->getJson($poll, $agent)->assertOk()->assertJsonPath('count', 0);
        $this->getJson($api.'/'.$reference, $vendor)->assertOk()->assertJsonPath('status', 'verification_pending');
        config(['taxnest-connect.ims_sale_profiles' => []]);
        config(['taxnest-connect.enabled' => false, 'taxnest-connect-branding.receipts_enabled' => false]);
        $this->postJson($api, $invoice, $headers)->assertNotFound();
        $this->getJson($api.'/'.$reference)->assertNotFound();
        $this->postJson($cb, $callback + $ack, $agent)->assertOk();
        $recovery = $vendor + ['X-Connect-External-Invoice-Id' => $invoice['external_invoice_id'], 'X-Connect-Company-Id' => (string) $company->id, 'X-Connect-Device-Uid' => $device];
        $this->getJson($api.'/recovery', array_replace($recovery, ['X-Connect-Device-Uid' => 'different']))->assertNotFound();
        $this->getJson($api.'/recovery', array_replace($recovery, ['X-Connect-Company-Id' => (string)($company->id+1)]))->assertNotFound();
        $this->getJson($api.'/recovery', $recovery)
            ->assertOk()->assertJsonPath('status', 'ims_local_accepted')->assertJsonPath('fiscal_number', $number)
            ->assertJsonPath('qr_payload', $number)->assertJsonPath('reported', false)
            ->assertJsonPath('receipt_brand.name', 'Reviewed counter')->assertJsonPath('receipt_brand.logo_sha256', hash('sha256', $logo))
            ->assertJsonPath('receipt_brand.logo_png', base64_encode($logo));
        // A local evidence row cannot attest its own central reporting, even after genuine local acceptance.
        DB::table('fbr_pos_submission_evidence')->where('transaction_id', $bill->id)->update(['central_verification_state' => 'verified']);
        $this->getJson($api.'/recovery', $recovery)->assertOk()->assertJsonPath('status', 'ims_local_accepted')
            ->assertJsonPath('central_verification', 'unknown')->assertJsonPath('reported', false)
            ->assertJsonPath('fiscal_number', $number)->assertJsonPath('qr_payload', $number);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
        $page = $this->get($receipt, $original)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertSee('Unconfirmed')->assertSee($reference)
            ->assertSee('TEST-525-A')->assertSee($number)->assertSee('Reviewed counter')
            ->assertSee('Total (PKR) 166.00')->assertSee('Tax (PKR) 16.00')->assertSee('2026-12-01T23:15:00+00:00')
            ->assertSee('data:image/png;base64,'.base64_encode($logo), false)->assertDontSee('ERP description')->assertDontSee($token);
        $html = $page->getContent();
        self::assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        self::assertSame(1, preg_match('/alt="Sandbox fiscal number QR code" src="data:image\/png;base64,([^"]+)"/', $html, $m));
        self::assertSame($number, (string) (new QRCode)->readFromBlob(base64_decode($m[1])));
        self::assertSame($html, $this->get($receipt, $original)->assertOk()->getContent());
        $directory = getenv('CONNECT_BRAND_BROWSER_FIXTURES');
        if ($directory !== false) {
            self::assertMatchesRegularExpression('~\A/tmp/tn-connect-brand-[a-zA-Z0-9]{6}\z~', $directory);
            self::assertSame($directory, realpath($directory));
            file_put_contents($directory.'/ims.html', $html);
        }
        $this->get($receipt, array_replace($original, ['X-Connect-External-Invoice-Id' => 'MISSING']))->assertNotFound();
        // Synthetic HTTPS host names go through the kernel, with no DNS, TLS or authority request.
        $domain = 'ims-receipts.connect-synthetic.org';
        config(['app.url' => 'https://qa.taxnest.test', 'taxnest-connect.enabled' => true,
            'taxnest-connect-domains.enabled' => true, 'taxnest-connect-domains.receipts_enabled' => true]);
        DB::table('connect_custom_domains')->insert(['company_id' => $company->id, 'branch_id' => $branch,
            'hostname' => $domain, 'verified_host' => $domain, 'state' => 'verified', 'generation' => 1,
            'verified_until_epoch' => now()->addDay()->timestamp, 'created_at' => now(), 'updated_at' => now()]);
        $mint = 'https://qa.taxnest.test/api/connect/v1/fbr_pos/custom-domain/receipt-proof';
        $redeem = 'https://'.$domain.'/api/connect/v1/fbr_pos/custom-domain/receipt';
        $proof = $this->post($mint, [], $original + ['X-Connect-Receipt-Host' => $domain])->assertSuccessful()->json('receipt_proof');
        self::assertIsString($proof);
        self::assertStringNotContainsString($token, $proof);
        $readOnly = ['Authorization' => 'Bearer '.$proof];
        $this->get($redeem, $vendor)->assertUnauthorized();
        self::assertSame($html, $this->get($redeem, $readOnly)->assertOk()->getContent());
        self::assertSame($html, $this->get($redeem, $readOnly)->assertOk()->getContent());
        $this->assertPrivateReceiptIngress($mint, $original + ['X-Connect-Receipt-Host' => $domain], $redeem, $html);
        DB::table('connect_custom_domains')->where('hostname', $domain)->increment('generation');
        $this->get($redeem, $readOnly)->assertNotFound()->assertDontSee($number);
        config(['taxnest-connect.enabled' => false]);
        $row = DB::table('connect_invoice_inbox')->where('reference', $reference);
        $row->update(['payload_hash' => str_repeat('0', 64)]);
        $this->get($receipt, $original)->assertConflict()->assertDontSee($number);
        DB::table('connect_api_grants')->where('token_hash', hash('sha256', $token))->update(['token_hash' => null]);
        $this->get($receipt, $original)->assertNotFound()->assertDontSee($number);
        $this->assertDatabaseCount('connect_invoice_inbox', 1);
        $this->assertDatabaseCount('fbr_pos_transactions', 1);
        $this->assertDatabaseCount('fbr_pos_submission_evidence', 1);
        Http::assertNothingSent();
    }
}
