<?php

namespace Tests\Feature\Reporting;

use App\Services\Reporting\DiagnosticSourceCollection;
use App\Services\Reporting\DiagnosticSourceEvidence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DiagnosticSourceCollectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-07 12:00:00', 'UTC'));
        config(['app.timezone' => 'UTC', 'reporting_connector.timezone' => 'Asia/Karachi']);
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('product_type');
            $t->softDeletes();
        });
        DB::table('companies')->insert([
            ['id' => 1, 'name' => 'Synthetic observed PRA', 'product_type' => 'pos'],
            ['id' => 2, 'name' => 'Other observed PRA', 'product_type' => 'pos'],
            ['id' => 3, 'name' => 'Legacy observed Healthcare', 'product_type' => 'health'],
        ]);
        (require base_path('database/migrations/2026_12_10_040000_create_diagnostic_source_observations.php'))->up();
        Schema::create('pra_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->dateTime('created_at');
            $t->text('payload');
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_observer_skips_inapplicable_vertical_and_pilot_sources_without_recording_coverage(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->string('erps_vertical')->nullable();
            $t->string('pos_type')->nullable();
            $t->string('business_category')->nullable();
        });
        foreach (['school', 'future', 'health'] as $index => $vertical) {
            DB::table('companies')->insert(['id' => 4 + $index, 'product_type' => 'erps', 'name' => $vertical, 'erps_vertical' => $vertical]);
        }
        foreach (['retail', 'education', 'clinic'] as $index => $category) {
            DB::table('companies')->insert(['id' => 7 + $index, 'product_type' => 'fbrpos', 'name' => $category, 'pos_type' => $category]);
        }
        foreach (['health_bills' => [3, 4, 5, 6], 'school_fee_accounts' => [7, 8], 'hospital_invoices' => [7, 9]] as $table => $companies) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->integer('company_id');
                $t->dateTime('created_at');
            });
            foreach ($companies as $id) {
                DB::table($table)->insert(['company_id' => $id, 'created_at' => '2026-11-06 12:00:00']);
            }
        }
        $this->artisan('diagnostics:observe-sources')->assertExitCode(0);
        $observations = DB::table('diagnostic_source_observations');
        foreach (['health.billing' => [3, 6], 'fbrpos.school.accounts' => [8], 'fbrpos.hospital.invoices' => [9]] as $source => $ids) {
            $rows = (clone $observations)->where('source', $source)->orderBy('company_id');
            $this->assertSame($ids, $rows->pluck('company_id')->all());
            $this->assertSame(['OBSERVED'], $rows->pluck('status')->unique()->values()->all());
        }
        $this->assertDatabaseHas('diagnostic_source_observations', ['company_id' => 4, 'source' => 'health.platform_audit']);
        $this->expectException(\InvalidArgumentException::class);
        app(DiagnosticSourceCollection::class)->capture(4, 'health.billing', '2026-11-06', (string) Str::uuid());
    }

    public function test_scoped_observations_preserve_late_arrivals_and_same_run_is_idempotent(): void
    {
        DB::table('pra_logs')->insert([
            ['id' => 1, 'company_id' => 1, 'created_at' => '2026-11-05 20:00:00', 'payload' => 'PRIVATE-TOKEN'],
            ['id' => 2, 'company_id' => 2, 'created_at' => '2026-11-05 21:00:00', 'payload' => 'FOREIGN-PRIVATE'],
            ['id' => 3, 'company_id' => 1, 'created_at' => '2026-11-05 18:59:59', 'payload' => 'OUTSIDE-DATE'],
        ]);
        $collector = app(DiagnosticSourceCollection::class);
        $run = (string) Str::uuid();
        $collector->capture(1, 'pra.fiscal', '2026-11-06', $run);
        $collector->capture(1, 'pra.fiscal', '2026-11-06', $run);
        $this->assertSame(1, DB::table('diagnostic_source_observations')->count());
        $old = DB::table('diagnostic_source_observations')->sole();
        $this->assertSame(1, (int) $old->retained_rows);
        DB::table('pra_logs')->insert(['id' => 4, 'company_id' => 1, 'created_at' => '2026-11-06 05:00:00', 'payload' => 'PRIVATE-LATE']);
        $collector->capture(1, 'pra.fiscal', '2026-11-06', (string) Str::uuid());
        $this->assertSame(2, DB::table('diagnostic_source_observations')->count());
        $this->assertEquals($old, DB::table('diagnostic_source_observations')->find($old->id));
        $report = app(DiagnosticSourceEvidence::class)->read(['company_name' => 'Synthetic observed PRA', 'source' => 'pra.fiscal', 'date_from' => '2026-11-06'], [1]);
        $this->assertSame(2, $report['collection_observation']['retained_rows']);
        $this->assertFalse($report['collection_observation']['complete_collection_proven']);
        $foreign = $collector->latest(2, 'pra.fiscal', '2026-11-06', '2026-11-06');
        $this->assertSame('NOT_OBSERVED', $foreign['status']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($report));
        $this->assertSame(4, DB::table('pra_logs')->count());
    }

    public function test_daily_coverage_preserves_missing_failed_incompatible_and_late_arrival_receipts(): void
    {
        $collector = app(DiagnosticSourceCollection::class);
        foreach (['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
            $collector->capture(1, 'pra.fiscal', $date, (string) Str::uuid());
        }
        DB::table('diagnostic_source_observations')->where('business_date', '2026-11-04')->update(['status' => 'SOURCE_QUERY_FAILED']);
        DB::table('diagnostic_source_observations')->where('business_date', '2026-11-05')->update(['registry_version' => 0]);
        DB::table('pra_logs')->insert(['company_id' => 1, 'created_at' => '2026-11-05 22:00:00', 'payload' => 'PRIVATE']);
        $collector->capture(1, 'pra.fiscal', '2026-11-06', (string) Str::uuid());
        $collector->capture(2, 'pra.fiscal', '2026-11-07', (string) Str::uuid());
        $before = DB::table('diagnostic_source_observations')->get()->toJson();
        $r = $collector->latest(1, 'pra.fiscal', '2026-11-01', '2026-11-07')['daily_coverage'];
        $this->assertCount(7, $r['days']);
        $this->assertSame(['2026-11-03', '2026-11-06'], $r['measured_dates']);
        $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-07'], $r['missing_dates']);
        $this->assertSame(['2026-11-04', '2026-11-05'], $r['unavailable_or_failed_dates']);
        $this->assertSame('INCOMPATIBLE_REGISTRY', $r['days'][4]['status']);
        $this->assertSame(1, $r['days'][5]['retained_rows']);
        $this->assertFalse($r['all_dates_measured']);
        $this->assertFalse($r['complete_collection_proven']);
        $this->assertSame($before, DB::table('diagnostic_source_observations')->get()->toJson());
        $single = $collector->latest(1, 'pra.fiscal', '2026-11-03', '2026-11-03')['daily_coverage'];
        $this->assertTrue($single['all_dates_measured']);
        $this->assertFalse($single['complete_collection_proven']);
        $this->expectException(\InvalidArgumentException::class);
        $collector->latest(1, 'pra.fiscal', '2026-10-01', '2026-11-07');
    }

    public function test_missing_empty_and_legacy_health_sources_remain_distinct(): void
    {
        $collector = app(DiagnosticSourceCollection::class);
        $this->assertSame('NO_RETAINED_EVENTS', $collector->capture(1, 'pra.fiscal', '2026-11-06', (string) Str::uuid()));
        $this->assertSame('UNAVAILABLE', $collector->capture(3, 'health.audit', '2026-11-06', (string) Str::uuid()));
        $this->assertNull($collector->latest(3, 'health.audit', '2026-11-06', '2026-11-06')['retained_rows']);
        $this->assertSame(0, $collector->latest(1, 'pra.fiscal', '2026-11-06', '2026-11-06')['retained_rows']);
        $this->expectException(\InvalidArgumentException::class);
        $collector->capture(3, 'pra.fiscal', '2026-11-06', (string) Str::uuid());
    }

    public function test_backup_gap_is_explicitly_unavailable_and_never_inferred_from_global_state(): void
    {
        $collector = app(DiagnosticSourceCollection::class);
        $this->assertSame('UNAVAILABLE', $collector->capture(1, 'pos.backup_evidence', '2026-11-06', (string) Str::uuid()));

        $report = app(DiagnosticSourceEvidence::class)->read([
            'company_name' => 'Synthetic observed PRA',
            'source' => 'pos.backup_evidence',
            'date_from' => '2026-11-06',
        ], [1]);

        $this->assertSame('UNAVAILABLE', $report['status']);
        $this->assertSame('NO_TENANT_BOUND_RETAINED_SOURCE', $report['availability_reason']);
        $this->assertSame('UNAVAILABLE', $report['collection_observation']['status']);
        $this->assertFalse($report['coverage']['complete']);
        $this->assertFalse($report['coverage']['seven_day_complete']);
        $this->assertSame([], $report['rows']);
        $this->assertStringNotContainsString('healthy', strtolower(json_encode($report)));
    }

    public function test_scheduled_collection_retires_only_derived_old_observations(): void
    {
        $collector = app(DiagnosticSourceCollection::class);
        $collector->capture(1, 'pra.fiscal', '2026-11-06', (string) Str::uuid());
        DB::table('diagnostic_source_observations')->update(['collected_at' => '2026-10-30 01:00:00']);
        DB::table('pra_logs')->insert(['id' => 1, 'company_id' => 1, 'created_at' => '2026-10-01 01:00:00', 'payload' => 'RETAIN-SOURCE']);
        $this->artisan('diagnostics:observe-sources')->assertSuccessful();
        $this->assertSame(0, DB::table('diagnostic_source_observations')->where('collected_at', '<', '2026-10-31 12:00:00')->count());
        // Fifteen PRA sources per company and thirteen legacy-Healthcare sources,
        // including one explicit unavailable backup-evidence gap per product.
        $this->assertSame(43, DB::table('diagnostic_source_observations')->count());
        $this->assertDatabaseHas('diagnostic_source_observations', ['company_id' => 1, 'source' => 'pos.offline_samples', 'status' => 'UNAVAILABLE']);
        $this->assertDatabaseHas('diagnostic_source_observations', ['company_id' => 3, 'source' => 'health.federal', 'status' => 'UNAVAILABLE']);
        $this->assertDatabaseHas('diagnostic_source_observations', ['company_id' => 1, 'source' => 'pos.support_cases', 'status' => 'UNAVAILABLE']);
        $this->assertDatabaseHas('diagnostic_source_observations', ['company_id' => 1, 'source' => 'pos.live_ops', 'status' => 'UNAVAILABLE']);
        $this->assertDatabaseHas('diagnostic_source_observations', ['company_id' => 1, 'source' => 'pos.backup_evidence', 'status' => 'UNAVAILABLE']);
        $this->assertSame('RETAIN-SOURCE', DB::table('pra_logs')->sole()->payload);
        $this->expectException(\InvalidArgumentException::class);
        $collector->capture(1, 'pra.fiscal', '2026-10-01', (string) Str::uuid());
    }

    public function test_incompatible_observation_schema_does_not_erase_the_independent_source_result(): void
    {
        Schema::drop('diagnostic_source_observations');
        Schema::create('diagnostic_source_observations', fn (Blueprint $t) => $t->id());
        $report = app(DiagnosticSourceEvidence::class)->read(['company_name' => 'Synthetic observed PRA',
            'source' => 'pra.fiscal', 'date_from' => '2026-11-06'], [1]);
        $this->assertSame('COLLECTION_READ_FAILED', $report['collection_observation']['status']);
        $this->assertSame('NO_RETAINED_EVENTS', $report['status']);
        $this->assertFalse($report['coverage']['seven_day_complete']);
        $this->assertStringNotContainsString('select', json_encode($report));
    }

    public function test_operational_adapter_collection_is_scoped_and_preserves_print_rows(): void
    {
        Schema::create('pos_print_jobs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->dateTime('created_at');
            $t->string('result_outcome')->nullable();
            $t->text('error')->nullable();
        });
        DB::table('pos_print_jobs')->insert([
            ['id' => 10, 'company_id' => 1, 'created_at' => '2026-11-05 20:00:00', 'result_outcome' => 'failed', 'error' => 'PRIVATE-DEVICE'],
            ['id' => 11, 'company_id' => 2, 'created_at' => '2026-11-05 20:00:00', 'result_outcome' => 'printed', 'error' => 'FOREIGN-PRIVATE'],
        ]);
        $before = DB::table('pos_print_jobs')->orderBy('id')->get()->toJson();
        $collector = app(DiagnosticSourceCollection::class);
        $this->assertSame('OBSERVED', $collector->capture(1, 'pos.print_attempts', '2026-11-06', (string) Str::uuid()));
        $latest = $collector->latest(1, 'pos.print_attempts', '2026-11-06', '2026-11-06');
        $this->assertSame(1, $latest['retained_rows']);
        $this->assertSame(DiagnosticSourceEvidence::REGISTRY_VERSION, $latest['registry_version']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($latest));
        $this->assertSame($before, DB::table('pos_print_jobs')->orderBy('id')->get()->toJson());
    }
}
