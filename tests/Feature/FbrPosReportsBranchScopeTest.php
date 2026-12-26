<?php

namespace Tests\Feature;

use App\Http\Controllers\FbrPosController;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\PosBusinessDay;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * FBR POS sales-report tiles follow the same branch rule as exportReportCsv
 * (audit MEDIUM, confirmed). The four tiles used to be company_id + date only,
 * so a manager on Branch A saw every branch's money under one heading.
 *
 * Pattern: sqlite :memory: + minimal Schema::create, controller invoked
 * directly (mirrors PosReportsLocalTabBranchScopeTest).
 */
class FbrPosReportsBranchScopeTest extends TestCase
{
    use \Tests\Support\RunsReportArchiveProofWorker;

    protected int $companyId;
    protected int $mainBranchId;
    protected int $cityBranchId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        User::flushScopeColumnCache();
        \App\Services\PosFeatureService::flushGateCaches();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->nullable();
            $table->string('status')->nullable();
            $table->string('pos_business_day_cutoff')->nullable();
            $table->boolean('is_internal_account')->default(false);
            $table->integer('invoice_limit_override')->nullable();
            $table->boolean('pos_setup_completed')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('pricing_plan_id')->nullable();
            $table->boolean('active')->default(false);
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
            $table->unsignedBigInteger('default_branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->boolean('is_head_office')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branch_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });

        Schema::create('fbr_pos_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('invoice_number');
            $table->string('transaction_type')->nullable()->default('sale');
            $table->unsignedBigInteger('parent_transaction_id')->nullable();
            $table->string('business_date')->nullable();
            $table->string('status');
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->string('payment_method')->nullable();
            $table->timestamps();
        });

