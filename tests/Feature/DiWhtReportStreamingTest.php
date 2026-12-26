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
    use \Tests\Support\RunsReportArchiveProofWorker;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        $this->createInvoicesTable();
        app()->instance('currentCompanyId', 1);
    }

    private function createInvoicesTable(): void
    {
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

    public function test_draft_partywise_stream_freezes_buyer_and_date_edits_between_pages(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('SQLite required for concurrent WAL fixture.');
        $path = tempnam(sys_get_temp_dir(), 'taxnest-wht-');
        $this->assertNotFalse($path);
        $default = DB::getDefaultConnection();
        config(['database.connections.di_concurrent' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '']]);
        DB::setDefaultConnection('di_concurrent');
        $writer = null;
        try {
            DB::connection()->select('PRAGMA journal_mode=WAL');
            $this->createInvoicesTable();
            foreach (array_chunk(range(1, 502), 50) as $batch) {
                DB::table('invoices')->insert(array_map(fn ($n) => $this->invoice([
                    'status' => 'draft', 'buyer_name' => sprintf('Party-%04d', $n),
                ]), $batch));
            }
            $writer = new \PDO('sqlite:'.$path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $edited = false;
            DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use ($writer, &$edited) {
                $sql = strtolower($event->sql);
                if ($edited || $event->connectionName !== 'di_concurrent' || !str_contains($sql, 'report_groups')
                    || !str_contains($sql, 'limit 500')) return;
                $edited = true;
                // An already emitted group moves forward and an unseen group moves
                // backwards. Count/totals alone would not catch the omission/duplication.
                $writer->exec("UPDATE invoices SET buyer_name='ZZZ-edited', invoice_date='2025-01-15' WHERE id=1");
                $writer->exec("UPDATE invoices SET buyer_name='AAA-edited', invoice_date='2025-01-16' WHERE id=501");
            });

            $rows = $this->csvRows((new WhtReportController())->downloadWht(Request::create('/reports/wht/download', 'GET', [
                'from_date' => '2025-01-01', 'to_date' => '2025-01-31', 'view' => 'partywise', 'status' => 'draft',
            ])));
            array_shift($rows);
            $this->assertTrue($edited);
            $this->assertCount(502, $rows);
            $this->assertSame(array_map(fn ($n) => sprintf('Party-%04d', $n), range(1, 502)), array_column($rows, 0));
            $this->assertSame(['2025-01-01'], array_values(array_unique(array_column($rows, 3))));
            $this->assertSame('AAA-edited', DB::table('invoices')->where('id', 501)->value('buyer_name'));
        } finally {
            $writer = null;
            DB::purge('di_concurrent');
            DB::setDefaultConnection($default);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) unlink($file);
            }
        }
    }

    public function test_database_queue_captures_di_rows_without_an_http_tenant_and_dedupes_replays(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id(); $t->string('product_type'); $t->string('company_status');
            $t->string('status'); $t->boolean('onboarding_completed'); $t->boolean('is_internal_account');
            $t->softDeletes();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('role'); $t->boolean('is_active');
        });
        DB::table('companies')->insert([
            'id' => 1, 'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => false,
        ]);
        DB::table('users')->insert(['id' => 7, 'company_id' => 1, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs(\App\Models\User::findOrFail(7), 'web');
        \Illuminate\Support\Facades\Storage::fake('local');
        config([
            'queue.default' => 'database',
            'queue.di_archive_background_capture' => true,
            'queue.connections.database.connection' => DB::getDefaultConnection(),
            'queue.connections.database.retry_after' => \App\Jobs\CaptureDiReportArchive::CAPTURE_TIMEOUT,
        ]);
        $this->assertFalse(\App\Services\PosReconciliationArchive::supportsQueuedDiCapture());
        config(['queue.connections.database.retry_after' => 360]);
        config(['queue.di_archive_background_capture' => false]);
        $this->assertFalse(\App\Services\PosReconciliationArchive::supportsQueuedDiCapture());
        config(['queue.di_archive_background_capture' => true]);
        $this->assertTrue(\App\Services\PosReconciliationArchive::supportsQueuedDiCapture());
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        Schema::create('jobs', function (Blueprint $t) {
            $t->id();
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });

        DB::table('invoices')->insert([
            $this->invoice(['buyer_name' => 'Own original']),
            $this->invoice(['buyer_name' => 'Excluded sandbox', 'fiscal_submission_environment' => 'sandbox']),
            $this->invoice(['buyer_name' => 'Excluded tenant', 'company_id' => 2]),
        ]);
        $controller = new \App\Http\Controllers\DiReportArchiveController();
        $archive = \App\Services\PosReconciliationArchive::class;
        $request = static fn ($source, $range) => Request::create('/reports/archives', 'POST', [
            'source' => $source, 'status' => 'production', 'view' => 'partywise',
        ] + $range);
        $controller->createReconciliationArchive($request('di-wht', [
            'from_date' => '2025-01-01', 'to_date' => '2025-01-31',
        ]));
        $report = DB::table($archive::TABLE)->sole();
        $this->assertSame('queued', $report->status);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertFileDoesNotExist($archive::file($report->id));
        $controller->advanceReconciliationArchive($report->id);
        $this->assertSame('queued', DB::table($archive::TABLE)->where('id', $report->id)->value('status'));
        $this->assertSame(1, DB::table('jobs')->count());

        // A dead worker can leave unpublished bytes. Restart the same archive
        // ID from a complete snapshot rather than appending to those bytes.
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            $archive::directory($report->id).'/report.csv.tmp', 'abandoned bytes'
        );
        app()->instance('currentCompanyId', 2);
        auth('web')->forgetUser();
        $job = new \App\Jobs\CaptureDiReportArchive($report->id);
        $job->handle();
        $this->assertSame('building', DB::table($archive::TABLE)->where('id', $report->id)->value('status'));
        $this->assertSame(2, app('currentCompanyId'));
        $this->assertFalse($archive::advance($report->id));
        $csv = file_get_contents($archive::file($report->id));
        $this->assertStringContainsString('Own original', $csv);
        $this->assertStringNotContainsString('Excluded', $csv);
        $this->assertStringNotContainsString('abandoned bytes', $csv);
        $job->handle();
        $this->assertSame($csv, file_get_contents($archive::file($report->id)));
        $this->assertSame(2, DB::table('jobs')->count());

        app()->instance('currentCompanyId', 1);
        $this->actingAs(\App\Models\User::findOrFail(7), 'web');
        $controller->createReconciliationArchive($request('di-annual', ['year' => '2025']));
        $revokedId = DB::table($archive::TABLE)->where('source', 'di-annual')->value('id');
        DB::table('users')->where('id', 7)->update(['is_active' => false]);
        (new \App\Jobs\CaptureDiReportArchive($revokedId))->handle();
        $this->assertSame('revoked', DB::table($archive::TABLE)->where('id', $revokedId)->value('status'));
        $this->assertFileDoesNotExist($archive::file($revokedId));

        // A queue insertion failure must not strand an archive or block retry.
        DB::table('users')->where('id', 7)->update(['is_active' => true]);
        $this->actingAs(\App\Models\User::findOrFail(7), 'web');
        Schema::rename('jobs', 'temporarily_unavailable_jobs');
        try {
            $controller->createReconciliationArchive($request('di-annual', ['year' => '2025']));
            $this->fail('A failed queue insert unexpectedly admitted an archive.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('jobs', $exception->getMessage());
        } finally {
            Schema::rename('temporarily_unavailable_jobs', 'jobs');
        }
        $this->assertSame(2, DB::table($archive::TABLE)->count());
        $controller->createReconciliationArchive($request('di-annual', ['year' => '2025']));
        $this->assertSame(1, DB::table($archive::TABLE)->where('status', 'queued')->count());
    }

    public function test_di_partywise_archive_groups_across_pages_in_a_real_database_worker(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || !function_exists('proc_open')) {
            $this->markTestSkipped('File-backed SQLite and subprocess support are required.');
        }
        $original = DB::getDefaultConnection();
        $dir = sys_get_temp_dir().'/taxnest-di-report-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($dir, 0700));
        $database = $dir.'/report.sqlite';
        $storage = $dir.'/storage';
        $this->assertTrue(mkdir($storage, 0700));
        try {
            Schema::create('companies', function (Blueprint $table) {
                $table->id();
                $table->string('product_type');
                $table->string('company_status');
                $table->string('status');
                $table->boolean('onboarding_completed');
                $table->boolean('is_internal_account');
                $table->softDeletes();
            });
            Schema::create('users', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->string('role');
                $table->boolean('is_active');
            });
            DB::table('companies')->insert([
                'id' => 1, 'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
                'onboarding_completed' => true, 'is_internal_account' => false,
            ]);
            DB::table('users')->insert(['id' => 7, 'company_id' => 1, 'role' => 'company_admin', 'is_active' => true]);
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
            $expected = [];
            $days = ['2025-01-02', '2026-02-03', '2026-04-05'];
            foreach (array_chunk(range(0, 1200), 30) as $chunk) {
                $batch = [];
                foreach ($chunk as $n) {
                    $party = $n % 401 + 1;
                    $day = $days[intdiv($n, 401)];
                    $name = sprintf('WHT-%04d', $party);
                    // Repeat names across days, and alternate null NTN/CNIC
                    // so date and NULL-aware composite cursor boundaries matter.
                    $ntn = $party % 2 ? sprintf('000%04d', $party) : null;
                    $cnic = $party % 2 ? null : sprintf('999%010d', $party);
                    $row = $this->invoice([
                        'invoice_date' => $day, 'buyer_name' => $name, 'buyer_ntn' => $ntn, 'buyer_cnic' => $cnic,
                        'total_value_excluding_st' => 100, 'total_amount' => 117, 'total_sales_tax' => 17,
                        'wht_amount' => 2, 'net_receivable' => 115,
                    ]);
                    $batch[] = $row;
                    // The legacy import belongs to production and must join its own group.
                    $batch[] = $n === 1200 ? array_replace($row, [
                        'fiscal_submission_environment' => null, 'source' => 'archive_import', 'submission_mode' => 'manual',
                    ]) : $row;
                    $expected[implode('|', [$name, $ntn, $cnic, $day])] = [2, 20_000, 3_400, 200, 400, 23_000];
                }
                DB::table('invoices')->insert($batch);
            }
            DB::table('invoices')->insert([
                $this->invoice(['buyer_name' => 'DENIED-TENANT', 'company_id' => 2]),
                $this->invoice(['buyer_name' => 'DENIED-DRAFT', 'status' => 'draft']),
                $this->invoice(['buyer_name' => 'DENIED-SANDBOX', 'fiscal_submission_environment' => 'sandbox']),
                $this->invoice(['buyer_name' => 'DENIED-DATE', 'invoice_date' => '2026-04-06']),
                $this->invoice(['buyer_name' => 'DENIED-NONWHT', 'wht_rate' => 0]),
            ]);
            DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($database));
            config([
                'database.connections.archive_worker_test' => array_replace(config('database.connections.'.$original), [
                    'database' => $database, 'url' => null,
                ]),
                'queue.default' => 'database',
                'queue.connections.database.connection' => 'archive_worker_test',
                'queue.connections.database.queue' => 'archive-proof',
                'queue.connections.database.retry_after' => 360,
                'queue.di_archive_background_capture' => true,
                'filesystems.disks.local.root' => $storage,
            ]);
            DB::setDefaultConnection('archive_worker_test');
            \Illuminate\Support\Facades\Storage::forgetDisk('local');
            $this->actingAs(\App\Models\User::findOrFail(7), 'web');
            // Entry route/controller and validation remain real; company
            // onboarding middleware is outside this synthetic fixture.
            $this->withoutMiddleware();
            $this->post(route('reports.archive.create'), [
                'source' => 'di-wht', 'status' => 'production', 'view' => 'partywise',
                'from_date' => '2025-01-02', 'to_date' => '2026-04-05',
            ])->assertRedirect();
            $archive = \App\Services\PosReconciliationArchive::class;
            $report = DB::table($archive::TABLE)->sole();
            $id = $report->id;
            $this->assertSame('queued', $report->status);
            $this->assertSame(1, DB::table('jobs')->count());

            // Capture, two CSV-part jobs, then the real workbook/ZIP job.
            $this->runReportArchiveProofWorker($dir, $database, $storage, 4);
            $report = DB::table($archive::TABLE)->sole();
            $this->assertSame('ready', $report->status);
            $this->assertSame(1202, (int) $report->expected_rows);
            $this->assertSame(1202, (int) $report->completed_rows);

            $manifest = $this->getJson(route('reports.archive.manifest', $id))->assertOk()->json();
            $this->assertCount(2, $manifest['parts']);
            $whole = file_get_contents($archive::file($id));
            $rebuilt = '';
            foreach ($manifest['parts'] as $part) {
                $bytes = file_get_contents($archive::file($id, $part['part']));
                $this->assertSame($part['sha256'], hash('sha256', $bytes));
                $this->assertSame((int) $part['bytes'], strlen($bytes));
                $rebuilt .= $bytes;
            }
            $this->assertSame($whole, $rebuilt);
            $this->assertSame($report->sha256, hash('sha256', $whole));
            $file = fopen($archive::file($id), 'rb');
            $actual = [];
            try {
                $this->assertSame(['Party Name', 'NTN', 'CNIC', 'Date', 'Invoice Count', 'Total Value (Excl ST)',
                    'Sales Tax', 'WHT Rate %', 'WHT Amount', 'Net Receivable'], fgetcsv($file, null, ',', '"', ''));
                while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
                    $key = implode('|', array_slice($row, 0, 4));
                    $this->assertArrayNotHasKey($key, $actual);
                    $actual[$key] = [(int) $row[4], ...array_map(
                        static fn ($value) => (int) round((float) $value * 100), array_slice($row, 5),
                    )];
                }
            } finally {
                fclose($file);
            }
            ksort($expected);
            ksort($actual);
            $this->assertSame($expected, $actual);
            $offset = (int) $manifest['parts'][0]['bytes'] - 11;
            $last = $offset + 31;
            $range = $this->get(route('reports.archive.download', $id), [
                'Range' => "bytes={$offset}-{$last}", 'If-Range' => '"'.$report->sha256.'"',
            ])->assertStatus(206)->assertHeader('Content-Range', "bytes {$offset}-{$last}/".strlen($whole));
            $body = static function ($response): string {
                ob_start();
                try {
                    $response->baseResponse->sendContent();
                    return ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            };
            $this->assertSame(substr($whole, $offset, 32), $body($range));

            $this->assertSame('ready', $manifest['package_status']);
            $this->assertSame(0, DB::table('jobs')->count());
            $packageBodies = [];
            foreach (['xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'zip' => 'application/zip'] as $format => $mime) {
                $entry = $manifest['package_files'][$format];
                $size = (int) $entry['bytes'];
                $etag = '"'.$entry['sha256'].'"';
                $url = route('reports.archive.package.download', [$id, $format]);
                $download = $this->get($url)->assertOk()->assertHeader('Content-Type', $mime)
                    ->assertHeader('Content-Length', (string) $size)->assertHeader('ETag', $etag);
                $binary = $body($download);
                $this->assertStringStartsWith("PK\x03\x04", $binary);
                $this->assertSame($size, strlen($binary));
                $this->assertSame($entry['sha256'], hash('sha256', $binary));
                $packageBodies[$format] = $binary;

                $from = intdiv($size, 2);
                $to = $from + 63;
                $resumed = $this->get($url, ['Range' => "bytes={$from}-{$to}", 'If-Range' => $etag])
                    ->assertStatus(206)->assertHeader('Content-Range', "bytes {$from}-{$to}/{$size}")
                    ->assertHeader('ETag', $etag);
                $this->assertSame(substr($binary, $from, 64), $body($resumed));
                $stale = $this->get($url, ['Range' => "bytes={$from}-{$to}", 'If-Range' => '"stale"'])
                    ->assertOk()->assertHeaderMissing('Content-Range')->assertHeader('ETag', $etag);
                $this->assertSame($binary, $body($stale));
                $this->get($url, ['Range' => "bytes={$size}-", 'If-Range' => $etag])->assertStatus(416)
                    ->assertHeader('Content-Range', 'bytes */'.$size);
            }
            if (class_exists(\ZipArchive::class)) {
                // Cross-check actual package members when the optional reader
                // is available; the real HTTP assertions above run regardless.
                $package = \Illuminate\Support\Facades\Storage::disk('local')->path(
                    $archive::packageDirectory($id, $report->package_lease).'/reconciliation.zip'
                );
                $zip = new \ZipArchive();
                $this->assertTrue($zip->open($package, \ZipArchive::RDONLY));
                try {
                    $this->assertSame($whole, $zip->getFromName('di-wht.csv'));
                    $this->assertSame($packageBodies['xlsx'], $zip->getFromName('di-wht.xlsx'));
                    $bundled = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
                    $this->assertSame($manifest['sha256'], $bundled['sha256']);
                    $this->assertSame($manifest['package_files']['xlsx'], $bundled['workbook']);
                } finally {
                    $zip->close();
                }

                // Compare the rendered cells with the independently computed groups, not only the ZIP member digest.
                $workbook = new \ZipArchive();
                $this->assertTrue($workbook->open(dirname($package).'/reconciliation.xlsx', \ZipArchive::RDONLY));
                try {
                    $sheet = new \DOMDocument();
                    $this->assertTrue($sheet->loadXML($workbook->getFromName('xl/worksheets/sheet1.xml'), LIBXML_NONET));
                    $groups = [];
                    foreach ($sheet->getElementsByTagName('row') as $index => $line) {
                        if ($index === 0) continue;
                        $cells = [];
                        foreach ($line->getElementsByTagName('c') as $cell) {
                            $cells[] = $cell->textContent;
                        }
                        $this->assertCount(10, $cells);
                        $key = implode('|', array_slice($cells, 0, 4));
                        $this->assertArrayNotHasKey($key, $groups);
                        $groups[$key] = [(int) $cells[4], ...array_map(
                            static fn ($value) => (int) round((float) $value * 100), array_slice($cells, 5),
                        )];
                    }
                    ksort($groups);
                    $this->assertSame($expected, $groups);
                } finally {
                    $workbook->close();
                }
            }

            // A same-length storage error must not be served with the original strong validator.
            $downloads = [
                [route('reports.archive.download', $id), $archive::file($id), $report->sha256],
                [route('reports.archive.download', [$id, 1]), $archive::file($id, 1), $manifest['parts'][0]['sha256']],
            ];
            foreach (['xlsx', 'zip'] as $format) {
                $path = \Illuminate\Support\Facades\Storage::disk('local')->path(
                    $archive::packageDirectory($id, $report->package_lease).'/reconciliation.'.$format
                );
                $downloads[] = [route('reports.archive.package.download', [$id, $format]), $path, $manifest['package_files'][$format]['sha256']];
            }
            foreach ($downloads as [$url, $path, $digest]) {
                $originalBytes = file_get_contents($path);
                $headers = ['Range' => 'bytes=0-31', 'If-Range' => '"'.$digest.'"'];
                $damaged = $originalBytes;
                $damaged[5] = chr(ord($damaged[5]) ^ 1);
                $this->assertSame(strlen($originalBytes), file_put_contents($path, $damaged));
                $this->getJson($url, $headers)->assertStatus(409)->assertHeaderMissing('ETag')->assertHeaderMissing('Content-Range');
                $this->getJson($url)->assertStatus(409)->assertHeaderMissing('ETag');
                file_put_contents($path, $originalBytes);
                $restored = $this->get($url, $headers)->assertStatus(206)->assertHeader('ETag', '"'.$digest.'"');
                $this->assertSame(substr($originalBytes, 0, 32), $body($restored));
            }

            // A once-valid resume URL/ETag cannot outlive actor authority.
            DB::table('users')->where('id', 7)->update(['is_active' => false]);
            $this->actingAs(\App\Models\User::findOrFail(7), 'web');
            foreach (['xlsx', 'zip'] as $format) {
                $this->getJson(route('reports.archive.package.download', [$id, $format]), [
                    'Range' => 'bytes=0-63', 'If-Range' => '"'.$manifest['package_files'][$format]['sha256'].'"',
                ])->assertNotFound()->assertHeaderMissing('ETag');
            }
        } finally {
            \Illuminate\Support\Facades\Storage::forgetDisk('local');
            DB::setDefaultConnection($original);
            DB::purge('archive_worker_test');
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    public function test_di_artifact_keeps_draft_and_production_origins_separate_and_revokes_inactive_tenant(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id(); $t->string('product_type'); $t->string('company_status');
            $t->string('status'); $t->boolean('onboarding_completed'); $t->boolean('is_internal_account');
            $t->softDeletes();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('role'); $t->boolean('is_active');
        });
        DB::table('companies')->insert([
            'id' => 1, 'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => false,
        ]);
        DB::table('users')->insert(['id' => 7, 'company_id' => 1, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs(\App\Models\User::findOrFail(7), 'web');
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['queue.default' => 'sync']);
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        DB::table('invoices')->insert([
            $this->invoice(['buyer_name' => 'Production row']),
            $this->invoice(['buyer_name' => 'Archived production', 'fiscal_submission_environment' => null, 'source' => 'archive_import']),
            $this->invoice(['buyer_name' => 'Sandbox row', 'fiscal_submission_environment' => 'sandbox']),
            $this->invoice(['buyer_name' => 'Draft row', 'status' => 'draft']),
            $this->invoice(['buyer_name' => 'Other tenant', 'company_id' => 2]),
        ]);
        $controller = new \App\Http\Controllers\DiReportArchiveController();
        $table = \App\Services\PosReconciliationArchive::TABLE;
        foreach (['di-wht' => 'production', 'di-annual' => 'draft'] as $source => $status) {
            $controller->createReconciliationArchive(Request::create('/reports/archives', 'POST', [
                'source' => $source, 'status' => $status, 'view' => 'partywise',
            ] + ($source === 'di-wht' ? ['from_date' => '2025-01-01', 'to_date' => '2025-01-31'] : ['year' => '2025'])));
            $id = DB::table($table)->where('source', $source)->value('id');
            $controller->advanceReconciliationArchive($id);
            $manifest = $controller->reconciliationArchiveManifest($id)->getData(true);
            $this->assertSame($status, $manifest['filters']['status']);
            $csv = file_get_contents(\App\Services\PosReconciliationArchive::file($id));
            $this->assertStringContainsString($status === 'draft' ? 'Draft row' : 'Production row', $csv);
            if ($status === 'production') $this->assertStringContainsString('Archived production', $csv);
            $this->assertStringNotContainsString($status === 'draft' ? 'Production row' : 'Draft row', $csv);
            $this->assertStringNotContainsString('Sandbox row', $csv);
            $this->assertStringNotContainsString('Other tenant', $csv);
        }
        DB::table('companies')->where('id', 1)->update(['company_status' => 'suspended']);
        $this->assertFalse(\App\Services\PosReconciliationArchive::authorized(DB::table($table)->where('id', $id)->first()));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $controller->downloadReconciliationArchive($id);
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
