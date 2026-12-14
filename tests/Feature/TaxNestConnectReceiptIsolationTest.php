<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class TaxNestConnectReceiptIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICES = '/api/connect/v1/invoices';
    private const EXTERNAL_ID = 'TEST-CONNECT-SHARED-37';

    public function test_each_company_recovers_only_its_own_receipt_even_with_the_same_external_invoice_id(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        config([
            'taxnest-connect.enabled' => true,
            'taxnest-connect.lab_ims_pilot' => false,
            'lab-ims.sandbox_enabled' => false,
            'lab-ims-vendor.fiscal.sandbox_enabled' => false,
        ]);

        $reviewer = AdminUser::create([
            'name' => 'Synthetic Review', 'email' => 'reviewer-37@example.test',
            'password' => 'fictional-only', 'role' => 'super_admin',
        ]);
        [$companyA, $branchA, $a] = $this->issue($reviewer, '9993701');
        [, , $b] = $this->issue($reviewer, '9993702');
        auth('admin')->forgetUser();

        $invoice = [
            'external_invoice_id' => self::EXTERNAL_ID, 'issued_at' => now()->toIso8601String(),
            'currency' => 'PKR', 'lines' => [['service_code' => 'SYNTHETIC', 'quantity' => '1.000',
                'unit_price' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00',
                'line_total' => '100.00']], 'subtotal' => '100.00', 'discount_amount' => '0.00',
            'tax_amount' => '0.00', 'invoice_total' => '100.00', 'received_amount' => '100.00',
            'payment_method' => 'cash',
        ];
        $first = $this->postJson(self::INVOICES, $invoice, $a)->assertAccepted()->json('reference');
        $second = $this->postJson(self::INVOICES, [...$invoice, 'payment_method' => 'card'], $b)
            ->assertAccepted()->json('reference');
        $this->assertIsString($first);
        $this->assertIsString($second);
        $this->assertNotSame($first, $second);
        foreach ([[$a, $first, $second], [$b, $second, $first]] as [$headers, $own, $other]) {
            $this->privateResponse($this->getJson(self::INVOICES.'/recovery', $headers)
                ->assertOk()->assertJsonPath('reference', $own)->assertJsonPath('reported', false));
            $this->privateResponse($this->getJson(self::INVOICES.'/'.$other, $headers)
                ->assertNotFound()->assertExactJson(['error' => 'Resource not found.']));
        }

        DB::table('branches')->where('id', $branchA)->where('company_id', $companyA)->update(['is_active' => false]);
        $this->privateResponse($this->getJson(self::INVOICES.'/recovery', $a)->assertUnauthorized());
        $this->privateResponse($this->postJson(self::INVOICES, $invoice, $a)->assertUnauthorized());
        $this->getJson(self::INVOICES.'/recovery', $b)->assertOk()->assertJsonPath('reference', $second);

        $this->assertDatabaseCount('connect_invoice_inbox', 2);
        foreach (['connect_ims_links', 'lab_ims_dispatch_links', 'fbr_pos_transactions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }

    public function test_disabled_machine_api_returns_a_private_json_error_even_without_an_accept_header(): void
    {
        config(['taxnest-connect.enabled' => false]);
        $response = $this->get(self::INVOICES.'/11111111-1111-4111-8111-111111111111');
        $this->privateResponse($response->assertNotFound()->assertExactJson(['error' => 'Resource not found.']));
    }

    private function issue(AdminUser $admin, string $ntn): array
    {
        $company = Company::create([
            'name' => 'Synthetic Tenant '.$ntn, 'ntn' => $ntn, 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'company_status' => 'active', 'fbr_reporting_enabled' => false,
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic Branch', 'code' => 'BR'.$ntn, 'is_active' => true,
        ]);
        $token = $this->actingAs($admin, 'admin')->postJson(
            "/admin/companies/{$company->id}/branches/{$branch}/connect/sandbox/credential/issue"
        )->assertOk()->json('token');
        $this->assertIsString($token);

        return [$company->id, $branch, ['Authorization' => 'Bearer '.$token,
            'X-Connect-Mode' => 'intake-only', 'X-Connect-External-Invoice-Id' => self::EXTERNAL_ID]];
    }

    private function privateResponse(TestResponse $response): void
    {
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
    }
}
