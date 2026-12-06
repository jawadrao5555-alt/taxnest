<?php

namespace Tests\Feature\LiveOps;

use App\Services\LiveOps\LiveOpsDiagnosticsService;
use Illuminate\Support\Facades\DB;

class LiveOpsSalesEvidenceTest extends LiveOpsTestCase
{
    public function test_company_history_excludes_other_dates_from_print_and_pra_samples(): void
    {
        $id = $this->makeCompany('Date test');
        $day = now()->subDays(2)->toDateString();
        foreach ([$day, now()->toDateString()] as $date) {
            $this->makeTxn($id, ['business_date' => $date]);
            DB::table('pos_print_jobs')->insert([
                'company_id' => $id, 'status' => 'failed', 'error' => 'print failed',
                'created_at' => $date.' 12:00:00', 'updated_at' => $date.' 12:00:01',
            ]);
        }
        $args = ['company_id' => $id, 'date_from' => $day, 'date_to' => $day];
        $service = app(LiveOpsDiagnosticsService::class);
        $data = $service->run('COMPANY_DIAGNOSTIC', $args)['data'];
        $this->assertSame([$day], array_column($data['pra']['recent_submitted'], 'business_date'));
        $this->assertCount(1, $data['printer']['recent_jobs']);
        $this->assertSame(1, $service->run('ERROR_SUMMARY', $args)['data']['print_failed_count']);
    }

    public function test_saved_sales_survive_an_empty_billing_result_and_do_not_mix_shops_or_dates(): void
    {
        $a = $this->makeCompany('First shop');
        $b = $this->makeCompany('Other shop');
        $day = now()->toDateString();
        $service = app(LiveOpsDiagnosticsService::class);
        $args = ['company_id' => $a, 'date_from' => $day, 'date_to' => $day];
        $missing = $service->run('COMPANY_DIAGNOSTIC', $args)['data']['sales_evidence'][0];
        $this->assertSame('Source unavailable', $missing['status']);
        $this->assertNull($missing['receipts']);
        DB::statement('CREATE TABLE pos_day_close_reports (id INTEGER PRIMARY KEY, company_id INTEGER, report_date DATE, total_invoices INTEGER, total_amount DECIMAL(12,2))');
        DB::statement('CREATE TABLE pos_rider_settlements (company_id INTEGER, business_date DATE, panel VARCHAR(12), bill_count INTEGER, total_amount DECIMAL(12,2))');
        DB::table('pos_day_close_reports')->insert(['id' => 1, 'company_id' => $a, 'report_date' => $day, 'total_invoices' => 8, 'total_amount' => 801.25]);
        foreach ([[$a, $day, 'pra'], [$b, $day, 'pra'], [$a, null, 'pra'], [$a, $day, 'fbr'], [$a, now()->subDay()->toDateString(), 'pra']] as [$id,$date,$panel]) {
            DB::table('pos_rider_settlements')->insert(['company_id' => $id, 'business_date' => $date, 'panel' => $panel, 'bill_count' => 3, 'total_amount' => 90]);
        }
        $this->makeTxn($b);
        $report = $service->run('COMPANY_DIAGNOSTIC', $args);
        $row = $report['data']['sales_evidence'][0];
        $this->assertSame(0, $row['rows']);
        $this->assertEquals(8, $row['closed_bills']);
        $this->assertSame(1, $row['receipts']);
        $this->assertEquals(3, $row['bill_entries']);
        $this->assertEquals(90, $row['received']);
        $this->assertSame('date_range', $report['data']['printer']['job_coverage']['mode']);
        $html = view('saas-admin.live-ops.sales-evidence', compact('report'))->render();
        $this->assertStringContainsString('Rs. 801.25', $html);
        $this->assertStringNotContainsString('Other shop', $html);
        $report = $service->run('DAILY_OPS', ['date_from' => $day, 'date_to' => $day]);
        $html = view('saas-admin.live-ops.sales-evidence', compact('report'))->render();
        $this->assertStringContainsString('Saved sales, no retained completed rows', $html);
        $this->assertStringContainsString('name="date_from" value="'.$day.'"', $html);
        DB::table('pos_day_close_reports')->insert(['id' => 2, 'company_id' => $a, 'report_date' => $day, 'total_invoices' => 8, 'total_amount' => 801.25]);
        $multiple = $service->run('COMPANY_DIAGNOSTIC', $args)['data']['sales_evidence'][0];
        $this->assertNull($multiple['closed_amount']);
        $this->assertSame('Multiple closes, review branches', $multiple['status']);
    }
}
