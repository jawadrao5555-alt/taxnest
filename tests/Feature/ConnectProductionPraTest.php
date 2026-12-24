<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\SystemSetting;
use App\Services\TaxNestConnect\ProductionPraDispatch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConnectGrantReviewFixture;
use Tests\Concerns\ConnectPaidFixture;
use Tests\TestCase;

final class ConnectProductionPraTest extends TestCase
{
    use ConnectGrantReviewFixture, ConnectPaidFixture;

    private const API = '/api/connect/v1/production/pra_eims/invoices';

    public function test_committed_paid_claim_verified_original_and_unknown_hold(): void
    {
        Http::preventStrayRequests();
        $this->artisan('migrate:fresh')->assertSuccessful();
        $company = Company::create(['ntn' => '9990989', 'name' => 'Synthetic PRA', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'active', 'pra_environment' => 'production',
            'pra_pos_id' => '123', 'pra_reporting_enabled' => true, 'pra_production_token' => 'fixture-only', 'agent_enabled' => false,
            'pra_connection_mode' => 'cloud']);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic branch', 'code' => 'QA-PRA-CLOUD', 'is_active' => true,
        ]);
        $profile = ['pos_id' => 123, 'services' => ['SVC' => ['pct' => '01234567', 'rate' => '16.00', 'name' => 'Approved service']]];
        $token = 'tn_live_'.str_repeat('7', 64);
        $grant = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id,
            'branch_id' => $branch, 'environment' => 'production', 'service' => 'pra_eims',
            'token_hash' => hash('sha256', $token)]);
        $invoice = ['schema_version' => 'connect-ims-v1', 'external_invoice_id' => 'EXT-1',
            'issued_at' => '2026-12-03T09:00:00+00:00', 'currency' => 'PKR',
            'subtotal' => '100.00', 'tax_amount' => '16.00', 'discount_amount' => '0.00',
            'invoice_total' => '116.00', 'received_amount' => '116.00', 'payment_method' => 'card',
            'lines' => [['item_type' => 'service', 'item_code' => 'SVC', 'item_name' => 'Guest description',
                'quantity' => '2.000', 'unit_price' => '50.00', 'tax_rate' => '16.00', 'tax_amount' => '16.00',
                'discount_amount' => '0.00', 'line_total' => '116.00']]];

        config(['connect-developer.production_management' => true,
            'taxnest-connect.pra_production_profiles' => [$company->id.':'.$branch => $profile],
            'taxnest-connect-billing.production_purchase_enabled' => true,
            'taxnest-connect-billing.production_usage_enabled' => true,
            'taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id]);
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Connect-Mode' => 'production-submit'];
        $send = fn (array $body) => $this->postJson(self::API, $body, $headers);
        $recover = fn (string $id, string $key, array $extra = []) => $this->getJson(self::API.'/recovery',
            ['Authorization' => 'Bearer '.$key, 'X-Connect-External-Invoice-Id' => $id] + $extra);

        $mode = 'accept';
        $requests = 0;
        Http::fake(function (Request $request) use (&$mode, &$requests, $token, $invoice) {
            self::assertSame('https://ims.pral.com.pk/ims/production/api/Live/PostData', $request->url());
            self::assertSame(0, DB::transactionLevel());
            self::assertSame(123, $request['POSID']);
            self::assertSame('01234567', $request['Items'][0]['PCTCode']);
            $attempt = DB::table('connect_pra_attempts')->where('merchant_reference', $request['USIN'])->sole();
            self::assertSame($request->body(), Crypt::decryptString($attempt->request_encrypted));
            if (++$requests === 1) {
                self::assertSame('verification_pending', app(ProductionPraDispatch::class)->submit($token, $invoice)['status']);
                self::assertSame(0, DB::table('connect_accepted_usage')->count());
            }

            return match ($mode) {
                'accept', 'duplicate' => Http::response(['Code' => '100', 'InvoiceNumber' => 'PRA-12345678',
                    'USIN' => $request['USIN'], 'POSID' => 123, 'Environment' => 'production']),
                'overage' => Http::response(['Code' => '100', 'InvoiceNumber' => 'PRA-12345690',
                    'USIN' => $request['USIN'], 'POSID' => 123, 'Environment' => 'production']),
                'timeout' => throw new ConnectionException('Synthetic timeout'),
                'conflict' => Http::response(['Code' => '100', 'InvoiceNumber' => 'PRA-12345679', 'USIN' => 'OTHER']),
                'sandbox' => Http::response(['Code' => '100', 'InvoiceNumber' => 'PRA-12345680', 'Environment' => 'sandbox']),
                'rejected' => Http::response(['Code' => '112']),
            };
        });

        $this->app->instance('env', 'production');
        $send($invoice)->assertNotFound();
        config(['taxnest-connect.pra_cloud_production' => true]);
        $send($invoice)->assertConflict();
        $this->reviewConnectGrant($company->id, $branch, 'pra_eims');
        $send($invoice)->assertConflict();
        $this->paidConnectTerm($company, 'pra_eims');
        SystemSetting::set('demo_mode', 'true');
        $send($invoice)->assertConflict();
        SystemSetting::set('demo_mode', 'false');
        $invalid = $invoice;
        $invalid['lines'][0]['quantity'] = 'private-bad-quantity';
        $this->postJson(self::API, $invalid, $headers + ['X-Connect-Diagnostics' => '1'])
            ->assertUnprocessable()->assertJsonStructure(['diagnostic' => ['fields' => ['lines.*.quantity']]])
            ->assertDontSee('private-bad-quantity');
        $wrong = $invoice;
        $wrong['lines'][0]['item_code'] = 'UNKNOWN';
        $send($wrong)->assertUnprocessable();
        self::assertSame(0, $requests);
        self::assertSame(0, DB::table('connect_invoice_inbox')->count());

        $accepted = $send($invoice)->assertOk()->assertJson(['status' => 'pra_accepted',
            'fiscal_number' => 'PRA-12345678', 'qr_payload' => 'PRA-12345678'])->json();
        $send($invoice)->assertExactJson($accepted);
        // GET must preserve the saved original and billing evidence, including existing rows.
        $saved = \Tests\Support\ConnectRecoverySnapshot::capture();
        $recover('EXT-1', $token)->assertExactJson($accepted);
        $recover('EXT-1', $token, ['X-Connect-Diagnostics' => '1'])->assertJsonPath('diagnostic.reason', 'provider_accepted');
        $this->assertSame($saved, \Tests\Support\ConnectRecoverySnapshot::capture());
        $send($wrong)->assertConflict();
        self::assertSame(1, $requests);
        self::assertSame(1, DB::table('connect_accepted_usage')->count());

        $other = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Other', 'is_active' => true]);
        $otherKey = 'tn_live_'.str_repeat('6', 64);
        DB::table('connect_api_grants')->insert(['company_id' => $company->id, 'branch_id' => $other,
            'environment' => 'production', 'service' => 'pra_eims', 'token_hash' => hash('sha256', $otherKey)]);
        $recover('EXT-1', $otherKey)->assertNotFound();

        foreach (['timeout', 'conflict', 'sandbox', 'duplicate', 'rejected'] as $mode) {
            $invoice['external_invoice_id'] = $mode;
            $result = $send($invoice)->assertJson(['status' => $mode === 'rejected' ? 'provider_rejected' : 'verification_pending',
                'fiscal_number' => null, 'qr_payload' => null])->json();
            $recover($mode, $token)->assertExactJson($result);
            $send($invoice)->assertExactJson($result);
        }
        self::assertSame(6, $requests);
        self::assertSame(1, DB::table('connect_accepted_usage')->count());
        $mode = 'overage';
        $invoice['external_invoice_id'] = 'EXT-2';
        $second = $send($invoice)->assertOk()->assertJson(['status' => 'pra_accepted',
            'fiscal_number' => 'PRA-12345690', 'qr_payload' => 'PRA-12345690'])->json();
        $send($invoice)->assertExactJson($second);
        $recover('EXT-2', $token)->assertExactJson($second);
        self::assertSame([0, 145], DB::table('connect_accepted_usage')->orderBy('ordinal')->pluck('charge_minor')->all());
        $this->assertPaidStatement($company, 'pra_eims');
        config(['taxnest-connect.pra_cloud_production' => false]);
        $recover('EXT-1', $token)->assertExactJson($accepted);
        DB::table('connect_pra_attempts')->whereNotNull('fiscal_key')->update(['fiscal_key' => null]);
        $recover('EXT-1', $token)->assertJson(['status' => 'verification_pending', 'fiscal_number' => null]);
        DB::table('connect_api_grants')->where('id', $grant)->delete();
        $recover('EXT-1', $token)->assertUnauthorized();
        self::assertSame(7, $requests);
    }
}
