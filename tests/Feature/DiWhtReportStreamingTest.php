<?php

namespace Tests\Feature;

use App\Http\Controllers\WhtReportController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class DiWhtReportStreamingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('status');
            $table->date('invoice_date');
            $table->string('buyer_name')->nullable();
            $table->string('buyer_ntn')->nullable();
            $table->string('buyer_cnic')->nullable();
            $table->string('fiscal_submission_environment')->nullable();
            $table->string('source')->nullable();
            $table->string('submission_mode')->nullable();
            $table->decimal('total_value_excluding_st', 12, 2)->default(100);
            $table->decimal('total_amount', 12, 2)->default(117);
            $table->decimal('total_sales_tax', 12, 2)->default(17);
            $table->decimal('wht_rate', 8, 2)->default(2);
            $table->decimal('wht_amount', 12, 2)->default(2);
            $table->decimal('net_receivable', 12, 2)->default(115);
        });
        app()->instance('currentCompanyId', 1);
    }

    private function invoice(array $overrides = []): array
    {
        return array_replace([
            'company_id' => 1, 'status' => 'locked', 'invoice_date' => '2025-01-01',
            'buyer_name' => 'Party', 'buyer_ntn' => '0012345', 'buyer_cnic' => null,
            'fiscal_submission_environment' => 'production', 'source' => null, 'submission_mode' => null,
            'wht_rate' => 2,
        ], $overrides);
    }

    private function csvRows(StreamedResponse $response): array
    {
        ob_start();
        try {
            $response->sendContent();
            $csv = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $file = fopen('php://temp', 'w+');
        fwrite($file, $csv);
        rewind($file);
        $rows = [];
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($file);

        return $rows;
    }

    public function test_wht_partywise_stream_keeps_full_range_scope_headers_and_order(): void
    {
        $controller = new WhtReportController();
        foreach (array_chunk(range(1, 501), 50) as $batch) {
            DB::table('invoices')->insert(array_map(fn ($n) => $this->invoice([
                'buyer_name' => null, 'buyer_ntn' => str_pad((string) $n, 7, '0', STR_PAD_LEFT),
            ]), $batch));
        }
        DB::table('invoices')->insert([
            $this->invoice(['buyer_name' => '  =Party', 'buyer_ntn' => "\t@NTN", 'buyer_cnic' => '＋CNIC', 'invoice_date' => '2026-07-01']),
            $this->invoice(['buyer_name' => '  =Party', 'buyer_ntn' => "\t@NTN", 'buyer_cnic' => '＋CNIC']),
            $this->invoice(['buyer_name' => '  =Party', 'buyer_ntn' => "\t@NTN", 'buyer_cnic' => '＋CNIC']),
            $this->invoice(['buyer_name' => 'Archived import', 'fiscal_submission_environment' => null, 'source' => 'archive_import', 'submission_mode' => 'manual']),
            $this->invoice(['buyer_name' => 'Other company', 'company_id' => 2]),
            $this->invoice(['buyer_name' => 'Sandbox', 'fiscal_submission_environment' => 'sandbox']),
            $this->invoice(['buyer_name' => 'Demo', 'fiscal_submission_environment' => 'demo']),
            $this->invoice(['buyer_name' => 'Draft', 'status' => 'draft']),
            $this->invoice(['buyer_name' => 'No WHT', 'wht_rate' => 0]),
            $this->invoice(['buyer_name' => 'Outside Date', 'invoice_date' => '2026-07-02']),
        ]);

        $response = $controller->downloadWht(Request::create('/reports/wht/download', 'GET', [
            'from_date' => '2025-01-01', 'to_date' => '2026-07-01', 'view' => 'partywise',
        ]));
        $this->assertInstanceOf(StreamedResponse::class, $response);
        DB::table('invoices')->insert($this->invoice(['buyer_name' => 'Late insertion']));
        $rows = $this->csvRows($response);
        $header = array_shift($rows);

        $this->assertSame(['Party Name', 'NTN', 'CNIC', 'Date', 'Invoice Count', 'Total Value (Excl ST)', 'Sales Tax', 'WHT Rate %', 'WHT Amount', 'Net Receivable'], $header);
        $this->assertCount(504, $rows);
        $this->assertSame('0000001', $rows[0][1]);
        $this->assertSame('0000501', $rows[500][1]);
        $this->assertSame(["'  =Party", "'\t@NTN", "'＋CNIC", '2026-07-01', '1', '100.00', '17.00', '2.00', '2.00', '115.00'], $rows[501]);
        $this->assertSame(['2025-01-01', '2', '200.00', '34.00'], array_slice($rows[502], 3, 4));
        $this->assertSame('Archived import', $rows[503][0]);

        $screen = $controller->index(Request::create('/reports/wht', 'GET', [
            'from_date' => '2025-01-01', 'to_date' => '2026-07-01', 'party' => 'Archived',
        ]))->getData();
        $this->assertSame(1, (int) $screen['totals']['invoice_count']);
        $this->assertSame(2.0, (float) $screen['totals']['total_wht']);

        $whole = $this->csvRows($controller->downloadWht(Request::create('/reports/wht/download', 'GET', [
            'from_date' => '2025-01-01', 'to_date' => '2026-07-01', 'party' => '=Party',
        ])));
        $this->assertSame(['Party Name', 'NTN', 'CNIC', 'Invoice Count', 'Total Value (Excl ST)', 'Sales Tax', 'WHT Rate %', 'WHT Amount', 'Net Receivable'], $whole[0]);
        $this->assertCount(2, $whole);
        $this->assertSame(["'  =Party", "'\t@NTN", "'＋CNIC", '3', '300.00', '51.00', '2.00', '6.00', '345.00'], $whole[1]);
    }

    public function test_print_parts_keep_exact_di_group_scope_and_continuation(): void
    {
        foreach (array_chunk(range(1, 202), 50) as $batch) {
            DB::table('invoices')->insert(array_map(fn ($n) => $this->invoice(['buyer_name' => 'Print-'.$n]), $batch));
        }
        DB::table('invoices')->insert([
            $this->invoice(['buyer_name' => 'Sandbox', 'fiscal_submission_environment' => 'sandbox']),
            $this->invoice(['buyer_name' => 'Other company', 'company_id' => 2]),
            $this->invoice(['buyer_name' => 'Draft', 'status' => 'draft']),
        ]);
        $actor = new \App\Models\User();
        $actor->forceFill(['id' => 7, 'company_id' => 1, 'role' => 'user', 'is_active' => true]);
        $request = Request::create('/reports/wht/pdf', 'GET', ['parts' => 1]);
        $request->setUserResolver(fn () => $actor);
        $controller = new WhtReportController();
        $source = new \ReflectionMethod($controller, 'getWhtQuery');
        $groupQuery = new \ReflectionMethod($controller, 'whtResultQuery');
        $part = new \ReflectionMethod($controller, 'diPrintPart');
        $scope = $source->invoke($controller, 1, '2025-01-01', '2026-07-01', null, 'production');
        $filters = ['from_date' => '2025-01-01', 'to_date' => '2026-07-01', 'status' => 'production', 'period' => 'daily', 'view' => 'partywise'];
        $group = fn ($q) => $groupQuery->invoke($controller, $q, 'daily');
        [$page, $info, $aggregate] = $part->invoke($controller, $request, $scope, $group, 'reports.wht.pdf', $filters);
        $this->assertCount(200, $page);
        $this->assertSame(202, $info['total']);
        $this->assertSame(404.0, (float) $aggregate->sum('wht_amount'));

        DB::table('invoices')->insert($this->invoice(['buyer_name' => 'Late invoice']));
        $followup = Request::create($info['next'], 'GET');
        $followup->setUserResolver(fn () => $actor);
        [$records, $last, $old] = $part->invoke($controller, $followup, $scope, $group, 'reports.wht.pdf', $filters);
        $this->assertSame(['Print-201', 'Print-202'], $records->pluck('buyer_name')->all());
        $this->assertSame(404.0, (float) $old->sum('wht_amount'));
        $this->assertNull($last['next']);

        $another = $actor->replicate();
        $another->id = 8;
        $followup->setUserResolver(fn () => $another);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $part->invoke($controller, $followup, $scope, $group, 'reports.wht.pdf', $filters);
    }

    public function test_annual_whole_and_partywise_streams_preserve_calendar_order_and_draft_isolation(): void
    {
        DB::table('invoices')->insert([
            $this->invoice(['buyer_name' => 'Z Party', 'invoice_date' => '2026-12-01']),
            $this->invoice(['buyer_name' => "A \"Party\", Inc.", 'invoice_date' => '2026-01-01', 'wht_rate' => 0]),
            $this->invoice(['buyer_name' => 'Archived import', 'invoice_date' => '2026-01-02', 'fiscal_submission_environment' => null, 'source' => 'archive_import']),
            $this->invoice(['buyer_name' => 'Separate Draft', 'status' => 'draft', 'invoice_date' => '2026-01-03']),
            $this->invoice(['buyer_name' => 'Sandbox', 'invoice_date' => '2026-01-04', 'fiscal_submission_environment' => 'sandbox']),
            $this->invoice(['buyer_name' => 'Older Year', 'invoice_date' => '2025-12-31']),
            $this->invoice(['buyer_name' => 'Other company', 'invoice_date' => '2026-01-03', 'company_id' => 2]),
        ]);
        $controller = new WhtReportController();
        $whole = $this->csvRows($controller->downloadTaxSummary(Request::create('/reports/tax-summary/download', 'GET', ['year' => '2026'])));
        $this->assertSame([
            ['Month', 'Invoice Count', 'Total Billed', 'Sales Tax Collected', 'WHT Collected', 'Net Amount'],
            ['2026-01', '2', '234.00', '34.00', '4.00', '230.00'],
            ['2026-12', '1', '117.00', '17.00', '2.00', '115.00'],
        ], $whole);

        $party = $this->csvRows($controller->downloadTaxSummary(Request::create('/reports/tax-summary/download', 'GET', ['year' => '2026', 'view' => 'partywise'])));
        $this->assertSame(['Party Name', 'Month', 'Invoice Count', 'Total Billed', 'Sales Tax Collected', 'WHT Collected', 'Net Amount'], $party[0]);
        $this->assertSame(["A \"Party\", Inc.", 'Archived import', 'Z Party'], array_column(array_slice($party, 1), 0));
        $draft = $this->csvRows($controller->downloadTaxSummary(Request::create('/reports/tax-summary/download', 'GET', ['year' => '2026', 'status' => 'draft', 'view' => 'partywise'])));
        $this->assertSame(['Separate Draft'], array_column(array_slice($draft, 1), 0));
    }
}
