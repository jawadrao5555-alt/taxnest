<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentCoreSaleDayCloseReplayTest extends TestCase
{
    use RefreshDatabase;

    public static function offerCases(): array
    {
        return [[true,'exclusive',0,90,90], [false,'exclusive',14,104,90],
            [false,'inclusive',12.41,90,77.59], [false,'inclusive_card_save',12.41,90,77.59]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('offerCases')]
    public function test_scoped_snapshot_offer_posts_one_cash_receipt_after_offer_end_and_rejects_tampering(bool $exempt, string $mode, float $tax, int $amount, float $base): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::fake();
        $company = Company::create([
            'name' => 'Synthetic Agent replay shop', 'ntn' => Str::random(12),
            'email' => Str::uuid().'@shop.test', 'status' => 'approved',
            'company_status' => 'active', 'product_type' => 'pos',
            'is_internal_account' => true, 'pra_reporting_enabled' => false,
        ]);
        $company->forceFill([
            'agent_api_key' => 'synthetic-day-close-key', 'agent_enabled' => true,
            'agent_core_enabled' => true,
            'pos_dayclose_provisional_action' => 'delete', 'pos_dayclose_final_local_action' => 'delete',
        ])->save();
        $stamp = now();
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic counter branch', 'is_active' => true,
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        $otherBranch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic other branch', 'is_active' => true,
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'role' => 'company_admin', 'pos_role' => 'pos_admin',
            'default_branch_id' => $branch, 'is_active' => true,
        ]);
        DB::table('subscriptions')->insert([
            'company_id' => $company->id, 'active' => true, 'start_date' => $stamp->toDateString(),
            'override_type' => 'lifetime', 'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        foreach (['synthetic-counter-a', 'synthetic-counter-b'] as $device) {
            DB::table('pos_agent_devices')->insert([
                'company_id' => $company->id, 'device_uid' => $device,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
        }
        DB::table('saas_local_bill_retention')->insert(['company_id' => $company->id, 'retain' => false]);


        $product=\App\Models\PosProduct::forceCreate(['company_id'=>$company->id,'name'=>'Water','price'=>50,
            'is_active'=>true,'is_tax_exempt'=>$exempt]);
        if (\Schema::hasColumn('pos_products','branch_id')) $product->forceFill(['branch_id'=>$branch])->save();
        $company->forceFill(['is_internal_account'=>true,'business_category'=>'restaurant','inventory_enabled'=>false,'pos_tax_pricing_mode'=>$mode,'pos_tax_rate_cash'=>16])->save();
        \App\Services\PosFeatureService::flushGateCaches();
        $offer=\App\Models\PosPromotion::create(['company_id'=>$company->id,'title'=>'Short offer',
            'percent'=>10,'applies_to'=>'all','product_ids'=>[],'priority'=>1,'timezone'=>'Asia/Karachi',
            'starts_at'=>now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            'ends_at'=>now('UTC')->addMinute()->format('Y-m-d H:i:s'),'is_active'=>true]);
        self::assertTrue(\App\Services\PosPromotions::enabled($company));
        self::assertCount(1,\App\Services\PosPromotions::quotes($company,[$product]));
        $lease=app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company,$actor,$branch,'synthetic-counter-a');
        DB::table('pos_agent_devices')->where('company_id',$company->id)->update(['last_seen_at'=>now()]);
        $input = new \Symfony\Component\Process\InputStream();
        $input->write(json_encode(['lease'=>$lease,'now'=>$stamp->getTimestampMs(),'exempt'=>$exempt,'mode'=>$mode,'tax'=>$tax,'amount'=>$amount], JSON_THROW_ON_ERROR)."\n");
        $process = new \Symfony\Component\Process\Process(['node','tests/Fixtures/counter-offer-replay.cjs'],base_path());
        $process->setInput($input);
        $process->start();
        try {
            $hello = '';
            $process->waitUntil(function ($type,$bytes) use (&$hello) {
                if ($type === 'out') $hello .= $bytes;
                return str_contains($hello,"\n");
            });
            self::assertNotEmpty($hello,$process->getErrorOutput());
            $snapshot=$this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/snapshot',[
                'device_uid'=>'synthetic-counter-a','branch_id'=>$branch,'lease_id'=>$lease['lease_id'],
                'lease_token'=>$lease['token'],
            ]+json_decode($hello,true,512,JSON_THROW_ON_ERROR))->assertOk()->assertJsonCount(1,'payload.catalog.counter_offers')->json();
            $quote=$snapshot['payload']['catalog']['counter_offers'][0];
            self::assertSame((string)$lease['lease_id'],$quote['cash_lease']);
            self::assertSame(64,strlen($quote['cash_proof']));
            $input->write(json_encode($snapshot,JSON_THROW_ON_ERROR)."\n");
            $input->close();
            $process->wait();
            self::assertTrue($process->isSuccessful(),$process->getErrorOutput());
            $event=json_decode(substr($process->getOutput(),strlen($hello)),true,512,JSON_THROW_ON_ERROR);
        } finally {
            if ($process->isRunning()) $process->stop(1);
        }
        $send = fn (array $event) => $this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/events', [
            'version' => 1, 'device_uid' => $event['scope']['device_id'], 'events' => [$event],
        ]);

        $this->travelTo($stamp->copy()->addMinutes(2));
        foreach (['rider_id', 'rider_assignment_revision', 'rider_settlement_id', 'rider_collection_amount',
                  'rider_partial_paid', 'delivery_credit_amount', 'delivery_status', 'assignment_ticket'] as $field) {
            $bad = $event;
            $bad['event_id'] = $bad['idempotency_key'] = 'invalid-dispatch-'.$field;
            $bad['payload']['sale']['offline_uuid'] = (string) Str::uuid();
            $bad['payload']['sale'][$field] = 1;
            $send($bad)->assertOk()->assertJsonPath('results.0.status', 'rejected');
        }
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertDatabaseCount('pos_payments', 0);
        $this->assertDatabaseCount('pos_print_jobs', 0);
        $first=$send($event)->assertOk()->json('results.0');
        self::assertSame('projected',$first['status'],json_encode($first));
        $send($event)->assertOk()->assertJsonPath('duplicate_count',1)->assertJsonPath('results.0',$first);
        $this->assertDatabaseHas('pos_transaction_items',['transaction_id'=>$first['transaction_id'],
            'promotion_discount'=>10,'subtotal'=>90,'quantity'=>2]);
        $this->assertDatabaseHas('pos_payments',['transaction_id'=>$first['transaction_id'],'amount'=>$amount]);
        $this->assertDatabaseHas('pos_transactions',['id'=>$first['transaction_id'],'tax_amount'=>$tax,
            'total_amount'=>$amount,'subtotal'=>$base]);
        $wrong=$event;
        $wrong['scope']['branch_id']=(string)$otherBranch;
        $send($wrong)->assertForbidden();
        foreach (['price','percent','product_id','cash_lease','valid_before_ms','cash_proof','tax','exemption','basis','time','quantity','discount'] as $key) {
            $bad=$event;
            $bad['event_id']=$bad['idempotency_key']='tampered-offer-'.$key;
            $bad['payload']['sale']['offline_uuid']=(string)Str::uuid();
            if ($key==='price') $bad['payload']['sale']['items'][0]['unit_price']=45;
            elseif ($key==='tax') $bad['payload']['sale']['totals']['tax_amount']=99;
            elseif ($key==='exemption') $bad['payload']['sale']['items'][0]['is_tax_exempt']=!$exempt;
            elseif ($key==='basis') $bad['payload']['sale']['counter_offer']['cash_tax']['basis']=1;
            elseif ($key==='time') $bad['occurred_at']=now()->toIso8601String();
            elseif ($key==='quantity') $bad['payload']['sale']['items'][0]['quantity']=3;
            elseif ($key==='discount') $bad['payload']['sale']['discount_value']=5;
            else $bad['payload']['sale']['counter_offer'][$key]='altered';
            $send($bad)->assertOk()->assertJsonPath('results.0.status','rejected');
        }
        self::assertDatabaseCount('pos_transactions',1);
        self::assertDatabaseCount('pos_payments',1);
        Http::assertNothingSent();
    }

    public function test_agent_lost_ack_and_equivalent_retry_do_not_recreate_a_day_closed_bill(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::fake();
        $company = Company::create([
            'name' => 'Synthetic Agent replay shop', 'ntn' => Str::random(12),
            'email' => Str::uuid().'@shop.test', 'status' => 'approved',
            'company_status' => 'active', 'product_type' => 'pos',
            'is_internal_account' => true, 'pra_reporting_enabled' => false,
        ]);
        $company->forceFill([
            'agent_api_key' => 'synthetic-day-close-key', 'agent_enabled' => true,
            'agent_core_enabled' => true,
            'pos_dayclose_provisional_action' => 'delete', 'pos_dayclose_final_local_action' => 'delete',
        ])->save();
        $stamp = now();
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic counter branch', 'is_active' => true,
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        $otherBranch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic other branch', 'is_active' => true,
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'role' => 'company_admin', 'pos_role' => 'pos_admin',
            'default_branch_id' => $branch, 'is_active' => true,
        ]);
        DB::table('subscriptions')->insert([
            'company_id' => $company->id, 'active' => true, 'start_date' => $stamp->toDateString(),
            'override_type' => 'lifetime', 'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        foreach (['synthetic-counter-a', 'synthetic-counter-b'] as $device) {
            DB::table('pos_agent_devices')->insert([
                'company_id' => $company->id, 'device_uid' => $device,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
        }
        DB::table('saas_local_bill_retention')->insert(['company_id' => $company->id, 'retain' => false]);

        $event = [
            'event_id' => 'initial-synthetic-sale', 'event_type' => 'sale.created',
            'idempotency_key' => 'initial-synthetic-sale-key', 'occurred_at' => $stamp->toIso8601String(),
            'scope' => [
                'company_id' => (string) $company->id, 'branch_id' => (string) $branch,
                'device_id' => 'synthetic-counter-a', 'user_id' => (string) $actor->id,
            ],
            'payload' => [
                'schema' => 'pra.manual-immediate.v1',
                'sale' => [
                    'offline_uuid' => (string) Str::uuid(),
                    'items' => [['type' => 'manual', 'name' => 'Synthetic Meal', 'quantity' => 1,
                        'unit_price' => 100, '_manual' => true, 'is_tax_exempt' => true]],
                    'payment_method' => 'cash', 'discount_type' => 'amount', 'discount_value' => 0,
                    'cash_received' => 100, 'totals' => ['total_amount' => 100],
                ],
            ],
        ];
        $send = fn (array $event) => $this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/events', [
            'version' => 1, 'device_uid' => $event['scope']['device_id'], 'events' => [$event],
        ]);
        $first = $send($event)->assertOk()->assertJsonPath('results.0.status', 'projected')->json('results.0');
        $id = $first['transaction_id'];
        $reference = $first['invoice_number'];
        $this->assertDatabaseHas('pos_transactions', ['id' => $id, 'branch_id' => $branch]);
        $this->assertDatabaseHas('pos_payments', ['transaction_id' => $id, 'amount' => 100]);

        $this->actingAs($actor, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')->post('/pos/day-close', ['date' => '2026-11-29'])->assertSessionHas('success');
        $this->assertDatabaseMissing('pos_transactions', ['id' => $id]);
        $this->assertDatabaseMissing('pos_payments', ['transaction_id' => $id]);
        $this->assertDatabaseMissing('saas_local_bill_records', ['company_id' => $company->id]);
        $dayReports = DB::table('pos_day_close_reports')->where('company_id', $company->id)->get()->all();
        $markers = DB::table('pos_sale_replays')->where('company_id', $company->id)->get()->all();
        $this->assertCount(1, $dayReports);
        $this->assertCount(1, $markers);

        $this->travelTo($stamp->addDay());
        $send($event)->assertOk()->assertJsonPath('duplicate_count', 1)->assertJsonPath('results.0', $first);
        $changed = $event;
        $changed['payload']['sale']['items'][0]['name'] = 'Different same-total line';
        $send($changed)->assertConflict();
        $alternate = $event;
        $alternate['event_id'] = 'alternate-synthetic-sale';
        $alternate['idempotency_key'] = 'alternate-synthetic-sale-key';
        $alternate['scope']['device_id'] = 'synthetic-counter-b';
        $send($alternate)->assertOk()->assertJsonPath('acknowledged_ids.0', $alternate['event_id'])
            ->assertJsonPath('results.0.replayed', true)
            ->assertJsonPath('results.0.receipt_unavailable', true)
            ->assertJsonPath('results.0.transaction_id', $id)
            ->assertJsonPath('results.0.invoice_number', $reference);

        $changedContents = $alternate;
        $changedContents['event_id'] = 'changed-contents-synthetic-sale';
        $changedContents['idempotency_key'] = 'changed-contents-synthetic-sale-key';
        $changedContents['payload']['sale']['items'][0]['name'] = 'Different same-total line';
        $send($changedContents)->assertOk()->assertJsonCount(0, 'acknowledged_ids')
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonMissingPath('results.0.transaction_id')
            ->assertJsonMissingPath('results.0.invoice_number');

        $changedAmount = $alternate;
        $changedAmount['event_id'] = 'changed-amount-synthetic-sale';
        $changedAmount['idempotency_key'] = 'changed-amount-synthetic-sale-key';
        $changedAmount['payload']['sale']['items'][0]['unit_price'] = 110;
        $changedAmount['payload']['sale']['totals']['total_amount'] = 110;
        $send($changedAmount)->assertOk()->assertJsonCount(0, 'acknowledged_ids')
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonMissingPath('results.0.transaction_id');

        $foreignBranch = $alternate;
        $foreignBranch['event_id'] = 'other-branch-synthetic-sale';
        $foreignBranch['idempotency_key'] = 'other-branch-synthetic-sale-key';
        $foreignBranch['scope']['branch_id'] = (string) $otherBranch;
        $send($foreignBranch)->assertOk()->assertJsonCount(0, 'acknowledged_ids')
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonMissingPath('results.0.transaction_id')
            ->assertJsonMissingPath('results.0.invoice_number');

        $this->assertDatabaseMissing('pos_transactions', ['company_id' => $company->id]);
        $this->assertDatabaseMissing('pos_payments', ['transaction_id' => $id]);
        $this->assertEquals($dayReports, DB::table('pos_day_close_reports')->where('company_id', $company->id)->get()->all());
        $this->assertEquals($markers, DB::table('pos_sale_replays')->where('company_id', $company->id)->get()->all());
        Http::assertNothingSent();
    }
}