        $this->companyId = (int) DB::table('companies')->insertGetId([
            'name' => 'FBR Two Shops',
            'product_type' => 'fbrpos',
            'status' => 'active',
            'pos_setup_completed' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app()->bind('currentCompanyId', fn () => $this->companyId);

        $this->mainBranchId = $this->makeBranch('Main Shop', true);
        $this->cityBranchId = $this->makeBranch('Gulberg');

        $this->makeBill('F-MAIN', 1000, $this->mainBranchId);
        $this->makeBill('F-CITY', 500, $this->cityBranchId);
        $this->makeBill('F-OLD', 200, null);
    }

    protected function tearDown(): void
    {
        \App\Services\BranchStockService::flushMemo();
        session()->forget(BranchContextService::SESSION_KEY);
        Auth::guard('fbrpos')->logout();
        parent::tearDown();
    }

    private function makeBranch(string $name, bool $head = false): int
    {
        return (int) DB::table('branches')->insertGetId([
            'company_id' => $this->companyId,
            'name' => $name,
            'is_head_office' => $head,
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function makeUser(string $posRole = 'pos_admin', ?int $branchId = null, string $role = 'company_admin'): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'U' . uniqid(),
            'email' => uniqid('u') . '@taxnest.test',
            'company_id' => $this->companyId,
            'role' => $role,
            'pos_role' => $posRole,
            'default_branch_id' => $branchId,
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::find($id);
    }

    private function makeBill(string $number, float $amount, ?int $branchId): void
    {
        DB::table('fbr_pos_transactions')->insert([
            'company_id' => $this->companyId,
            'branch_id' => $branchId,
            'invoice_number' => $number,
            'transaction_type' => 'sale',
            'business_date' => PosBusinessDay::currentFbr($this->companyId),
            'status' => 'completed',
            'total_amount' => $amount,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function actAs(User $user, $branch = null): void
    {
        Auth::guard('fbrpos')->setUser($user);
        if ($branch !== null) {
            session([BranchContextService::SESSION_KEY => $branch]);
        }
    }

    /** @return array{today: float, month: float} */
    private function tiles(): array
    {
        $view = (new FbrPosController())->reports(Request::create('/fbr-pos/reports', 'GET'));
        $data = $view->getData();

        return [
            'today' => (float) ($data['todayStats']->revenue ?? 0),
            'month' => (float) ($data['monthStats']->revenue ?? 0),
        ];
    }

    public function test_analytics_pdf_matches_selected_branch_and_previous_period(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->boolean('fbr_pos_enabled')->default(true));
        DB::table('companies')->where('id', $this->companyId)->update(['is_internal_account' => true]);
        Schema::table('fbr_pos_transactions', function (Blueprint $table) {
            foreach (['created_by', 'customer_id', 'customer_name', 'customer_phone', 'subtotal', 'fbr_status'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('fbr_pos_transaction_items', function (Blueprint $table) {
            $table->id();
            foreach (['transaction_id', 'product_id', 'item_name', 'quantity', 'subtotal', 'tax_amount', 'item_discount', 'promotion_discount', 'cost_price'] as $column) {
                $table->string($column)->nullable();
            }
        });
        $this->makeBill('Y-CITY', 250, $this->cityBranchId);
        $this->makeBill('Y-MAIN', 700, $this->mainBranchId);
        DB::table('fbr_pos_transactions')->whereIn('invoice_number', ['Y-CITY', 'Y-MAIN'])
            ->update(['created_at' => now()->subDay()]);
        $this->actAs($this->makeUser(), $this->mainBranchId);
        $filters = ['branch_id' => $this->cityBranchId, 'from' => now()->toDateString(), 'to' => now()->toDateString()];
        $screen = $this->get(route('fbrpos.reports', $filters))->assertOk()->viewData('rangeAnalytics');
        $this->assertSame(500.0, $screen->summary->revenue);
        $this->assertSame(250.0, $screen->previous->revenue);

        $pdf = null;
        view()->composer('fbr-pos.reports-analytics-pdf', function ($view) use (&$pdf) {
            $pdf = $view->getData()['analytics'];
        });
        $this->get(route('fbrpos.reports.analytics-pdf', $filters))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($screen->summary->revenue, $pdf->summary->revenue);
        $this->assertSame($screen->previous->revenue, $pdf->previous->revenue);

        $this->get(route('fbrpos.reports.analytics-pdf'))->assertOk();
        $this->assertSame(1200.0, $pdf->summary->revenue);
        $this->assertSame(700.0, $pdf->previous->revenue);

        session([BranchContextService::SESSION_KEY => BranchContextService::ALL]);
        $this->get(route('fbrpos.reports.analytics-pdf'))->assertOk();
        $this->assertSame(1700.0, $pdf->summary->revenue);
        $this->assertSame(950.0, $pdf->previous->revenue);

        $foreign = $this->makeBranch('Other company');
        DB::table('branches')->where('id', $foreign)->update(['company_id' => $this->companyId + 1]);
        $this->get(route('fbrpos.reports.analytics-pdf', ['branch_id' => $foreign]))->assertForbidden();

        $this->actAs($this->makeUser('pos_cashier', $this->mainBranchId, 'employee'), $this->mainBranchId);
        $this->get(route('fbrpos.reports.analytics-pdf', $filters))->assertForbidden();
    }

    public function test_report_tiles_follow_the_active_branch(): void
    {
        $owner = $this->makeUser('pos_admin');

        $this->actAs($owner, $this->mainBranchId);
        $tiles = $this->tiles();
        $this->assertSame(1200.0, $tiles['today'], 'Main Shop + legacy only');
        $this->assertSame(1200.0, $tiles['month']);

        $this->actAs($owner, $this->cityBranchId);
        $tiles = $this->tiles();
        $this->assertSame(700.0, $tiles['today'], 'Gulberg + legacy only');
        $this->assertSame(700.0, $tiles['month']);
    }

    public function test_owner_all_branches_view_is_company_wide(): void
    {
        $this->actAs($this->makeUser('pos_admin'), BranchContextService::ALL);

        $tiles = $this->tiles();
        $this->assertSame(1700.0, $tiles['today']);
        $this->assertSame(1700.0, $tiles['month']);
    }

    public function test_manager_pivoted_to_one_branch_cannot_see_the_other(): void
    {
        $manager = $this->makeUser('pos_manager', null, 'user');
        DB::table('branch_user')->insert([
            'branch_id' => $this->mainBranchId,
            'user_id' => $manager->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actAs($manager);
        $this->assertSame(1200.0, $this->tiles()['today']);

        $this->actAs($manager, $this->cityBranchId);
        $this->assertSame(1200.0, $this->tiles()['today'], 'a manager cannot reach a branch outside their pivot');

        $this->assertFalse(app(BranchContextService::class)->setActiveBranch(BranchContextService::ALL));
    }

    public function test_requested_branch_id_the_user_cannot_access_is_403(): void
    {
        $manager = $this->makeUser('pos_manager', null, 'user');
        DB::table('branch_user')->insert([
            'branch_id' => $this->mainBranchId,
            'user_id' => $manager->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actAs($manager);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new FbrPosController())->reports(Request::create('/fbr-pos/reports', 'GET', [
            'branch_id' => $this->cityBranchId,
        ]));
    }


    public function test_sales_csv_exports_full_date_range_across_chunks_with_branch_scope(): void
    {
        DB::table('companies')->where('id', $this->companyId)->update(['is_internal_account' => true]);
        \App\Services\PosFeatureService::flushGateCaches();
        $manager = $this->makeUser('pos_manager', null, 'user');
        DB::table('branch_user')->insert([
            'branch_id' => $this->mainBranchId, 'user_id' => $manager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actAs($manager, $this->mainBranchId);
        $old = now()->subDays(500)->toDateString();
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'company_id' => $this->companyId, 'branch_id' => $this->mainBranchId,
                'invoice_number' => "RANGE-{$i}", 'status' => 'completed',
                'created_at' => $old.' 00:00:00', 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('fbr_pos_transactions')->insert($chunk);
        }

        // Authenticate and freeze scope before sending the streamed payload.
        $response = (new FbrPosController())->exportReportCsv(Request::create('/fbr-pos/reports/export-csv', 'GET', [
            'from' => $old, 'to' => now()->toDateString(), 'branch_id' => $this->mainBranchId,
        ]));
        $this->makeBill('LATE-INSERT', 700, $this->mainBranchId);
        ob_start();
        try {
            $response->sendContent();
        } finally {
            $csv = (string) ob_get_clean();
        }
        $lines = preg_split('/\r?\n/', trim($csv));
        $invoiceNumbers = array_map(fn ($line) => str_getcsv($line)[1], array_slice($lines, 1));
        $this->assertCount(502, $invoiceNumbers);
        $this->assertCount(502, array_unique($invoiceNumbers));
        $this->assertContains('F-MAIN', $invoiceNumbers);
        $this->assertContains('RANGE-0', $invoiceNumbers);
        $this->assertContains('RANGE-500', $invoiceNumbers);
        $this->assertNotContains('F-CITY', $invoiceNumbers);
        $this->assertNotContains('F-OLD', $invoiceNumbers);
        $this->assertNotContains('LATE-INSERT', $invoiceNumbers);
    }

    public function test_queued_sales_and_tax_apply_saved_report_bounds_without_a_fbr_session(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('fbr_pos_enabled')->default(false);
        });
        Schema::table('fbr_pos_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('fbr_service_charge', 12, 2)->default(0);
            $table->string('fbr_status')->nullable();
        });
        DB::table('companies')->where('id', $this->companyId)->update([
            'fbr_pos_enabled' => true, 'is_internal_account' => true,
        ]);
        $cashier = $this->makeUser('pos_cashier', $this->mainBranchId, 'employee');
        $this->actAs($cashier, $this->mainBranchId);
        DB::table('fbr_pos_transactions')->update(['created_by' => $cashier->id]);
        $this->makeBill('EXCLUDED-OTHER-CASHIER', 800, $this->mainBranchId);
        $this->makeBill('INCLUDED-RETURN', 40, $this->mainBranchId);
        DB::table('fbr_pos_transactions')->where('invoice_number', 'INCLUDED-RETURN')->update([
            'created_by' => $cashier->id, 'transaction_type' => 'return', 'subtotal' => 35, 'tax_amount' => 5,
        ]);
        $this->makeBill('EXCLUDED-FOREIGN-TENANT', 999, $this->mainBranchId);
        DB::table('fbr_pos_transactions')->where('invoice_number', 'EXCLUDED-FOREIGN-TENANT')->update([
            'created_by' => $cashier->id, 'company_id' => $this->companyId + 1,
        ]);
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        \Illuminate\Support\Facades\Storage::fake('local');
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => DB::getDefaultConnection(),
            'queue.connections.database.retry_after' => 360,
            'queue.fbr_archive_background_capture' => true,
        ]);

        $archive = \App\Services\PosReconciliationArchive::class;
        $controller = new \App\Http\Controllers\FbrSalesArchiveController();
        $request = fn ($source, $filters = []) => Request::create('/fbr-pos/reports/sales-archives', 'POST', $filters + [
            'source' => $source, 'from' => now()->toDateString(), 'to' => now()->toDateString(),
        ]);

        $controller->createReconciliationArchive($request('fbr-sales'));
        $sales = DB::table($archive::TABLE)->where('source', 'fbr-sales')->sole();
        $this->assertSame('queued', $sales->status);
        $this->assertFileDoesNotExist($archive::file($sales->id));
        $this->assertSame(1, DB::table('jobs')->count());

        // Simulate a queue worker: no FBR user and an unrelated request tenant.
        Auth::guard('fbrpos')->forgetUser();
        app()->instance('currentCompanyId', $this->companyId + 1);
        (new \App\Jobs\CaptureFbrReportArchive($sales->id))->handle();
        $this->assertSame('building', DB::table($archive::TABLE)->where('id', $sales->id)->value('status'));
        $this->assertSame($this->companyId + 1, app('currentCompanyId'));
        $this->assertFalse($archive::advance($sales->id));
        $csv = file_get_contents($archive::file($sales->id));
        $this->assertStringContainsString('F-MAIN', $csv);
        $this->assertStringContainsString('F-OLD', $csv);
        $this->assertStringContainsString('INCLUDED-RETURN', $csv);
        $this->assertStringNotContainsString('F-CITY', $csv);
        $this->assertStringNotContainsString('EXCLUDED-', $csv);

        app()->instance('currentCompanyId', $this->companyId);
        $this->actAs($cashier, $this->mainBranchId);
        $controller->createReconciliationArchive($request('fbr-tax', [
            'branch_id' => $this->mainBranchId, 'bill_type' => 'returns',
        ]));
        $tax = DB::table($archive::TABLE)->where('source', 'fbr-tax')->sole();
        Auth::guard('fbrpos')->forgetUser();
        app()->instance('currentCompanyId', $this->companyId + 1);
        (new \App\Jobs\CaptureFbrReportArchive($tax->id))->handle();
        $this->assertSame('building', DB::table($archive::TABLE)->where('id', $tax->id)->value('status'));
        $this->assertSame($this->companyId + 1, app('currentCompanyId'));
        $this->assertFalse($archive::advance($tax->id));
        $csv = file_get_contents($archive::file($tax->id));
        $this->assertStringContainsString('"Bill Total (PKR)",40', $csv);
        $this->assertStringContainsString('"Total Tax Collected (PKR)",5', $csv);
        $this->assertStringNotContainsString('800', $csv);

        app()->instance('currentCompanyId', $this->companyId);
        $this->actAs($cashier, $this->mainBranchId);
        $controller->createReconciliationArchive($request('fbr-sales'));
        $pending = DB::table($archive::TABLE)->where('status', 'queued')->sole();
        DB::table('users')->where('id', $cashier->id)->update(['is_active' => false]);
        (new \App\Jobs\CaptureFbrReportArchive($pending->id))->handle();
        $this->assertSame('revoked', DB::table($archive::TABLE)->where('id', $pending->id)->value('status'));
        $this->assertFileDoesNotExist($archive::file($pending->id));
    }

    public function test_fbr_large_archive_runs_in_an_isolated_database_worker_and_resumes_at_checkpoint(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || !function_exists('proc_open')) {
            $this->markTestSkipped('File-backed SQLite and subprocess support are required.');
        }
        $original = DB::getDefaultConnection();
        $dir = sys_get_temp_dir().'/taxnest-fbr-report-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($dir, 0700));
        $database = $dir.'/report.sqlite';
        $storage = $dir.'/storage';
        $this->assertTrue(mkdir($storage, 0700));
        try {
            Schema::table('companies', function (Blueprint $table) {
                $table->boolean('fbr_pos_enabled')->default(false);
            });
            Schema::table('fbr_pos_transactions', function (Blueprint $table) {
                $table->unsignedBigInteger('created_by')->nullable();
            });
            DB::table('companies')->where('id', $this->companyId)->update([
                'fbr_pos_enabled' => true, 'is_internal_account' => true,
            ]);
            (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
            Schema::create('jobs', function (Blueprint $table) {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });

            $actor = $this->makeUser();
            DB::table('fbr_pos_transactions')->delete();
            $foreign = $this->makeUser();
            DB::table('users')->where('id', $foreign->id)->update(['company_id' => $this->companyId + 1]);
            $stamp = '2024-02-29 12:00:00';
            $fixture = fn ($name, $tenant, $branch) => [
                'company_id' => $tenant, 'branch_id' => $branch, 'invoice_number' => $name, 'created_at' => $stamp,
                'status' => 'completed', 'payment_method' => 'cash', 'total_amount' => 1.25, 'tax_amount' => 0.25,
            ];
            for ($start = 1; $start <= 20501; $start += 100) {
                $rows = [];
                for ($n = $start; $n <= min($start + 99, 20501); $n++) {
                    $rows[] = $fixture(sprintf('QUEUE-%05d', $n), $this->companyId, $this->mainBranchId);
                }
                DB::table('fbr_pos_transactions')->insert($rows);
            }
            DB::table('fbr_pos_transactions')->insert([
                $fixture('DENIED-BRANCH', $this->companyId, $this->cityBranchId),
                $fixture('DENIED-TENANT', $this->companyId + 1, $this->mainBranchId),
            ]);
            DB::table('fbr_pos_transactions')->where('invoice_number', 'QUEUE-00001')->update([
                'created_by' => $actor->id, 'created_at' => '2024-01-01 00:00:00',
            ]);
            DB::table('fbr_pos_transactions')->where('invoice_number', 'QUEUE-20501')->update([
                'created_by' => $foreign->id, 'created_at' => '2024-12-31 23:59:59',
            ]);
            DB::table('fbr_pos_transactions')->insert([
                ['created_at' => '2023-12-31 23:59:59'] + $fixture('DENIED-BEFORE', $this->companyId, $this->mainBranchId),
                ['created_at' => '2025-01-01 00:00:00'] + $fixture('DENIED-AFTER', $this->companyId, $this->mainBranchId),
            ]);
            // The existing fixture uses in-memory SQLite. Copy the committed
            // synthetic DB to the only file that the child worker can open.
            DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($database));
            config([
                'database.connections.archive_worker_test' => array_replace(config('database.connections.'.$original), [
                    'database' => $database, 'url' => null,
                ]),
                'queue.default' => 'database',
                'queue.connections.database.connection' => 'archive_worker_test',
                'queue.connections.database.queue' => 'archive-proof',
                'queue.connections.database.retry_after' => 360,
                'queue.fbr_archive_background_capture' => true,
                'filesystems.disks.local.root' => $storage,
            ]);
            DB::setDefaultConnection('archive_worker_test');
            \Illuminate\Support\Facades\Storage::forgetDisk('local');
            $this->actAs($actor, $this->mainBranchId);
            // Route, validation and controller are real; synthetic series bypass
            // company onboarding and heartbeat middleware (tested separately).
            $this->withoutMiddleware();
            $rangeFilters = ['branch_id' => $this->mainBranchId, 'from' => '2024-01-01', 'to' => '2024-12-31'];
            $direct = $this->get(route('fbrpos.reports.export-csv', $rangeFilters))->assertOk()->streamedContent();
            $this->assertStringContainsString($actor->name, $direct);
            $this->assertStringContainsString('QUEUE-20501', $direct);
            $this->assertStringNotContainsString($foreign->name, $direct);
            $this->assertStringNotContainsString('DENIED-', $direct);
            unset($direct);

            $this->post(route('fbrpos.sales-archive.create'), ['source' => 'fbr-sales'] + $rangeFilters)->assertRedirect();

            $archive = \App\Services\PosReconciliationArchive::class;
            $report = DB::table($archive::TABLE)->sole();
            $id = $report->id;
            $this->assertSame('queued', $report->status);
            $this->assertSame(1, DB::table('jobs')->count());
            $disk = \Illuminate\Support\Facades\Storage::disk('local');
            $disk->put($archive::directory($id).'/report.csv.tmp', 'unfinished capture checkpoint');

            $this->runReportArchiveProofWorker($dir, $database, $storage, 2);
            $report = DB::table($archive::TABLE)->sole();
            $this->assertSame('building', $report->status);
            $this->assertSame(1000, (int) $report->completed_rows);
            $firstPart = file_get_contents($archive::file($id, 1));
            $this->assertIsString($firstPart);
            $disk->put($archive::directory($id).'/part-2.csv.tmp', 'unfinished part checkpoint');

            $this->runReportArchiveProofWorker($dir, $database, $storage, 20);
            $report = DB::table($archive::TABLE)->sole();
            $this->assertSame('ready', $report->status);
            $this->assertSame(20502, (int) $report->expected_rows); // 20,501 data rows + header.
            $this->assertSame(20502, (int) $report->completed_rows);
            $this->assertSame($firstPart, file_get_contents($archive::file($id, 1)));
            $manifest = $this->getJson(route('fbrpos.sales-archive.manifest', $id))->assertOk()->json();
            $parts = $manifest['parts'];
            $this->assertCount(21, $parts);
            $whole = file_get_contents($archive::file($id));
            $rebuilt = '';
            foreach ($parts as $part) {
                $bytes = file_get_contents($archive::file($id, $part['part']));
                $this->assertSame($part['sha256'], hash('sha256', $bytes));
                $this->assertSame((int) $part['bytes'], strlen($bytes));
                $rebuilt .= $bytes;
            }
            $this->assertSame($whole, $rebuilt);
            $this->assertSame($report->sha256, hash('sha256', $whole));
            preg_match_all('/\bQUEUE-[0-9]{5}\b/', $whole, $matches);
            $this->assertSame(array_map(fn ($n) => sprintf('QUEUE-%05d', $n), range(1, 20501)), $matches[0]);
            $this->assertStringNotContainsString('DENIED-', $whole);
            $this->assertStringContainsString($actor->name, $whole);
            $this->assertStringNotContainsString($foreign->name, $whole);
            // Sum the actual exported columns, not the synthetic input list.
            $csv = fopen($archive::file($id), 'rb');
            try {
                $columns = array_flip(fgetcsv($csv, null, ',', '"', ''));
                $gross = $tax = 0;
                while (($row = fgetcsv($csv, null, ',', '"', '')) !== false) {
                    $gross += (int) round((float) $row[$columns['Total']] * 100);
                    $tax += (int) round((float) $row[$columns['Tax']] * 100);
                }
            } finally {
                fclose($csv);
            }
            $this->assertSame(2_562_625, $gross);
            $this->assertSame(512_525, $tax);
            $url = route('fbrpos.sales-archive.download', $id);
            $range = $this->get($url, ['Range' => 'bytes=123-250', 'If-Range' => '"'.$report->sha256.'"'])
                ->assertStatus(206)->assertHeader('Content-Range', 'bytes 123-250/'.strlen($whole));
            ob_start();
            try {
                $range->baseResponse->sendContent();
                $this->assertSame(substr($whole, 123, 128), ob_get_contents());
            } finally {
                ob_end_clean();
            }
            $this->actAs($actor, $this->cityBranchId);
            $this->getJson($url)->assertNotFound();
            $this->getJson(route('fbrpos.sales-archive.manifest', $id))->assertNotFound();
            // Same tenant, different archive owner. Hide the archive's existence.
            $this->actAs($this->makeUser(), $this->mainBranchId);
            $this->getJson($url)->assertNotFound();
            $this->getJson(route('fbrpos.sales-archive.manifest', $id))->assertNotFound();

            // The fixture reassigned this user via the query builder. Reload the
            // authenticated model before exercising the company mismatch guard.
            $foreign->refresh();
            $this->assertSame($this->companyId + 1, (int) $foreign->company_id);
            $this->actAs($foreign, $this->mainBranchId);
            $this->getJson($url)->assertForbidden();
            $this->getJson(route('fbrpos.sales-archive.manifest', $id))->assertForbidden();
        } finally {
            \Illuminate\Support\Facades\Storage::forgetDisk('local');
            DB::setDefaultConnection($original);
            DB::purge('archive_worker_test');
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    public function test_a_shop_without_branches_still_sees_every_bill(): void
    {
        DB::table('branches')->delete();
        DB::table('fbr_pos_transactions')->update(['branch_id' => null]);
        $this->actAs($this->makeUser('pos_admin'));

        $this->assertSame(1700.0, $this->tiles()['today']);
    }
}
