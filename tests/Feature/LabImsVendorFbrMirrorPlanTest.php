<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Services\FbrService;
use App\Services\LabIms\VendorFbrMirrorPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LabImsVendorFbrMirrorPlanTest extends TestCase
{
    use RefreshDatabase;

    private const REFERENCE = '55dc885d-e8b9-489c-84a3-641b88229c31';

    public function test_full_invoice_plan_preserves_vendor_totals_through_existing_fbr_ims_payload_builder(): void
    {
        Http::fake();
        $plan = app(VendorFbrMirrorPlan::class)->fromInvoice(self::REFERENCE, $this->invoice(), $this->services());
        $this->assertArrayNotHasKey('fbr_status', $plan['transaction']);
        $this->assertArrayNotHasKey('invoice_mode', $plan['transaction']);
        $this->assertArrayNotHasKey('company_id', $plan['transaction']);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $this->assertSame('38.02', $plan['transaction']['subtotal']);
        $this->assertSame('0.00', $plan['transaction']['discount_amount']);
        $this->assertSame('39.17', $plan['transaction']['total_amount']);

        $company = Company::create([
            'name' => 'Synthetic Lab', 'ntn' => '100200300', 'email' => 'fiscal-lab@example.test',
            'status' => 'approved', 'company_status' => 'active', 'is_internal_account' => true,
            'fbr_pos_id' => '24680',
        ]);
        $bill = new FbrPosTransaction([
            ...$plan['transaction'], 'company_id' => $company->id, 'invoice_mode' => 'local', 'status' => 'completed',
        ]);
        $bill->forceFill(['created_at' => $plan['transaction']['created_at']])->save();
        $bill->items()->createMany($plan['items']);
        // Use the existing serializer, not a duplicate wire contract. The row
        // deliberately remains local and this test never dispatches it.
        $payload = app(FbrService::class)->buildFbrPosPayload($bill);
        $this->assertSame(24680, $payload['POSID']);
        $this->assertSame('LV-'.self::REFERENCE, $payload['USIN']);
        $this->assertSame('2026-11-30 18:00:00', $payload['DateTime']);
        $this->assertSame(38.02, $payload['TotalSaleValue']);
        $this->assertSame(1.15, $payload['TotalTaxCharged']);
        $this->assertSame(39.17, $payload['TotalBillAmount']);
        $this->assertSame(0.0, $payload['Discount']);
        $this->assertSame(2, $payload['PaymentMode']);
        $this->assertSame('12345678', $payload['Items'][0]['PCTCode']);
        $this->assertSame(2.0, $payload['Items'][0]['Discount']);
        $this->assertSame(24.15, $payload['Items'][0]['TotalAmount']);
        $this->assertSame('87654321', $payload['Items'][1]['PCTCode']);
        $this->assertSame(15.02, $payload['Items'][1]['TotalAmount']);
        $this->assertSame('local', $bill->fresh()->invoice_mode);
        Http::assertNothingSent();
    }

    public function test_missing_or_placeholder_pct_inconsistent_tax_and_partial_receipts_cannot_be_translated(): void
    {
        $valid = $this->services();
        $partial = [...$this->invoice(), 'received_amount' => '15.00'];
        foreach ([
            [$this->invoice(), [], 'non-placeholder PCT code'],
            [$this->invoice(), [...$valid, 'QA-LAB' => [...$valid['QA-LAB'], 'pct' => '00000000']], 'non-placeholder PCT code'],
            [$this->invoice(), [...$valid, 'QA-LAB' => [...$valid['QA-LAB'], 'rate' => '4.00']], 'Vendor tax disagrees'],
            [$partial, $valid, 'fully settled invoice'],
        ] as [$invoice, $map, $expected]) {
            try {
                app(VendorFbrMirrorPlan::class)->fromInvoice(self::REFERENCE, $invoice, $map);
                $this->fail('An unverified or inconsistent amount was translated.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString($expected, $exception->errors()['ims'][0]);
            }
        }
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
    }

    private function services(): array
    {
        // Fictional mappings to test the serializer shape and no fallback,
        // never official lab rates or product codes.
        return [
            'QA-LAB' => ['pct' => '12345678', 'rate' => '5.00', 'name' => 'QA Lab Service'],
            'QA-SUPPLY' => ['pct' => '87654321', 'rate' => '0.00', 'name' => 'QA Lab Supply'],
        ];
    }

    private function invoice(): array
    {
        return [
            'external_invoice_id' => 'QA-TRANSLATION',
            'issued_at' => '2026-11-30T13:00:00+00:00',
            'currency' => 'PKR',
            'lines' => [
                ['service_code' => 'QA-LAB', 'quantity' => '1.000', 'unit_price' => '25.00', 'discount_amount' => '2.00',
                    'tax_amount' => '1.15', 'line_total' => '24.15'],
                ['service_code' => 'QA-SUPPLY', 'quantity' => '1.500', 'unit_price' => '10.01', 'discount_amount' => '0.00',
                    'tax_amount' => '0.00', 'line_total' => '15.02'],
            ],
            'subtotal' => '40.02',
            'discount_amount' => '2.00',
            'tax_amount' => '1.15',
            'invoice_total' => '39.17',
            'received_amount' => '39.17',
            'payment_method' => 'card',
        ];
    }
}
