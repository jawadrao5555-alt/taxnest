<?php

namespace Tests\Feature\LiveOps;

use App\Models\AdminUser;
use App\Models\PosAgentDevice;
use App\Services\LiveOps\LiveOpsRemediationService;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class LiveOpsAdminAndRunnerTest extends LiveOpsTestCase
{
    public function test_admin_live_ops_requires_super_admin(): void
    {
        DB::table('admin_users')->insert([
            'name' => 'Staff',
            'email' => 'staff@taxnest.test',
            'password' => Hash::make('x'),
            'role' => 'support',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $staff = AdminUser::where('email', 'staff@taxnest.test')->first();
        $this->actingAs($staff, 'admin')->get('/admin/live-ops')->assertStatus(403);
        $this->post('/admin/live-ops/diagnose', [
            '_token' => csrf_token(),
            'operation' => 'BILLING_SUMMARY',
            'detail_page' => 2,
        ])->assertStatus(403);
    }

    public function test_super_admin_can_page_billing_company_detail_without_mutating_invoices(): void
    {
        config(['live_ops.limits.max_companies_in_report' => 1]);
        $a = $this->makeCompany('First Detail Shop');
        $b = $this->makeCompany('Second Detail Shop');
        $this->makeTxn($a, ['total_amount' => 200]);
        $this->makeTxn($b, ['total_amount' => 100]);
        $this->actingAsAdmin();
        $input = [
            '_token' => csrf_token(),
            'operation' => 'BILLING_SUMMARY',
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
        ];
        $first = $this->post('/admin/live-ops/diagnose', $input)->assertOk()
            ->assertSee('Next companies')->assertDontSee('Previous companies')->viewData('report');
        $second = $this->post('/admin/live-ops/diagnose', $input + ['detail_page' => 2])->assertOk()
            ->assertSee('Previous companies')->assertDontSee('Next companies')->viewData('report');
        $this->assertSame($first['data']['totals'], $second['data']['totals']);
        $this->assertSame([$a], array_column($first['data']['companies'], 'company_id'));
        $this->assertSame([$b], array_column($second['data']['companies'], 'company_id'));
        $this->assertSame(2, DB::table('pos_transactions')->count());
    }

    public function test_runner_api_daily_ops_without_company(): void
    {
        Config::set('live_ops.runner_token', str_repeat('c', 40));
        $this->makeCompany('Fleet Shop');
        $this->postJson('/api/live-ops/v1/diagnose', [
            'operation' => 'DAILY_OPS',
            'requester' => 'actions',
        ], [
            'X-Live-Ops-Token' => str_repeat('c', 40),
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('report.operation', 'DAILY_OPS')
            ->assertJsonPath('report.scope.company_id', null);
    }

    public function test_admin_index_and_company_diagnostic(): void
    {
        $id = $this->makeCompany('UI Shop');
        $this->actingAsAdmin()->get('/admin/live-ops')->assertOk()->assertSee('Live Ops')->assertSee('DAILY_OPS');
        $this->actingAsAdmin()->get('/admin/live-ops/company/'.$id)
            ->assertOk()
            ->assertSee('Diagnostic report')
            ->assertSee('UI Shop');
    }

    public function test_scoped_agent_health_report_distinguishes_unknown_offline_and_online_counters(): void
    {
        $company = $this->makeCompany('Synthetic Counter Shop');
        $other = $this->makeCompany('Other Counter Shop');
        $counter = PosAgentDevice::create([
            'company_id' => $company,
            'device_uid' => 'unobserved-counter',
        ]);
        PosAgentDevice::create([
            'company_id' => $other,
            'device_uid' => 'other-counter',
            'last_seen_at' => now()->subMinutes(5),
        ]);
        $this->actingAsAdmin();
        $input = [
            '_token' => csrf_token(),
            'operation' => 'AGENT_HEALTH',
            'company_id' => $company,
        ];

        $unobserved = $this->post('/admin/live-ops/diagnose', $input)
            ->assertOk()
            ->assertViewHas('agentHealthReport.overall', 'UNKNOWN')
            ->assertSeeText('Counter 1: UNKNOWN')
            ->assertDontSee('other-counter');
        $this->assertFalse($unobserved->viewData('report')['data']['devices'][0]['online']);
        $this->assertNull($unobserved->viewData('report')['data']['devices'][0]['last_seen_at']);

        $counter->update(['last_seen_at' => now()->subMinutes(5)]);
        $this->post('/admin/live-ops/diagnose', $input)
            ->assertOk()
            ->assertViewHas('agentHealthReport.overall', 'ATTENTION')
            ->assertSeeText('Counter 1: OFFLINE');

        $counter->update(['last_seen_at' => now()]);
        $this->post('/admin/live-ops/diagnose', $input)
            ->assertOk()
            ->assertViewHas('agentHealthReport.overall', 'GREEN')
            ->assertSeeText('Counter 1: ONLINE');
    }

    public function test_company_lookup_filters_by_product_and_links_to_scoped_reports(): void
    {
        $this->makeCompany('Synthetic PRA Lookup');
        $fbr = $this->makeCompany('Synthetic FBR Lookup', ['product_type' => 'fbrpos']);
        $di = $this->makeCompany('Synthetic DI Lookup', ['product_type' => 'di']);

        $this->actingAsAdmin()->get('/admin/live-ops?search=Synthetic&product=fbrpos')
            ->assertOk()
            ->assertSee('Synthetic FBR Lookup')
            ->assertSee(route('saas.admin.live-ops.fbr-reconciliation', $fbr))
            ->assertDontSee('Synthetic PRA Lookup')
            ->assertDontSee('Synthetic DI Lookup');
        $this->get('/admin/live-ops?search=Synthetic&product=di')
            ->assertOk()
            ->assertSee(route('saas.admin.dashboard.detail', ['metric' => 'di_invoices', 'company_id' => $di]))
            ->assertDontSee('Synthetic FBR Lookup');
    }

    public function test_missing_report_history_is_distinct_from_empty_audit_history(): void
    {
        $admin = $this->actingAsAdmin();
        $schema = \Illuminate\Support\Facades\Schema::getFacadeRoot();
        $proxy = \Mockery::mock($schema);
        $proxy->shouldReceive('hasTable')->andReturnUsing(
            static function (string $table) use ($schema): bool {
                return $table === 'live_ops_diagnostic_reports'
                    ? false
                    : $schema->hasTable($table);
            }
        );
        \Illuminate\Support\Facades\Schema::swap($proxy);
        try {
            $admin->get('/admin/live-ops')->assertOk()
                ->assertSee('History unavailable. The number of records is unknown.')
                ->assertDontSee('No diagnostic reports yet.')
                ->assertSee('No audit events yet.');
        } finally {
            \Illuminate\Support\Facades\Schema::swap($schema);
        }
    }

    public function test_empty_history_explains_each_section_without_enabling_actions(): void
    {
        $this->actingAsAdmin()->get('/admin/live-ops')->assertOk()
            ->assertSee('No diagnostic reports yet.')
            ->assertSee('No remediation requests yet.')
            ->assertSee('No agent commands yet.')
            ->assertSee('No audit events yet.')
            ->assertSee('Propose remediation (does not execute)')
            ->assertSee('tn-live-ops');
        $this->assertSame(0, DB::table('live_ops_remediation_requests')->count());
        $this->assertSame(0, DB::table('live_ops_agent_commands')->count());
    }

    public function test_bounded_history_lists_disclose_older_retained_records_without_reading_them(): void
    {
        $now = now();
        foreach (range(1, 21) as $id) {
            DB::table('live_ops_diagnostic_reports')->insert([
                'report_id' => 'report-'.$id,
                'operation' => 'SERVER_HEALTH',
                'artifact_digest' => str_repeat((string) ($id % 10), 64),
                'result_count' => 0,
                'created_at' => $now->copy()->addSeconds($id),
                'updated_at' => $now->copy()->addSeconds($id),
            ]);
        }
        foreach (range(1, 31) as $id) {
            DB::table('live_ops_audit_events')->insert([
                'event_type' => 'diagnose',
                'operation' => 'SERVER_HEALTH',
                'created_at' => $now->copy()->addSeconds($id),
                'updated_at' => $now->copy()->addSeconds($id),
            ]);
        }

        $response = $this->actingAsAdmin()->get('/admin/live-ops')->assertOk()
            ->assertSee('Earlier diagnostic reports omitted')
            ->assertSee('Earlier audit events omitted')
            ->assertSee('Showing the latest 20 retained records')
            ->assertSee('Showing the latest 30 retained records');

        $this->assertCount(20, $response->viewData('recentReports'));
        $this->assertCount(30, $response->viewData('recentAudit'));
        $this->assertFalse($response->viewData('recentReports')->contains('report_id', 'report-1'));
        $this->assertTrue($response->viewData('recentReports')->contains('report_id', 'report-21'));
        $this->assertTrue($response->viewData('historyCoverage')['reports']['omitted']);
        $this->assertTrue($response->viewData('historyCoverage')['audit']['omitted']);
    }

    public function test_admin_propose_approve_execute_flow(): void
    {
        $id = $this->makeCompany('Fix Shop');
        $this->actingAsAdmin()->post('/admin/live-ops/propose', [
            '_token' => csrf_token(),
            'action' => 'REFRESH_OPERATIONAL_STATE',
            'company_id' => $id,
            'proposal' => 'refresh please',
            'idempotency_key' => 'ui-1',
        ])->assertRedirect();

        $actionId = DB::table('live_ops_remediation_requests')->value('action_id');
        $this->assertNotEmpty($actionId);

        $this->actingAsAdmin()->post('/admin/live-ops/remediation/'.$actionId.'/approve', [
            '_token' => csrf_token(),
            'owner_approval_phrase' => LiveOpsRemediationService::APPROVAL_PHRASE,
            'execute_now' => '1',
        ])->assertRedirect();

        $this->assertSame('executed', DB::table('live_ops_remediation_requests')->where('action_id', $actionId)->value('status'));
    }

    public function test_runner_api_requires_token(): void
    {
        Config::set('live_ops.runner_token', str_repeat('a', 40));
        $this->postJson('/api/live-ops/v1/diagnose', [
            'operation' => 'AGENT_HEALTH',
        ])->assertStatus(401);
    }

    public function test_runner_api_diagnose_with_token(): void
    {
        Config::set('live_ops.runner_token', str_repeat('b', 40));
        $id = $this->makeCompany('API Shop');
        $this->postJson('/api/live-ops/v1/diagnose', [
            'operation' => 'COMPANY_HEALTH',
            'company_id' => $id,
            'requester' => 'actions',
        ], [
            'X-Live-Ops-Token' => str_repeat('b', 40),
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('report.data.company.id', $id);
    }

    public function test_runner_rejects_short_token_config(): void
    {
        Config::set('live_ops.runner_token', 'short');
        $this->postJson('/api/live-ops/v1/diagnose', [
            'operation' => 'AGENT_HEALTH',
        ], [
            'X-Live-Ops-Token' => 'short',
        ])->assertStatus(503);
    }

    public function test_safe_auto_deploy_requires_token_and_blocks_high_risk_paths(): void
    {
        Config::set('live_ops.runner_token', str_repeat('d', 40));
        $this->postJson('/api/live-ops/v1/safe-auto-deploy', [
            'pull_request_number' => 1,
            'head_sha' => str_repeat('a', 40),
            'paths' => ['public/js/pos-print-attempt.js'],
        ])->assertStatus(401);

        $this->postJson('/api/live-ops/v1/safe-auto-deploy', [
            'pull_request_number' => 1,
            'head_sha' => str_repeat('a', 40),
            'paths' => ['database/migrations/x.php'],
        ], [
            'X-Live-Ops-Token' => str_repeat('d', 40),
        ])->assertStatus(422)
            ->assertJsonPath('ok', false);
    }
}
