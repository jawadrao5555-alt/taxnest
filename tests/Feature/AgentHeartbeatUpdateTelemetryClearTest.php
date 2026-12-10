<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;

/**
 * Task #1209 — self-update telemetry lifecycle on the agent heartbeat.
 *
 * A stuck update attempt (e.g. the v1.9.0 fixed-Temp-dir EPERM trap) is
 * recorded via update_target/stage/error fields. After a SUCCESSFUL update
 * the new agent never re-sends the old attempt's telemetry, so the heartbeat
 * must clear the stale columns once the reported version has reached (or
 * passed) the stored target — otherwise the shop looks stuck forever in
 * saas-admin. A shop still below the target must keep its telemetry.
 */
class AgentHeartbeatUpdateTelemetryClearTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->nullable();
            $table->string('pra_connection_mode')->nullable();
            $table->boolean('agent_enabled')->default(true);
            $table->boolean('agent_submits_pra')->default(false);
            $table->string('agent_api_key')->nullable();
            $table->string('agent_version')->nullable();
            $table->timestamp('agent_last_seen')->nullable();
            $table->string('agent_update_target')->nullable();
            $table->string('agent_update_stage')->nullable();
            $table->text('agent_update_error')->nullable();
            $table->timestamp('agent_update_at')->nullable();
            $table->boolean('fbr_pos_enabled')->default(false);
            $table->string('fbr_connection_mode')->nullable();
            $table->text('pos_printer_settings')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('pos_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('pra_invoice_number')->nullable();
            $table->string('pra_status')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_print_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('device_uid', 64)->nullable();
        });

        Schema::create('pos_agent_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('device_uid', 64);
            $table->string('hostname', 120)->nullable();
            $table->string('name', 60)->nullable();
            $table->string('agent_version', 32)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->json('printers')->nullable();
            $table->timestamp('printers_reported_at')->nullable();
            $table->string('receipt_printer')->nullable();
            $table->json('monitoring')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'device_uid']);
        });

        // agentUpdateInfo reads the cached GitHub latest-release info —
        // pre-seed the cache so no real HTTP call happens in tests.
        Cache::put('taxnest_agent_latest_release', ['tag' => null, 'assets' => [], 'available' => false, 'reason' => 'release_unavailable'], 600);
    }

    private function makeCompany(array $attrs = []): Company
    {
        return Company::query()->forceCreate(array_merge([
            'name' => 'EPERM Shop',
            'product_type' => 'pos',
            'agent_enabled' => true,
            'agent_api_key' => 'test-agent-key-1209',
            'agent_version' => '1.9.0',
            'agent_update_target' => '1.9.1',
            'agent_update_stage' => 'download',
            'agent_update_error' => 'EPERM, Permission denied: taxnest-agent-update',
            'agent_update_at' => now()->subHours(5),
        ], $attrs));
    }

    private function beat(string $version): void
    {
        $this->postJson('/api/agent/heartbeat', ['version' => $version], [
            'Authorization' => 'Bearer test-agent-key-1209',
        ])->assertOk();
    }

    public function test_reaching_target_version_clears_stale_update_telemetry(): void
    {
        $company = $this->makeCompany();

        $this->beat('1.9.1');

        $company->refresh();
        $this->assertSame('1.9.1', $company->agent_version);
        $this->assertNull($company->agent_update_target);
        $this->assertNull($company->agent_update_stage);
        $this->assertNull($company->agent_update_error);
        $this->assertNull($company->agent_update_at);
    }

    public function test_authenticated_heartbeat_identifies_pra_fiscal_device_for_agent_ui(): void
    {
        $this->makeCompany(['pra_connection_mode' => 'fiscal_device']);

        $this->postJson('/api/agent/heartbeat', ['version' => '1.13.15'], [
            'Authorization' => 'Bearer test-agent-key-1209',
        ])->assertOk()->assertJsonPath('company.product_type', 'pos')
          ->assertJsonPath('company.pra_connection_mode', 'fiscal_device')
          ->assertJsonPath('company.fbr_connection_mode', 'cloud');
    }

    public function test_passing_target_version_also_clears(): void
    {
        $company = $this->makeCompany();

        $this->beat('1.10.0');

        $company->refresh();
        $this->assertNull($company->agent_update_target);
        $this->assertNull($company->agent_update_error);
    }

    public function test_still_below_target_keeps_telemetry(): void
    {
        $company = $this->makeCompany();

        $this->beat('1.9.0');

        $company->refresh();
        $this->assertSame('1.9.1', $company->agent_update_target);
        $this->assertSame('download', $company->agent_update_stage);
        $this->assertNotNull($company->agent_update_error);
        $this->assertNotNull($company->agent_update_at);
    }

    public function test_fresh_failure_report_still_writes_telemetry(): void
    {
        $company = $this->makeCompany([
            'agent_update_target' => null,
            'agent_update_stage' => null,
            'agent_update_error' => null,
            'agent_update_at' => null,
        ]);

        $this->postJson('/api/agent/heartbeat', [
            'version' => '1.9.0',
            'update_target' => '1.9.1',
            'update_stage' => 'download',
            'update_error' => 'EPERM, Permission denied',
            'update_attempted_at' => now()->toISOString(),
        ], ['Authorization' => 'Bearer test-agent-key-1209'])->assertOk();

        $company->refresh();
        $this->assertSame('1.9.1', $company->agent_update_target);
        $this->assertSame('download', $company->agent_update_stage);
    }

    public function test_pending_invoice_poll_does_not_write_a_fresh_last_seen(): void
    {
        $company = $this->makeCompany([
            'agent_submits_pra' => false,
            'agent_last_seen' => now()->subSeconds(5),
        ]);
        $request = Request::create('/api/agent/pending-invoices', 'GET');
        $request->attributes->set('agent_company', $company);

        (new \App\Http\Controllers\AgentController())->pendingInvoices($request);

        $company->refresh();
        $this->assertEqualsWithDelta(
            now()->subSeconds(5)->timestamp,
            $company->agent_last_seen->timestamp,
            2,
            'A frequent poll must not rewrite a fresh last-seen timestamp'
        );
    }

    public function test_pending_invoice_poll_refreshes_an_old_last_seen(): void
    {
        $company = $this->makeCompany([
            'agent_submits_pra' => false,
            'agent_last_seen' => now()->subMinute(),
        ]);
        $oldTimestamp = $company->agent_last_seen->timestamp;
        $request = Request::create('/api/agent/pending-invoices', 'GET');
        $request->attributes->set('agent_company', $company);

        (new \App\Http\Controllers\AgentController())->pendingInvoices($request);

        $company->refresh();
        $this->assertGreaterThan($oldTimestamp, $company->agent_last_seen->timestamp);
    }

    public function test_heartbeat_stores_bounded_diagnostics_without_overwriting_printer_configuration(): void
    {
        $company = $this->makeCompany([
            'pos_printer_settings' => [
                'receipt_printer' => 'Counter thermal',
                'silent_print_enabled' => true,
            ],
        ]);

        $this->postJson('/api/agent/heartbeat', [
            'version' => '1.9.0',
            'agent_diagnostics' => [
                'process_online' => false,
                'printer' => ['printing_enabled' => true, 'printers_reported' => 999, 'healthy' => false],
                'fiscal_connectivity' => ['state' => 'reachable', 'checked_at' => '2026-08-01T11:58:00Z'],
                'queue' => ['pending_callbacks' => 100001, 'last_sync_at' => '2026-08-01T11:57:00Z'],
            ],
        ], ['Authorization' => 'Bearer test-agent-key-1209'])->assertOk();

        $settings = (array) $company->fresh()->pos_printer_settings;
        $this->assertSame('Counter thermal', $settings['receipt_printer']);
        $this->assertTrue($settings['silent_print_enabled']);
        $this->assertTrue($settings['agent_diagnostics']['process_online'], 'an authenticated heartbeat proves process liveness');
        $this->assertSame(100, $settings['agent_diagnostics']['printer']['printers_reported']);
        $this->assertSame(100000, $settings['agent_diagnostics']['queue']['pending_callbacks']);
        $this->assertSame('reachable', $settings['agent_diagnostics']['fiscal_connectivity']['state']);
    }

    public function test_old_agent_heartbeat_does_not_create_or_rewrite_diagnostics(): void
    {
        $company = $this->makeCompany([
            'pos_printer_settings' => ['receipt_printer' => 'Existing thermal'],
        ]);
        $this->beat('1.9.0');

        $settings = (array) $company->fresh()->pos_printer_settings;
        $this->assertSame(['receipt_printer' => 'Existing thermal'], $settings);
    }

    public function test_each_counter_retains_its_own_bounded_sync_and_update_observations(): void
    {
        $company = $this->makeCompany([
            'agent_update_target' => null,
            'agent_update_stage' => null,
            'agent_update_error' => null,
            'agent_update_at' => null,
        ]);
        $other = $this->makeCompany([
            'name' => 'Other Tenant',
            'agent_api_key' => 'other-device-monitoring-key',
            'agent_update_target' => null,
            'agent_update_stage' => null,
            'agent_update_error' => null,
            'agent_update_at' => null,
        ]);

        $beat = function (string $key, array $payload): void {
            $this->postJson('/api/agent/heartbeat', $payload, [
                'Authorization' => 'Bearer '.$key,
            ])->assertOk();
        };

        $beat('test-agent-key-1209', [
            'device_uid' => 'counter-a',
            'version' => '1.9.0',
            'update_target' => '2.0.0',
            'update_stage' => 'download',
            'update_error' => 'private local path must not enter device monitoring',
            'update_attempted_at' => '2026-08-01T11:58:00Z',
            'agent_diagnostics' => [
                'queue' => ['pending_callbacks' => 4, 'last_sync_at' => '2026-08-01T11:57:00Z'],
            ],
        ]);
        $beat('test-agent-key-1209', [
            'device_uid' => 'counter-b',
            'version' => '1.8.0',
            'agent_diagnostics' => [
                'queue' => ['pending_callbacks' => 9, 'last_sync_at' => '2026-08-01T10:00:00Z'],
            ],
        ]);
        $beat('other-device-monitoring-key', [
            'device_uid' => 'counter-a',
            'version' => '3.0.0',
            'agent_diagnostics' => [
                'queue' => ['pending_callbacks' => 1, 'last_sync_at' => '2026-08-01T09:00:00Z'],
            ],
        ]);

        $counterA = \App\Models\PosAgentDevice::where('company_id', $company->id)
            ->where('device_uid', 'counter-a')->firstOrFail();
        $counterB = \App\Models\PosAgentDevice::where('company_id', $company->id)
            ->where('device_uid', 'counter-b')->firstOrFail();
        $otherCounterA = \App\Models\PosAgentDevice::where('company_id', $other->id)
            ->where('device_uid', 'counter-a')->firstOrFail();

        $this->assertSame(4, $counterA->monitoring['pending_callbacks']);
        $this->assertSame('2026-08-01T11:57:00+00:00', $counterA->monitoring['last_successful_sync_at']);
        $this->assertSame('2.0.0', $counterA->monitoring['update']['target']);
        $this->assertSame('download', $counterA->monitoring['update']['stage']);
        $this->assertStringNotContainsString('private local path', json_encode($counterA->monitoring));
        $this->assertSame(9, $counterB->monitoring['pending_callbacks']);
        $this->assertSame('2026-08-01T10:00:00+00:00', $counterB->monitoring['last_successful_sync_at']);
        $this->assertSame(1, $otherCounterA->monitoring['pending_callbacks']);

        // Invalid diagnostics retain the last useful value for this device;
        // they must not coerce to zero or affect another counter or tenant.
        foreach (['private-marker', -2] as $invalidPendingCallbacks) {
            $beat('test-agent-key-1209', [
                'device_uid' => 'counter-a',
                'version' => '1.9.0',
                'agent_diagnostics' => [
                    'queue' => ['pending_callbacks' => $invalidPendingCallbacks],
                ],
            ]);
        }
        $counterA->refresh();
        $counterB->refresh();
        $otherCounterA->refresh();
        $companySettings = (array) $company->fresh()->pos_printer_settings;
        $otherSettings = (array) $other->fresh()->pos_printer_settings;
        $this->assertSame(9, $companySettings['agent_diagnostics']['queue']['pending_callbacks'],
            'Malformed counter telemetry must not turn the company diagnostic into a false zero.');
        $this->assertSame(1, $otherSettings['agent_diagnostics']['queue']['pending_callbacks']);
        $this->assertSame(4, $counterA->monitoring['pending_callbacks']);
        $this->assertSame(9, $counterB->monitoring['pending_callbacks']);
        $this->assertSame(1, $otherCounterA->monitoring['pending_callbacks']);

        // A successful update clears only this counter's attempt. Omitting a
        // new sync timestamp retains its last known successful sync.
        $beat('test-agent-key-1209', [
            'device_uid' => 'counter-a',
            'version' => '2.0.0',
            'agent_diagnostics' => ['queue' => ['pending_callbacks' => 0]],
        ]);

        $counterA->refresh();
        $counterB->refresh();
        $otherCounterA->refresh();
        $this->assertSame(0, $counterA->monitoring['pending_callbacks']);
        $this->assertSame('2026-08-01T11:57:00+00:00', $counterA->monitoring['last_successful_sync_at']);
        $this->assertArrayNotHasKey('update', $counterA->monitoring);
        $this->assertSame(9, $counterB->monitoring['pending_callbacks']);
        $this->assertSame(1, $otherCounterA->monitoring['pending_callbacks']);
    }

    public function test_monitoring_schema_failure_does_not_fail_agent_heartbeat(): void
    {
        $company = $this->makeCompany();
        Schema::shouldReceive('hasColumn')->andReturnUsing(function (string $table, string $column): bool {
            if ($table === 'pos_agent_devices' && $column === 'monitoring') {
                throw new \RuntimeException('transient schema lookup failure');
            }

            return true;
        });
        Schema::shouldReceive('hasTable')->andReturnUsing(
            fn (string $table): bool => $table === 'pos_agent_devices'
        );

        $this->postJson('/api/agent/heartbeat', [
            'device_uid' => 'counter-a',
            'version' => '1.9.0',
            'agent_diagnostics' => ['queue' => ['pending_callbacks' => 3]],
        ], ['Authorization' => 'Bearer test-agent-key-1209'])->assertOk();

        $this->assertNotNull($company->fresh()->agent_last_seen);
    }

    public function test_authenticated_offline_sample_upload_is_durable_idempotent_and_preserves_settings(): void
    {
        (require database_path('migrations/2026_12_22_090000_create_pra_diagnostic_samples.php'))->up();
        $company = $this->makeCompany(['pos_printer_settings'=>['receipt_printer'=>'Counter-A','silent_print_enabled'=>true]]);
        $this->makeCompany(['agent_api_key'=>'other-synthetic-key']);
        $payload = ['device_uid'=>'synthetic-device','diagnostic_evidence'=>['version'=>1,'stream_id'=>'11111111-1111-4111-8111-111111111111',
            'events'=>[['sequence'=>1,'at'=>'2026-11-01T01:02:03.456Z','pending_callbacks'=>4,'raw_error'=>'PRIVATE']]]];
        $this->postJson('/api/agent/heartbeat', $payload)->assertUnauthorized();
        foreach ([1,2] as $retry) $this->postJson('/api/agent/heartbeat', $payload, ['Authorization'=>'Bearer test-agent-key-1209'])
            ->assertOk()->assertJsonPath('diagnostic_evidence_ack.accepted', [1]);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('pra_diagnostic_samples')->count());
        $this->assertSame($company->id, \Illuminate\Support\Facades\DB::table('pra_diagnostic_samples')->value('company_id'));
        $this->assertSame(['receipt_printer'=>'Counter-A','silent_print_enabled'=>true], $company->fresh()->pos_printer_settings);
        Schema::drop('pra_diagnostic_samples');
        $this->postJson('/api/agent/heartbeat', $payload, ['Authorization'=>'Bearer test-agent-key-1209'])
            ->assertOk()->assertJsonPath('diagnostic_evidence_ack.status', 'unavailable')->assertJsonPath('diagnostic_evidence_ack.accepted', []);
        $this->beat('1.9.0');
    }

}
