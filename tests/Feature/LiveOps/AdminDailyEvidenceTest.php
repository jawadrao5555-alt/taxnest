<?php

namespace Tests\Feature\LiveOps;

use App\Services\LiveOps\AdminDailyEvidence;
use App\Services\LiveOps\ProbeHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

class AdminDailyEvidenceTest extends LiveOpsTestCase
{
    public function test_daily_lab_and_hr_activity_is_healthcare_only_and_never_exposes_personnel_or_patient_fields(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->string('erps_vertical')->nullable());
        foreach (['health_lab_orders' => 'created_at', 'health_attendance_punches' => 'punched_at'] as $table => $stamp) {
            Schema::create($table, function (Blueprint $table) use ($stamp) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->timestamp($stamp);
                $table->string('private_note')->nullable();
            });
        }
        $health = $this->makeCompany('Health', ['product_type' => 'erps', 'erps_vertical' => 'health']);
        $legacy = $this->makeCompany('Legacy health', ['product_type' => 'health']);
        $school = $this->makeCompany('School', ['product_type' => 'erps', 'erps_vertical' => 'school']);
        // A later school event must affect neither healthcare maximum.
        // Use one report date even if the test crosses a second or midnight.
        $date = now()->toDateString();
        foreach ([
            [$health, '10:00:00', '10:20:00'],
            [$legacy, '10:10:00', '10:05:00'],
            [$school, '11:00:00', '11:00:00'],
        ] as [$company, $labTime, $punchTime]) {
            DB::table('health_lab_orders')->insert(['company_id' => $company, 'created_at' => "$date $labTime", 'private_note' => 'private patient']);
            DB::table('health_attendance_punches')->insert(['company_id' => $company, 'punched_at' => "$date $punchTime", 'private_note' => 'private staff']);
        }

        $sources = app(AdminDailyEvidence::class)->read(['date_from' => $date, 'date_to' => $date])['sources'];
        $this->assertSame(['state' => 'Recorded', 'count' => 2, 'latest' => "$date 10:10:00"], $sources['health.lab_orders']);
        $this->assertSame(['state' => 'Recorded', 'count' => 2, 'latest' => "$date 10:20:00"], $sources['health.hr_punches']);
        $this->assertStringNotContainsString('private', json_encode($sources));
    }

    public function test_healthcare_shared_audit_evidence_excludes_other_erp_verticals(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->string('erps_vertical')->nullable());
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->timestamp('created_at');
        });
        $health = $this->makeCompany('Health', ['product_type' => 'erps', 'erps_vertical' => 'health']);
        $legacyHealth = $this->makeCompany('Legacy health', ['product_type' => 'health']);
        $school = $this->makeCompany('School', ['product_type' => 'erps', 'erps_vertical' => 'school']);
        foreach ([$health, $legacyHealth, $school] as $company) {
            DB::table('audit_logs')->insert(['company_id' => $company, 'created_at' => now()]);
        }

        $date = now()->toDateString();
        $source = app(AdminDailyEvidence::class)->read(['date_from' => $date, 'date_to' => $date])['sources']['health.platform_audit'];
        $this->assertSame('Recorded', $source['state']);
        $this->assertSame(2, $source['count']);
    }

    public function test_shared_product_tables_are_inspected_once_per_report_and_counts_are_bounded(): void
    {
        $company = $this->makeCompany('Synthetic');
        $date = now()->toDateString();
        $row = ['company_id' => $company, 'created_at' => now(), 'status' => 'completed'];
        for ($i = 0; $i < 50; $i++) {
            DB::table('pos_transactions')->insert(array_fill(0, 100, $row));
        }
        $scope = ['date_from' => $date, 'date_to' => $date];
        $reader = app(AdminDailyEvidence::class);
        $first = $reader->read($scope)['sources']['pos.sales'];
        $this->assertSame('Recorded', $first['state']);
        $this->assertSame(5000, $first['count']);
        $this->assertNotNull($first['latest']);
        $this->makeTxn($company);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $limited = $reader->read($scope)['sources']['pos.sales'];
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame(['state' => 'Limited', 'count' => 5000, 'latest' => null], $limited);
        $metadata = array_filter($queries, static function (array $query): bool {
            $sql = strtolower($query['query'].' '.implode(' ', $query['bindings']));
            return str_contains($sql, 'audit_logs') && (str_contains($sql, 'pragma_table') || str_contains($sql, 'information_schema.columns'));
        });
        $this->assertCount(1, $metadata);
    }

    public function test_shareable_summary_explains_missing_and_capped_evidence_without_private_fields(): void
    {
        $report = ['scope' => ['date_from' => '2026-12-05', 'date_to' => '2026-12-05'],
            'timestamp' => '2026-12-06T10:00:00Z', 'data' => ['fleet_scope' => ['eligible' => 0]]];
        $evidence = [
            'samples' => [['date' => '2026-12-05', 'missing' => 17, 'events' => []]],
            'sources' => ['private-table' => ['state' => 'Limited']],
            'timeline' => ['private-service' => null],
        ];
        $summary = app(\App\Services\LiveOps\PlainDailyReport::class)->build($report, $evidence);
        foreach (['en', 'ur', 'roman'] as $language) {
            $lines = implode(' ', $summary[$language]['items']);
            $this->assertStringContainsString('17', $lines);
            $this->assertStringContainsString('5,000', $lines);
            $this->assertCount(3, $summary[$language]['items']);
            $this->assertStringNotContainsString('private', $lines);
        }
    }

    public function test_shareable_languages_use_only_safe_facts(): void
    {
        $report = ['scope' => ['date_from' => '2026-12-05', 'date_to' => '2026-12-05'], 'timestamp' => '2026-12-06T10:00:00Z',
            'data' => ['fleet_scope' => ['eligible' => 1], 'owner_company_cards' => [['name' => 'private shop', 'agent' => 'OFFLINE', 'failed_print_jobs' => 2, 'issues_line' => 'private receipt']]]];
        $dailyEvidence = ['samples' => [['date' => '2026-12-05', 'events' => ['14:30 · Worker stale private error']]]];
        $plain = app(\App\Services\LiveOps\PlainDailyReport::class)->build($report, $dailyEvidence);
        $this->assertSame(['en', 'ur', 'roman'], array_keys($plain));
        $this->assertStringContainsString('15:00', $plain['en']['header']);
        $this->assertStringContainsString('پرنٹ', implode(' ', $plain['ur']['items']));
        $this->assertStringContainsString('14:30', implode(' ', $plain['roman']['items']));
        $this->assertStringNotContainsString('private', json_encode($plain));
        $html = view('saas-admin.live-ops.plain-daily', compact('report', 'dailyEvidence'))->render();
        $this->assertStringContainsString('Copy summary', $html);
        $this->assertStringNotContainsString('private', $html);
    }

    public function test_shareable_summary_discloses_truncated_history_without_copying_event_details(): void
    {
        $report = ['scope' => ['date_from' => '2026-12-05', 'date_to' => '2026-12-05'],
            'timestamp' => '2026-12-06T10:00:00Z', 'data' => ['fleet_scope' => ['eligible' => 0]]];
        $day = ['day' => '2026-12-05', 'failed' => 0, 'missing' => 0, 'omitted' => 0];
        $sample = ['date' => '2026-12-05', 'missing' => 0, 'omitted' => 0, 'events' => []];
        $cases = [
            ['history' => ['partial' => true, 'days' => [$day + ['private' => 'probe detail']]]],
            ['history' => ['partial' => false, 'days' => [array_replace($day, ['omitted' => 3, 'private' => 'probe detail'])]]],
            ['samples' => [array_replace($sample, ['omitted' => 2, 'private' => 'server detail'])]],
            ['timeline' => ['Release record updated' => ['limited' => true, 'events' => ['private release detail']]]],
        ];

        foreach ($cases as $evidence) {
            $summary = app(\App\Services\LiveOps\PlainDailyReport::class)->build($report, $evidence);
            $this->assertStringContainsString('partial or truncated', implode(' ', $summary['en']['items']));
            $this->assertStringContainsString('جزوی یا محدود', implode(' ', $summary['ur']['items']));
            $this->assertStringContainsString('adhoora ya limited', implode(' ', $summary['roman']['items']));
            $this->assertStringNotContainsString('private', json_encode($summary));
        }

        $complete = app(\App\Services\LiveOps\PlainDailyReport::class)->build($report, [
            'history' => ['partial' => false, 'days' => [$day]],
            'samples' => [$sample],
            'timeline' => ['Release record updated' => ['limited' => false, 'events' => []]],
        ]);
        $this->assertStringNotContainsString('partial or truncated', implode(' ', $complete['en']['items']));
    }

    public function test_sample_capture_resumes_after_a_malformed_day_without_backfilling_it(): void
    {
        $day = \Illuminate\Support\Carbon::parse('2026-12-09', 'Asia/Karachi');
        $this->travelTo($day->copy()->addMinutes(6));
        $cache = app('cache')->store();
        $key = 'live-ops.samples.2026-12-09';
        $cache->put($key, 'invalid-day');
        $service = app(\App\Services\LiveOps\PlatformSamples::class);
        $service->capture();
        $this->assertSame([1], array_keys($cache->get($key)));
        $report = $service->history($day, $day)[0];
        $this->assertSame(1, $report['missing']);
        $this->assertStringContainsString('00:06', implode(' ', $report['events']));
        $this->travelBack();
    }

    public function test_sample_history_uses_only_valid_slots_for_events_and_peaks(): void
    {
        $day = \Illuminate\Support\Carbon::parse('2026-12-09', 'Asia/Karachi');
        $this->travelTo($day->copy()->addMinutes(15));
        $row = ['worker' => 'current', 'scheduler' => 'current', 'mail' => 'unknown', 'ping' => 1];
        app('cache')->store()->put('live-ops.samples.2026-12-09', [
            ['time' => '00:01', 'worker' => 'private-marker', 'memory' => 99] + $row,
            ['time' => '00:17', 'memory' => 98] + $row,
            ['time' => '00:11', 'memory' => 120, 'jobs' => 2.5, 'uptime' => 90.5] + $row,
            ['time' => '00:15', 'memory' => 40, 'jobs' => 0, 'uptime' => 30] + $row,
            ['time' => '00:20', 'memory' => 97] + $row,
        ]);
        $report = app(\App\Services\LiveOps\PlatformSamples::class)->history($day, $day)[0];
        $this->assertSame(2, $report['missing']);
        $this->assertSame('40 at 00:15', $report['peaks']['RAM %']);
        $this->assertSame('0 at 00:15', $report['peaks']['Queued rows']);
        $this->assertStringNotContainsString('private-marker', json_encode($report));
        $this->assertStringNotContainsString('uptime decreased', json_encode($report));
        $this->travelBack();
    }

    public function test_scheduled_history_records_gaps_and_worker_recovery_without_mail_details(): void
    {
        $this->travelTo(now()->startOfDay()->addHour());
        $service = app(\App\Services\LiveOps\PlatformSamples::class);
        \App\Models\SystemSetting::set('queue_last_heartbeat', now()->subHour()->toDateTimeString());
        \App\Models\SystemSetting::set('mail_health_failure', 'private error');
        $service->capture();
        $this->travel(10)->minutes();
        \App\Models\SystemSetting::set('queue_last_heartbeat', now()->toDateTimeString());
        $service->capture();
        $day = $service->history(now()->startOfDay(), now())[0];
        $this->assertSame(13, $day['missing']);
        $this->assertStringContainsString('Worker stale', implode(' ', $day['events']));
        $this->assertStringContainsString('Worker current', implode(' ', $day['events']));
        $this->assertStringNotContainsString('private error', json_encode($day));
        $this->travelBack();
    }

    public function test_rotated_probes_distinguish_silence_failure_and_recovery(): void
    {
        $dir = sys_get_temp_dir().'/probe-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $file = $dir.'/uptime-watch.log-20250102.gz';
        $line = fn ($t, $kind) => "2025-01-01 $t:00 | edge=private | origin=- | $kind\n";
        file_put_contents($file, gzencode($line('00:00', 'OK').$line('00:04', 'ORIGIN-DOWN').$line('00:06', 'OK').$line('00:08', 'private')));
        try {
            $date = now()->parse('2025-01-01');
            $report = app(ProbeHistory::class)->read($date, $date, $dir);
            $day = $report['days'][0];
            $this->assertTrue($report['partial']);
            $this->assertSame(717, $day['missing']);
            $this->assertSame(1, $day['failed']);
            $this->assertSame(2, $day['ok']);
            $this->assertSame(['OK', 'No observation', 'ORIGIN-DOWN', 'OK', 'No observation'], array_column($day['changes'], 'state'));
            $this->assertStringNotContainsString('private', json_encode($report));
        } finally {
            unlink($file);
            rmdir($dir);
        }
    }

    public function test_reordered_failures_do_not_invent_a_state_change(): void
    {
        $dir = sys_get_temp_dir().'/probe-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $file = $dir.'/uptime-watch.log';
        $line = fn ($minute, $kind) => "2025-01-01 00:$minute:00 | edge | origin | $kind\n";
        file_put_contents($file, $line('00', 'ORIGIN-DOWN').$line('01', 'ORIGIN-TLS-INVALID')
            .$line('02', 'ORIGIN-TLS-INVALID').$line('03', 'ORIGIN-DOWN').$line('04', 'OK'));
        try {
            $date = now()->parse('2025-01-01');
            $day = app(ProbeHistory::class)->read($date, $date, $dir)['days'][0];
            $this->assertSame(4, $day['failed']);
            $this->assertSame(1, $day['ok']);
            $this->assertSame(['00:00', '00:04', '00:06'], array_column($day['changes'], 'at'));
            $this->assertSame(['ORIGIN-DOWN, ORIGIN-TLS-INVALID', 'OK', 'No observation'], array_column($day['changes'], 'state'));
        } finally {
            unlink($file);
            rmdir($dir);
        }
    }

    public function test_split_probe_line_cannot_invent_recovery_or_hide_next_failure(): void
    {
        $dir = sys_get_temp_dir().'/probe-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $file = $dir.'/uptime-watch.log';
        file_put_contents($file, str_repeat('x', 4095)."2025-01-01 00:00:00 | edge | origin | OK\n"
            ."2025-01-01 00:02:00 | edge | origin | ORIGIN-DOWN\n");
        try {
            $date = now()->parse('2025-01-01');
            $report = app(ProbeHistory::class)->read($date, $date, $dir);
            $this->assertSame(0, $report['days'][0]['ok']);
            $this->assertSame(1, $report['days'][0]['failed']);
            $this->assertSame(719, $report['days'][0]['missing']);
            $this->assertTrue($report['partial']);
        } finally {
            unlink($file);
            rmdir($dir);
        }
    }

    public function test_admin_evidence_filters_products_dates_and_sensitive_fields(): void
    {
        $a = $this->makeCompany('Shop');
        $b = $this->makeCompany('DI', ['product_type' => 'di']);
        $this->makeTxn($a);
        $this->makeTxn($b);
        $this->makeTxn($a, ['created_at' => now()->subDays(3)]);
        DB::table('failed_jobs')->insert(['failed_at' => now(), 'exception' => 'private stack', 'payload' => 'private payload']);
        DB::table('failed_jobs')->insert(['failed_at' => now()->subDays(2)]);
        $date = now()->toDateString();
        $report = app(AdminDailyEvidence::class)->read(['date_from' => $date, 'date_to' => $date]);
        $this->assertSame(1, $report['sources']['pos.sales']['count']);
        $this->assertSame('Unavailable', $report['sources']['di.sales']['state']);
        $this->assertCount(1, $report['timeline']['Failed job']['events']);
        $this->assertStringNotContainsString('private', json_encode($report));
        $this->actingAsAdmin()->post(route('saas.admin.live-ops.diagnose'), ['operation' => 'DAILY_OPS'])
            ->assertOk()->assertSee('Availability history')->assertSee('Automatic product activity checks')->assertSee('Daily snapshot');
    }
}
