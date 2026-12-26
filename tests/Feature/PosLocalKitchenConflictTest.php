<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\AgentCoreAggregateMap;
use App\Services\KotPrintService;
use App\Services\PosBusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosLocalKitchenConflictTest extends TestCase
{
    use RefreshDatabase;

    private Company $shop;
    private User $owner;
    private RestaurantOrder $order;
    private int $line;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->shop = Company::create(['name'=>'Kitchen test', 'ntn'=>Str::random(12),
            'email'=>Str::uuid().'@shop.test', 'status'=>'approved', 'company_status'=>'active',
            'product_type'=>'pos', 'is_internal_account'=>true, 'pra_reporting_enabled'=>false]);
        $this->shop->forceFill(['restaurant_mode'=>true, 'feature_flags'=>['tables'=>true, 'kot'=>true, 'kitchen'=>true], 'agent_core_enabled'=>true, 'agent_enabled'=>true])->save();
        DB::table('subscriptions')->insert(['company_id'=>$this->shop->id, 'active'=>true,
            'start_date'=>now()->toDateString(), 'override_type'=>'lifetime', 'created_at'=>now(), 'updated_at'=>now()]);
        $this->owner = User::factory()->create(['company_id'=>$this->shop->id, 'role'=>'company_admin',
            'pos_role'=>'pos_admin', 'is_active'=>true]);
        $this->actingAs($this->owner,'pos');
        $this->order = RestaurantOrder::create(['company_id'=>$this->shop->id, 'order_number'=>'SYNTHETIC-1',
            'source'=>'agent_core', 'order_type'=>'takeaway', 'status'=>'held', 'created_by'=>$this->owner->id,
            'subtotal'=>150, 'total_amount'=>150]);
        $this->line = DB::table('restaurant_order_items')->insertGetId(['order_id'=>$this->order->id,
            'item_type'=>'manual', 'item_name'=>'Sample', 'quantity'=>1, 'unit_price'=>150, 'subtotal'=>150]);
    }

    private function assertBlocked(string $code): void
    {
        $id = $this->order->id;
        $url = "/pos/restaurant/orders/{$id}";
        $before = $this->order->fresh()->getAttributes();
        foreach (['delete'=>[], 'pay'=>['payment_method'=>'cash'], 'online-payment'=>['awaited'=>true]] as $route=>$input) {
            $response = $this->postJson("$url/$route", $input);
            $this->assertSame(409, $response->status(), $route.' '.$response->getContent());
            $response->assertJsonPath('code', $code);
        }
        $this->from('/pos/day-close')->post("/pos/day-close/open-order/{$id}/cancel")
            ->assertSessionHas('error', fn ($message)=>str_contains($message,'original counter'));
        $this->from('/pos/day-close')->post('/pos/day-close', [
            'date'=>PosBusinessDay::current($this->shop->id), 'clear_blockers'=>1])
            ->assertSessionHas('error', __('pos.dc_clear_partial', ['items'=>$this->order->order_number]));
        $this->assertSame($before,$this->order->fresh()->getAttributes());
        $this->assertDatabaseCount('pos_day_close_reports',0);
        $this->assertDatabaseCount('pos_transactions',0);
        $this->assertDatabaseCount('pos_payments',0);
        $this->assertDatabaseMissing('pos_print_jobs',['type'=>'kot_void']);
        Http::assertNothingSent();
    }

    public function test_active_and_interrupted_handoffs_block_cloud_changes_until_acknowledged(): void
    {
        $job = KotPrintService::openLocalHandoff($this->shop,$this->order,'original',[$this->line],
            'counter',$this->owner->id,now()->subDay(),true);
        $this->assertNotNull($job);
        $this->assertBlocked('local_kot_pending');
        $this->assertTrue(KotPrintService::markLocalHandoffActionRequired($job));
        $this->assertBlocked('local_kot_pending');
        DB::transaction(fn()=>KotPrintService::acknowledgeLocalHandoff($this->shop,$this->order,'original'));
        $this->assertSame('done',$job->fresh()->status);
        $this->postJson("/pos/restaurant/orders/{$this->order->id}/delete",
            ['cancellation_reason'=>'Kitchen confirmed','prepared_quantities'=>[$this->line=>0]])
            ->assertOk()->assertJsonPath('success',true);
        $this->assertSame('cancelled',$this->order->fresh()->status);
    }

    public function test_receipt_evidence_is_scoped_to_the_uncertain_attempt_and_never_replays_a_ticket(): void
    {
        $job = KotPrintService::openLocalHandoff($this->shop,$this->order,'extra-'.str_repeat('a',32),
            [$this->line],'counter',$this->owner->id,now(),true);
        $this->assertTrue(KotPrintService::markLocalHandoffActionRequired($job));
        $evidence = \App\Services\KotSlipReceipt::describe($this->shop->id,collect([$job->fresh()]))[0];
        $url = route('pos.api.kot-slip-received');
        $input = ['job_id'=>$job->id,'fingerprint'=>$evidence['fingerprint'],'slip_received'=>true];
        $this->postJson($url,['fingerprint'=>str_repeat('f',64)]+$input)->assertConflict();
        $this->postJson($url,['slip_received'=>false]+$input)->assertUnprocessable();
        $this->postJson($url,$input)->assertOk();
        $this->postJson($url,$input)->assertOk();
        $this->assertDatabaseCount('kot_slip_receipts',1);
        $this->assertDatabaseHas('kot_slip_receipts',['actor_id'=>$this->owner->id,'job_id'=>$job->id]);
        $this->assertSame('failed',$job->fresh()->status);
        $this->assertDatabaseCount('pos_print_jobs',1);
        // Receipt evidence is not a machine ACK, a waste decision or a payment.
        $this->assertBlocked('local_kot_pending');
    }

    public function test_pending_void_survives_ticket_ack_and_blocks_pay_under_the_order_lock(): void
    {
        $map = app(AgentCoreAggregateMap::class)->bind($this->shop->id,0,'restaurant_order','original',
            'restaurant_order',$this->order->id,['local_kot_item_ids'=>[$this->line]]);
        foreach (['original','void-1'] as $ticket) {
            $job = KotPrintService::openLocalHandoff($this->shop,$this->order,$ticket,[$this->line],
                'counter',$this->owner->id,now(),true);
            $job->update(['status'=>'done']);
        }
        // SQLite deterministic barrier: insert a void after the initial mapping
        // read returned its rows, before pay obtains its fresh locked order.
        $armed = true;
        DB::listen(function ($query) use (&$armed,$map) {
            if (!$armed || !str_contains($query->sql,'agent_core_aggregate_mappings') ||
                !str_starts_with($query->sql,'select') || !str_contains($query->sql,'metadata')) return;
            $armed = false;
            $map->update(['metadata'=>['local_kot_item_ids'=>[$this->line],'void_ticket'=>'void-1']]);
        });
        $this->postJson("/pos/restaurant/orders/{$this->order->id}/pay", ['payment_method'=>'cash'])
            ->assertStatus(409)->assertJsonPath('code','local_void_pending');
        $this->assertFalse($armed);
        $this->assertBlocked('local_void_pending');
    }

    public function test_explicit_hand_back_and_cloud_printer_failure_do_not_hold_cloud_authority(): void
    {
        $job = KotPrintService::openLocalHandoff($this->shop,$this->order,'returned',[$this->line],
            'counter',$this->owner->id,now(),true);
        $job->update(['status'=>'failed','render_query'=>'local=1','error'=>'Shop PC gave the slip back: no printer']);
        $cloud = $job->replicate();
        $cloud->forceFill(['claim_token'=>'cloud-1', 'target_printer'=>'Kitchen',
            'error'=>'unconfirmed_after_print_content_fetched'])->save();
        $this->postJson("/pos/restaurant/orders/{$this->order->id}/online-payment", ['awaited'=>true])
            ->assertOk()->assertJsonPath('awaited',true);
        $this->assertNotNull($this->order->fresh()->online_payment_awaited_at);
        Http::assertNothingSent();
    }

    public function test_normal_cloud_order_stays_cancellable_and_cashier_denial_is_preserved(): void
    {
        $this->order->update(['source'=>'pos']);
        $cashier = User::factory()->create(['company_id'=>$this->shop->id, 'role'=>'staff',
            'pos_role'=>'pos_cashier', 'is_active'=>true]);
        $url = "/pos/restaurant/orders/{$this->order->id}/delete";
        $this->actingAs($cashier,'pos')->postJson($url)->assertForbidden();
        $this->assertSame('held',$this->order->fresh()->status);
        $this->actingAs($this->owner,'pos')->postJson($url)->assertOk()->assertJsonPath('success',true);
        $this->assertSame('cancelled',$this->order->fresh()->status);
        Http::assertNothingSent();
    }
}
