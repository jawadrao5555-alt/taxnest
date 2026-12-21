<?php

namespace Tests\Feature\LiveOps;

use App\Models\AdminUser;
use App\Services\Reporting\DiagnosticSourceEvidence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class LiveOpsProductDiagnosticsTest extends LiveOpsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00', 'Asia/Karachi'));
        Schema::table('companies', function (Blueprint $table) {
            $table->string('erps_vertical')->nullable();
            $table->string('pos_type')->nullable();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
        });
        Schema::table('pos_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id')->nullable();
        });
    }

    public function test_scope_is_resolved_from_company_and_foreign_branch_is_rejected_before_reading(): void
    {
        $company = $this->makeCompany('Synthetic PRA');
        $other = $this->makeCompany('Foreign PRA');
        $branch = $this->branch($company, 'Main Branch');
        $otherBranch = $this->branch($other, 'Foreign Branch');

        $visible = DB::table('pos_transactions')->insertGetId([
            'company_id' => $company, 'branch_id' => $branch, 'created_at' => '2026-12-04 08:00:00',
        ]);
        $hidden = DB::table('pos_transactions')->insertGetId([
            'company_id' => $other, 'branch_id' => $otherBranch, 'created_at' => '2026-12-04 09:00:00',
        ]);
        DB::table('pra_logs')->insert([
            ['company_id' => $company, 'transaction_id' => $visible, 'created_at' => '2026-12-04 08:02:00'],
            ['company_id' => $company, 'transaction_id' => $hidden, 'created_at' => '2026-12-04 09:02:00'],
            ['company_id' => $other, 'transaction_id' => $visible, 'created_at' => '2026-12-04 09:03:00'],
        ]);

        $this->actingAsAdmin()->get('/admin/live-ops?search=Synthetic&product=pos')
            ->assertSee(route('saas.admin.live-ops.product-company', ['id' => $company, 'product' => 'pos']))
            ->assertSee(route('saas.admin.live-ops.company', $company));
        $response = $this->get($this->path($company, 'pos', ['branch_id' => $branch]))
            ->assertOk()->assertSee('Main Branch')->assertDontSee('Foreign Branch');
        $this->assertSame(1, $response->viewData('report')['measurements'][1]['count']);
        $this->assertSame('2026-12-04 08:02:00', $response->viewData('report')['measurements'][1]['latest_evidence']);

        $this->getJson($this->path($company, 'pos', ['branch_id' => $otherBranch]))
            ->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->getJson($this->path($company, 'di'))->assertNotFound();
        $this->getJson($this->path($company, 'pos', ['date_from' => '2026-11-25']))->assertUnprocessable();

        $staff = AdminUser::first();
        $staff->forceFill(['role' => 'support'])->save();
        $this->actingAs($staff, 'admin')->get($this->path($company, 'pos'))->assertForbidden();
    }

    public function test_retail_fbr_di_and_healthcare_use_only_the_selected_branch_and_erp_vertical(): void
    {
        $this->createSources();
        foreach ([
            ['fbrpos', null, 'fbr_pos_transactions', 'fbr_pos_logs', 'transaction_id', 'FBR POS fiscal attempts'],
            ['di', null, 'invoices', 'fbr_logs', 'invoice_id', 'Digital invoicing fiscal attempts'],
            ['erps', 'health', 'health_bills', 'health_fbr_submissions', 'health_bill_id', 'Healthcare federal submissions'],
        ] as [$product, $vertical, $parents, $logs, $foreign, $label]) {
            $company = $this->makeCompany('Synthetic '.$product, ['product_type' => $product, 'erps_vertical' => $vertical]);
            $branch = $this->branch($company, 'Selected site');
            $sibling = $this->branch($company, 'Sibling site');
            foreach ([$branch, $sibling] as $i => $site) {
                $parent = DB::table($parents)->insertGetId([
                    'company_id' => $company, 'branch_id' => $site, 'created_at' => '2026-12-04 08:00:00',
                ]);
                $log = [$foreign => $parent, 'created_at' => '2026-12-04 0'.($i + 8).':00:00'];
                if ($product !== 'di') {
                    $log['company_id'] = $company;
                }
                DB::table($logs)->insert($log);
            }

            $response = $this->actingAsAdmin()->get($this->path($company, $product, ['branch_id' => $branch]))
                ->assertOk()->assertSee($label);
            $measurements = collect($response->viewData('report')['measurements'])->keyBy('label');
            $this->assertSame(1, $measurements[$label]['count']);
            $this->assertSame('2026-12-04 08:00:00', $measurements[$label]['latest_evidence']);
        }

        $schoolErp = $this->makeCompany('School ERP', ['product_type' => 'erps', 'erps_vertical' => 'school']);
        $this->get($this->path($schoolErp, 'erps', ['vertical' => 'school']))
            ->assertOk()->assertSee('Platform audit records')->assertSee('Not applicable')->assertDontSee('Healthcare federal submissions');
        $this->getJson($this->path($schoolErp, 'erps', ['vertical' => 'health']))->assertNotFound();
        $unknown = $this->makeCompany('Unregistered ERP', ['product_type' => 'erps', 'erps_vertical' => 'future']);
        $this->get($this->path($unknown, 'erps'))
            ->assertOk()->assertSee('Module-specific diagnostics are unavailable')->assertDontSee('Healthcare federal submissions');
    }

    public function test_counter_filter_is_tenant_scoped_and_shows_signal_printer_and_last_attempt_without_action(): void
    {
        $company = $this->makeCompany('Counter scope');
        $other = $this->makeCompany('Other counter scope');
        $counter = \App\Models\PosAgentDevice::create([
            'company_id' => $company,
            'device_uid' => 'counter-a',
            'name' => 'Front counter',
            'agent_version' => '2.4.1',
            'last_seen_at' => now()->subMinute(),
            'printers' => [['name' => 'Receipt 80']],
            'printers_reported_at' => now()->subMinute(),
            'receipt_printer' => 'Receipt 80',
        ]);
        $foreign = \App\Models\PosAgentDevice::create([
            'company_id' => $other,
            'device_uid' => 'counter-b',
            'name' => 'Foreign counter',
        ]);
        DB::table('pos_print_jobs')->insert([
            'company_id' => $company,
            'device_uid' => 'counter-a',
            'status' => 'printed',
            'attempts' => 1,
            'target_printer' => 'Receipt 80',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);
        $before = DB::table('pos_print_jobs')->get()->toArray();

        $response = $this->actingAsAdmin()->get($this->path($company, 'pos', ['counter_id' => $counter->id]))
            ->assertOk()->assertSee('Selected counter')->assertSee('Front counter')
            ->assertSee('Healthy')->assertSee('Receipt 80')->assertSee('printed');
        $this->assertSame('Healthy', $response->viewData('report')['counter']['state']);
        $this->assertEquals($before, DB::table('pos_print_jobs')->get()->toArray());
        $this->getJson($this->path($company, 'pos', ['counter_id' => $foreign->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('counter_id');
    }

    public function test_school_and_hospital_receipt_and_fiscal_state_are_branch_scoped_and_read_only(): void
    {
        Http::fake();
        Queue::fake();
        foreach ([
            ['education', 'school', 'school_fee_accounts', 'school_fee_receipts', 'school_fee_day_closes'],
            ['clinic', 'hospital', 'hospital_invoices', 'hospital_payments', 'hospital_day_closes'],
        ] as [$type, $category, $principal, $receipts, $closings]) {
            $this->createLocalLedger($principal, $receipts, $closings, $category);
            $company = $this->makeCompany('Synthetic '.$category, ['product_type' => 'fbrpos', 'pos_type' => $type]);
            $campus = $this->branch($company, 'Selected '.$category.' campus');
            $sibling = $this->branch($company, 'Sibling '.$category.' campus');
            $other = $this->makeCompany('Other '.$category, ['product_type' => 'fbrpos', 'pos_type' => $type]);
            $foreign = $this->branch($other, 'Other '.$category.' campus');
            $stamp = '2026-12-04 08:00:00';
            foreach ([[$company, $campus], [$company, $sibling], [$other, $foreign]] as $i => [$tenant, $site]) {
                $account = DB::table($principal)->insertGetId([
                    'company_id' => $tenant, 'branch_id' => $site,
                    $category === 'school' ? 'payable_paisa' : 'total_paisa' => 30000, 'created_at' => $stamp,
                ]);
                DB::table($receipts)->insert([
                    'id' => $i === 0 ? 100 : 900 + $i, 'company_id' => $tenant, 'branch_id' => $site,
                    $category === 'school' ? 'account_id' : 'invoice_id' => $account,
                    'amount_paisa' => 10000 + $i, 'payment_method' => 'cash', 'collected_at' => $stamp,
                    'fiscal_route_snapshot' => json_encode([
                        'company_id' => $tenant, 'category' => $category,
                        'route' => $category === 'school' ? 'off' : 'ims', 'eligible' => $category !== 'school',
                    ]),
                    'fbr_status' => $category === 'school' ? null : 'submitted',
                ]);
            }
            $receiptSnapshot = DB::table($receipts)->orderBy('id')->get()->toArray();

            $response = $this->actingAsAdmin()->get($this->path($company, 'fbrpos', ['branch_id' => $campus]))
                ->assertOk()->assertSee('Local collections')->assertSee('Receipt #100')
                ->assertSee($category === 'school' ? 'Not applicable · local-only receipt' : 'Stored submission')
                ->assertDontSee('Receipt #901')->assertDontSee('Receipt #902')->assertDontSee('FBR POS sales records');
            $report = $response->viewData('report');
            $this->assertSame(10000, $report['local']['payments']['collected_paisa']);
            $this->assertSame(20000, $report['local']['balances']['outstanding_paisa']);
            $this->assertSame(1, $report['fiscal']['total']);
            $this->assertEquals($receiptSnapshot, DB::table($receipts)->orderBy('id')->get()->toArray());
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_measured_zero_missing_and_stale_are_distinct(): void
    {
        Schema::create('diagnostic_source_observations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('source');
            $table->date('business_date');
            $table->unsignedInteger('registry_version');
            $table->timestamp('collected_at');
            $table->string('status');
            $table->unsignedInteger('retained_rows')->nullable();
            $table->timestamp('first_source_at')->nullable();
            $table->timestamp('last_source_at')->nullable();
        });
        $company = $this->makeCompany('Freshness fixture');
        DB::table('diagnostic_source_observations')->insert([
            'company_id' => $company, 'source' => 'pos.sales', 'business_date' => '2026-12-01',
            'registry_version' => DiagnosticSourceEvidence::REGISTRY_VERSION,
            'status' => 'NO_RETAINED_EVENTS', 'retained_rows' => 0, 'collected_at' => '2026-12-01 03:15:00',
        ]);
        $this->actingAsAdmin()->get($this->path($company, 'pos'))
            ->assertOk()
            ->assertSee('Measured zero')
            ->assertSee('Collection observation Stale')
            ->assertSee('Collection observation Missing');
        $branch = $this->branch($company, 'Fixture campus');
        $this->get($this->path($company, 'pos', ['branch_id' => $branch]))
            ->assertOk()->assertSee('Unsupported at branch scope');
    }

    public function test_counter_observations_are_separate_from_heartbeat_and_tenant_totals(): void
    {
        $migration = require database_path('migrations/2026_12_13_180000_add_counter_observations_to_pos_agent_devices.php');
        $migration->up();
        $migration->up();
        $a = $this->makeCompany('Counter readings', ['pra_environment' => 'production']);
        $b = $this->makeCompany('Other shop');
        $headers = fn ($id) => ['Authorization' => 'Bearer '.\App\Models\Company::findOrFail($id)->agent_api_key];
        $beat = function ($company, $uid, $count) use ($headers) {
            $this->postJson('/api/agent/heartbeat', [
                'device_uid' => $uid, 'version' => '1.13.55',
                'agent_diagnostics' => ['queue' => [
                    'pending_callbacks' => $count, 'sampled_at' => now()->toIso8601String(), 'last_sync_at' => now()->subSeconds(9)->toIso8601String(),
                ]],
                'update_target' => '1.13.56', 'update_stage' => 'download',
                'update_error' => 'PRIVATE_DIAGNOSTIC', 'update_attempted_at' => now()->subSeconds(5)->toIso8601String(),
            ], $headers($company))->assertOk();
        };
        $beat($a, 'front', '7');
        $beat($a, 'back', 0);
        $beat($b, 'front', 9123);
        $find = fn ($id, $uid) => \App\Models\PosAgentDevice::where('company_id', $id)->where('device_uid', $uid)->firstOrFail();
        $front = $find($a, 'front');
        $this->assertStringNotContainsString('PRIVATE_DIAGNOSTIC', $front->getRawOriginal('counter_observations'));
        $this->assertNull($front->pra_ack_at);
        $this->assertNull($front->ims_local_ack_at);
        $this->assertNull($front->ims_central_ack_at);

        $this->actingAsAdmin()->get($this->path($a, 'pos'))->assertOk()
            ->assertSee('7 pending')->assertSee('0 pending')->assertDontSee('9123 pending')
            ->assertSee('Last completed poll')->assertSee('Completed · '.now()->subSeconds(9)->toIso8601String())
            ->assertSee('Failed at download')->assertDontSee('PRIVATE_DIAGNOSTIC');
        $this->get($this->path($a, 'pos', ['counter_id' => $front->id]))->assertOk()
            ->assertSee('7 pending')->assertDontSee('0 pending · '.now()->toIso8601String());

        $callback = [
            'device_uid' => 'front', 'success' => true,
            'transaction_id' => $this->makeTxn($a, ['pra_status' => 'pending', 'pra_invoice_number' => null]),
            'pra_invoice_number' => '123456ABCD1234', 'response' => ['Code' => 100, 'InvoiceNumber' => '123456ABCD1234'],
        ];
        $ambiguous = $callback;
        $ambiguous['transaction_id'] = $this->makeTxn($a, ['pra_status' => 'pending', 'pra_invoice_number' => null]);
        unset($ambiguous['response']['Code']);
        $this->postJson('/api/agent/submit-result', $ambiguous, $headers($a))->assertOk();
        $this->assertNull($front->fresh()->pra_ack_at, 'The existing default response code is not acknowledgement proof.');
        $this->postJson('/api/agent/submit-result', $callback, $headers($a))->assertOk();
        $ack = $front->fresh()->pra_ack_at;
        $this->assertNotNull($ack);
        $this->travel(20)->seconds();
        $this->postJson('/api/agent/submit-result', $callback, $headers($a))->assertOk()->assertJsonPath('already_submitted', true);
        $this->assertSame($ack, $front->fresh()->pra_ack_at);
        $this->assertNull($find($a, 'back')->pra_ack_at);
        $this->assertNull($find($b, 'front')->pra_ack_at);

        $this->postJson('/api/agent/heartbeat', [
            'device_uid' => 'front', 'agent_diagnostics' => ['queue' => [
                'pending_callbacks' => -1, 'last_sync_at' => now()->addDay()->toIso8601String(),
            ]],
        ], $headers($a))->assertOk();
        $rows = \App\Services\LiveOps\CounterObservations::display($front->fresh());
        $this->assertSame('Unknown · '.$front->counter_observations['queue_at'], $rows['POS result retry queue']);
        $this->assertSame('Unknown · '.$front->counter_observations['poll_at'], $rows['Last completed poll']);
        $this->assertSame('Unknown · '.$front->counter_observations['update_at'], $rows['Last update attempt']);
        $this->assertSame('Unknown', $rows['IMS central confirmation']);
        $this->assertStringStartsWith('Recorded', $rows['PRA acknowledgement']);
        $this->assertSame(9123, $find($b, 'front')->counter_observations['pending']);

        $this->travel(3)->minutes();
        $back = $find($a, 'back');
        $stale = \App\Services\LiveOps\CounterObservations::display($back);
        $this->assertSame('Stale · '.$back->counter_observations['queue_at'], $stale['POS result retry queue']);
        $this->assertStringStartsWith('Stale', $stale['Last completed poll']);
        $this->assertStringStartsWith('Stale', $stale['Last update attempt']);
        $migration->down();
        $this->get($this->path($a, 'pos'))->assertOk()->assertSee('Unknown');
    }

    public function test_an_old_agent_default_zero_is_not_proof_of_an_empty_queue(): void
    {
        $prior = now()->subMinutes(7)->toIso8601String();
        $device = new \App\Models\PosAgentDevice();
        foreach ([['pending_callbacks' => 0], ['pending_callbacks' => 0, 'sampled_at' => $prior],
            ['pending_callbacks' => 3, 'sampled_at' => 'bad'], []] as $queue) {
            $request = \Illuminate\Http\Request::create('/', 'POST', [
                'agent_diagnostics' => ['queue' => $queue + ['last_sync_at' => now()->toIso8601String()]],
            ]);
            $device->counter_observations = \App\Services\LiveOps\CounterObservations::heartbeat($request, ['queue_at' => $prior]);
            $rows = \App\Services\LiveOps\CounterObservations::display($device);
            $this->assertSame((($queue['sampled_at'] ?? null) === $prior ? 'Stale' : 'Unknown').' · '.$prior, $rows['POS result retry queue']);
            $this->assertStringStartsWith('Completed', $rows['Last completed poll']);
        }
    }

    public function test_current_zero_requires_a_valid_callback_queue_sample(): void
    {
        $at = now()->toIso8601String();
        [$count, $sample] = \App\Services\LiveOps\CounterObservations::queueSample([
            'pending_callbacks' => 0, 'sampled_at' => $at,
        ]);
        $this->assertSame(0, $count);
        $this->assertSame($at, $sample->toIso8601String());
        foreach ([['pending_callbacks' => 0], ['pending_callbacks' => null, 'sampled_at' => null],
            ['pending_callbacks' => 0, 'sampled_at' => now()->addMinute()->toIso8601String()]] as $unknown) {
            $this->assertSame([null, null], \App\Services\LiveOps\CounterObservations::queueSample($unknown));
        }
        // Compatibility with the older producer's observable positive count.
        $this->assertSame([3, null], \App\Services\LiveOps\CounterObservations::queueSample(['pending_callbacks' => 3]));
    }

    public function test_unavailable_or_invalid_monitoring_is_unknown_and_local_ack_is_not_central(): void
    {
        (require database_path('migrations/2026_12_13_180000_add_counter_observations_to_pos_agent_devices.php'))->up();
        $id = $this->makeCompany('Legacy counter');
        $device = \App\Models\PosAgentDevice::create(['company_id' => $id, 'device_uid' => 'front']);
        foreach ([null, 'bad', -1, false, '1.1', [], 3.5] as $invalid) {
            $this->assertNull(\App\Services\LiveOps\CounterObservations::pending($invalid));
        }
        $this->assertSame(100000, \App\Services\LiveOps\CounterObservations::pending('100001'));
        \App\Services\LiveOps\CounterObservations::acknowledge($id, 'front', 'ims_local_ack_at');
        $rows = \App\Services\LiveOps\CounterObservations::display($device->fresh());
        $this->assertSame('Unknown', $rows['POS result retry queue']);
        $this->assertSame('Unknown', $rows['Last completed poll']);
        $this->assertSame('Unknown', $rows['Last update attempt']);
        $this->assertStringStartsWith('Recorded', $rows['IMS local acknowledgement']);
        $this->assertSame('Unknown', $rows['IMS central confirmation']);
        $this->assertSame('Unknown', $rows['PRA acknowledgement']);
    }

    private function path(int $company, string $product, array $filters = []): string
    {
        return route('saas.admin.live-ops.product-company', ['id' => $company, 'product' => $product] + $filters);
    }

    private function branch(int $company, string $name): int
    {
        return DB::table('branches')->insertGetId(['company_id' => $company, 'name' => $name]);
    }

    private function createSources(): void
    {
        foreach (['fbr_pos_transactions', 'invoices', 'health_bills'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->timestamps();
            });
        }
        foreach (['fbr_pos_logs' => 'transaction_id', 'fbr_logs' => 'invoice_id', 'health_fbr_submissions' => 'health_bill_id'] as $name => $foreign) {
            Schema::create($name, function (Blueprint $table) use ($name, $foreign) {
                $table->id();
                if ($name !== 'fbr_logs') {
                    $table->unsignedBigInteger('company_id');
                }
                $table->unsignedBigInteger($foreign);
                $table->timestamps();
            });
        }
    }

    private function createLocalLedger(string $principal, string $receipts, string $closings, string $category): void
    {
        Schema::create($principal, function (Blueprint $table) use ($category) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger($category === 'school' ? 'payable_paisa' : 'total_paisa');
            $table->timestamps();
        });
        Schema::create($receipts, function (Blueprint $table) use ($category) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger($category === 'school' ? 'account_id' : 'invoice_id');
            $table->unsignedBigInteger('amount_paisa');
            $table->string('payment_method');
            $table->timestamp('collected_at');
            $table->text('fiscal_route_snapshot')->nullable();
            $table->string('fbr_status')->nullable();
            $table->unsignedBigInteger('fbr_pos_transaction_id')->nullable();
        });
        Schema::create($closings, function (Blueprint $table) use ($category) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_key');
            $table->date('report_date');
            $table->integer('receipt_count');
            $table->unsignedBigInteger($category === 'school' ? 'cash_amount_paisa' : 'cash_paisa');
            $table->unsignedBigInteger('counted_cash_paisa')->nullable();
            $table->bigInteger('variance_paisa')->nullable();
            $table->timestamp('closed_at');
        });
    }
}
