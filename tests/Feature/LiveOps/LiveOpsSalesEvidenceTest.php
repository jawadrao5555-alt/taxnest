<?php

namespace Tests\Feature\LiveOps;

use App\Services\LiveOps\LiveOpsDiagnosticsService;
use Illuminate\Support\Facades\DB;

class LiveOpsSalesEvidenceTest extends LiveOpsTestCase
{
    public function test_rank_limit_never_turns_a_sale_into_zero(): void
    {
        config(['live_ops.limits.max_companies_in_report' => 1]);
        $a = $this->makeCompany('First');
        $b = $this->makeCompany('Higher gross');
        $empty = $this->makeCompany('Empty');
        $this->makeTxn($a);
        $this->makeTxn($b, ['total_amount' => 999]);
        $data = app(LiveOpsDiagnosticsService::class)->run('DAILY_OPS', [])['data'];
        $this->assertSame(1, $data['owner_company_cards'][0]['bill_count']);
        $this->assertSame([$empty], array_column($data['zero_billing_companies'], 'company_id'));
        $this->assertSame(1, $data['company_activity']['zero_billing_count']);
    }

    public function test_admin_product_directory_preserves_dates_beyond_first_page(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->makeCompany(sprintf('Invoice shop %02d', $i), ['product_type' => 'di']);
        }
        $this->makeCompany('Separate POS shop');
        $this->actingAsAdmin()->post(route('saas.admin.live-ops.diagnose'), ['operation' => 'DAILY_OPS'])
            ->assertOk()->assertSee('26 companies')->assertSee('Open diagnostics');
        $this->get(route('saas.admin.live-ops', ['product' => 'di', 'page' => 2, 'date_from' => '2026-12-04', 'date_to' => '2026-12-05']))
            ->assertOk()->assertSee('Invoice shop 25')->assertDontSee('Separate POS shop')
            ->assertSee('date_from=2026-12-04')->assertSee('date_to=2026-12-05');
    }

    public function test_rotated_and_current_logs_are_bounded_redacted_host_samples(): void
    {
        $dir = sys_get_temp_dir().'/daily-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $file = $dir.'/slow-requests-2026-12-05.log';
        $archive = $file.'-20261206.gz';
        try {
            $prefix = '[2026-12-05 09:00:00] production.INFO: slow_request ';
            file_put_contents($archive, gzencode($prefix.'{"method":"GET","path":"/api/agent/print-jobs","duration_ms":8000,"status":200,"user":"private"} []'."\n"));
            file_put_contents($file, $prefix.'{"method":"POST","path":"/private","duration_ms":4200,"status":503}'."\nbroken\n");
            $days = app(\App\Services\LiveOps\DailySlowRequests::class)->read(now()->parse('2026-12-04'), now()->parse('2026-12-05'), $dir);
            $this->assertSame('Partial', $days[0]['coverage']);
            $this->assertSame(8000, $days[0]['groups']['Print polling']['max_ms']);
            $this->assertSame(1, $days[0]['groups']['Other requests']['http_5xx']);
            $this->assertSame('Unavailable', $days[1]['coverage']);
            $this->assertStringNotContainsString('private', json_encode($days));
        } finally {
            @unlink($file);
            @unlink($archive);
            rmdir($dir);
        }
    }

    public function test_daily_overview_discloses_limits_and_flags_updates_without_copying_error_text_into_cards(): void
    {
        config(['live_ops.limits.max_companies_in_report' => 1]);
        $this->makeCompany('First shop', ['agent_update_error' => 'private local path', 'pra_reporting_enabled' => false]);
        $this->makeCompany('Second shop');
        $this->makeCompany('Excluded', ['product_type' => 'erp']);
        $report = app(LiveOpsDiagnosticsService::class)->run('DAILY_OPS', []);
        $data = $report['data'];
        $this->assertSame(['eligible' => 2, 'shown' => 1, 'review' => 1], $data['fleet_scope']);
        $card = $data['owner_company_cards'][0];
        $this->assertStringNotContainsString('private local path', json_encode($card));
        $this->assertStringContainsString('Agent update error', $card['issues_line']);
        $this->assertSame('No jobs recorded', $card['printer']);
        $this->assertContains($data['overall']['status'], ['ATTENTION', 'CRITICAL']);
        $html = view('saas-admin.live-ops.daily-overview', compact('report'))->render();
        $this->assertStringContainsString('1 of 2', $html);
        $this->assertStringContainsString('Company limit reached', $html);
        $this->assertStringContainsString('Worker heartbeat', $html);
        $this->actingAsAdmin()->post(route('saas.admin.live-ops.diagnose'), ['operation' => 'DAILY_OPS'])
            ->assertOk()->assertSee('System snapshot')->assertSee('Open diagnostic')->assertSee('Slow requests by log date');
    }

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
        DB::statement('CREATE TABLE pos_day_close_reports (id INTEGER PRIMARY KEY, company_id INTEGER, report_date DATE, cash_variance DECIMAL(12,2), total_invoices INTEGER, total_amount DECIMAL(12,2))');
        DB::statement('CREATE TABLE pos_rider_settlements (id INTEGER PRIMARY KEY, company_id INTEGER, rider_id INTEGER, business_date DATE, panel VARCHAR(12), bill_count INTEGER, total_amount DECIMAL(12,2), allocation TEXT, outstanding_after DECIMAL(12,2), receipt_kind VARCHAR(20), branch_id INTEGER, scope_snapshot TEXT, created_at DATETIME)');
        DB::table('pos_day_close_reports')->insert(['id' => 1, 'cash_variance' => -25, 'company_id' => $a, 'report_date' => $day, 'total_invoices' => 8, 'total_amount' => 801.25]);
        foreach ([[$a, $day, 'pra'], [$b, $day, 'pra'], [$a, null, 'pra'], [$a, $day, 'fbr'], [$a, now()->subDay()->toDateString(), 'pra']] as [$id,$date,$panel]) {
            $allocation = collect(range(1, 50))->map(fn ($bill) => ['bill_id' => $bill, 'amount' => 1.8])->all();
            $scope = $date === $day && $panel === 'pra' ? json_encode([
                'version' => 1, 'captured_at' => $day.'T12:00:00+05:00', 'source' => 'rider',
                'panel' => 'pra', 'business_date' => $day, 'billing_scope' => 'pra',
                'selection_mode' => 'selected', 'open_bill_count' => 97, 'selected_bill_count' => 50,
                'date_from' => null, 'date_to' => null, 'reference_filtered' => false,
            ]) : null;
            DB::table('pos_rider_settlements')->insert(['company_id' => $id, 'rider_id' => 42, 'business_date' => $date, 'panel' => $panel, 'bill_count' => 3, 'total_amount' => 90, 'allocation' => json_encode($allocation), 'outstanding_after' => 47, 'receipt_kind' => 'rider', 'branch_id' => 7, 'scope_snapshot' => $scope, 'created_at' => $day.' 12:00:00']);
        }
        // A returned bill is not an immutable cash-receipt reversal event and
        // must not be presented as one by the diagnostic.
        $this->makeTxn($a, ['status' => 'returned', 'business_date' => $day]);
        $this->makeTxn($b);
        $report = $service->run('COMPANY_DIAGNOSTIC', $args);
        $row = $report['data']['sales_evidence'][0];
        $this->assertSame(0, $row['rows']);
        $this->assertEquals(8, $row['closed_bills']);
        $this->assertSame(1, $row['receipts']);
        $this->assertEquals(3, $row['bill_entries']);
        $this->assertEquals(3, $row['fully_settled_bills']);
        $this->assertSame(50, $row['allocation_entries']);
        $this->assertSame('Complete', $row['settlement_detail_status']);
        $this->assertNull($row['original_open_bills']);
        $this->assertNull($row['selected_bills']);
        $this->assertNull($row['current_dashboard_open_bills']);
        $this->assertSame(1, $row['undated_receipts']);
        $this->assertEquals(90, $row['received']);
        $this->assertSame('Complete', $row['receipt_detail_status']);
        $this->assertCount(1, $row['settlement_receipts']);
        $receipt = $row['settlement_receipts'][0];
        $this->assertSame(1, $receipt['receipt_id']);
        $this->assertSame('rider', $receipt['kind']);
        $this->assertSame(7, $receipt['branch_id']);
        $this->assertSame(50, $receipt['allocation_entries']);
        $this->assertSame(3, $receipt['fully_settled_bills']);
        $this->assertTrue($receipt['partial']);
        $this->assertEquals(47, $receipt['outstanding_after']);
        $this->assertSame('Unavailable', $receipt['reversal_evidence']);
        $this->assertSame('Complete', $receipt['scope_snapshot_status']);
        $this->assertSame(97, $receipt['scope_snapshot']['open_bill_count']);
        $this->assertSame(50, $receipt['scope_snapshot']['selected_bill_count']);
        $this->assertSame('Unavailable', $row['reversal_evidence_status']);
        $this->assertSame('No supported immutable POS receipt reversal event source is retained.', $row['reversal_evidence_reason']);
        $this->assertSame('Complete', $row['rider_balance_status']);
        $this->assertCount(1, $row['rider_balance_snapshots']);
        $balance = $row['rider_balance_snapshots'][0];
        $this->assertSame(42, $balance['rider_id']);
        $this->assertSame(1, $balance['receipt_id']);
        $this->assertSame($day.' 12:00:00', $balance['as_of']);
        $this->assertEquals(47, $balance['outstanding_after']);
        $this->assertSame('Whole rider khata after this receipt', $balance['scope']);
        $this->assertSame(1, $row['undated_rider_balance_events']);
        $this->assertSame('Unavailable', $row['branch_balance_status']);
        $this->assertSame('date_range', $report['data']['printer']['job_coverage']['mode']);
        $html = view('saas-admin.live-ops.sales-evidence', compact('report'))->render();
        $this->assertStringContainsString('Rs. 801.25', $html);
        $this->assertStringNotContainsString('Other shop', $html);
        $report = $service->run('DAILY_OPS', ['date_from' => $day, 'date_to' => $day]);
        $html = view('saas-admin.live-ops.sales-evidence', compact('report'))->render();
        $this->assertStringContainsString('Cash variance Rs. -25.00', $html);
        $this->assertStringContainsString('Rs. 90.00', $html);
        $this->assertStringContainsString('bills receiving cash / fully settled', $html);
        $this->assertStringContainsString('50 / 3 / Rs. 90.00', $html);
        $this->assertStringContainsString('1 PRA receipt(s), Rs. 90.00, have no business date', $html);
        $this->assertStringContainsString('Receipt drill-down · 1 retained receipt(s)', $html);
        $this->assertStringContainsString('#1 / '.$day.' 12:00:00', $html);
        $this->assertStringContainsString('Partial cash receipt', $html);
        $this->assertStringContainsString('Open at receipt / selected: 97 / 50', $html);
        $this->assertStringContainsString('Rs. 47.00 / Unavailable', $html);
        $this->assertStringContainsString('Rider balance snapshots · 1 retained rider(s)', $html);
        $this->assertStringContainsString('#42', $html);
        $this->assertStringContainsString('Branch balance: Unavailable', $html);
        $this->assertStringContainsString('INVOICE_DIAGNOSTIC', $html);
        $this->assertStringContainsString('Saved sales, no retained completed rows', $html);
        $this->assertStringContainsString('name="date_from" value="'.$day.'"', $html);
        DB::table('pos_day_close_reports')->insert(['id' => 2, 'company_id' => $a, 'report_date' => $day, 'total_invoices' => 8, 'total_amount' => 801.25]);
        $multiple = $service->run('COMPANY_DIAGNOSTIC', $args)['data']['sales_evidence'][0];
        $this->assertSame([], $multiple['closing']);
        $this->assertNull($multiple['closed_amount']);
        $this->assertSame('Multiple closes, review branches', $multiple['status']);

        $daily = $service->run('DAILY_OPS', ['date_from' => $day, 'date_to' => $day]);
        $plain = app(\App\Services\LiveOps\PlainDailyReport::class)->build($daily, []);
        $this->assertStringContainsString('Partial cash can cause this', implode(' ', $plain['en']['items']));
        $this->assertStringContainsString('جزوی رقم', implode(' ', $plain['ur']['items']));
        $this->assertStringContainsString('Partial cash se aisa ho sakta hai', implode(' ', $plain['roman']['items']));
        $this->assertStringContainsString('business date nahi hai', implode(' ', $plain['roman']['items']));
        $this->assertStringContainsString('paid at least one bill partially', implode(' ', $plain['en']['items']));
        $this->assertStringContainsString('نقد رسید واپس کرنے کی تاریخ دستیاب نہیں', implode(' ', $plain['ur']['items']));
        $this->assertStringContainsString('reversal history available nahi', implode(' ', $plain['roman']['items']));
        $this->assertStringContainsString('whole rider khata immediately after', implode(' ', $plain['en']['items']));
        $this->assertStringContainsString('موجودہ یا برانچ بیلنس نہیں', implode(' ', $plain['ur']['items']));
        $this->assertStringContainsString('dated snapshots mein shamil nahi', implode(' ', $plain['roman']['items']));
        $this->assertStringContainsString('branch ID poore rider khatay', implode(' ', $plain['roman']['items']));
        $this->assertStringContainsString('asal open aur selected bills', implode(' ', $plain['roman']['items']));
    }

    public function test_legacy_receipts_keep_the_totals_but_mark_allocation_history_unavailable(): void
    {
        $company = $this->makeCompany('Legacy settlement shop');
        $day = now()->toDateString();
        DB::statement('CREATE TABLE pos_rider_settlements (company_id INTEGER, business_date DATE, panel VARCHAR(12), bill_count INTEGER, total_amount DECIMAL(12,2))');
        DB::table('pos_rider_settlements')->insert([
            'company_id' => $company,
            'business_date' => $day,
            'panel' => 'pra',
            'bill_count' => 4,
            'total_amount' => 125,
        ]);

        $report = app(LiveOpsDiagnosticsService::class)->run('COMPANY_DIAGNOSTIC', [
            'company_id' => $company,
            'date_from' => $day,
            'date_to' => $day,
        ]);
        $row = $report['data']['sales_evidence'][0];
        $this->assertSame(1, $row['receipts']);
        $this->assertEquals(4, $row['fully_settled_bills']);
        $this->assertEquals(125, $row['received']);
        $this->assertNull($row['allocation_entries']);
        $this->assertSame('Unavailable', $row['settlement_detail_status']);
        $this->assertSame('Unavailable', $row['receipt_detail_status']);
        $this->assertSame([], $row['settlement_receipts']);
        $this->assertSame('Receipt identifiers or timestamps are not retained in this schema.', $row['receipt_detail_reason']);
        $this->assertSame('Unavailable', $row['rider_balance_status']);
        $this->assertSame([], $row['rider_balance_snapshots']);
        $this->assertSame('Rider after-balance source is unavailable.', $row['rider_balance_reason']);
        $this->assertNull($row['undated_rider_balance_events']);
        $this->assertSame('Unavailable', $row['branch_balance_status']);

        $html = view('saas-admin.live-ops.sales-evidence', compact('report'))->render();
        $this->assertStringContainsString('Allocation detail: Unavailable', $html);
        $this->assertStringContainsString('Receipt identifiers or timestamps are not retained in this schema.', $html);
        $this->assertStringContainsString('1 / — / 4 / Rs. 125.00', $html);
    }

    public function test_allocation_summary_and_receipt_details_share_validation_across_dates_and_shops(): void
    {
        $company = $this->makeCompany('Allocation under review');
        $other = $this->makeCompany('Independent shop');
        $day = now()->toDateString();
        $previous = now()->subDay()->toDateString();
        DB::statement('CREATE TABLE pos_rider_settlements (id INTEGER PRIMARY KEY, company_id INTEGER, business_date DATE, panel VARCHAR(12), bill_count INTEGER, total_amount DECIMAL(12,2), allocation TEXT, created_at DATETIME)');
        $entry = ['bill_id' => 42, 'amount' => 10];
        $store = static function ($id, $date, $value): void {
            DB::table('pos_rider_settlements')->insert([
                'company_id' => $id, 'business_date' => $date, 'panel' => 'pra', 'bill_count' => 1,
                'total_amount' => 10, 'allocation' => $value, 'created_at' => $date.' 12:00:00',
            ]);
        };
        // One bill may appear on separate partial receipts. A duplicate
        // within one receipt does not establish two paid entries.
        $store($company, $day, json_encode([$entry, $entry]));
        $store($company, $day, json_encode([$entry, ['bill_id' => 43]]));
        $store($company, $day, json_encode((object) [0 => $entry]));
        $store($company, $day, json_encode([['bill_id' => 42, 'amount' => '0.00']]));
        $store($company, $previous, json_encode([$entry + ['note' => str_repeat('x', 65536)]]));
        $store($other, $day, json_encode([$entry]));
        $store($other, $day, json_encode([['bill_id' => '42', 'amount' => '10.00']]));

        $service = app(LiveOpsDiagnosticsService::class);
        $dates = ['date_from' => $previous, 'date_to' => $day];
        [$oversize, $invalid] = $service->run('COMPANY_DIAGNOSTIC', $dates + ['company_id' => $company])['data']['sales_evidence'];
        $this->assertSame('Unavailable or over size limit', $oversize['settlement_detail_status']);
        $this->assertNull($oversize['allocation_entries']);
        $this->assertSame($oversize['settlement_detail_status'], $oversize['settlement_receipts'][0]['allocation_status']);
        $this->assertSame('Invalid allocation history', $invalid['settlement_detail_status']);
        $this->assertNull($invalid['allocation_entries']);
        $this->assertSame(4, $invalid['receipts']);
        $this->assertEquals(40, $invalid['received']);
        $this->assertSame(array_fill(0, 4, 'Invalid allocation history'), array_column($invalid['settlement_receipts'], 'allocation_status'));
        [, $valid] = $service->run('COMPANY_DIAGNOSTIC', $dates + ['company_id' => $other])['data']['sales_evidence'];
        $this->assertSame('Complete', $valid['settlement_detail_status']);
        $this->assertSame(2, $valid['allocation_entries']);
        $this->assertSame([1, 1], array_column($valid['settlement_receipts'], 'allocation_entries'));

        $report = ['scope' => $dates, 'timestamp' => $day.'T13:00:00+05:00', 'data' => [
            'fleet_scope' => ['eligible' => 2],
            'owner_company_cards' => [
                ['name' => 'Allocation under review', 'sales_evidence' => [$oversize, $invalid]],
                ['name' => 'Independent shop', 'sales_evidence' => [$valid]],
            ],
        ]];
        $summary = app(\App\Services\LiveOps\PlainDailyReport::class)->build($report, []);
        $this->assertStringContainsString('unavailable for 2 shop/date rows', implode(' ', $summary['en']['items']));
        $this->assertStringContainsString('2 دکان/تاریخ', implode(' ', $summary['ur']['items']));
        $this->assertStringContainsString('2 shop/tareekh rows', implode(' ', $summary['roman']['items']));
        $this->assertStringNotContainsString('Independent shop', json_encode($summary));
    }

    public function test_receipt_drill_down_is_bounded_and_tenant_date_panel_scoped(): void
    {
        $company = $this->makeCompany('Bounded receipt shop');
        $other = $this->makeCompany('Other receipt shop');
        $day = now()->toDateString();
        DB::statement('CREATE TABLE pos_rider_settlements (id INTEGER PRIMARY KEY, company_id INTEGER, rider_id INTEGER, branch_id INTEGER, business_date DATE, panel VARCHAR(12), bill_count INTEGER, total_amount DECIMAL(12,2), allocation TEXT, outstanding_after DECIMAL(12,2), created_at DATETIME)');
        $rows = [];
        foreach (range(1, 201) as $id) {
            $rows[] = [
                'id' => $id,
                'company_id' => $company,
                'rider_id' => $id,
                'branch_id' => 1,
                'business_date' => $day,
                'panel' => 'pra',
                'bill_count' => 1,
                'total_amount' => 10,
                'allocation' => json_encode([['bill_id' => $id, 'amount' => 10]]),
                'outstanding_after' => 500 - $id,
                'created_at' => $day.' 12:'.str_pad((string) ($id % 60), 2, '0', STR_PAD_LEFT).':00',
            ];
        }
        $rows[] = ['id' => 500, 'company_id' => $other, 'rider_id' => 9500, 'branch_id' => 9, 'business_date' => $day, 'panel' => 'pra', 'bill_count' => 99, 'total_amount' => 999, 'allocation' => '[]', 'outstanding_after' => 99, 'created_at' => $day.' 23:59:00'];
        $rows[] = ['id' => 501, 'company_id' => $company, 'rider_id' => 9501, 'branch_id' => 9, 'business_date' => $day, 'panel' => 'fbr', 'bill_count' => 88, 'total_amount' => 888, 'allocation' => '[]', 'outstanding_after' => 88, 'created_at' => $day.' 23:58:00'];
        $rows[] = ['id' => 502, 'company_id' => $company, 'rider_id' => 9502, 'branch_id' => 9, 'business_date' => now()->subDay()->toDateString(), 'panel' => 'pra', 'bill_count' => 77, 'total_amount' => 777, 'allocation' => '[]', 'outstanding_after' => 77, 'created_at' => $day.' 23:57:00'];
        $rows[] = ['id' => 503, 'company_id' => $company, 'rider_id' => 9503, 'branch_id' => 9, 'business_date' => null, 'panel' => 'pra', 'bill_count' => 1, 'total_amount' => 9, 'allocation' => '[]', 'outstanding_after' => 9, 'created_at' => $day.' 23:56:00'];
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('pos_rider_settlements')->insert($chunk);
        }

        $report = app(LiveOpsDiagnosticsService::class)->run('COMPANY_DIAGNOSTIC', [
            'company_id' => $company,
            'date_from' => $day,
            'date_to' => $day,
        ]);
        $row = $report['data']['sales_evidence'][0];
        $this->assertSame(201, $row['receipts']);
        $this->assertSame('Limited', $row['receipt_detail_status']);
        $this->assertSame('Only the newest 200 receipts in the selected scope are shown.', $row['receipt_detail_reason']);
        $this->assertCount(200, $row['settlement_receipts']);
        $this->assertNotContains(500, array_column($row['settlement_receipts'], 'receipt_id'));
        $this->assertNotContains(501, array_column($row['settlement_receipts'], 'receipt_id'));
        $this->assertNotContains(502, array_column($row['settlement_receipts'], 'receipt_id'));
        $this->assertSame('Limited', $row['rider_balance_status']);
        $this->assertCount(200, $row['rider_balance_snapshots']);
        $this->assertNotContains(9500, array_column($row['rider_balance_snapshots'], 'rider_id'));
        $this->assertNotContains(9501, array_column($row['rider_balance_snapshots'], 'rider_id'));
        $this->assertNotContains(9502, array_column($row['rider_balance_snapshots'], 'rider_id'));
        $this->assertNotContains(9503, array_column($row['rider_balance_snapshots'], 'rider_id'));
        $this->assertSame(1, $row['undated_rider_balance_events']);
        $this->assertSame('Unavailable', $row['branch_balance_status']);
    }
}
