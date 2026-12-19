<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MisInvoiceRangeCsvTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_range_streams_complete_scoped_rows_and_reconciles_summary(): void
    {
        $company = Company::create([
            'name' => 'MIS Report Fixture', 'ntn' => '2500123', 'email' => 'mis-fixture@example.test',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => true,
        ]);
        $other = Company::create([
            'name' => 'Foreign MIS Fixture', 'ntn' => '2500124', 'email' => 'mis-foreign@example.test',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => true,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs($actor, 'web');

        $row = ['company_id' => $company->id, 'status' => 'locked', 'buyer_name' => " =Buyer(\"x\")",
            'buyer_ntn' => '0012345', 'invoice_date' => '2024-01-01', 'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00', 'total_value_excluding_st' => 100, 'total_sales_tax' => 17,
            'wht_amount' => 2, 'total_amount' => 117];
        foreach (array_chunk(range(1, 501), 30) as $batch) {
            DB::table('invoices')->insert(array_map(fn ($n) => $row + ['invoice_number' => 'SAFE-'.$n], $batch));
        }
        DB::table('invoices')->insert([
            array_replace($row, ['invoice_number' => 'SAFE-CREDIT', 'created_at' => '2025-12-31 23:59:59',
                'total_value_excluding_st' => -10, 'total_sales_tax' => -1.70, 'wht_amount' => -.20, 'total_amount' => -11.70]),
            array_replace($row, ['invoice_number' => 'EXCLUDED-PREVIOUS', 'created_at' => '2023-12-31 23:59:59']),
            array_replace($row, ['invoice_number' => 'EXCLUDED-NEXT', 'created_at' => '2026-01-01 00:00:00']),
            array_replace($row, ['invoice_number' => 'EXCLUDED-DRAFT', 'status' => 'draft']),
            array_replace($row, ['invoice_number' => 'EXCLUDED-TENANT', 'company_id' => $other->id]),
        ]);

        $params = ['type' => 'monthly', 'from' => '2024-01-01', 'to' => '2025-12-31', 'status' => 'production'];
        $whole = $this->get(route('mis.export', $params))->assertOk()->streamedContent();
        $this->assertStringStartsWith('"Invoice Number",Date,"Buyer Name","Buyer NTN",Subtotal,"Sales Tax",WHT,Total,Status', $whole);
        $this->assertSame(501, preg_match_all('/^SAFE-\d+,/m', $whole));
        $this->assertStringContainsString('SAFE-CREDIT', $whole);
        $this->assertStringContainsString(',-10.00,-1.70,-0.20,-11.70,production', $whole);
        $this->assertStringNotContainsString('EXCLUDED-', $whole);

        $party = $this->get(route('mis.export', $params + ['view' => 'partywise']))->assertOk()->streamedContent();
        $this->assertStringStartsWith('"Party Name",NTN,"Invoice No",Date,Subtotal,"Sales Tax",WHT,Total,Status', $party);
        $this->assertStringContainsString("\"' =Buyer(\"\"x\"\")\",0012345,SAFE-501,", $party);

        $summary = $this->get(route('mis.export', $params + ['format' => 'summary']))->assertOk()->streamedContent();
        $this->assertStringContainsString('2024-01-01,2025-12-31,production,502,50090.00,8515.30,1001.80,58605.30', $summary);
        $this->getJson(route('mis.export', ['type' => 'monthly', 'from' => '2025-12-31', 'to' => '2024-01-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }
}
