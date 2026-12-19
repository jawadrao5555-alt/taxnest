<?php

namespace Tests\Feature;

use App\Http\Controllers\FbrPosController;
use App\Http\Controllers\PosController;
use App\Models\User;
use App\Services\PosFeatureService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * TAX REPORT CREDIT-NOTE FILTER + NETTING LOCK (Task 695).
 *
 * Return rows are stored POSITIVE with transaction_type='return' and
 * status='completed' — before Task 695 the tax report summed them as sales,
 * OVERSTATING the monthly tax figures the owner files. Locked here:
 *   - All-bills view: summary figures are SIGNED (returns subtract), invoice
 *     count = sale bills only, credit-note count/refunded amount shown
 *     alongside (nothing hidden).
 *   - bill_type=sales excludes returns; bill_type=returns lists only credit
 *     notes with POSITIVE (refunded) figures.
 *   - Item-level path (tax-rate filter) nets returns through their return
 *     transaction join.
 *   - CSV export honors the filter and uses the same signed math.
 *   - FBR POS tax report mirrors all of the above (monthly totals + rate-wise
 *     breakdown netted, credit-note line, bill-type filter).
 *
 * Pattern: sqlite :memory: + minimal Schema::create in setUp (schema mirrors
 * PosDashboardReturnNettingTest; numbers mirror the canonical netting day).
 *
 * Run:
 *   env -u DATABASE_URL -u DB_CONNECTION -u PGHOST -u PGPORT -u PGUSER \
 *     -u PGPASSWORD -u PGDATABASE APP_ENV=testing DB_CONNECTION=sqlite \
 *     DB_DATABASE=':memory:' php vendor/bin/phpunit tests/Feature/PosTaxReportCreditNoteNettingTest.php
 */
class PosTaxReportCreditNoteNettingTest extends TestCase
{
    private int $companyId;
    private User $posAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        PosFeatureService::flushGateCaches();
        Schema::dropAllTables();
        User::flushScopeColumnCache();
        $this->buildSchema();
        $this->companyId = $this->makeCompany();
        $this->posAdmin = $this->makePosUser($this->companyId);
        $this->seedNettingDay($this->companyId);
        $this->seedFbrNettingMonth($this->companyId);

