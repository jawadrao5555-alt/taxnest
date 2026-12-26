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
        $this->get(route('mis.index'))->assertOk()
            ->assertSee('formaction="'.route('mis.pdf').'" name="format" value="summary"', false);

        $this->travelTo(now()->setDate(2026, 3, 10));
        $reports = [];
        view()->composer('reports.mis-invoice-summary', function ($view) use (&$reports) {
            $reports[] = $view->getData();
        });
        $retrieved = 0;
        \App\Models\Invoice::retrieved(function () use (&$retrieved) {
            $retrieved++;
        });
        $pdf = $this->get(route('mis.pdf', $params + ['format' => 'summary', 'view' => 'partywise']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('mis_invoices_production_summary_2024-01-01_to_2025-12-31.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame(0, $retrieved, 'The summary must not hydrate invoice detail.');
        $this->assertSame($company->id, $reports[0]['company']->id);
        $totals = $reports[0]['totals'];
        $this->assertSame(502, (int) $totals->invoices);
        $this->assertSame([50090.0, 8515.30, 1001.80, 58605.30], array_map(
            fn ($amount) => round((float) $amount, 2),
            [$totals->subtotal, $totals->sales_tax, $totals->wht, $totals->billed]
        ));

        $this->get(route('mis.pdf', array_replace($params, ['format' => 'summary', 'status' => 'draft'])))
            ->assertOk();
        $this->assertSame(1, (int) $reports[1]['totals']->invoices);
        $this->assertSame(117.0, (float) $reports[1]['totals']->billed);
        $this->get(route('mis.pdf', ['type' => 'monthly', 'format' => 'summary']))
            ->assertDownload('mis_invoices_all_summary_2026-03-01_to_2026-03-31.pdf');
        $this->assertSame(0, (int) $reports[2]['totals']->invoices);
        $this->get(route('mis.pdf', ['type' => 'monthly', 'status' => 'production']))
            ->assertDownload('MIS_Monthly_production_2026-03_whole.pdf');
        $this->getJson(route('mis.pdf', ['type' => 'monthly', 'format' => 'summary',
            'from' => '2025-12-31', 'to' => '2024-01-01', 'status' => 'invalid']))
            ->assertUnprocessable()->assertJsonValidationErrors(['to', 'status']);
        $this->getJson(route('mis.export', ['type' => 'monthly', 'from' => '2025-12-31', 'to' => '2024-01-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_month_end_continuation_and_fresh_csv_recovery(): void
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

        $this->travelTo(now()->setDate(2025, 12, 31)->setTime(23, 55));
        $row = ['company_id' => $company->id, 'status' => 'locked', 'buyer_name' => 'Example',
            'buyer_ntn' => '0012345', 'invoice_date' => '2025-12-01', 'created_at' => '2025-12-01 00:00:00',
            'updated_at' => '2025-12-01 00:00:00', 'total_value_excluding_st' => 100,
            'total_sales_tax' => 17, 'wht_amount' => 2, 'total_amount' => 117];
        foreach (array_chunk(range(1, 101), 30) as $batch) {
            DB::table('invoices')->insert(array_map(fn ($n) => $row + ['invoice_number' => 'DEC-'.$n], $batch));
        }
        $parts = [];
        view()->composer('reports.mis-pdf', function ($view) use (&$parts) {
            $parts[] = $view->getData()['printPart'];
        });
        $params = ['type' => 'monthly', 'status' => 'production', 'view' => 'whole'];
        $this->get(route('mis.pdf', $params))->assertDownload('MIS_Monthly_production_2025-12_whole_part_1.pdf');
        $next = $parts[0]['next'];
        $this->travel(10)->minutes();
        $this->get($next)->assertDownload('MIS_Monthly_production_2025-12_whole_part_2.pdf');
        $this->get(route('mis.pdf', $params))->assertDownload('MIS_Monthly_production_2026-01_whole.pdf');

        DB::table('invoices')->where('company_id', $company->id)->where('invoice_number', 'DEC-1')
            ->update(['updated_at' => now()]);
        $this->getJson($next)->assertStatus(409)->assertJsonFragment([
            'message' => 'Invoice scope or totals changed. Restart the PDF only if the printed month is still current. Otherwise use Full invoice CSV for the printed month with the same company, status and detail order. The CSV reads current records.',
        ]);
        $this->travel(21)->minutes();
        $this->get($next)->assertForbidden();

        DB::table('invoices')->insert([
            array_replace($row, ['invoice_number' => 'LATE-CREDIT', 'created_at' => '2025-12-31 23:59:59',
                'total_value_excluding_st' => -10, 'total_sales_tax' => -1.70, 'wht_amount' => -.20, 'total_amount' => -11.70]),
            array_replace($row, ['invoice_number' => 'EXCLUDED-JAN', 'created_at' => '2026-01-01 00:00:00']),
            array_replace($row, ['invoice_number' => 'EXCLUDED-DRAFT', 'status' => 'draft']),
            array_replace($row, ['invoice_number' => 'EXCLUDED-OTHER', 'company_id' => $other->id]),
        ]);
        foreach (['whole', 'partywise'] as $view) {
            $csv = $this->get(route('mis.export', array_replace($params, [
                'from' => '2025-12-01', 'to' => '2025-12-31', 'format' => 'detail', 'view' => $view,
            ])))->assertOk()->streamedContent();
            $this->assertSame(101, substr_count($csv, 'DEC-'));
            $this->assertStringContainsString('LATE-CREDIT', $csv);
            $this->assertStringContainsString(',-10.00,-1.70,-0.20,-11.70,production', $csv);
            $this->assertStringNotContainsString('EXCLUDED-', $csv);
        }
    }
}
