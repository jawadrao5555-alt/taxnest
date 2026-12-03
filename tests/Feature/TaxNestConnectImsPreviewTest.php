<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Services\FbrPosIdentity;
use App\Services\FbrService;
use App\Services\TaxNestConnect\UniversalImsPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TaxNestConnectImsPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_ims_preview_is_non_fiscal_and_never_creates_a_dispatch(): void
    {
        Http::fake();
        config(['taxnest-connect.enabled' => true, 'taxnest-connect.lab_ims_pilot' => true]);
        $company = Company::create([
            'name' => 'Synthetic IMS preview', 'ntn' => '9990501', 'product_type' => 'erps',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Preview branch', 'code' => 'QAPREVIEW', 'is_active' => true,
        ]);
        $token = 'tn_sandbox_'.str_repeat('9', 64);
        DB::table('connect_api_grants')->insert([
            'company_id' => $company->id, 'branch_id' => $branch, 'environment' => 'sandbox',
            'service' => 'fbr_pos', 'token_hash' => hash('sha256', $token),
        ]);

        $headers = ['X-Connect-Mode' => 'ims-preview'];
        $this->postJson('/api/connect/v1/invoices', $this->invoice(), $headers)->assertUnauthorized();
        $headers['Authorization'] = 'Bearer '.$token;
        $this->getJson('/api/connect/v1/capabilities', $headers)->assertOk()
            ->assertJsonPath('ims_preview_supported', true)->assertJsonPath('intake_only_ready', false);
        $response = $this->postJson('/api/connect/v1/invoices', $this->invoice(), $headers)->assertOk()
            ->assertExactJson([
                'mode' => 'ims-preview', 'environment' => 'sandbox', 'service' => 'fbr_pos',
                'status' => 'plan_compatible', 'line_count' => 2, 'reported' => false,
                'fiscal_number' => null, 'qr_payload' => null,
            ]);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control', ''));
        $partial = [...$this->invoice(), 'received_amount' => '100.00'];
        $this->postJson('/api/connect/v1/invoices', $partial, $headers)->assertUnprocessable();
        $wrongRate = $this->invoice();
        $wrongRate['lines'][0]['tax_rate'] = '17.00';
        $this->postJson('/api/connect/v1/invoices', $wrongRate, $headers)->assertUnprocessable();
        DB::table('branches')->where('id', $branch)->update(['is_active' => false]);
        $this->postJson('/api/connect/v1/invoices', $this->invoice(), $headers)->assertUnauthorized();

        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('connect_ims_links', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        Http::assertNothingSent();
    }

    public function test_mixed_plan_reuses_ims_serializer_without_product_mapping(): void
    {
        $plan = UniversalImsPlan::fromInvoice($this->invoice());

        $bill = new FbrPosTransaction;
        $bill->forceFill($plan['transaction'] + [
            'invoice_number' => 'SYNTHETIC-IMS-PREVIEW',
        ]);
        $bill->setRelation('company', new Company);
        $bill->setRelation('items', collect(array_map(
            static fn (array $item): object => (object) ($item + ['product_id' => null]), $plan['items'],
        )));
        $this->mock(FbrPosIdentity::class)->shouldReceive('capture')->once()
            ->with($bill)->andReturn(['pos_id' => '999999', 'device_uid' => 'synthetic-preview']);

        $payload = app(FbrService::class)->buildFbrPosPayload($bill);
        self::assertSame(999999, $payload['POSID']);
        self::assertSame('2026-11-29 23:55:00', $payload['DateTime']);
        self::assertSame('00000000', $payload['Items'][0]['PCTCode']);
        self::assertSame('12345678', $payload['Items'][1]['PCTCode']);
        self::assertSame(140.0, $payload['TotalSaleValue']);
        self::assertSame(14.4, $payload['TotalTaxCharged']);
        self::assertSame(154.4, $payload['TotalBillAmount']);
        self::assertSame(10.0, $payload['Items'][0]['Discount']);
        self::assertSame(0.0, $payload['Discount']);
    }

    private function invoice(): array
    {
        return [
            'schema_version' => 'connect-ims-v1', 'external_invoice_id' => 'SYNTHETIC-PREVIEW-1',
            'issued_at' => '2026-11-29T18:55:00+00:00', 'currency' => 'PKR',
            'lines' => [
                ['item_code' => 'SYN-GOOD', 'item_type' => 'goods', 'item_name' => 'Synthetic good',
                    'quantity' => '2.000', 'unit_price' => '50.00', 'discount_amount' => '10.00',
                    'tax_rate' => '16.00', 'tax_amount' => '14.40', 'line_total' => '104.40'],
                ['item_code' => 'SYN-SVC', 'item_type' => 'service', 'item_name' => 'Synthetic service',
                    'pct_code' => '12345678', 'quantity' => '1.000', 'unit_price' => '50.00',
                    'discount_amount' => '0.00', 'tax_rate' => '0.00', 'tax_amount' => '0.00', 'line_total' => '50.00'],
            ],
            'subtotal' => '150.00', 'discount_amount' => '10.00', 'tax_amount' => '14.40',
            'invoice_total' => '154.40', 'received_amount' => '154.40', 'payment_method' => 'cash',
        ];
    }
}