        Auth::guard('pos')->setUser($this->posAdmin);
        app()->instance('currentCompanyId', $this->companyId);
    }

    protected function tearDown(): void
    {
        Auth::guard('pos')->logout();
        PosFeatureService::flushGateCaches();
        parent::tearDown();
    }

    private function buildSchema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->nullable();
            $table->string('status')->nullable();
            $table->boolean('is_internal_account')->default(false);
            $table->boolean('pra_reporting_enabled')->default(false);
            $table->boolean('fbr_pos_enabled')->default(false);
            $table->boolean('pos_setup_completed')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('role')->nullable();
            $table->string('pos_role')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('pos_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('terminal_id')->nullable();
            $table->string('invoice_number');
            $table->string('transaction_type')->nullable()->default('sale');
            $table->unsignedBigInteger('parent_transaction_id')->nullable();
            $table->string('status');
            $table->string('invoice_mode')->nullable();
            $table->string('pra_status')->nullable();
            $table->string('pra_invoice_number')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('customer_name')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('exempt_amount', 12, 2)->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('payment_method')->nullable();
            $table->boolean('tax_inclusive')->default(false);
            $table->timestamps();
        });

        Schema::create('pos_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id');
            $table->string('item_name');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->boolean('is_tax_exempt')->default(false);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('pos_terminals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('terminal_name')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_tax_rules', function (Blueprint $table) {
            $table->id();
            $table->string('payment_method')->nullable();
            $table->decimal('tax_rate', 8, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('fbr_pos_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('invoice_number');
            $table->string('transaction_type')->nullable()->default('sale');
            $table->unsignedBigInteger('parent_transaction_id')->nullable();
            $table->string('status')->nullable();
            $table->string('fbr_status')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('fbr_service_charge', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('fbr_invoice_number')->nullable();
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('loyalty_redemption_amount', 12, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('fbr_pos_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id')->index();
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('subtotal', 12, 2);
            $table->decimal('tax_amount', 12, 2);
            $table->boolean('is_tax_exempt')->default(false);
            $table->decimal('deal_unit_price', 12, 2)->nullable();
        });
    }

    private function makeCompany(): int
    {
        return (int) DB::table('companies')->insertGetId([
            'name' => 'Tax Report Netting Co',
            'product_type' => 'pos',
            'status' => 'active',
            // internal account → planAllows() short-circuits, CSV planGate passes
            'is_internal_account' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function makePosUser(int $companyId): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'POS Admin',
            'email' => 'admin' . $companyId . '@taxnest.test',
            'company_id' => $companyId,
            'role' => 'user',
            'pos_role' => 'pos_admin',
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::find($id);
    }

    private function makeTxn(int $companyId, string $number, array $attrs = [], array $items = []): int
    {
        $id = (int) DB::table('pos_transactions')->insertGetId(array_merge([
            'company_id' => $companyId,
            'invoice_number' => $number,
            'transaction_type' => 'sale',
            'status' => 'completed',
            'invoice_mode' => 'pra',
            'pra_status' => 'submitted',
            'pra_invoice_number' => 'PRA-' . $number,
            'subtotal' => 0, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0,
            'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));

        foreach ($items as $item) {
            DB::table('pos_transaction_items')->insert(array_merge([
                'transaction_id' => $id,
                'quantity' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ], $item));
        }

        return $id;
    }

    /**
     * Canonical netting day (same numbers as PosDashboardReturnNettingTest):
     *   Sale A — 1000 sub, 100 disc, 170 tax, 1070 total (Burger, 17%).
     *   Sale B — 500 sub, 85 tax, 585 total (Chai, 17%).
     *   Return R — POSITIVE 200 sub, 20 disc share, 34 tax, 214 refund.
     * Netted: sales 1441, tax 221, taxable 1220, invoices 2.
     */
    private function seedNettingDay(int $companyId): void
    {
        $saleA = $this->makeTxn($companyId, 'P-0001', [
            'subtotal' => 1000, 'discount_amount' => 100, 'tax_rate' => 17,
            'tax_amount' => 170, 'total_amount' => 1070,
        ], [
            ['item_name' => 'Burger', 'quantity' => 4, 'subtotal' => 1000,
             'tax_rate' => 17, 'tax_amount' => 170],
        ]);
        $this->makeTxn($companyId, 'P-0002', [
            'subtotal' => 500, 'tax_rate' => 17, 'tax_amount' => 85,
            'total_amount' => 585, 'payment_method' => 'debit_card',
        ], [
            ['item_name' => 'Chai', 'quantity' => 5, 'subtotal' => 500,
             'tax_rate' => 17, 'tax_amount' => 85],
        ]);
        $this->makeTxn($companyId, 'RET-0001', [
            'transaction_type' => 'return',
            'parent_transaction_id' => $saleA,
            'subtotal' => 200, 'discount_amount' => 20, 'tax_rate' => 17,
            'tax_amount' => 34, 'total_amount' => 214,
        ], [
            ['item_name' => 'Burger', 'quantity' => 2, 'subtotal' => 200,
             'tax_rate' => 17, 'tax_amount' => 34],
        ]);
    }

    /** FBR mirror month: sale 1000/170, sale 500/85, return 200/34 (positive). */
    private function seedFbrNettingMonth(int $companyId): void
    {
        $row = fn (string $num, array $attrs) => array_merge([
            'company_id' => $companyId,
            'invoice_number' => $num,
            'transaction_type' => 'sale',
            'status' => 'completed',
            'fbr_status' => 'submitted',
            'tax_rate' => 18,
            'fbr_service_charge' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs);

        DB::table('fbr_pos_transactions')->insert([
            $row('F-0001', ['subtotal' => 1000, 'tax_amount' => 170, 'fbr_service_charge' => 1, 'total_amount' => 1171]),
            $row('F-0002', ['subtotal' => 500, 'tax_amount' => 85, 'fbr_service_charge' => 1, 'total_amount' => 586]),
            $row('FRET-0001', ['transaction_type' => 'return', 'subtotal' => 200, 'tax_amount' => 34, 'total_amount' => 234]),
        ]);
    }

    private function praTaxReport(array $query = []): array
    {
        $view = (new PosController())->taxReports(Request::create('/pos/tax-reports', 'GET', $query));

        return $view->getData();
    }

    // ── 1. PRA all-bills view: signed summary + credit-note line ────────────

    public function test_pra_summary_nets_returns_and_exposes_credit_note_stats(): void
    {
        $data = $this->praTaxReport();
        $summary = $data['summary'];

        $this->assertSame(2, (int) $summary->total_invoices, 'credit note must not count as a bill');
        $this->assertSame(1441.0, (float) $summary->total_sales, '1070 + 585 − 214 refund');
        $this->assertSame(221.0, (float) $summary->total_tax, '170 + 85 − 34 return tax');
        $this->assertSame(1220.0, (float) $summary->total_taxable, '900 + 500 − 180');
        $this->assertSame(80.0, (float) $summary->total_discount, '100 − 20 return share');
        $this->assertSame(1, (int) $summary->return_count);
        $this->assertSame(214.0, (float) $summary->return_amount);
        $this->assertSame(34.0, (float) $summary->return_tax);
        $this->assertSame(3, $data['transactions']->total(), 'list still shows every bill incl. the credit note');
    }

    // ── 2. bill_type filter: sales-only / credit-notes-only ─────────────────

    public function test_bill_type_sales_excludes_credit_notes(): void
    {
        $data = $this->praTaxReport(['bill_type' => 'sales']);
        $summary = $data['summary'];

        $this->assertSame(2, $data['transactions']->total());
        $this->assertSame(1655.0, (float) $summary->total_sales, '1070 + 585, no netting needed');
        $this->assertSame(255.0, (float) $summary->total_tax);
        $this->assertSame(0, (int) $summary->return_count);
    }

    public function test_bill_type_returns_lists_only_credit_notes_with_positive_refund_figures(): void
    {
        $data = $this->praTaxReport(['bill_type' => 'returns']);
        $summary = $data['summary'];

        $this->assertSame(1, $data['transactions']->total());
        $this->assertSame('RET-0001', $data['transactions']->first()->invoice_number);
        $this->assertSame(1, (int) $summary->total_invoices);
        $this->assertSame(214.0, (float) $summary->total_sales, 'refunded figures stay POSITIVE');
        $this->assertSame(34.0, (float) $summary->total_tax);
        $this->assertSame(1, (int) $summary->return_count);
        $this->assertSame('returns', $data['billTypeFilter']);
    }

    // ── 3. item-level path (tax-rate filter) nets through the return join ───

    public function test_tax_rate_filter_summary_nets_return_items(): void
    {
        $data = $this->praTaxReport(['tax_rate' => '17']);
        $summary = $data['summary'];

        $this->assertSame(2, (int) $summary->total_invoices, 'sale bills only');
        $this->assertSame(1300.0, (float) $summary->total_sales, '1000 + 500 − 200 return items');
        $this->assertSame(221.0, (float) $summary->total_tax, '170 + 85 − 34');
        $this->assertSame(1, (int) $summary->return_count);
        $this->assertSame(234.0, (float) $summary->return_amount, '200 base + 34 tax refunded');
    }

    public function test_tax_rate_filter_with_returns_only_stays_positive(): void
    {
        $data = $this->praTaxReport(['tax_rate' => '17', 'bill_type' => 'returns']);
        $summary = $data['summary'];

        $this->assertSame(1, (int) $summary->total_invoices);
        $this->assertSame(200.0, (float) $summary->total_sales);
        $this->assertSame(34.0, (float) $summary->total_tax);
    }

    // ── 4. CSV export: same filter + signed math as the screen ──────────────

    private function csvExport(array $query = []): string
    {
        $response = (new PosController())->exportTaxReportCsv(
            Request::create('/pos/tax-reports/csv', 'GET', $query)
        );
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    public function test_zero_rate_is_not_all_taxes_and_unknown_stays_unknown(): void
    {
        $amount = ['subtotal' => 10.25, 'total_amount' => 10.25];
        foreach ([['ZERO', 0, false], ['UNKNOWN', null, false], ['EXEMPT', 0, true]] as [$invoice, $rate, $exempt]) {
            $this->makeTxn($this->companyId, $invoice, $amount + ['tax_rate' => $rate], [
                ['item_name' => $invoice, 'subtotal' => 10.25, 'tax_rate' => $rate, 'tax_amount' => 0, 'is_tax_exempt' => $exempt],
            ]);
        }
        $data = $this->praTaxReport(['tax_rate' => '0']);
        $this->assertSame('0', $data['taxRateFilter']);
        $this->assertSame(1, (int) $data['summary']->total_invoices);
        $this->assertSame(10.25, (float) $data['summary']->total_sales);
        $this->assertContains(0.0, $data['availableRates']);
        $this->assertSame(['ZERO'], $data['transactions']->getCollection()->pluck('invoice_number')->all());
        $filtered = $this->csvExport(['tax_rate' => '0']);
        $this->assertStringContainsString('PRA-ZERO', $filtered);
        $this->assertStringNotContainsString('PRA-UNKNOWN', $filtered);
        $this->assertStringNotContainsString('PRA-EXEMPT', $filtered);
        $this->assertStringContainsString(',Unknown,', $this->csvExport());
        $this->assertPdfSummaryMatchesScreen(['tax_rate' => '0'], ['total_invoices', 'total_sales', 'total_tax']);
        $summaryCsv = $this->csvExport(['tax_rate' => '0', 'summary' => '1']);
        $this->assertStringContainsString('"Selected Item Total (PKR)",10.25', $summaryCsv);
        $this->assertStringNotContainsString('PRA-ZERO', $summaryCsv);
    }

    public function test_summary_csv_includes_full_range_but_not_other_tenants_or_filtered_rows(): void
    {
        $old = now()->subDays(550)->toDateString();
        $bill = [
            'company_id' => $this->companyId, 'invoice_number' => 'SUMMARY', 'status' => 'completed',
            'transaction_type' => 'sale', 'invoice_mode' => 'pra', 'pra_status' => 'submitted',
            'created_at' => $old.' 00:00:00', 'updated_at' => now(), 'payment_method' => 'cash',
            'subtotal' => 10, 'tax_amount' => 2, 'total_amount' => 12,
        ];
        foreach (array_chunk(range(1, 1200), 50) as $numbers) {
            DB::table('pos_transactions')->insert(array_map(
                fn ($number) => array_replace($bill, ['invoice_number' => 'SUMMARY-'.$number]), $numbers
            ));
        }
        DB::table('pos_transactions')->insert([
            array_replace($bill, ['invoice_number' => 'OTHER-TENANT', 'company_id' => $this->companyId + 1]),
            array_replace($bill, ['invoice_number' => 'OTHER-TENDER', 'payment_method' => 'qr_payment']),
            array_replace($bill, ['invoice_number' => 'OUTSIDE-DATE', 'created_at' => now()->subDays(551)]),
        ]);
        $q = ['date_from' => $old, 'date_to' => $old, 'payment_method' => 'cash'];
        $page = $this->praTaxReport($q + ['page' => '2']);
        $this->assertSame(1200, (int) $page['summary']->total_invoices);
        $this->assertSame(14400.0, (float) $page['summary']->total_sales);
        $csv = $this->csvExport($q + ['summary' => '1', 'page' => '2']);
        $this->assertStringContainsString('"Total Invoices",1200', $csv);
        $this->assertStringContainsString('"Total Sales Amount (PKR)",14400.00', $csv);
        $this->assertStringContainsString('"Total Tax Amount (PKR)",2400.00', $csv);
        $this->assertStringNotContainsString('SUMMARY-1', $csv);
    }

    public function test_full_rate_detail_pages_scoped_old_mixed_bills_with_signed_totals_and_safe_text(): void
    {
        $old = now()->subDays(600)->toDateString();
        $item = ['item_name' => '0% line', 'subtotal' => 10, 'tax_rate' => 0, 'tax_amount' => 0];
        $otherItem = ['item_name' => '17% line', 'subtotal' => 100, 'tax_rate' => 17, 'tax_amount' => 17];
        $bill = ['subtotal' => 110, 'tax_rate' => 17, 'tax_amount' => 17, 'total_amount' => 127,
            'created_at' => $old.' 12:00:00', 'customer_name' => '  =SUM(A1:A3)'];
        for ($i = 1; $i <= 503; $i++) {
            $this->makeTxn($this->companyId, 'CSV-'.$i, $bill, [$item, $otherItem]);
        }
        $this->makeTxn($this->companyId, 'CSV-CREDIT', $bill + ['transaction_type' => 'return'], [$item, $otherItem]);
        $this->makeTxn($this->companyId + 1, 'OUTSIDE-COMPANY', $bill, [$item]);
        $this->makeTxn($this->companyId, 'OUTSIDE-RATE', $bill, [$otherItem]);

        $csv = $this->csvExport(['tax_rate' => '0', 'date_from' => $old, 'date_to' => $old]);
        $this->assertSame(503, preg_match_all('/^CSV-\d+,/m', $csv));
        $this->assertStringContainsString('CSV-CREDIT,PRA-CSV-CREDIT,', $csv);
        $this->assertStringContainsString(',-10.00,0.00,-10.00,', $csv);
        $this->assertStringContainsString("\"'  =SUM(A1:A3)\"", $csv);
        $this->assertStringContainsString('"0% Tax Value (PKR)",5020.00', $csv);
        $this->assertStringContainsString('"Exported detail rows",504', $csv);
        $this->assertStringNotContainsString('OUTSIDE-', $csv);

        \Illuminate\Support\Facades\Storage::fake('local');
        config(['queue.default' => 'sync']);
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        $controller = new PosController();
        $controller->createReconciliationArchive(Request::create('/pos/reports/reconciliation-archives', 'POST', [
            'source' => 'pra-tax', 'tax_rate' => '0', 'from' => $old, 'to' => $old, 'customer' => '=SUM',
        ]));
        $id = DB::table(\App\Services\PosReconciliationArchive::TABLE)->value('id');
        $controller->advanceReconciliationArchive($id);
        $manifest = $controller->reconciliationArchiveManifest($id)->getData(true);
        $this->assertSame('pra-tax', $manifest['source']);
        $this->assertSame('0', $manifest['filters']['tax_rate']);
        $file = file_get_contents(\App\Services\PosReconciliationArchive::file($id));
        $this->assertStringContainsString('"0% Tax Value (PKR)",5020', $file);
        $this->assertStringContainsString('"Exported detail rows",504', $file);
        $this->assertStringNotContainsString('OUTSIDE-', $file);
    }

    public function test_csv_export_totals_are_netted_and_credit_notes_reported(): void
    {
        $csv = $this->csvExport();

        $this->assertStringContainsString('"Total Sales Amount (PKR)",1441.00', $csv);
        $this->assertStringContainsString('"Total Tax Amount (PKR)",221.00', $csv);
        $this->assertStringContainsString('"Total Invoices",2', $csv);
        $this->assertStringContainsString('"Credit Notes (count)",1', $csv);
        $this->assertStringContainsString('"Credit Notes Refunded (PKR)",214.00', $csv);
        // The credit-note row itself is marked and signed negative
        $this->assertStringContainsString('Credit Note', $csv);
        $this->assertStringContainsString('-214.00', $csv);
    }

    public function test_csv_export_honors_returns_only_filter(): void
    {
        $csv = $this->csvExport(['bill_type' => 'returns']);

        $this->assertStringContainsString('RET-0001', $csv);
        $this->assertStringNotContainsString('P-0001', $csv);
        $this->assertStringContainsString('"Total Sales Amount (PKR)",214.00', $csv);
        $this->assertStringContainsString('Credit Notes Only', $csv);
    }

    // ── 4b. Printed PDF: view data must ALWAYS match the screen (Task 700) ──
    //
    // exportTaxReportPdf duplicates the summary aggregation; the owner files
    // taxes from the printed copy. Lock every summary figure the PDF renders
    // against the screen's for the same filters — without rendering DomPDF —
    // via buildTaxReportPdfData() (the exact array handed to renderReportPdf).

    private function pdfViewData(array $query = []): array
    {
        $controller = new PosController();
        $method = new \ReflectionMethod($controller, 'buildTaxReportPdfData');
        $method->setAccessible(true);
        [$data, $filename] = $method->invoke(
            $controller,
            Request::create('/pos/tax-reports/pdf', 'GET', $query)
        );
        $this->assertStringEndsWith('.pdf', $filename);

        return $data;
    }

    private function assertPdfSummaryMatchesScreen(array $query, array $fields): void
    {
        $pdf = $this->pdfViewData($query)['summary'];
        $screen = $this->praTaxReport($query)['summary'];

        foreach ($fields as $field) {
            $this->assertEqualsWithDelta(
                (float) ($screen->{$field} ?? 0),
                (float) ($pdf->{$field} ?? 0),
                0.001,
                "PDF summary '{$field}' drifted from the screen for filters " . json_encode($query)
            );
        }
    }

    private const PDF_SUMMARY_FIELDS = [
        'total_invoices', 'total_sales', 'total_tax', 'total_taxable',
        'total_discount', 'return_count', 'return_amount', 'return_tax',
    ];

    public function test_print_parts_and_summary_cover_a_large_range_without_loading_or_printing_every_invoice(): void
    {
        app()->setLocale('en');
        $older = now()->subDays(600)->toDateString();
        $bill = ['company_id' => $this->companyId, 'invoice_number' => 'PRINT', 'transaction_type' => 'sale',
            'status' => 'completed', 'invoice_mode' => 'pra', 'pra_status' => 'submitted',
            'created_at' => $older.' 00:00:00', 'updated_at' => now(), 'payment_method' => 'cash',
            'subtotal' => 10, 'tax_amount' => 2, 'total_amount' => 12,
        ];
        foreach (array_chunk(range(1, 252), 50) as $numbers) {
            DB::table('pos_transactions')->insert(array_map(
                fn ($number) => array_replace($bill, ['invoice_number' => 'PRINT-'.$number]), $numbers
            ));
        }
        DB::table('pos_transactions')->insert(array_replace($bill, ['invoice_number' => 'OTHER-TENANT', 'company_id' => $this->companyId + 1]));
        $filters = ['date_from' => $older, 'date_to' => $older];
        $summaryOnly = $this->pdfViewData($filters + ['summary' => '1']);
        $this->assertTrue($summaryOnly['summaryOnly']);
        $this->assertCount(0, $summaryOnly['transactions']);
        $this->assertSame(3024.0, (float) $summaryOnly['summary']->total_sales);
        $summaryHtml = view('pos.tax-report-pdf', $summaryOnly)->render();
        $this->assertStringContainsString('3,024.00', $summaryHtml);
        $this->assertStringNotContainsString('PRINT-1', $summaryHtml);

        $first = $this->pdfViewData($filters + ['parts' => '1']);
        $this->assertSame(['first' => 1, 'last' => 250, 'total' => 252, 'part' => 1], array_diff_key(
            $first['printPart'], ['next' => true]
        ));
        $this->assertCount(250, $first['transactions']);
        $this->assertSame('PRINT-1', $first['transactions']->first()->invoice_number);
        $this->assertSame('PRINT-250', $first['transactions']->last()->invoice_number);
        $this->assertStringContainsString('Open next PDF part', view('pos.tax-report-pdf', $first)->render());
        DB::table('pos_transactions')->insert(array_replace($bill, ['invoice_number' => 'INSERTED-LATER']));

        $nextUrl = $first['printPart']['next'];
        $method = new \ReflectionMethod(PosController::class, 'buildTaxReportPdfData');
        [$last] = $method->invoke(new PosController(), Request::create($nextUrl, 'GET'));
        $this->assertSame(['PRINT-251', 'PRINT-252'], $last['transactions']->pluck('invoice_number')->all());
        $this->assertSame(['first' => 251, 'last' => 252, 'total' => 252, 'part' => 2, 'next' => null], $last['printPart']);
        $this->assertSame(3024.0, (float) $last['summary']->total_sales);

        DB::table('pos_transactions')->where('invoice_number', 'PRINT-252')->delete();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('The selected report has changed.');
        $method->invoke(new PosController(), Request::create($nextUrl, 'GET'));
    }

    public function test_pdf_all_bills_summary_matches_screen_and_is_netted(): void
    {
        $this->assertPdfSummaryMatchesScreen([], self::PDF_SUMMARY_FIELDS);

        // Absolute lock too — parity alone would pass if BOTH paths broke.
        $data = $this->pdfViewData();
        $summary = $data['summary'];
        $this->assertSame(2, (int) $summary->total_invoices);
        $this->assertSame(1441.0, (float) $summary->total_sales, '1070 + 585 − 214 refund');
        $this->assertSame(221.0, (float) $summary->total_tax);
        $this->assertSame(1220.0, (float) $summary->total_taxable);
        $this->assertSame(1, (int) $summary->return_count);
        $this->assertSame(214.0, (float) $summary->return_amount);
        $this->assertCount(3, $data['transactions'], 'PDF lists every bill incl. the credit note');
        $this->assertTrue($data['billTypeReady']);
        $this->assertSame('', $data['billTypeFilter']);
    }

    public function test_month_size_tax_report_renders_as_one_complete_pdf(): void
    {
        app()->setLocale('en');
        $data = $this->pdfViewData();
        // Use the no-discount sale and reconcile the footer to all 1,450
        // printed rows. Cloning the first row used to repeat a credit note
        // while keeping the unrelated three-row summary.
        $sample = $data['transactions']->firstWhere('invoice_number', 'P-0002');
        $this->assertNotNull($sample);
        $data['summary'] = (object) array_merge((array) $data['summary'], [
            'total_invoices' => 1450, 'total_taxable' => 725000, 'total_discount' => 0,
            'total_tax' => 123250, 'total_sales' => 848250, 'total_exempt' => 0,
            'return_count' => 0, 'return_amount' => 0, 'return_tax' => 0,
        ]);
        $data['transactions'] = collect(range(1, 1450))->map(function (int $number) use ($sample) {
            $row = clone $sample;
            $row->invoice_number = sprintf('MONTH-%04d', $number);

            return $row;
        });

        $html = view('pos.tax-report-pdf', $data)->render();
        $this->assertStringContainsString('MONTH-0001', $html);
        $this->assertStringContainsString('MONTH-1450', $html);
        $this->assertSame(1, substr_count($html, 'class="total-row"'));

        $controller = new class extends PosController {
            public function renderTaxReport(array $data): \Illuminate\Http\Response
            {
                return $this->renderReportPdf('pos.tax-report-pdf', $data, 'month-tax-report.pdf', 'landscape');
            }
        };
        $response = $controller->renderTaxReport($data);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());

        // Verify the rendered artifact, including interior pages and footer.
        $document = (new \Smalot\PdfParser\Parser())->parseContent((string) $response->getContent());
        $pages = $document->getPages();
        $this->assertGreaterThan(1, count($pages));
        $numbers = [];
        $footer = '';
        foreach ($pages as $page) {
            $text = preg_replace('/\s+/', '', $page->getText());
            preg_match_all('/MONTH-([0-9]{4})/', $text, $matches);
            array_push($numbers, ...array_map('intval', $matches[1]));
            $footer = substr($footer.$text, -1500);
        }
        $this->assertSame(range(1, 1450), $numbers);
        foreach (['725,000.00', '123,250.00', '848,250.00'] as $total) {
            $this->assertStringContainsString($total, $footer);
        }
    }

    public function test_pdf_sales_only_summary_matches_screen(): void
    {
        $this->assertPdfSummaryMatchesScreen(['bill_type' => 'sales'], self::PDF_SUMMARY_FIELDS);

        $data = $this->pdfViewData(['bill_type' => 'sales']);
        $this->assertSame(1655.0, (float) $data['summary']->total_sales, '1070 + 585, no netting');
        $this->assertSame(0, (int) $data['summary']->return_count);
        $this->assertCount(2, $data['transactions']);
        $this->assertSame('sales', $data['billTypeFilter']);
    }

    public function test_pdf_returns_only_summary_matches_screen_and_stays_positive(): void
    {
        $this->assertPdfSummaryMatchesScreen(['bill_type' => 'returns'], self::PDF_SUMMARY_FIELDS);

        $data = $this->pdfViewData(['bill_type' => 'returns']);
        $this->assertSame(214.0, (float) $data['summary']->total_sales, 'refund figures stay POSITIVE');
        $this->assertSame(34.0, (float) $data['summary']->total_tax);
        $this->assertCount(1, $data['transactions']);
        $this->assertSame('RET-0001', $data['transactions']->first()->invoice_number);
    }

    public function test_pdf_tax_rate_filter_summary_matches_screen_item_level_path(): void
    {
        // Item-level path builds total_discount differently (PDF pins it to 0),
        // so compare every OTHER figure the printed copy shows.
        $fields = ['total_invoices', 'total_sales', 'total_tax', 'return_count', 'return_amount'];
        $this->assertPdfSummaryMatchesScreen(['tax_rate' => '17'], $fields);

        $data = $this->pdfViewData(['tax_rate' => '17']);
        $this->assertSame(1300.0, (float) $data['summary']->total_sales, '1000 + 500 − 200 return items');
        $this->assertSame(221.0, (float) $data['summary']->total_tax);
        $this->assertSame('17', $data['taxRateFilter']);
        $this->assertNotEmpty($data['itemValues'], 'item-level values must ride along for per-bill rows');

        // Item-level + returns-only combo stays positive, matching the screen.
        $this->assertPdfSummaryMatchesScreen(['tax_rate' => '17', 'bill_type' => 'returns'], ['total_invoices', 'total_sales', 'total_tax']);
    }

    // ── 5. FBR POS tax report parity ─────────────────────────────────────────

    private function fbrTaxReport(array $query = []): array
    {
        $view = (new FbrPosController())->taxReports(Request::create('/fbr-pos/tax-reports', 'GET', $query));

        return $view->getData();
    }

    public function test_standalone_fbr_archives_cover_over_twenty_thousand_bills_and_preserve_scope(): void
    {
        DB::table('companies')->where('id', $this->companyId)->update(['product_type' => 'fbrpos', 'fbr_pos_enabled' => true]);
        DB::table('users')->where('id', $this->posAdmin->id)->update(['pos_role' => 'pos_cashier']);
        Auth::guard('fbrpos')->setUser($this->posAdmin->fresh());
        app()->instance('currentBranchGuard', 'fbrpos');
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['queue.default' => 'sync']);
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        $old = now()->subDays(600)->toDateString();
        $middle = now()->subDays(585)->toDateString();
        $end = now()->subDays(570)->toDateString();
        $sale = ['company_id' => $this->companyId, 'created_by' => $this->posAdmin->id, 'customer_name' => '=BAD()',
            'subtotal' => 10, 'discount_amount' => 0, 'tax_amount' => 1, 'total_amount' => 11,
            'created_at' => $old.' 12:00:00'];
        $count = 20_501;
        foreach (array_chunk(range(1, $count), 50) as $page) {
            DB::table('fbr_pos_transactions')->insert(array_map(
                static fn (int $number) => array_replace($sale, [
                    'invoice_number' => 'OLD-'.$number,
                    'created_at' => match ($number % 3) {
                        0 => $old.' 00:00:00',
                        1 => $middle.' 12:00:00',
                        default => $end.' 23:59:59',
                    },
                ]), $page
            ));
        }
        DB::table('fbr_pos_transactions')->insert(array_replace($sale, ['invoice_number' => 'OTHER-CASHIER', 'created_by' => 12345]));
        DB::table('fbr_pos_transactions')->insert(array_replace($sale, ['invoice_number' => 'OTHER-TENANT', 'company_id' => $this->companyId + 1]));

        DB::table('fbr_pos_transactions')->insert(array_replace($sale, [
            'invoice_number' => 'OTHER-DATE',
            'created_at' => now()->subDays(569)->toDateString().' 00:00:00',
        ]));

        $controller = new \App\Http\Controllers\FbrSalesArchiveController();
        $controller->createReconciliationArchive(Request::create('/fbr-pos/reports/sales-archives', 'POST', ['from' => $old, 'to' => $end]));
        $id = DB::table(\App\Services\PosReconciliationArchive::TABLE)->value('id');
        for ($part = 0; $part < 21; ++$part) {
            $controller->advanceReconciliationArchive($id);
        }
        $archivePath = \App\Services\PosReconciliationArchive::file($id);
        $csv = file_get_contents($archivePath);
        $this->assertSame($count, preg_match_all('/,OLD-(\d+),/m', $csv, $matches));
        $this->assertSame(range(1, $count), array_map('intval', $matches[1]));
        $this->assertStringContainsString("'=BAD()", $csv);
        $this->assertStringNotContainsString('OTHER-', $csv);
        $manifest = $controller->reconciliationArchiveManifest($id)->getData(true);
        $this->assertSame('fbr-sales', $manifest['source']);
        $this->assertSame('ready', $manifest['status']);
        $this->assertSame($count + 1, $manifest['records'], 'The manifest includes the CSV header.');
        $this->assertCount(21, $manifest['parts']);
        $this->assertSame(hash_file('sha256', $archivePath), $manifest['sha256']);
        $combined = hash_init('sha256');
        foreach ($manifest['parts'] as $segment) {
            $segmentPath = \App\Services\PosReconciliationArchive::file($id, $segment['part']);
            $this->assertSame(hash_file('sha256', $segmentPath), $segment['sha256']);
            hash_update_file($combined, $segmentPath);
        }
        $this->assertSame($manifest['sha256'], hash_final($combined));

        DB::table('fbr_pos_transactions')->insert(array_replace($sale, [
            'invoice_number' => 'R-1', 'transaction_type' => 'return', 'tax_rate' => 0,
        ]));
        $created = $controller->createReconciliationArchive(Request::create('/fbr-pos/reports/sales-archives', 'POST', [
            'source' => 'fbr-tax', 'from' => $old, 'to' => $end,
        ]));
        $taxId = DB::table(\App\Services\PosReconciliationArchive::TABLE)->where('source', 'fbr-tax')->value('id');
        $this->assertSame(route('fbrpos.sales-archive.status', $taxId), $created->getTargetUrl());
        $controller->advanceReconciliationArchive($taxId);
        $download = $controller->downloadReconciliationArchive($taxId);
        $this->assertStringContainsString('FBR-Tax-Summary-', $download->headers->get('Content-Disposition'));
        $this->assertTrue($download->headers->hasCacheControlDirective('private'));
        $this->assertTrue($download->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($download->headers->hasCacheControlDirective('public'));
        $taxCsv = file_get_contents($download->getFile()->getPathname());
        $this->assertStringContainsString('"Bill Total (PKR)",225500', $taxCsv);
        $this->assertStringContainsString('"Unknown (header only)",20501,205010,20501,225511', $taxCsv);
        $this->assertStringContainsString('"0.00% (header only)",0,-10,-1,-11', $taxCsv);
        $this->assertSame('fbr-tax', $controller->reconciliationArchiveManifest($taxId)->getData(true)['source']);

        DB::table('companies')->where('id', $this->companyId)->update(['fbr_pos_enabled' => false]);
        $stored = DB::table(\App\Services\PosReconciliationArchive::TABLE)->where('id', $id)->first();
        $this->assertFalse(\App\Services\PosReconciliationArchive::authorized($stored));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $controller->downloadReconciliationArchive($id);
    }

    public function test_fbr_mixed_rate_lines_reconcile_to_saved_bill_without_allocating_header_adjustments(): void
    {
        $stamp = now()->subDays(600)->startOfDay();
        $period = ['date_from' => $stamp->toDateString(), 'date_to' => $stamp->toDateString()];
        $add = function (string $number, array $header, array $lines, ?int $company = null) use ($stamp): void {
            $id = DB::table('fbr_pos_transactions')->insertGetId($header + [
                'company_id' => $company ?? $this->companyId, 'invoice_number' => $number,
                'created_at' => $stamp, 'tax_rate' => 18,
            ]);
            foreach ($lines as [$rate, $value, $tax, $exempt]) {
                DB::table('fbr_pos_transaction_items')->insert([
                    'transaction_id' => $id, 'tax_rate' => $rate, 'subtotal' => $value,
                    'tax_amount' => $tax, 'is_tax_exempt' => $exempt,
                    'deal_unit_price' => 223, // Repeated display metadata, never a line amount.
                ]);
            }
        };
        $add('MIXED', ['subtotal' => 200, 'tax_amount' => 23, 'fbr_service_charge' => 1,
            'discount_amount' => 12, 'loyalty_redemption_amount' => 4, 'total_amount' => 208],
            [[18, 100, 18, false], [5, 100, 5, false]]);
        $add('RETURN', ['subtotal' => 50, 'tax_amount' => 9, 'total_amount' => 59, 'transaction_type' => 'return'],
            [[18, 50, 9, false]]);
        $add('FOREIGN', ['subtotal' => 900, 'tax_amount' => 162, 'total_amount' => 1062],
            [[18, 900, 162, false]], $this->companyId + 1);

        $data = $this->fbrTaxReport($period);
        $byRate = $data['taxByRate']->keyBy('rate_label');
        $this->assertEquals([50, 9, 59], [$byRate['18.00%']->sales_total, $byRate['18.00%']->tax_total, $byRate['18.00%']->gross_total]);
        $this->assertEquals([100, 5, 105], [$byRate['5.00%']->sales_total, $byRate['5.00%']->tax_total, $byRate['5.00%']->gross_total]);
        $summary = $data['monthlyTax'];
        $this->assertEquals([150, 14, 164, 1, 12, 4, 0, 149], [
            $summary->total_sales, $summary->total_tax, $summary->rate_gross_total, $summary->total_pos_fee,
            $summary->cart_discount, $summary->loyalty_discount, $summary->unallocated_adjustment, $summary->billed_total,
        ]);
        $this->assertSame(1, (int) $summary->invoice_count);
        $returns = $this->fbrTaxReport($period + ['bill_type' => 'returns']);
        $this->assertSame(59.0, $returns['taxByRate']->sole()->gross_total);
        $this->assertEquals(59, $returns['monthlyTax']->billed_total);

        $request = Request::create('/fbr-pos/tax-reports', 'GET', $period);
        $rows = iterator_to_array((new FbrPosController())->fbrTaxSummaryExportRows($request, typed: true));
        $this->assertContains(['18.00%', 1, 50.0, 9.0, 59.0], $rows);
        $this->assertContains(['Bill Total (PKR)', 149.0], $rows);

        $add('ZERO-EXEMPT-UNKNOWN', ['subtotal' => 175, 'tax_amount' => 0, 'total_amount' => 175],
            [[0, 50, 0, false], [0, 100, 0, true], [null, 25, 0, false]]);
        $rates = $this->fbrTaxReport($period)['taxByRate']->keyBy('rate_label');
        $this->assertEquals([50, 100, 25], [$rates['0.00%']->sales_total, $rates['Exempt']->sales_total, $rates['Unknown']->sales_total]);
    }

    public function test_fbr_monthly_totals_and_rate_breakdown_are_netted(): void
    {
        $data = $this->fbrTaxReport();
        $monthly = $data['monthlyTax'];

        $this->assertSame(2, (int) $monthly->invoice_count, 'credit note must not count as a bill');
        $this->assertSame(1300.0, (float) $monthly->total_sales, '1000 + 500 − 200');
        $this->assertSame(221.0, (float) $monthly->total_tax, '170 + 85 − 34');
        $this->assertSame(1, (int) $monthly->return_count);
        $this->assertSame(234.0, (float) $monthly->return_amount);

        $rate = collect($data['taxByRate'])->firstWhere('tax_rate', 18);
        $this->assertNotNull($rate);
        $this->assertSame(2, (int) $rate->count);
        $this->assertSame(1300.0, (float) $rate->sales_total);
        $this->assertSame(221.0, (float) $rate->tax_total);
    }

    public function test_fbr_returns_only_filter_shows_positive_refunds(): void
    {
        $data = $this->fbrTaxReport(['bill_type' => 'returns']);
        $monthly = $data['monthlyTax'];

        $this->assertSame(1, (int) $monthly->invoice_count);
        $this->assertSame(200.0, (float) $monthly->total_sales);
        $this->assertSame(34.0, (float) $monthly->total_tax);
        $this->assertSame('returns', $data['billTypeFilter']);

        $rate = collect($data['taxByRate'])->firstWhere('tax_rate', 18);
        $this->assertSame(200.0, (float) $rate->sales_total, 'rate-wise stays POSITIVE in credit-notes-only view');
    }

    public function test_fbr_sales_only_filter_excludes_returns(): void
    {
        $data = $this->fbrTaxReport(['bill_type' => 'sales']);
        $monthly = $data['monthlyTax'];

        $this->assertSame(2, (int) $monthly->invoice_count);
        $this->assertSame(1500.0, (float) $monthly->total_sales);
        $this->assertSame(0, (int) $monthly->return_count);
    }
}
