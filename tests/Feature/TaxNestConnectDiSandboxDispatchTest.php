<?php

namespace Tests\Feature;

use App\Jobs\DispatchConnectDiSandbox;
use App\Models\Company;
use App\Services\DiFiscalSubmissionState;
use App\Services\TaxNestConnect\DiSandboxDispatch;
use App\Services\TaxNestConnect\DiSandboxIntake;
use App\Services\TaxNestConnect\DiSandboxInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class TaxNestConnectDiSandboxDispatchTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsPrivateReceiptIngress;

    private Company $company;

    private int $branch;

    private object $grant;

    private DiSandboxIntake $api;

    /** Give each test a pristine private in-memory copy so the worker can really commit its claim. */
    public function beginDatabaseTransaction(): void
    {
        $db = DB::connection();
        self::assertSame('sqlite', $db->getDriverName());
        self::assertSame(':memory:', $db->getDatabaseName());
        $uri = 'file:connect-di-'.bin2hex(random_bytes(10)).'?mode=memory&cache=shared';
        $fresh = new \PDO('sqlite:'.$uri);
        $original = $db->getPdo();
        $original->exec('VACUUM INTO '.$original->quote($uri));
        $fresh->exec('PRAGMA foreign_keys = ON');
        $db->setPdo($fresh);
        $this->beforeApplicationDestroyed(fn () => $db->setPdo($original));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->company = Company::create(['name' => 'Test Seller', 'ntn' => '9990017', 'address' => 'Test address',
            'province' => 'Punjab', 'product_type' => 'di', 'status' => 'approved', 'company_status' => 'active']);
        $this->company->forceFill(['fbr_environment' => 'sandbox', 'standard_tax_rate' => 18,
            'fbr_sandbox_token' => Crypt::encryptString(str_repeat('test', 10)), 'fbr_production_token' => null])->save();
        $this->branch = DB::table('branches')->insertGetId(['name' => 'Test branch', 'company_id' => $this->company->id, 'is_active' => true]);
        $id = DB::table('connect_api_grants')->insertGetId(['company_id' => $this->company->id, 'branch_id' => $this->branch,
            'service' => 'fbr_di', 'environment' => 'sandbox', 'generation' => 1, 'token_hash' => hash('sha256', 'test_only'),
            'created_at' => now(), 'updated_at' => now()]);
        $this->grant = DB::table('connect_api_grants')->find($id);
        config(['taxnest-connect.enabled' => true, 'taxnest-connect.di_sandbox_dispatch' => true, 'taxnest-connect.di_sandbox_intake' => true,
            'taxnest-connect.di_sandbox_profiles' => [$this->company->id => [$this->branch => ['seller_tax_id' => '9990017',
                'seller_name' => 'Test Seller', 'seller_address' => 'Test address', 'seller_province' => 'Punjab', 'scenarios' => ['SN001', 'SN002', 'SN026']]]],
            'taxnest-connect.di_sandbox_item_maps' => [$this->company->id => [$this->branch => ['CODE' => ['hs_code' => '2523.2900',
                'description' => 'Test item', 'default_uom' => 'Numbers, pieces, units', 'schedule_type' => 'standard', 'tax_rate' => '18.00']]]]]);
        $this->api = app(DiSandboxIntake::class);
    }

    private function payload(): array
    {
        return ['schema_version' => 'connect-di-v1', 'external_invoice_id' => 'TEST-001', 'issued_at' => '2025-11-01T00:00:00+05:00',
            'currency' => 'PKR', 'payment_method' => 'cash', 'scenario_id' => 'SN001',
            'buyer' => ['name' => 'Test Buyer', 'address' => 'Test address 2', 'province' => 'Sindh', 'registration_type' => 'Registered', 'role' => 'business', 'tax_id' => 'A123456'],
            'lines' => [['item_code' => 'CODE', 'item_type' => 'goods', 'quantity' => '1.000', 'unit_price' => '100.00',
                'discount_amount' => '0.00', 'tax_amount' => '18.00', 'line_total' => '118.00']],
            'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '18.00', 'invoice_total' => '118.00', 'received_amount' => '118.00'];
    }

    private function accept(): array
    {
        return ['invoiceNumber' => '9990017DI947005371', 'validationResponse' => ['statusCode' => '00', 'status' => 'Valid',
            'invoiceStatuses' => [['statusCode' => '00', 'status' => 'Valid', 'itemSNo' => '1']]]];
    }

    public function test_one_original_freezes_the_native_wire_sends_once_and_recovers_saved_acknowledgement(): void
    {
        Http::fake(['https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata_sb' => Http::response($this->accept())]);
        $p = $this->payload();
        $counter = $this->company->fresh()->next_invoice_number;
        $ack = $this->api->submit($this->grant, $p);
        self::assertSame('verification_pending', $ack['status']);
        self::assertFalse($ack['reported']);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 1);
        $this->assertDatabaseCount('connect_di_links', 1);
        Queue::assertPushed(DispatchConnectDiSandbox::class, 1);
        Http::assertNothingSent();
        self::assertEquals($counter, $this->company->fresh()->next_invoice_number);
        self::assertSame(0, \App\Services\PlanLimitService::getEffectiveLimits($this->company->id)['invoice']['used']);
        $native = \App\Models\Invoice::withoutGlobalScopes()->firstOrFail();
        $this->denied(fn () => $native->update(['buyer_name' => 'Manual amendment']), 409);
        $this->denied(fn () => $native->delete(), 409);
        $row = DB::table('connect_di_sandbox_dispatches')->first();
        self::assertNull(DiFiscalSubmissionState::reserve($row->native_invoice_id, 'manual', 'production'));
        self::assertStringNotContainsString('Test Buyer', $row->wire_encrypted);
        self::assertSame($ack, $this->api->submit($this->grant, $p));
        app(DiSandboxDispatch::class)->send($row->inbox_id);
        app(DiSandboxDispatch::class)->send($row->inbox_id);
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($row) {
            return hash('sha256', $request->body()) === $row->wire_digest && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer '.str_repeat('test', 10))
                && $request['sellerNTNCNIC'] === '9990017' && $request['buyerNTNCNIC'] === 'A123456' && $request['buyerProvince'] === 'Sindh'
                && $request['scenarioId'] === 'SN001' && $request['items'][0]['salesTaxApplicable'] == 18;
        });
        config(['taxnest-connect.enabled' => false, 'taxnest-connect.di_sandbox_intake' => false, 'taxnest-connect.di_sandbox_dispatch' => false]);
        $saved = $this->api->recover($this->grant, 'TEST-001');
        self::assertSame(['accepted', true, '9990017DI947005371', '9990017DI947005371'], [$saved['status'], $saved['reported'], $saved['fiscal_number'], $saved['qr_payload']]);
        self::assertSame($saved, $this->api->lookup($this->grant, $ack['reference']));
        $this->assertDatabaseHas('invoices', ['id' => $row->native_invoice_id, 'source' => 'connect_di', 'status' => 'locked', 'fbr_status' => 'sandbox']);
        $this->assertDatabaseCount('di_invoice_inventory_postings', 0);
    }

    public function test_reviewed_di_logo_is_frozen_on_the_first_dispatch_and_prints_after_retirement(): void
    {
        config(['taxnest-connect-branding.receipts_enabled' => true]);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $this->company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'di-art-fixture',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
        $logo = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKAQMAAACOm+ylAAAAA1BMVEU4esm6amKaAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12NgIA4AAAAoAAHkd23bAAAAAElFTkSuQmCC');
        $admin = \App\Models\AdminUser::create(['name' => 'QA review', 'role' => 'super_admin', 'email' => 'di-art@example.test', 'password' => 'synthetic']);
        \App\Services\TaxNestConnect\ReceiptBrand::stage($this->company->id, $this->branch, 17, 'Frozen DI receipt', '#465769', $logo);
        $version = DB::table(\App\Services\TaxNestConnect\ReceiptBrand::TABLE)->sole()->id;
        \App\Services\TaxNestConnect\ReceiptBrand::review($this->company->id, $this->branch, $admin->id, $version, 'approve');
        Http::fake(['https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata_sb' => Http::response($this->accept())]);
        $ack = $this->api->submit($this->grant, $this->payload());
        $this->denied(fn () => $this->api->receiptHtml($this->grant, 'TEST-001'), 409);
        $row = DB::table('connect_di_sandbox_dispatches')->sole();
        app(DiSandboxDispatch::class)->send($row->inbox_id);
        $html = $this->api->receiptHtml($this->grant, 'TEST-001');
        $dir = getenv('CONNECT_BRAND_BROWSER_FIXTURES');
        if ($dir !== false) {
            self::assertMatchesRegularExpression('~\A/tmp/tn-connect-brand-[a-zA-Z0-9]{6}\z~', $dir);
            self::assertSame($dir, realpath($dir));
            file_put_contents($dir.'/di.html', $html);
        }
        self::assertStringContainsString('Frozen DI receipt', $html);
        self::assertStringContainsString(base64_encode($logo), $html);
        self::assertStringContainsString($ack['reference'], $html);
        self::assertSame(1, preg_match('/alt="FBR sandbox number QR" src="data:image\/png;base64,([^"]+)"/', $html, $m));
        self::assertSame('9990017DI947005371', (string) (new \chillerlan\QRCode\QRCode)->readFromBlob(base64_decode($m[1])));
        \App\Services\TaxNestConnect\ReceiptBrand::review($this->company->id, $this->branch, $admin->id, $version, 'retire');
        DB::table('scoped_product_entitlements')->update(['revoked_at_epoch' => now()->timestamp]);
        config(['taxnest-connect.enabled' => false, 'taxnest-connect-branding.receipts_enabled' => false]);
        self::assertSame($html, $this->api->receiptHtml($this->grant, 'TEST-001'));
        Http::assertSentCount(1);
    }

    public function test_print_is_private_requires_an_accepted_original_and_never_dispatches(): void
    {
        $token = 'tn_sandbox_'.bin2hex(random_bytes(32));
        DB::table('connect_api_grants')->where('id', $this->grant->id)->update(['token_hash' => hash('sha256', $token)]);
        $url = '/api/connect/v1/fbr_di/invoices/receipt';
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Connect-External-Invoice-Id' => 'TEST-001'];
        Http::fake(['https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata_sb' => Http::response($this->accept())]);
        $this->get($url, $headers)->assertNotFound();
        $this->get($url, ['Authorization' => 'Bearer '.$token])->assertUnprocessable();
        $ack = $this->api->submit($this->grant, $this->payload());
        $this->get($url, $headers)->assertConflict()->assertDontSee('data:image/png');
        $this->get($url, array_replace($headers, ['Authorization' => 'Bearer tn_sandbox_'.str_repeat('a', 64)]))->assertUnauthorized();
        $row = DB::table('connect_di_sandbox_dispatches')->first();
        app(DiSandboxDispatch::class)->send($row->inbox_id);
        config(['taxnest-connect.enabled' => false, 'taxnest-connect.di_sandbox_intake' => false]);
        $receipt = $this->get($url, $headers)->assertOk()->assertSee('9990017DI947005371')
            ->assertSee('TEST-001')->assertSee($ack['reference'])->assertSee('PKR 118.00')
            ->assertSee('data:image/png;base64,')->assertDontSee('A123456')->assertDontSee('Test address 2')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        self::assertStringContainsString('private', $receipt->headers->get('Cache-Control'));
        self::assertSame($receipt->getContent(), $this->get($url, $headers)->assertOk()->getContent());
        // Read the same accepted original on an entitled, verified staging host. A GET must never enqueue or send.
        $host = 'receipts.di-fixture.co.uk';
        $domainUrl = 'https://'.$host.'/api/connect/v1/fbr_di/custom-domain/receipt';
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-domains.enabled' => true, 'taxnest-connect-domains.receipts_enabled' => true]);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $this->company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'di-domain-fixture',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
        config(['app.url' => 'https://qa.taxnest.test']);
        $issuer = 'https://qa.taxnest.test/api/connect/v1/fbr_di/custom-domain/receipt-proof';
        $mintHeaders = $headers + ['X-Connect-Receipt-Host' => $host];
        $this->post($issuer, [], $mintHeaders)->assertNotFound();
        DB::table('connect_custom_domains')->insert(['company_id' => $this->company->id, 'branch_id' => $this->branch, 'hostname' => $host,
            'verified_host' => $host, 'state' => 'verified', 'generation' => 2, 'verified_until_epoch' => now()->addDay()->timestamp]);
        $proof = $this->post($issuer, [], $mintHeaders)->assertOk()->json('receipt_proof');
        $reader = ['Authorization' => 'Bearer '.$proof];
        $domainReceipt = $this->get($domainUrl, $reader)->assertOk()->assertSee('9990017DI947005371');
        self::assertSame($receipt->getContent(), $domainReceipt->getContent());
        $this->assertPrivateReceiptIngress($issuer, $mintHeaders, $domainUrl, $receipt->getContent());
        self::assertSame([], $domainReceipt->headers->getCookies());
        DB::table('connect_di_sandbox_acknowledgements')->where('inbox_id', $row->inbox_id)->update(['conflicted' => true]);
        $this->get($url, $headers)->assertConflict()->assertDontSee('9990017DI947005371');
        $this->get($domainUrl, $reader)->assertConflict()->assertDontSee('9990017DI947005371');
        DB::table('connect_api_grants')->where('id', $this->grant->id)->update(['token_hash' => null]);
        $this->get($url, $headers)->assertUnauthorized();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('connect_di_sandbox_dispatches', 1);
    }

    public function test_copied_sandbox_flags_never_allow_new_work_on_a_production_process(): void
    {
        Http::fake();
        config(['taxnest-connect.enabled' => true, 'taxnest-connect.pra_cloud_sandbox' => true,
            'taxnest-connect.lab_ims_pilot' => true, 'taxnest-connect.ims_sale_profiles' => [$this->company->id => [1 => []]]]);
        $this->app->instance('env', 'production');
        try {
            self::assertFalse(\App\Services\TaxNestConnect\ApiGrant::serviceEnabled($this->company, 'fbr_pos'));
            self::assertSame([], \App\Services\TaxNestConnect\ImsSaleProfile::branches($this->company->id));
            $this->denied(fn () => app(\App\Services\TaxNestConnect\NativePraSandboxDispatch::class)->submit(null, []), 404);
            $this->denied(fn () => app(\App\Services\TaxNestConnect\SandboxIntake::class)->submit(null, []), 404);
            $this->denied(fn () => $this->api->submit($this->grant, $this->payload(), true), 409);
        } finally {
            $this->app->instance('env', 'testing');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('connect_pra_attempts', 0);
    }

    public static function outcomes(): array
    {
        return [
            'explicit rejection' => [['validationResponse' => ['statusCode' => '01', 'status' => 'Invalid',
                'invoiceStatuses' => [['itemSNo' => '1', 'statusCode' => '01', 'status' => 'Invalid', 'errorCode' => '0044']]]], 200, 'rejected'],
            'no header reference' => [['validationResponse' => ['statusCode' => '00', 'status' => 'Valid',
                'invoiceStatuses' => [['itemSNo' => '1', 'statusCode' => '00', 'status' => 'Valid', 'invoiceNumber' => 'ITEM-ONLY']]]], 200, 'verification_pending'],
            'missing item acknowledgements' => [['invoiceNumber' => 'DI-TEST', 'validationResponse' => ['statusCode' => '00', 'status' => 'Valid']], 200, 'verification_pending'],
            'server unavailable' => [[], 503, 'verification_pending'],
            'timeout' => [null, 0, 'verification_pending'],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_rejection_or_uncertain_network_never_exposes_a_number_or_resends(?array $body, int $code, string $status): void
    {
        Http::fake(['https://gw.fbr.gov.pk/*' => $body === null ? Http::failedConnection() : Http::response($body, $code)]);
        $ack = $this->api->submit($this->grant, $this->payload());
        $id = DB::table('connect_di_sandbox_dispatches')->value('inbox_id');
        app(DiSandboxDispatch::class)->send($id);
        app(DiSandboxDispatch::class)->send($id);
        $saved = $this->api->lookup($this->grant, $ack['reference']);
        self::assertSame($status, $saved['status']);
        self::assertFalse($saved['reported']);
        self::assertNull($saved['fiscal_number']);
        self::assertNull($saved['qr_payload']);
        self::assertSame($saved, $this->api->submit($this->grant, $this->payload()));
        $this->assertDatabaseHas('connect_di_sandbox_dispatches', ['inbox_id' => $id, 'state' => $status]);
        if ($code !== 0) {
            Http::assertSentCount(1);
        }
        Queue::assertPushed(DispatchConnectDiSandbox::class, 1);
    }

    public function test_intake_only_never_promotes_and_changed_original_is_refused(): void
    {
        Http::fake();
        $p = $this->payload();
        $initial = $this->api->submit($this->grant, $p, true);
        self::assertSame('received', $initial['status']);
        $this->denied(fn () => $this->api->submit($this->grant, $p), 409);
        $p['buyer']['address'] = 'Another address';
        $this->denied(fn () => $this->api->submit($this->grant, $p, true), 409);
        $other = clone $this->grant;
        $other->branch_id++;
        $this->denied(fn () => $this->api->lookup($other, $initial['reference']), 404);
        $other->service = 'fbr_pos';
        $this->denied(fn () => $this->api->submit($other, $p), 403);
        config(['taxnest-connect.enabled' => false]);
        $this->denied(fn () => $this->api->recover($this->grant, 'TEST-001'), 404);
        Http::assertNothingSent();
        $this->assertDatabaseCount('invoices', 0);
        Queue::assertNothingPushed();
    }

    public function test_bad_seller_scenario_buyer_or_production_gate_rolls_back_the_source_counter_and_native_invoice(): void
    {
        Http::fake();
        $p = $this->payload();
        $bad = $p;
        $bad['buyer']['province'] = 'unknown';
        $this->denied(fn () => DiSandboxInvoice::normalize($bad), 422);
        $bad = $p;
        $bad['scenario_id'] = 'SN002';
        $this->denied(fn () => DiSandboxInvoice::normalize($bad), 422);
        $bad = $p + ['seller' => ['ntn' => '1234567']];
        $this->denied(fn () => DiSandboxInvoice::normalize($bad), 422);
        $n = $this->company->fresh()->next_invoice_number;
        config(['taxnest-connect.di_sandbox_profiles' => []]);
        $this->denied(fn () => $this->api->submit($this->grant, $p), 422);
        self::assertEquals($n, $this->company->fresh()->next_invoice_number);
        $this->app->instance('env', 'production');
        try {
            $this->denied(fn () => $this->api->submit($this->grant, $p), 409);
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('invoices', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public static function invalidations(): array
    {
        return array_map(fn ($s) => [$s], ['rotated', 'revoked', 'seller', 'branch', 'frozen', 'source', 'native', 'link', 'already claimed']);
    }

    #[DataProvider('invalidations')]
    public function test_worker_rechecks_original_grant_binding_and_frozen_wire(string $change): void
    {
        Http::fake();
        $p = $this->payload();
        $this->api->submit($this->grant, $p);
        $d = DB::table('connect_di_sandbox_dispatches')->first();
        match ($change) {
            'rotated' => DB::table('connect_api_grants')->where('id', $this->grant->id)->increment('generation'),
            'revoked' => DB::table('connect_api_grants')->where('id', $this->grant->id)->update(['token_hash' => null]),
            'seller' => $this->company->update(['address' => 'Changed sender address']),
            'branch' => DB::table('branches')->where('id', $this->branch)->update(['is_active' => false]),
            'frozen' => DB::table('connect_di_sandbox_dispatches')->update(['wire_encrypted' => 'damaged']),
            'source' => DB::table('connect_invoice_inbox')->update(['payload_hash' => str_repeat('b', 64)]),
            'native' => DB::table('invoices')->update(['buyer_name' => 'Edited buyer']),
            'link' => DB::table('connect_di_links')->delete(),
            'already claimed' => DB::table('connect_di_sandbox_dispatches')->update(['state' => 'claimed']),
        };
        app(DiSandboxDispatch::class)->send($d->inbox_id);
        Http::assertNothingSent();
        self::assertNull(DB::table('invoices')->value('fbr_invoice_number'));
    }

    public function test_postcommit_queue_repair_only_enqueues_an_unattempted_original(): void
    {
        Http::fake();
        $ack = $this->api->submit($this->grant, $this->payload());
        $this->artisan('connect:di-resume-sandbox', ['reference' => $ack['reference']])->assertSuccessful();
        Queue::assertPushed(DispatchConnectDiSandbox::class, 2);
        DB::table('connect_di_sandbox_dispatches')->update(['claimed_at' => now(), 'state' => 'claimed']);
        $this->artisan('connect:di-resume-sandbox', ['reference' => $ack['reference']])->assertFailed();
        Queue::assertPushed(DispatchConnectDiSandbox::class, 2);
        Http::assertNothingSent();
    }

    public function test_authority_reply_is_retained_without_exposing_receipt_if_native_changed_in_flight(): void
    {
        Http::fake(function ($request) {
            DB::table('invoices')->update(['buyer_name' => 'Changed during transport']);

            return Http::response($this->accept());
        });
        $this->api->submit($this->grant, $this->payload());
        $id = DB::table('connect_di_sandbox_dispatches')->value('inbox_id');
        app(DiSandboxDispatch::class)->send($id);
        app(DiSandboxDispatch::class)->send($id);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('connect_di_sandbox_dispatches', ['inbox_id' => $id, 'state' => 'reconcile_accepted', 'fiscal_reference' => '9990017DI947005371']);
        $saved = $this->api->recover($this->grant, 'TEST-001');
        self::assertSame('verification_pending', $saved['status']);
        self::assertNull($saved['fiscal_number']);
    }

    public function test_ambient_transaction_cannot_erase_a_send_boundary(): void
    {
        Http::fake();
        $this->api->submit($this->grant, $this->payload());
        $id = DB::table('connect_di_sandbox_dispatches')->value('inbox_id');
        DB::beginTransaction();
        try {
            app(DiSandboxDispatch::class)->send($id);
            self::fail('Expected ambient transaction to block send');
        } catch (\LogicException $e) {
            self::assertStringContainsString('after commit', $e->getMessage());
        } finally {
            DB::rollBack();
        }
        Http::assertNothingSent();
        $this->assertDatabaseHas('connect_di_sandbox_dispatches', ['inbox_id' => $id, 'state' => 'queued', 'claimed_at' => null]);
    }

    public function test_echo_placeholder_and_inconsistent_header_do_not_authorize_receipts(): void
    {
        $index = 0;
        Http::fake(function ($request) use (&$index) {
            $data = $this->accept();
            $data['invoiceNumber'] = match (++$index) {
                1 => 'ECHO-1', 2 => $request['invoiceRefNo'], 3 => '00000000', 4 => 'PENDING-42',
                5 => '9990017DI947005371', default => 'MOCK-1234',
            };
            if ($index === 5) {
                $data['InvoiceNumber'] = '9990017DI947005372';
            }

            return Http::response($data);
        });
        foreach (range(1, 6) as $i) {
            $p = $this->payload();
            $p['external_invoice_id'] = 'ECHO-'.$i;
            $ack = $this->api->submit($this->grant, $p);
            $id = DB::table('connect_invoice_inbox')->where('reference', $ack['reference'])->value('id');
            app(DiSandboxDispatch::class)->send($id);
            $saved = $this->api->recover($this->grant, $p['external_invoice_id']);
            self::assertSame('verification_pending', $saved['status']);
            self::assertNull($saved['fiscal_number']);
        }
        Http::assertSentCount(6);
    }

    public function test_same_provider_number_claimed_for_two_originals_suppresses_both_receipts(): void
    {
        Http::fake(['*' => Http::response($this->accept())]);
        foreach (['ORIGINAL-A', 'ORIGINAL-B'] as $source) {
            $p = $this->payload();
            $p['external_invoice_id'] = $source;
            $ack = $this->api->submit($this->grant, $p);
            $id = DB::table('connect_invoice_inbox')->where('reference', $ack['reference'])->value('id');
            app(DiSandboxDispatch::class)->send($id);
        }
        foreach (['ORIGINAL-A', 'ORIGINAL-B'] as $source) {
            $saved = $this->api->recover($this->grant, $source);
            self::assertSame('verification_pending', $saved['status']);
            self::assertNull($saved['qr_payload']);
        }
        $this->assertDatabaseCount('connect_di_sandbox_acknowledgements', 1);
        $this->assertDatabaseHas('connect_di_sandbox_acknowledgements', ['conflicted' => true]);
        Http::assertSentCount(2);
    }

    public function test_a_receipt_already_owned_by_an_ordinary_native_sandbox_invoice_stays_pending(): void
    {
        Http::fake(['*' => Http::response($this->accept())]);
        DB::table('invoices')->insert(['company_id' => $this->company->id, 'invoice_number' => 'D0001',
            'buyer_name' => 'Native receiver', 'fbr_status' => 'sandbox', 'status' => 'locked',
            // Historical imports may preserve a different case. Authority references and Connect's
            // acknowledgement hash are case-insensitive, independent of the database collation.
            'fbr_invoice_number' => '9990017di947005371', 'fbr_invoice_id' => '9990017di947005371']);
        $this->api->submit($this->grant, $this->payload());
        $id = DB::table('connect_di_sandbox_dispatches')->value('inbox_id');
        app(DiSandboxDispatch::class)->send($id);
        $saved = $this->api->recover($this->grant, 'TEST-001');
        self::assertSame('verification_pending', $saved['status']);
        self::assertNull($saved['qr_payload']);
        $this->assertDatabaseHas('connect_di_sandbox_dispatches', ['state' => 'reconcile_accepted']);
        $this->assertDatabaseHas('invoices', ['invoice_number' => 'D0001', 'status' => 'locked']);
    }

    public function test_native_panel_public_share_and_pdf_cannot_bypass_connect_receipt_proof(): void
    {
        Http::fake();
        $this->api->submit($this->grant, $this->payload());
        $invoice = \App\Models\Invoice::withoutGlobalScopes()->firstOrFail();
        self::assertNull((new \App\Models\Invoice)->resolveRouteBinding($invoice->id));
        $this->get('/share/invoice/'.$invoice->share_uuid)->assertRedirect();
        $this->getJson('/share/invoice/'.$invoice->share_uuid)->assertNotFound();
        $this->getJson('/share/invoice/'.$invoice->share_uuid.'/pdf')->assertNotFound();
        $this->denied(fn () => \App\Services\InvoicePdfService::buildData($invoice), 404);
        Http::assertNothingSent();
    }

    private function denied(callable $fn, int $status): void
    {
        try {
            $fn();
            self::fail('Expected admission to be rejected');
        } catch (HttpExceptionInterface $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }
}
