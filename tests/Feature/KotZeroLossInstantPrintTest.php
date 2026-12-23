<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentController;
use App\Models\Company;
use App\Models\PosAgentDevice;
use App\Models\PosPrintJob;
use App\Models\RestaurantOrder;
use App\Services\KotPrintService;
use App\Support\KotPrintState;
use App\Support\PrinterIdentity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Issue #63 — zero-loss instant KOT. Reproduces the local/cloud failure
 * windows on disposable schema, then locks the universal contract:
 * one durable intent, instant local print or instant cloud failover,
 * no silent 3–5 minute wait, no duplicate-print weakening.
 */
class KotZeroLossInstantPrintTest extends TestCase
{
    private string $agentKey = 'test-agent-key-kot-zero-loss';

    private int $companyA;

    private int $companyB;

    private int $cashierA;

    private int $cashierB;

    private int $waiterId;

    /** @var array<string, float> */
    private array $timings = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('product_type')->nullable();
            $t->string('status')->default('approved');
            $t->string('company_status')->default('approved');
            $t->string('agent_api_key')->nullable();
            $t->boolean('agent_enabled')->default(false);
            $t->timestamp('agent_last_seen')->nullable();
            $t->text('pos_printer_settings')->nullable();
            $t->boolean('restaurant_mode')->default(true);
            $t->boolean('kot_on_final_if_unsent')->default(true);
            $t->boolean('pos_kot_full_mode')->default(false);
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('pos_role')->nullable();
            $t->timestamps();
        });
        Schema::create('pos_print_jobs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('type');
            $t->string('target_printer')->nullable();
            $t->unsignedBigInteger('transaction_id')->nullable();
            $t->unsignedBigInteger('restaurant_order_id')->nullable();
            $t->string('render_query')->nullable();
            $t->text('printed_item_ids')->nullable();
            $t->string('status')->default('pending');
            $t->string('claim_token')->nullable();
            $t->timestamp('content_fetched_at')->nullable();
            $t->string('device_uid')->nullable();
            $t->text('error')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('pos_agent_devices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('device_uid');
            $t->string('hostname')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->text('printers')->nullable();
            $t->timestamp('printers_reported_at')->nullable();
            $t->string('receipt_printer')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'device_uid']);
        });
        Schema::create('restaurant_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('order_number');
            $t->string('order_type')->default('takeaway');
            $t->string('status')->default('held');
            $t->timestamp('kot_sent_at')->nullable();
            $t->unsignedInteger('kot_print_count')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('restaurant_order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('item_type')->default('manual');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_name');
            $t->decimal('quantity', 8, 2)->default(1);
            $t->decimal('unit_price', 10, 2)->default(0);
            $t->decimal('subtotal', 10, 2)->default(0);
            $t->timestamp('kot_printed_at')->nullable();
            $t->unsignedInteger('kot_batch_no')->nullable();
            $t->timestamps();
        });
        Schema::create('pos_stations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('name');
            $t->text('categories')->nullable();
            $t->string('printer_name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });

        $now = now();
        $this->companyA = DB::table('companies')->insertGetId([
            'name' => 'Zero Loss A', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'approved',
            'agent_api_key' => $this->agentKey, 'agent_enabled' => true,
            'agent_last_seen' => $now, 'restaurant_mode' => true,
            'pos_printer_settings' => json_encode([
                'silent_print_enabled' => true,
                'kot_printer' => 'Kitchen Printer',
                'available_printers' => [
                    ['name' => 'Kitchen Printer', 'displayName' => 'Kitchen'],
                ],
            ]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->companyB = DB::table('companies')->insertGetId([
            'name' => 'Zero Loss B', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'approved',
            'agent_api_key' => 'other-tenant-key', 'agent_enabled' => true,
            'agent_last_seen' => $now, 'restaurant_mode' => true,
            'pos_printer_settings' => json_encode([
                'silent_print_enabled' => true,
                'kot_printer' => 'Tenant-B-Kitchen',
            ]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->cashierA = DB::table('users')->insertGetId([
            'name' => 'Cashier One', 'email' => 'c1@test.pk', 'company_id' => $this->companyA,
            'pos_role' => 'pos_cashier', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->cashierB = DB::table('users')->insertGetId([
            'name' => 'Cashier Two', 'email' => 'c2@test.pk', 'company_id' => $this->companyA,
            'pos_role' => 'pos_cashier', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->waiterId = DB::table('users')->insertGetId([
            'name' => 'Waiter Seven', 'email' => 'w7@test.pk', 'company_id' => $this->companyA,
            'pos_role' => 'pos_waiter', 'created_at' => $now, 'updated_at' => $now,
        ]);
        Cache::flush();
    }

    private function companyA(): Company
    {
        return Company::findOrFail($this->companyA);
    }

    private function holdOrder(int $companyId, string $number, ?int $userId = null): RestaurantOrder
    {
        $orderId = DB::table('restaurant_orders')->insertGetId([
            'company_id' => $companyId,
            'order_number' => $number,
            'order_type' => 'takeaway',
            'status' => 'held',
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('restaurant_order_items')->insert([
            'order_id' => $orderId, 'item_type' => 'manual', 'item_name' => 'Demo Item',
            'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return RestaurantOrder::findOrFail($orderId);
    }

    private function seedDevice(string $uid, array $printers): PosAgentDevice
    {
        return PosAgentDevice::create([
            'company_id' => $this->companyA,
            'device_uid' => $uid,
            'hostname' => strtoupper($uid).'-PC',
            'last_seen_at' => now(),
            'printers' => $printers,
            'printers_reported_at' => now(),
        ]);
    }

    private function claim(string $deviceUid = 'dev-kitchen'): array
    {
        $started = hrtime(true);
        $res = $this->getJson('/api/agent/print-jobs?device_uid='.$deviceUid, [
            'Authorization' => 'Bearer '.$this->agentKey,
        ]);
        $this->timings['claim_ms'] = (hrtime(true) - $started) / 1e6;
        $res->assertOk();

        return $res->json('jobs') ?? [];
    }

    public function test_reproduces_exact_printer_name_window_then_claims_after_case_space_fold(): void
    {
        $this->seedDevice('dev-kitchen', [
            ['name' => 'kitchen  printer', 'displayName' => 'Kitchen'],
        ]);
        $order = $this->holdOrder($this->companyA, 'ZL-CASE');
        $queued = KotPrintService::enqueueForOrder($this->companyA(), $order, $this->cashierA, true);
        $this->assertTrue($queued['printed']);
        $this->assertNotSame([], $queued['job_ids']);
        $job = PosPrintJob::find($queued['job_ids'][0]);
        $this->assertSame('Kitchen Printer', $job->target_printer, 'snapshot is not rewritten');
        $this->assertTrue(PrinterIdentity::same($job->target_printer, 'kitchen  printer'));

        $claimed = $this->claim('dev-kitchen');
        $this->assertCount(1, $claimed, 'case/space mismatch must not hide the job');
        $this->assertSame($job->id, $claimed[0]['id']);
    }

    public function test_legacy_null_device_uid_and_second_tenant_stay_isolated(): void
    {
        $this->seedDevice('dev-kitchen', [
            ['name' => 'Kitchen Printer', 'displayName' => 'Kitchen'],
        ]);
        $a = $this->holdOrder($this->companyA, 'ZL-A');
        $b = $this->holdOrder($this->companyB, 'ZL-B');
        KotPrintService::enqueueForOrder($this->companyA(), $a, $this->cashierA, true);
        KotPrintService::enqueueForOrder(Company::findOrFail($this->companyB), $b, null, true);

        $legacy = $this->getJson('/api/agent/print-jobs', [
            'Authorization' => 'Bearer '.$this->agentKey,
        ])->assertOk()->json('jobs');
        $ids = collect($legacy)->pluck('id')->all();
        $this->assertNotSame([], $ids);
        $this->assertSame(
            0,
            PosPrintJob::whereIn('id', $ids)->where('company_id', $this->companyB)->count(),
            'tenant B jobs are invisible to tenant A agent'
        );
        $this->assertSame(1, PosPrintJob::where('company_id', $this->companyB)->where('status', 'pending')->count());
    }

    public function test_concurrent_burst_two_cashiers_and_waiter_create_one_job_per_order(): void
    {
        $this->seedDevice('dev-kitchen', [
            ['name' => 'Kitchen Printer'],
        ]);
        $started = hrtime(true);
        $jobIds = [];
        foreach (range(1, 8) as $n) {
            $user = match ($n % 3) {
                0 => $this->waiterId,
                1 => $this->cashierA,
                default => $this->cashierB,
            };
            $order = $this->holdOrder($this->companyA, 'ZL-BURST-'.$n, $user);
            $first = KotPrintService::enqueueForOrder($this->companyA(), $order, $user, true);
            $retry = KotPrintService::enqueueForOrder($this->companyA(), $order, $user, true);
            $this->assertSame($first['job_ids'], $retry['job_ids'], 'double Enter / retry must collapse');
            $jobIds = array_merge($jobIds, $first['job_ids'] ?? []);
        }
        $this->timings['burst_enqueue_ms'] = (hrtime(true) - $started) / 1e6;
        $this->assertCount(8, $jobIds);
        $this->assertSame(8, PosPrintJob::where('company_id', $this->companyA)->where('type', 'kot')->where('status', 'pending')->count());

        $claimed = $this->claim('dev-kitchen');
        $this->assertCount(8, $claimed, 'batch of 10 covers a >7 order burst');
    }

    public function test_append_during_print_queues_only_lines_missing_from_claimed_slip(): void
    {
        $this->seedDevice('dev-kitchen', [['name' => 'Kitchen Printer']]);
        $company = $this->companyA();
        $order = $this->holdOrder($company->id, 'ZL-APPEND', $this->waiterId);
        $first = KotPrintService::enqueueForOrder($company, $order, $this->waiterId, true);
        $claimedId = $first['job_ids'][0];
        $this->assertSame($claimedId, $this->claim()[0]['id']);
        $claimedLines = PosPrintJob::findOrFail($claimedId)->printed_item_ids;

        $extraLine = DB::table('restaurant_order_items')->insertGetId([
            'order_id' => $order->id, 'item_name' => 'Extra dish', 'quantity' => 1,
        ]);
        $second = KotPrintService::enqueueForOrder($company, $order->fresh(), $this->waiterId, true);
        $next = PosPrintJob::findOrFail($second['job_ids'][0]);
        $this->assertNotSame($claimedId, $next->id);
        $this->assertSame([$extraLine], $next->printed_item_ids);
        $this->assertSame($claimedLines, PosPrintJob::findOrFail($claimedId)->printed_item_ids);
        KotPrintService::enqueueForOrder($company, $order->fresh(), $this->waiterId, true);
        $this->assertSame(2, PosPrintJob::where('restaurant_order_id', $order->id)->count());
    }

    public function test_large_backlog_is_counted_by_outlet_and_bounded_before_rendering(): void
    {
        (require database_path('migrations/2027_01_11_120000_create_kot_slip_receipts.php'))->up();
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->boolean('is_head_office')->default(false);
            $t->string('name')->default('Outlet');
            $t->boolean('is_active')->default(true);
        });
        Schema::table('users', fn (Blueprint $t) => $t->boolean('is_active')->default(true));

        Schema::table('restaurant_orders', fn (Blueprint $t) => $t->unsignedBigInteger('branch_id')->nullable());
        $actor = \App\Models\User::findOrFail($this->cashierA);
        $actor->pos_role = 'pos_admin';
        $actor->save();
        $this->actingAs($actor, 'pos');
        foreach ([2050, 25] as $index => $n) {
            $branch = DB::table('branches')->insertGetId(['company_id' => $this->companyA]);
            $order = $this->holdOrder($this->companyA, 'FLOOD-'.$index);
            DB::table('restaurant_orders')->where('id', $order->id)->update(['branch_id' => $branch]);
            $base = ['company_id' => $this->companyA,'type'=>'kot','restaurant_order_id'=>$order->id,
                'created_at'=>now(),'updated_at'=>now(),'device_uid'=>'test-device'];
            $rows = [];
            for ($k=0; $k<$n; $k++) $rows[]=$base+['status'=>'failed','target_printer'=>$index?'sibling':($k%2?'p1':'p2'),'error'=>'tmpfile: ENOSPC: no space left on device, write'];
            foreach (array_chunk($rows,80) as $chunk) DB::table('pos_print_jobs')->insert($chunk);
            DB::table('pos_print_jobs')->insert($base+['status'=>'done','target_printer'=>'92']);
        }
        $cashier = \App\Models\User::findOrFail($this->cashierB);
        $cashier->default_branch_id = 1;
        $this->actingAs($cashier, 'pos');
        $this->withSession(['active_branch_id' => 1]);
        $url = '/pos/api/kot-print-attention';
        $first = $this->getJson($url)->assertOk()
            ->assertJsonPath('status_meta.open', 2050)->assertJsonPath('status_meta.pages', 137)
            ->assertJsonCount(16, 'status_jobs');
        $this->assertLessThan(12000, strlen($first->getContent()));
        $rows = collect($first->json('status_jobs'));
        $this->assertFalse($rows->contains('printer', 'sibling'));
        $this->assertSame('printed', $rows->firstWhere('printer', '92')['state']);
        $second = $this->getJson($url.'?page=2')->assertOk()->assertJsonPath('status_meta.page', 2);
        $this->assertEmpty($rows->where('state', 'action_required')->pluck('id')
            ->intersect(collect($second->json('status_jobs'))->pluck('id'))->all());
        $last = $this->getJson($url.'?page=9999')->assertOk()
            ->assertJsonPath('status_meta.page', 137)->assertJsonCount(11, 'status_jobs');
        $this->assertSame(1, $last->json('status_jobs.9.id'));
        $job = $rows->firstWhere('printer', 'p1');
        $this->assertFalse($job['can_confirm']);
        $this->actingAs($actor, 'pos');
        $this->postJson(route('pos.api.kot-slip-received'), [
            'job_id' => $job['id'], 'fingerprint' => $job['fingerprint'], 'slip_received' => true,
        ])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('status_meta.open', 2049)
            ->assertJsonPath('status_meta.failed', 2050);
        PosPrintJob::whereKey($job['id'])->increment('attempts');
        $this->getJson($url)->assertOk()->assertJsonPath('status_meta.open', 2050);
        $this->withSession(['active_branch_id' => 2])->getJson($url)->assertOk()
            ->assertJsonPath('status_meta.open', 25)->assertJsonPath('status_jobs.0.printer', 'sibling');
        $this->actingAs(\App\Models\User::findOrFail($this->waiterId), 'pos');
        $this->getJson($url)->assertRedirect('/pos/waiter');
    }

    public function test_physical_slip_confirmation_is_scoped_per_attempt_and_never_reprints(): void
    {
        (require database_path('migrations/2027_01_11_120000_create_kot_slip_receipts.php'))->up();
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->boolean('is_head_office')->default(false);
            $t->string('name')->default('Outlet');
            $t->boolean('is_active')->default(true);
        });
        Schema::table('users', fn (Blueprint $t) => $t->boolean('is_active')->default(true));
        $order = $this->holdOrder($this->companyA, 'SYNTHETIC');
        $make = fn ($printer, $status, $company, $error = null) => PosPrintJob::create([
            'company_id' => $company, 'type' => 'kot', 'target_printer' => $printer,
            'restaurant_order_id' => $order->id, 'status' => $status, 'error' => $error, 'device_uid' => 'pc1',
        ]);
        $one = $make('p1', 'failed', $this->companyA, 'tmpfile: ENOSPC: no space left on device, write');
        $other = $make('92', 'done', $this->companyA);
        $unknown = $make('kitchen', 'failed', $this->companyA, 'timeout');
        $foreign = $make('foreign', 'failed', $this->companyB);
        $actor = \App\Models\User::findOrFail($this->cashierA);
        $this->actingAs($actor, 'pos');
        app()->instance('currentCompanyId', $this->companyA);
        $poll = fn () => collect(app(\App\Http\Controllers\PosController::class)
            ->apiKotPrintAttention(request())->getData(true)['status_jobs'])->keyBy('id');
        $rows = $poll();
        $this->assertFalse($rows->has($foreign->id));
        $this->assertStringContainsString('storage full', $rows[$one->id]['label']);
        $this->assertStringContainsString('uncertain', $rows[$unknown->id]['label']);
        $this->assertSame('printed', $rows[$other->id]['state']);
        $this->assertFalse($rows[$one->id]['can_confirm']);
        $url = route('pos.api.kot-slip-received');
        $payload = ['job_id' => $one->id, 'fingerprint' => $rows[$one->id]['fingerprint'], 'slip_received' => true];
        $this->postJson($url, $payload)->assertForbidden();
        $actor->pos_role = 'pos_admin';
        $actor->save();
        $this->assertTrue($poll()[$one->id]['can_confirm']);
        $this->postJson($url, ['job_id' => $foreign->id] + $payload)->assertNotFound();
        $this->postJson($url, ['slip_received' => false] + $payload)->assertUnprocessable();
        $this->postJson($url, ['job_id' => $unknown->id] + $payload)->assertConflict();
        $this->assertDatabaseCount('kot_slip_receipts', 0);
        $this->postJson($url, $payload)->assertOk()->assertJson(['received' => true]);
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseCount('kot_slip_receipts', 1);
        $this->assertDatabaseHas('kot_slip_receipts', [
            'company_id' => $this->companyA, 'actor_id' => $actor->id, 'restaurant_order_id' => $order->id,
            'branch_id' => null, 'job_id' => $one->id, 'printer' => 'p1', 'device_uid' => 'pc1',
        ]);
        $this->assertTrue($poll()[$one->id]['received']);
        $this->assertFalse($poll()[$unknown->id]['received']);
        $this->assertSame('failed', $one->fresh()->status);
        $this->assertSame('done', $other->fresh()->status);
        $this->assertDatabaseCount('pos_print_jobs', 4);
        $one->increment('attempts');
        $this->assertFalse($poll()[$one->id]['received']);
        $this->postJson($url, $payload)->assertConflict();
        $this->assertDatabaseCount('kot_slip_receipts', 1);

        // A real branch cannot inherit a branchless receipt confirmation.
        $a = DB::table('branches')->insertGetId(['company_id' => $this->companyA]);
        $b = DB::table('branches')->insertGetId(['company_id' => $this->companyA]);
        session(['active_branch_id' => $a]);
        $this->assertFalse($poll()[$unknown->id]['can_confirm']);
        Schema::table('restaurant_orders', fn (Blueprint $t) => $t->unsignedBigInteger('branch_id')->nullable());
        DB::table('restaurant_orders')->where('id', $order->id)->update(['branch_id' => $b]);
        $this->assertFalse($poll()->has($unknown->id));
        session(['active_branch_id' => 'all']);
        $this->assertFalse($poll()[$unknown->id]['can_confirm']);
        session(['active_branch_id' => $b]);
        $scoped = $poll()[$unknown->id];
        $this->assertTrue($scoped['can_confirm']);
        $receipt = ['job_id' => $unknown->id, 'fingerprint' => $scoped['fingerprint'], 'slip_received' => true];
        $this->withSession(['active_branch_id' => $a])->postJson($url, $receipt)->assertConflict();
        $this->withSession(['active_branch_id' => $b])->postJson($url, $receipt)->assertOk();
        $this->assertDatabaseHas('kot_slip_receipts', ['job_id' => $unknown->id, 'branch_id' => $b]);
        $this->assertDatabaseCount('pos_print_jobs', 4);
    }

    public function test_kot_status_keeps_each_printer_outcome_and_isolates_tenants(): void
    {
        Schema::table('pos_print_jobs', function (Blueprint $table) {
            $table->string('result_outcome')->nullable();
        });
        $order = $this->holdOrder($this->companyA, 'ZL-STATUS');
        $makeJob = fn (string $printer, string $status, array $extra = []) => PosPrintJob::create($extra + [
            'company_id' => $this->companyA, 'type' => 'kot', 'target_printer' => $printer,
            'restaurant_order_id' => $order->id, 'status' => $status,
        ]);
        $queued = $makeJob('Kitchen', 'pending');
        $printing = $makeJob('Drinks', 'printing');
        $printed = $makeJob('Grill', 'done', ['result_outcome' => 'spool_accepted']);
        $empty = $makeJob('Counter', 'done', ['result_outcome' => 'no_document']);
        $failed = $makeJob('Dessert', 'failed', ['error' => 'Paper jam']);
        $waiting = $makeJob('Cold Kitchen', 'pending');
        PosPrintJob::whereKey($waiting->id)->update(['updated_at' => now()->subSeconds(45)]);
        $other = $makeJob('Private kitchen', 'failed', ['company_id' => $this->companyB]);

        app()->instance('currentCompanyId', $this->companyA);
        $response = app(\App\Http\Controllers\PosController::class)->apiKotPrintAttention(
            \Illuminate\Http\Request::create('/pos/api/kot-print-attention')
        );
        $states = collect($response->getData(true)['status_jobs'])->pluck('state', 'id');
        $this->assertSame('pending', $states[$queued->id]);
        $this->assertSame('printing', $states[$printing->id]);
        $this->assertSame('printed', $states[$printed->id]);
        $this->assertSame('no_document', $states[$empty->id]);
        $this->assertSame('action_required', $states[$failed->id]);
        $this->assertSame('waiting', $states[$waiting->id]);
        $this->assertFalse($states->has($other->id));
    }

    public function test_silent_print_off_and_missing_printer_do_not_invent_a_cloud_job(): void
    {
        $company = $this->companyA();
        $settings = $company->printerSettings();
        $settings['silent_print_enabled'] = false;
        $company->pos_printer_settings = $settings;
        $company->save();

        $order = $this->holdOrder($this->companyA, 'ZL-OFF');
        $out = KotPrintService::enqueueForOrder($company->fresh(), $order, $this->cashierA, true);
        $this->assertFalse($out['printed']);
        $this->assertSame('disabled', $out['reason']);
        $this->assertSame(0, PosPrintJob::where('restaurant_order_id', $order->id)->where('status', 'pending')->count());
        $this->assertSame(
            $settings['kot_printer'],
            $company->fresh()->printerSettings()['kot_printer'],
            'saved printer setting is not rewritten'
        );
    }

    public function test_fresh_local_handoff_suppresses_cloud_until_watchdog_or_handback(): void
    {
        $order = $this->holdOrder($this->companyA, 'ZL-HAND');
        $lineIds = DB::table('restaurant_order_items')->where('order_id', $order->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $handoff = KotPrintService::openLocalHandoff($this->companyA(), $order, 'zl-hand', $lineIds, 'dev-kitchen', $this->waiterId, now());
        $this->assertSame(KotPrintService::LOCAL_STATUS, $handoff->status);
        $this->assertSame(KotPrintState::PRINTING, KotPrintState::forJob($handoff)['key']);

        $cloud = KotPrintService::enqueueForOrder($this->companyA(), $order->fresh(), $this->cashierA, true);
        $this->assertSame('local_handoff', $cloud['reason']);
        $this->assertSame([], $cloud['job_ids']);

        $fresh = KotPrintService::expireLocalHandoffs($this->companyA());
        $this->assertSame(0, $fresh['expired']);
        $this->assertSame(0, $fresh['queued']);
        $this->assertSame(0, $fresh['action_required']);
        $all = KotPrintService::expireLocalHandoffsAll();
        $this->assertSame(0, $all['expired']);
        $this->assertSame(0, $all['queued']);
        $this->assertSame(0, $all['action_required']);
        $this->assertSame(1, $all['companies']);
    }

    public function test_dead_local_agent_is_action_required_immediately_without_auto_reprint(): void
    {
        $this->seedDevice('dev-kitchen', [['name' => 'Kitchen Printer']]);
        DB::table('pos_agent_devices')->where('device_uid', 'dev-kitchen')
            ->update(['last_seen_at' => now()->subSeconds(KotPrintService::HANDOFF_UNRESPONSIVE_SECONDS + 5)]);
        $order = $this->holdOrder($this->companyA, 'ZL-DEAD');
        $lineIds = DB::table('restaurant_order_items')->where('order_id', $order->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $handoff = KotPrintService::openLocalHandoff($this->companyA(), $order, 'zl-dead', $lineIds, 'dev-kitchen', $this->waiterId, now());
        $this->assertFalse(KotPrintService::reprintProvenSafe($handoff));

        $started = hrtime(true);
        $out = KotPrintService::expireLocalHandoffs($this->companyA());
        $this->timings['dead_agent_failover_ms'] = (hrtime(true) - $started) / 1e6;

        $this->assertSame(0, $out['expired']);
        $this->assertSame(0, $out['queued']);
        $this->assertSame(1, $out['action_required']);
        $row = PosPrintJob::where('claim_token', 'ac:kot:zl-dead')->first();
        $this->assertSame('failed', $row->status);
        $this->assertStringStartsWith('local_agent_unresponsive', (string) $row->error);
        $this->assertSame(KotPrintState::ACTION_REQUIRED, KotPrintState::forJob($row)['key']);
        $this->assertSame([], KotPrintService::freshLocalHandoffLineIds($this->companyA(), $order->fresh()));
        $this->assertSame(0, PosPrintJob::where('restaurant_order_id', $order->id)->where('status', 'pending')->count());
        $this->assertTrue(KotPrintState::isActionRequiredError((string) $row->error));
        $jobs = KotPrintService::actionRequiredJobs($this->companyA());
        $this->assertSame([$row->id], collect($jobs)->pluck('id')->all());
        fwrite(STDOUT, "\nKOT dead-agent failover (ms): ".json_encode($this->timings, JSON_PRETTY_PRINT)."\n");
        $this->assertLessThan(2000, $this->timings['dead_agent_failover_ms']);
    }

    public function test_interrupted_transport_requires_operator_action_and_stays_tenant_and_device_scoped(): void
    {
        $order = $this->holdOrder($this->companyA, 'ZL-RESTART');
        $lineIds = DB::table('restaurant_order_items')->where('order_id', $order->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $handoff = KotPrintService::openLocalHandoff($this->companyA(), $order, 'zl-restart', $lineIds, 'dev-kitchen', $this->waiterId, now());

        $this->assertSame(0, KotPrintService::reportInterruptedLocalPrints(Company::findOrFail($this->companyB), 'dev-kitchen', ['zl-restart']));
        $this->assertSame(0, KotPrintService::reportInterruptedLocalPrints($this->companyA(), 'dev-other', ['zl-restart']));
        $this->assertSame(0, KotPrintService::reportInterruptedLocalPrints($this->companyA(), null, ['zl-restart']));
        $this->assertSame(KotPrintService::LOCAL_STATUS, $handoff->fresh()->status);
        $this->assertSame(1, KotPrintService::reportInterruptedLocalPrints($this->companyA(), 'dev-kitchen', ['zl-restart']));
        $this->assertSame(0, KotPrintService::reportInterruptedLocalPrints($this->companyA(), 'dev-kitchen', ['zl-restart']));

        $row = $handoff->fresh();
        $this->assertSame('failed', $row->status);
        $this->assertTrue(KotPrintState::isActionRequiredError((string) $row->error));
        $this->assertSame(KotPrintState::ACTION_REQUIRED, KotPrintState::forJob($row)['key']);
        $this->assertSame([$row->id], collect(KotPrintService::actionRequiredJobs($this->companyA()))->pluck('id')->all());
        $this->assertSame(0, KotPrintService::expireLocalHandoffs($this->companyA())['queued']);
        $this->assertEqualsCanonicalizing($lineIds, KotPrintService::uncertainLocalLineIds($this->companyA(), $order));
        $this->assertSame([], KotPrintService::enqueueForOrder($this->companyA(), $order, $this->waiterId, true)['job_ids']);
        $this->assertSame(0, PosPrintJob::where('restaurant_order_id', $order->id)->where('status', 'pending')->count());
    }

    public function test_local_core_down_report_is_instant_action_required_even_if_heartbeat_is_fresh(): void
    {
        $this->seedDevice('dev-kitchen', [['name' => 'Kitchen Printer']]);
        $this->seedDevice('dev-other', [['name' => 'Other']]);
        $dead = $this->holdOrder($this->companyA, 'ZL-COREDOWN');
        $alive = $this->holdOrder($this->companyA, 'ZL-OTHER');
        $deadLines = DB::table('restaurant_order_items')->where('order_id', $dead->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $aliveLines = DB::table('restaurant_order_items')->where('order_id', $alive->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        KotPrintService::openLocalHandoff($this->companyA(), $dead, 'zl-coredown', $deadLines, 'dev-kitchen', $this->waiterId, now());
        KotPrintService::openLocalHandoff($this->companyA(), $alive, 'zl-other', $aliveLines, 'dev-other', $this->cashierB, now());

        $started = hrtime(true);
        $out = KotPrintService::reportLocalCoreDown($this->companyA(), 'dev-kitchen');
        $this->timings['local_core_down_ms'] = (hrtime(true) - $started) / 1e6;

        $this->assertSame(1, $out['marked']);
        $this->assertSame('failed', DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:zl-coredown')->value('status'));
        $this->assertSame(KotPrintService::LOCAL_STATUS, DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:zl-other')->value('status'));
        $this->assertLessThan(2000, $this->timings['local_core_down_ms']);
    }

    public function test_dead_agent_after_content_fetch_fails_closed_without_reprint(): void
    {
        $this->seedDevice('dev-kitchen', [['name' => 'Kitchen Printer']]);
        $order = $this->holdOrder($this->companyA, 'ZL-FETCHED');
        $queued = KotPrintService::enqueueForOrder($this->companyA(), $order, $this->cashierA, true);
        $jobId = (int) $queued['job_ids'][0];
        $this->claim('dev-kitchen');
        PosPrintJob::whereKey($jobId)->update([
            'content_fetched_at' => now()->subSeconds(KotPrintService::HANDOFF_UNRESPONSIVE_SECONDS + 5),
            'device_uid' => 'dev-kitchen',
            'updated_at' => now()->subSeconds(KotPrintService::HANDOFF_UNRESPONSIVE_SECONDS + 5),
        ]);
        DB::table('pos_agent_devices')->where('device_uid', 'dev-kitchen')
            ->update(['last_seen_at' => now()->subSeconds(KotPrintService::HANDOFF_UNRESPONSIVE_SECONDS + 5)]);

        $started = hrtime(true);
        $out = KotPrintService::expireLocalHandoffs($this->companyA());
        $this->timings['content_fetched_dead_ms'] = (hrtime(true) - $started) / 1e6;

        $this->assertSame(1, $out['action_required']);
        $this->assertSame(0, $out['cloud_requeued']);
        $row = PosPrintJob::find($jobId);
        $this->assertSame('failed', $row->status);
        $this->assertStringStartsWith('unconfirmed_after_print_content_fetched', (string) $row->error);
        $this->assertSame(KotPrintState::ACTION_REQUIRED, KotPrintState::forJob($row)['key']);
        $this->assertSame([], $this->claim('dev-kitchen'));
        $this->assertLessThan(2000, $this->timings['content_fetched_dead_ms']);
    }

    public function test_dead_agent_before_content_fetch_requeues_immediately(): void
    {
        $this->seedDevice('dev-kitchen', [['name' => 'Kitchen Printer']]);
        $order = $this->holdOrder($this->companyA, 'ZL-SAFE');
        $queued = KotPrintService::enqueueForOrder($this->companyA(), $order, $this->cashierA, true);
        $jobId = (int) $queued['job_ids'][0];
        $this->claim('dev-kitchen');
        PosPrintJob::whereKey($jobId)->update([
            'device_uid' => 'dev-kitchen',
            'updated_at' => now()->subSeconds(KotPrintService::HANDOFF_UNRESPONSIVE_SECONDS + 5),
        ]);
        $this->assertNull(PosPrintJob::find($jobId)->content_fetched_at);
        $this->assertTrue(KotPrintService::reprintProvenSafe(PosPrintJob::find($jobId)));
        DB::table('pos_agent_devices')->where('device_uid', 'dev-kitchen')
            ->update(['last_seen_at' => now()->subSeconds(KotPrintService::HANDOFF_UNRESPONSIVE_SECONDS + 5)]);

        $started = hrtime(true);
        $out = KotPrintService::expireLocalHandoffs($this->companyA());
        $this->timings['safe_requeue_ms'] = (hrtime(true) - $started) / 1e6;

        $this->assertSame(1, $out['cloud_requeued']);
        $this->assertSame('pending', PosPrintJob::find($jobId)->status);
        $this->assertCount(1, $this->claim('dev-kitchen'));
        $this->assertLessThan(2000, $this->timings['safe_requeue_ms']);
    }

    public function test_independent_watchdog_recovers_overdue_handoff_without_agent_poll(): void
    {
        $order = $this->holdOrder($this->companyA, 'ZL-WD');
        $lineIds = DB::table('restaurant_order_items')->where('order_id', $order->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        KotPrintService::openLocalHandoff($this->companyA(), $order, 'zl-wd', $lineIds, null, $this->waiterId, now());
        DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:zl-wd')
            ->update(['created_at' => now()->subSeconds(KotPrintService::LOCAL_HANDOFF_TIMEOUT_SECONDS + 5)]);

        $started = hrtime(true);
        $exit = Artisan::call('print:expire-local-handoffs');
        $this->timings['watchdog_ms'] = (hrtime(true) - $started) / 1e6;
        $this->assertSame(0, $exit);
        $this->assertSame(KotPrintService::LOCAL_EXPIRED_STATUS, DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:zl-wd')->value('status'));
        $this->assertSame(1, PosPrintJob::where('restaurant_order_id', $order->id)->where('status', 'pending')->count());
        $this->assertSame(
            KotPrintState::RECOVERED,
            KotPrintState::forJob(PosPrintJob::where('claim_token', 'ac:kot:zl-wd')->first())['key']
        );
    }

    public function test_print_path_timings_and_lost_ack_do_not_duplicate(): void
    {
        $this->seedDevice('dev-kitchen', [
            ['name' => 'Kitchen Printer'],
        ]);
        $order = $this->holdOrder($this->companyA, 'ZL-TIME', $this->cashierA);

        $t0 = hrtime(true);
        $queued = KotPrintService::enqueueForOrder($this->companyA(), $order, $this->cashierA, true);
        $this->timings['job_create_ms'] = (hrtime(true) - $t0) / 1e6;
        $this->assertTrue($queued['printed']);
        $jobId = (int) $queued['job_ids'][0];

        $claimed = $this->claim('dev-kitchen');
        $this->assertSame([$jobId], collect($claimed)->pluck('id')->all());

        $t1 = hrtime(true);
        $this->postJson('/api/agent/print-jobs/'.$jobId.'/result', [
            'success' => true,
            'device_uid' => 'dev-kitchen',
        ], ['Authorization' => 'Bearer '.$this->agentKey])->assertOk();
        $this->timings['result_ack_ms'] = (hrtime(true) - $t1) / 1e6;
        $this->assertSame('done', PosPrintJob::find($jobId)->status);
        $this->assertSame(KotPrintState::PRINTED, KotPrintState::forJob(PosPrintJob::find($jobId))['key']);

        $lost = $this->holdOrder($this->companyA, 'ZL-LOST');
        $lostQ = KotPrintService::enqueueForOrder($this->companyA(), $lost, $this->cashierB, true);
        $lostId = (int) $lostQ['job_ids'][0];
        $this->claim('dev-kitchen');
        PosPrintJob::whereKey($lostId)->update([
            'content_fetched_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ]);
        Cache::flush();
        $again = $this->claim('dev-kitchen');
        $this->assertSame([], collect($again)->pluck('id')->all());
        $this->assertSame('failed', PosPrintJob::find($lostId)->status);
        $this->assertStringStartsWith('unconfirmed_after_print_content_fetched', (string) PosPrintJob::find($lostId)->error);

        fwrite(STDOUT, "\nKOT print-path timings (ms): ".json_encode($this->timings, JSON_PRETTY_PRINT)."\n");
        foreach ($this->timings as $ms) {
            $this->assertLessThan(2000, $ms, 'local print-path step stayed under 2s');
        }
    }

    public function test_agent_without_the_kitchen_queue_cannot_claim_an_unstamped_kot(): void
    {
        $this->seedDevice('dev-office', [
            ['name' => 'Office-Laser'],
        ]);
        $this->seedDevice('dev-kitchen', [
            ['name' => 'Kitchen Printer'],
        ]);
        $order = $this->holdOrder($this->companyA, 'ZL-OFFICE');
        KotPrintService::enqueueForOrder($this->companyA(), $order, $this->cashierA, true);

        $wrong = $this->claim('dev-office');
        $this->assertSame([], $wrong);
        $right = $this->claim('dev-kitchen');
        $this->assertCount(1, $right);
    }
    public function test_twenty_five_orders_drain_across_two_capable_devices_without_loss_or_double_claim(): void
    {
        $this->seedDevice('dev-first', [['name' => 'Kitchen Printer']]);
        $this->seedDevice('dev-second', [['name' => 'kitchen  printer']]);
        $foreign = $this->holdOrder($this->companyB, 'ZL-FOREIGN-BURST');
        KotPrintService::enqueueForOrder(Company::findOrFail($this->companyB), $foreign, null, true);
        $expected = [];
        foreach (range(1, 25) as $n) {
            $user = $n % 2 === 0 ? $this->cashierA : $this->cashierB;
            $order = $this->holdOrder($this->companyA, 'ZL-LARGE-'.$n, $user);
            $first = KotPrintService::enqueueForOrder($this->companyA(), $order, $user, true);
            $again = KotPrintService::enqueueForOrder($this->companyA(), $order, $user, true);
            $this->assertSame($first['job_ids'], $again['job_ids']);
            $expected = array_merge($expected, $first['job_ids']);
        }

        $claimed = [];
        foreach (['dev-first' => 10, 'dev-second' => 10] as $device => $count) {
            $batch = $this->claim($device);
            $this->assertCount($count, $batch);
            $claimed = array_merge($claimed, collect($batch)->pluck('id')->all());
        }
        $last = $this->claim('dev-first');
        $this->assertCount(5, $last);
        $claimed = array_merge($claimed, collect($last)->pluck('id')->all());
        $this->assertCount(25, array_unique($claimed), 'capable agents never claim the same live job twice');
        sort($expected);
        sort($claimed);
        $this->assertSame($expected, $claimed, 'every kitchen intent survives multiple claim batches');
        $this->assertSame([], $this->claim('dev-second'));
        $this->assertSame(25, PosPrintJob::where('company_id', $this->companyA)->where('status', 'printing')->count());
        $this->assertSame(1, PosPrintJob::where('company_id', $this->companyB)->where('status', 'pending')->count());
    }

}
