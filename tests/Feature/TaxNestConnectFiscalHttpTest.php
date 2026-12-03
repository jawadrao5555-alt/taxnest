<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TaxNestConnectFiscalHttpTest extends TestCase
{
    // The PRA transport has to run after a real commit. Do not use a test wrapper transaction.
    public function test_only_reviewed_service_grants_admit_and_recover_the_same_original_over_http(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        config(['taxnest-connect.enabled' => true]);
        [$di, $diBranch] = $this->business('di', '9990811');
        [$pos, $posBranch] = $this->business('pos', '9990812');
        $admin = AdminUser::create(['name' => 'Synthetic reviewer', 'email' => 'reviewer@example.test',
            'password' => 'fictional-only', 'role' => 'super_admin']);
        $this->actingAs($admin, 'admin');
        $diBase = "/admin/companies/{$di->id}/branches/{$diBranch}/connect/sandbox/fbr_di/credential/";
        $praBase = "/admin/companies/{$pos->id}/branches/{$posBranch}/connect/sandbox/pra_eims/credential/";
        $this->postJson($diBase.'issue')->assertForbidden();
        config(['taxnest-connect.di_sandbox_intake' => true, 'taxnest-connect.pra_cloud_sandbox' => true,
            'taxnest-connect.pra_sandbox_profiles' => [$pos->id.':'.$posBranch => ['pos_id' => 123,
                'services' => ['SVC' => ['pct' => '01234567', 'rate' => '16.00', 'name' => 'Approved service']]]]]);
        $this->get(route('saas.admin.connect-overview', ['company' => $di->id, 'branch' => $diBranch]))
            ->assertOk()->assertSee('Issue fbr_di sandbox key')->assertDontSee('Issue pra_eims sandbox key');
        $this->postJson(str_replace('fbr_di', 'pra_eims', $diBase).'issue')->assertForbidden();
        $this->postJson(str_replace("/branches/{$diBranch}/", "/branches/{$posBranch}/", $diBase).'issue')->assertForbidden();
        $diKey = $this->postJson($diBase.'issue')->assertOk()->assertJsonPath('service', 'fbr_di')->json('token');
        $praKey = $this->postJson($praBase.'issue')->assertOk()->json('token');
        $this->assertNotSame($diKey, $praKey);
        $this->assertDatabaseMissing('connect_api_grants', ['token_hash' => $praKey]);
        auth('admin')->forgetUser();

        $headers = static fn ($key, $mode) => ['Authorization' => 'Bearer '.$key, 'X-Connect-Mode' => $mode];
        $external = 'VENDOR-101';
        $diUrl = '/api/connect/v1/fbr_di/invoices';
        $praUrl = '/api/connect/v1/pra_eims/invoices';
        $this->postJson($praUrl, [], $headers($diKey, 'sandbox-submit'))->assertUnauthorized();
        $this->postJson($diUrl, [], $headers($praKey, 'sandbox-submit'))->assertUnauthorized();
        $this->postJson($diUrl, [], $headers($diKey, 'ims-preview'))->assertUnprocessable();
        $this->postJson($praUrl, [], $headers($praKey, 'intake-only'))->assertUnprocessable();
        $this->postJson($diUrl, ['long' => str_repeat('a', 32769)], $headers($diKey, 'intake-only'))->assertStatus(413);
        $this->getJson('/api/connect/v1/capabilities', $headers($diKey, 'intake-only'))->assertUnauthorized();

        $body = ['schema_version' => 'connect-di-v1', 'external_invoice_id' => $external,
            'issued_at' => '2026-12-03T09:00:00+00:00', 'currency' => 'PKR', 'payment_method' => 'cash',
            'buyer' => ['name' => 'Fictional buyer', 'address' => 'Fictional address', 'province' => 'Sindh',
                'registration_type' => 'Registered', 'role' => 'business', 'tax_id' => 'A123456'], 'scenario_id' => 'SN001',
            'lines' => [['item_code' => 'GOODS', 'item_type' => 'goods', 'quantity' => '1.000', 'unit_price' => '100.00',
                'discount_amount' => '0.00', 'tax_amount' => '18.00', 'line_total' => '118.00']],
            'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '18.00',
            'invoice_total' => '118.00', 'received_amount' => '118.00'];
        $saved = $this->postJson($diUrl, $body, $headers($diKey, 'intake-only'))->assertAccepted()
            ->assertJsonPath('status', 'received')->assertJsonPath('fiscal_number', null)->json('reference');
        $this->postJson($diUrl, $body, $headers($diKey, 'sandbox-submit'))->assertConflict();
        $this->assertDatabaseCount('invoices', 0);
        $read = static fn ($key) => ['Authorization' => 'Bearer '.$key, 'X-Connect-External-Invoice-Id' => $external];
        $this->getJson($diUrl.'/recovery', $read($diKey))->assertOk()->assertJsonPath('reference', $saved);
        $this->getJson($praUrl.'/recovery', $read($praKey))->assertNotFound();

        $pra = $body;
        unset($pra['buyer'], $pra['scenario_id']);
        $pra['schema_version'] = 'connect-ims-v1';
        $pra['lines'][0] = array_replace($pra['lines'][0], ['item_type' => 'service', 'item_code' => 'SVC',
            'item_name' => 'Reviewed line', 'tax_rate' => '16.00', 'tax_amount' => '16.00', 'line_total' => '116.00']);
        $pra['invoice_total'] = $pra['received_amount'] = '116.00';
        $pra['tax_amount'] = '16.00';
        Http::preventStrayRequests();
        Http::fake(['https://ims.pral.com.pk/ims/sandbox/api/Live/PostData' =>
            Http::response(['Code' => '100', 'InvoiceNumber' => 'SYNTHETIC-655432'])]);
        $result = $this->postJson($praUrl, $pra, $headers($praKey, 'sandbox-submit'))->assertAccepted()
            ->assertJsonPath('status', 'pra_accepted')->assertJsonPath('fiscal_number', 'SYNTHETIC-655432')
            ->assertJsonPath('environment', 'sandbox')->json('reference');
        $this->assertNotSame($saved, $result);
        $this->get($praUrl.'/receipt', $read($praKey))->assertOk()->assertSee('SYNTHETIC-655432')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $this->getJson($praUrl.'/receipt', $read($diKey))->assertUnauthorized();
        $this->postJson($praUrl, $pra, $headers($praKey, 'sandbox-submit'))->assertAccepted()->assertJsonPath('reference', $result);
        config(['taxnest-connect.enabled' => false, 'taxnest-connect.pra_cloud_sandbox' => false]);
        $this->getJson($praUrl.'/recovery', $read($praKey))->assertOk()->assertJsonPath('reference', $result);
        $this->actingAs($admin, 'admin')->postJson($praBase.'revoke')->assertOk();
        $this->getJson($praUrl.'/recovery', $read($praKey))->assertUnauthorized();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('connect_invoice_inbox', 2);
    }

    private function business(string $product, string $ntn): array
    {
        $company = Company::create(['name' => 'Fictional '.$product, 'ntn' => $ntn, 'product_type' => $product,
            'status' => 'approved', 'company_status' => 'active']);
        $company->forceFill(['fbr_environment' => 'sandbox', 'pra_environment' => 'sandbox', 'pra_pos_id' => 123,
            'pra_reporting_enabled' => true, 'agent_enabled' => false, 'pra_connection_mode' => 'cloud'])->save();
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Fictional branch',
            'code' => strtoupper($product), 'is_active' => true]);
        return [$company, $branch];
    }
}
