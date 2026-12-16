<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use App\Services\TaxNestConnect\ProductionGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\ConnectGrantReviewFixture;
use Tests\Concerns\ConnectPaidFixture;
use Tests\TestCase;

final class ConnectProductionDiSubmissionTest extends TestCase
{
    use ConnectGrantReviewFixture, ConnectPaidFixture, RefreshDatabase;

    private const API = '/api/connect/v1/production/fbr_di/invoices';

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

    public function test_new_paid_original_one_shot_dispatch_recovery_and_uncertain_attempts(): void
    {
        Http::preventStrayRequests();
        $company = Company::create(['name' => 'Test Seller', 'ntn' => '9990017', 'address' => 'Test address',
            'province' => 'Punjab', 'product_type' => 'di', 'status' => 'approved', 'company_status' => 'active']);
        $company->forceFill(['fbr_environment' => 'production', 'standard_tax_rate' => 18,
            'fbr_production_token' => Crypt::encryptString(str_repeat('test', 10))])->save();
        $branch = DB::table('branches')->insertGetId(['name' => 'Test branch', 'company_id' => $company->id, 'is_active' => true]);
        $token = 'tn_live_'.str_repeat('a', 64);
        $scope = ProductionGrant::scope($company->id, $branch);
        DB::table('connect_api_grants')->insert($scope + ['generation' => 1, 'token_hash' => hash('sha256', $token)]);
        config(['connect-developer.production_management' => true,
            'taxnest-connect-billing.production_purchase_enabled' => true,
            'taxnest-connect-billing.production_usage_enabled' => true,
            'taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id,
            'taxnest-connect.di_production_profiles' => [$company->id => [$branch => [
                'review_reference' => 'REVIEW-1', 'seller_tax_id' => '9990017', 'seller_name' => 'Test Seller',
                'seller_address' => 'Test address', 'seller_province' => 'Punjab',
                'items' => ['CODE' => ['hs_code' => '2523.2900', 'description' => 'Test item',
                    'default_uom' => 'Numbers, pieces, units', 'schedule_type' => 'standard', 'tax_rate' => '18.00']],
            ]]]]);
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Connect-Mode' => 'production-submit'];
        $send = fn ($input) => $this->postJson(self::API, $input, $headers);
        $recover = fn ($id) => $this->getJson(self::API.'/recovery', $headers + ['X-Connect-External-Invoice-Id' => $id]);
        $p = $this->payload();
        $mode = 'approved';
        $attempts = [];
        $during = null;
        Http::fake(function ($request) use (&$attempts, &$mode, &$during, $send, $p) {
            $attempts[] = [$request->url(), DB::transactionLevel(), isset($request['scenarioId']), $request['sellerNTNCNIC']];
            if (count($attempts) === 1) {
                $during = $send($p)->json('status');
            }

            return match ($mode) {
                'approved' => Http::response($this->accept()),
                'second' => Http::response(array_replace($this->accept(), ['invoiceNumber' => '9990017DI947005372'])),
                'case_collision' => Http::response(array_replace($this->accept(), ['invoiceNumber' => '9990017di947005371'])),
                'timeout' => throw new ConnectionException('Synthetic timeout'),
                'partial' => Http::response(['invoiceNumber' => '9990017DI947005373',
                    'validationResponse' => ['statusCode' => '00', 'status' => 'Valid', 'invoiceStatuses' => []]]),
                'rejected' => Http::response(['validationResponse' => ['statusCode' => '01', 'status' => 'Invalid']]),
            };
        });

        $this->app->instance('env', 'production');
        $send($p)->assertForbidden();
        config(['taxnest-connect.di_production_dispatch' => true]);
        $send($p)->assertForbidden();
        $this->reviewConnectGrant($company->id, $branch, 'fbr_di');
        $send($p)->assertForbidden();
        $capabilities = '/api/connect/v1/production/fbr_di/capabilities';
        $this->getJson($capabilities, $headers)->assertOk()->assertJsonPath('dispatch_enabled', false);
        $term = $this->paidConnectTerm($company, 'fbr_di');
        $this->getJson($capabilities, $headers)->assertOk()->assertJsonPath('dispatch_enabled', true);
        $invalid = $p;
        $invalid['buyer']['tax_id'] = 'not-a-public-id';
        $this->postJson(self::API, $invalid, $headers + ['X-Connect-Diagnostics' => '1'])
            ->assertUnprocessable()->assertJsonPath('diagnostic.reason', 'invalid_invoice_fields')
            ->assertJsonStructure(['diagnostic' => ['fields' => ['buyer.tax_id']]])
            ->assertDontSee('not-a-public-id');
        $this->postJson(self::API, $invalid, $headers)->assertUnprocessable()->assertJsonMissingPath('diagnostic');
        $wrong = $p;
        $wrong['lines'][0]['item_code'] = 'UNKNOWN';
        $send($wrong)->assertUnprocessable();
        $this->postJson(self::API, $p, ['Authorization' => 'Bearer '.$token])->assertUnprocessable();
        self::assertSame([], $attempts);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $accepted = $send($p)->assertOk()->assertJson(['status' => 'accepted',
            'fiscal_number' => '9990017DI947005371', 'qr_payload' => '9990017DI947005371'])->json();
        self::assertSame('verification_pending', $during);
        $send($p)->assertExactJson($accepted);
        $recover($p['external_invoice_id'])->assertExactJson($accepted);
        $send($wrong)->assertConflict();
        self::assertSame([['https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata', 0, false, '9990017']], $attempts);
        $invoice = Invoice::withoutGlobalScopes()->sole();
        self::assertSame('9990017DI947005371', $invoice->qr_data);
        try {
            $invoice->update(['buyer_name' => 'Changed']);
            self::fail('A Connect invoice cannot be modified after submission.');
        } catch (HttpException $failure) {
            self::assertSame(409, $failure->getStatusCode());
        }
        self::assertNull(DiFiscalSubmissionState::reserve($invoice->id, 'manual', 'production'));
        $this->assertDatabaseCount('connect_accepted_usage', 1);
        $this->assertDatabaseHas('connect_invoice_admissions', ['di_usage_completion_state' => 'recorded']);
        $this->assertDatabaseCount('connect_di_sandbox_dispatches', 0);
        $this->assertDatabaseCount('connect_di_links', 1);
        $this->assertDatabaseCount('invoices', 1);
        $mode = 'second';
        $p['external_invoice_id'] = 'SECOND';
        $second = $send($p)->assertOk()->assertJsonPath('status', 'accepted')->json();
        $send($p)->assertExactJson($second);
        $recover('SECOND')->assertExactJson($second);
        $this->assertDatabaseHas('connect_accepted_usage', ['ordinal' => 2, 'charge_minor' => 145]);

        foreach (['timeout', 'partial', 'rejected', 'approved', 'case_collision'] as $mode) {
            $p['external_invoice_id'] = $mode;
            $held = $send($p)->assertJsonPath('status', $mode === 'rejected' ? 'rejected' : 'verification_pending')
                ->assertJsonPath('fiscal_number', null)->assertJsonPath('qr_payload', null)->json();
            $send($p)->assertExactJson($held);
            $recover($mode)->assertExactJson($held);
        }
        self::assertCount(7, $attempts);
        $this->assertDatabaseCount('connect_accepted_usage', 2);
        self::assertSame([0, 145], DB::table('connect_accepted_usage')->orderBy('ordinal')->pluck('charge_minor')->all());
        $this->assertPaidStatement($company, 'fbr_di');
        DB::table('invoices')->where('id', $invoice->id)->update(['qr_data' => 'unrelated']);
        $recover('TEST-001')->assertJsonPath('status', 'verification_pending')->assertJsonPath('qr_payload', null);
        $term->forceFill(['revoked_at_epoch' => now()->timestamp])->save();
        $this->getJson($capabilities, $headers)->assertOk()->assertJsonPath('dispatch_enabled', false);
        $p['external_invoice_id'] = 'EXPIRED';
        $send($p)->assertForbidden();
        $recover('SECOND')->assertExactJson($second);
        self::assertCount(7, $attempts);
    }
}
