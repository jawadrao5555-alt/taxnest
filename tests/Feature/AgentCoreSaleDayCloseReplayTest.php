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

    private function checkHeldPrice($company,$lease,$snapshot,$wire,$stamp,bool $recipe): void
    {
        $scope = $lease['scope'] + ['_lease_id'=>$lease['lease_id']];
        $hold = new \App\Models\AgentCoreEvent(['company_id'=>$company->id,'device_uid'=>$scope['device_id'],
            'event_scope'=>$scope,'occurred_at'=>$stamp,'payload'=>['command_type'=>'order.hold']]);
        $day = $snapshot['payload']['settings']['counter_fence']['day'];
        $makeLine = static fn($q,$item)=>$item + ['held_offer'=>$q,'unit_price_cents'=>5000,'product_id'=>(string)$q['product_id'],
            'item_type'=>'product','direct_consumption_snapshot'=>[]];
        $quotes = $snapshot['payload']['catalog']['counter_offers'];
        $items = $wire['payload']['sale']['items'];
        $original = $makeLine($quotes[0],$items[0]);
        $replacement = $makeLine($quotes[1],$items[1]);
        $verify = fn($line)=>\App\Services\CounterOfferPrice::verifyHeld($company,$hold,$line,$day);
        $deny = function ($fn) {
            try {
                $fn();
                self::fail('Invalid held terms must fail closed.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                self::assertNotEmpty($e->errors());
            }
        };
        self::assertSame('allocated-v1',$original['held_offer']['held_rule']);
        self::assertSame(90.0,(float)$verify($original)['net']);
        foreach (['held_proof','cash_proof','journal','day','product_name'] as $key) {
            $bad = $original;
            $bad['held_offer'][$key]='tampered';
            $deny(fn()=>$verify($bad));
        }
        $deny(fn()=>$verify(['quantity'=>6]+$original));
        $hold->payload=['command_type'=>'order.line.correct'];
        self::assertSame(45.0,(float)$verify(['quantity'=>1]+$original)['net']);
        $approved = $verify($replacement);
        self::assertSame((int)$quotes[1]['lot'],$approved['lot']);
        $this->travelTo($stamp->copy()->addMinutes(2));
        $hold->occurred_at=now();
        $deny(fn()=>$verify($replacement));

        $tax=$recipe ? 12.41 : 14;
        $total=$recipe ? 90 : 104;
        $sale=['order_id'=>'synthetic-held-1','order_type'=>'takeaway','discount_type'=>'amount','discount_value'=>10,'payment_method'=>'cash','payment'=>['method'=>'cash'],
            'business_date'=>$day,'counter_reporting'=>false,'cash_received'=>$total,'offline_uuid'=>(string) Str::uuid(),
            'items'=>[['line_total'=>100]+$replacement],'totals'=>['subtotal'=>100,'subtotal_cents'=>10000,
                'discount_amount'=>10,'discount_cents'=>1000,'tax_amount'=>$tax,'tax_cents'=>(int)round($tax*100),
                'total_amount'=>$total,'total_cents'=>$total*100,'tax_inclusive'=>$recipe]];
        $project = fn($row,$proof)=>app(\App\Services\AgentCoreSaleProjector::class)->project($company,$scope['device_id'],[
            'event_type'=>'sale.created','event_id'=>'synthetic-held-1:sale','scope'=>$scope,'occurred_at'=>now()->toIso8601String(),
            'payload'=>['schema'=>'pra.manual-immediate.v1','sale'=>$row]],$proof);
        $deny(fn()=>$project($sale,null));
        $deny(fn()=>$project(['payment_method'=>'card']+$sale,$approved));
        $deny(fn()=>$project($sale,['quantity'=>1]+$approved));
        $bad=$sale;
        $bad['totals']['discount_cents']=0;
        $deny(fn()=>$project($bad,$approved));
        self::assertDatabaseCount('pos_counter_offer_debits',0);
        self::assertDatabaseCount('pos_payments',0);
        $result=$project($sale,$approved);
        self::assertSame('projected',$result['status']);
        self::assertDatabaseHas('pos_payments',['transaction_id'=>$result['transaction_id'],'amount'=>$total]);
        self::assertDatabaseHas('pos_transaction_items',['transaction_id'=>$result['transaction_id'],'promotion_discount'=>10,'subtotal'=>90]);
        self::assertDatabaseHas('pos_transactions',['id'=>$result['transaction_id'],'tax_amount'=>$tax,'subtotal'=>$recipe ? 77.59 : 90]);
        self::assertDatabaseCount('pos_counter_offer_debits',1);
        self::assertDatabaseHas('pos_counter_offer_debits',['lot_id'=>$approved['lot'],'units'=>2]);
        Http::assertNothingSent();
    }

    public static function offerCases(): array
    {
        return [
            'head office taxable mix and recipe'=>[false,'exclusive',14,204,190,true,true,true,true,true,false,true],
            'head office direct lots'=>[false,'exclusive',29,209,180,true,false,false,false,false,false,true],
            'held allocated cash'=>[false,'exclusive',29,209,180,true,false,false,false,false,true],
            'held allocated recipe'=>[false,'inclusive',24.83,180,155.17,true,false,false,false,true,true],
            'partial recipe'=>[true,'exclusive',0,180,180,true,true,false,false,true],
            'partial mixed recipe'=>[false,'exclusive',14,204,190,true,true,true,true,true],
            'taxable stock pair'=>[false,'exclusive',29,209,180,true],
            'taxable regular mix'=>[false,'exclusive',30,220,190,true,false,true],
            'inclusive exempt companion'=>[false,'inclusive',12.41,190,177.59,true,false,true,true],
            'inclusive cash regular mix'=>[false,'inclusive_card_save',26.21,190,163.79,true,false,true],
            'sealed inclusive mix'=>[false,'inclusive',12.41,190,177.59,true,true,true,true],
            'sealed taxable mix'=>[false,'exclusive',14,204,190,true,true,true,true],
            'sealed stock'=>[true,'exclusive',0,180,180,true,true],'stock pair'=>[true,'exclusive',0,180,180,true],[true,'exclusive',0,90,90], [false,'exclusive',14,104,90],
            [false,'inclusive',12.41,90,77.59], [false,'inclusive_card_save',12.41,90,77.59]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('offerCases')]
    public function test_scoped_snapshot_offer_posts_one_cash_receipt_after_offer_end_and_rejects_tampering(bool $exempt, string $mode, float $tax, int $amount, float $base, bool $stock = false, bool $seal = false, bool $mixed = false, bool $secondExempt = false, bool $recipe = false, bool $held = false, bool $office = false): void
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
        $branch = $office ? null : DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic counter branch', 'is_active' => true,
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        $otherBranch = $office ? null : DB::table('branches')->insertGetId([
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
        $company->forceFill(['is_internal_account'=>true,'business_category'=>'restaurant','restaurant_mode'=>$held || $office,'inventory_enabled'=>$stock,'pos_tax_pricing_mode'=>$mode,'pos_tax_rate_cash'=>16])->save();
        \App\Services\PosFeatureService::flushGateCaches();
        $offer=\App\Models\PosPromotion::create(['company_id'=>$company->id,'title'=>'Short offer',
            'percent'=>10,'applies_to'=>'all','product_ids'=>[],'priority'=>1,'timezone'=>'Asia/Karachi',
            'starts_at'=>now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            'ends_at'=>now('UTC')->addMinute()->format('Y-m-d H:i:s'),'is_active'=>true]);
        self::assertTrue(\App\Services\PosPromotions::enabled($company));
        if ($stock) {
            $second = $product->replicate();
            $second->name='Tea';
            if ($mixed) {
                $offer->update(['applies_to'=>'selected','product_ids'=>[$product->id]]);
                $second->is_tax_exempt=$secondExempt;
            }
            $second->save();
            if ($recipe) {
                $milk=DB::table('ingredients')->insertGetId(['company_id'=>$company->id,'name'=>'Milk','unit'=>'L','min_stock_level'=>0,'cost_per_unit'=>1,'current_stock'=>1.25]);
                DB::table('ingredient_stocks')->insert(['company_id'=>$company->id,'branch_id'=>$branch,'ingredient_id'=>$milk,'quantity'=>1.25]);
                DB::table('product_recipes')->insert(['company_id'=>$company->id,'ingredient_id'=>$milk,'product_id'=>$second->id,
                    'quantity_needed'=>0.25,'recipe_version'=>3,'is_active'=>true]);
            }
            $unused = $product->replicate();
            $unused->name='Juice';
            $unused->save();
            foreach ([$product,$second,$unused] as $row) {
                DB::table('products')->insert(['id'=>$row->id,'company_id'=>$company->id,'hs_code'=>'00000000','name'=>$row->name]);
                DB::table('inventory_stocks')->insert(['company_id'=>$company->id,'branch_id'=>$branch,'product_id'=>$row->id,'quantity'=>5]);
            }
        }
        self::assertCount(1,\App\Services\PosPromotions::quotes($company,[$product]));
        $lease=app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company,$actor,$branch ?? 0,'synthetic-counter-a');
        DB::table('pos_agent_devices')->where('company_id',$company->id)->update(['last_seen_at'=>now()]);
        $input = new \Symfony\Component\Process\InputStream();
        $input->write(json_encode(['recipe'=>$recipe,'mixed'=>$mixed,'secondExempt'=>$secondExempt,'seal'=>$seal,'lease'=>$lease,'now'=>$stamp->getTimestampMs(),'stock'=>$stock,'exempt'=>$exempt,'mode'=>$mode,'tax'=>$tax,'amount'=>$amount], JSON_THROW_ON_ERROR)."\n");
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
                'device_uid'=>'synthetic-counter-a','branch_id'=>$branch ?? 0,'lease_id'=>$lease['lease_id'],
                'lease_token'=>$lease['token'],
            ]+json_decode($hello,true,512,JSON_THROW_ON_ERROR))->assertOk()->assertJsonCount($stock && !$mixed ? 3 : 1,'payload.catalog.counter_offers')->json();
            if ($stock) {
                $journal=json_decode($hello,true)['counter_journal'];
                $this->actingAs($actor,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch]);
                $requests=$snapshot['payload']['catalog']['counter_offers'];
                if ($mixed) {
                    foreach ([$second,$unused] as $row) {
                        $requests[]=['product_id'=>$row->id,'version'=>'regular-v1','percent'=>0];
                    }
                }
                foreach ($requests as $q) {
                    self::assertArrayNotHasKey('cash_proof',$q);
                    $request=['journal'=>$journal,'lease_id'=>$lease['lease_id'],'lease_token'=>$lease['token'],
                        'units'=>$recipe ? 5 : 2,'product_id'=>$q['product_id'],'price'=>50,'percent'=>$q['percent'],'version'=>$q['version']];
                    $allocate=fn($data)=>$this->postJson('/pos/desktop/counter-offer-stock',$data);
                    $allocate(['units'=>6]+$request)->assertUnprocessable();
                    $allocate(['price'=>40]+$request)->assertUnprocessable();
                    $allocate(['percent'=>15]+$request)->assertUnprocessable();
                    $allocate(['journal'=>(string)Str::uuid()]+$request)->assertUnprocessable();
                    if ($seal && $q['product_id']==$product->id) {
                        DB::beginTransaction();
                        try {
                            app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company,$actor,$branch ?? 0,'synthetic-counter-b');
                            $allocate($request)->assertUnprocessable();
                            self::assertDatabaseCount('pos_counter_offer_units',0);
                        } finally {
                            DB::rollBack();
                        }
                    }
                    $allocate($request)->assertOk();
                    $allocate($request)->assertOk();
                }
                self::assertDatabaseCount('pos_counter_offer_units',3);
                self::assertSame($recipe ? 5.0 : 9.0,(float)DB::table('inventory_stocks')->sum('quantity'));
                $snapshot=$this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/snapshot',[
                    'device_uid'=>'synthetic-counter-a','branch_id'=>$branch ?? 0,'lease_id'=>$lease['lease_id'],
                    'lease_token'=>$lease['token'],'counter_journal'=>$journal,
                ])->assertOk()->json();
            }
            if ($mixed) {
                $rows = collect($snapshot['payload']['catalog']['counter_offers'])->keyBy('product_id');
                self::assertSame(0,$rows[$second->id]['percent']);
                self::assertSame('regular-v1',$rows[$second->id]['version']);
                self::assertSame($rows[$product->id]['valid_before_ms'],$rows[$second->id]['valid_before_ms']);
            }
            $quote=$snapshot['payload']['catalog']['counter_offers'][0];
            self::assertSame((string)$lease['lease_id'],$quote['cash_lease']);
            self::assertSame(64,strlen($quote['cash_proof']));
            $input->write(json_encode($snapshot,JSON_THROW_ON_ERROR)."\n");
            if ($seal) {
                $line='';
                $process->waitUntil(function ($type,$bytes) use (&$line) {
                    if ($type==='out') $line.=$bytes;
                    return str_contains($line,"\n");
                });
                self::assertNotEmpty($line,$process->getErrorOutput());
                $event=json_decode($line,true,512,JSON_THROW_ON_ERROR);
                if ($recipe) {
                    self::assertSame(0.0,(float)DB::table('ingredient_stocks')->sole()->quantity);
                    self::assertCount(2,$event);
                    self::assertSame(3,$event[0]['payload']['sale']['items'][1]['recipe_snapshot'][0]['version']);
                    $original=$event[0];
                    $original['scope'][$office ? '_office_lease_id' : '_offer_lease_id']=(string)$lease['lease_id'];
                    $lots=\App\Services\CounterOfferPrice::verifyStock($company,$actor,$original);
                    self::assertTrue($lots[1]['partial_allowed']);
                    $altered=$original;
                    $altered['payload']['sale']['items'][1]['recipe_snapshot'][0]['quantity']=0.01;
                    try {
                        \App\Services\CounterOfferPrice::verifyStock($company,$actor,$altered);
                        self::fail('Recipe substitution must be rejected.');
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        self::assertArrayHasKey('items',$e->errors());
                    }
                    self::assertDatabaseCount('pos_counter_offer_debits',0);
                }
                $send=fn()=>$this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/events',[
                    'version'=>1,'device_uid'=>'synthetic-counter-a','events'=>$recipe ? $event : [$event],
                ])->assertOk()->assertJsonPath('results.0.status','projected');
                $send();
                if ($recipe) {
                    $extra=$original['payload']['sale'];
                    $extra['offline_uuid']=(string)Str::uuid();
                    try {
                        DB::transaction(fn()=>\App\Services\CounterOfferStock::redeem($lots,$extra,$actor->id,$company->id,$branch));
                        self::fail('Only one reserved unit remains.');
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        self::assertArrayHasKey('items',$e->errors());
                    }
                    self::assertDatabaseCount('pos_counter_offer_debits',4);
                    self::assertDatabaseCount('pos_payments',2);
                }
                $date=$stamp->toDateString();
                $status=fn()=>app(\App\Services\PosCounterWriterDay::class)->status($company->id,$branch,$date);
                $post=fn($data)=>$this->actingAs($actor,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                    ->from('/pos/day-close')->post('/pos/day-close',['date'=>$date]+$data);
                $post(['writer_action'=>'request','writer_version'=>$status()['version']])->assertSessionHas('success');
                $post([])->assertSessionHas('error');
                self::assertSame($recipe ? 5.0 : 9.0,(float)DB::table('inventory_stocks')->sum('quantity'));
                $fetch=fn($extra=[])=>$this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/snapshot',[
                    'device_uid'=>'synthetic-counter-a','branch_id'=>$branch ?? 0,'lease_id'=>$lease['lease_id'],
                    'lease_token'=>$lease['token'],'counter_journal'=>$journal,
                ]+$extra)->assertOk()->json();
                $input->write(json_encode(['snapshot'=>$fetch(),'reply'=>$send()->assertJsonPath('duplicate_count',$recipe ? 2 : 1)->json()],JSON_THROW_ON_ERROR)."\n");
                $input->close();
                $process->wait();
                self::assertTrue($process->isSuccessful(),$process->getErrorOutput());
                $proof=json_decode(trim(substr($process->getOutput(),strlen($hello.$line))),true,512,JSON_THROW_ON_ERROR);
                $fetch(['counter_proof'=>$proof]);
                self::assertSame(0,$status()['waiting']);
                $review=$this->actingAs($actor,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                    ->get('/pos/day-close?date='.$date)->assertOk();
                self::assertSame(1,preg_match('/name="counter_preview" value="([a-f0-9]{64})"/',$review->getContent(),$m));
                $post(['counter_preview'=>$m[1]])->assertSessionHas('success');
                $post(['counter_preview'=>$m[1]])->assertSessionHas('error');
                $closed = DB::table('pos_day_close_reports')->sole();
                self::assertSame((float)$amount*($recipe ? 2 : 1),(float)$closed->cash_amount);
                self::assertSame($tax*($recipe ? 2 : 1),(float)$closed->total_tax);
                self::assertSame(11.0,(float)DB::table('inventory_stocks')->sum('quantity'));
                self::assertSame($recipe ? 3 : 1,DB::table('pos_counter_offer_units')->whereNotNull('released_at')->count());
                self::assertSame($recipe ? 0 : 2,DB::table('pos_counter_offer_units')->whereNotNull('sale_uuid')->count());
                if ($recipe) {
                    self::assertDatabaseCount('pos_counter_offer_debits',4);
                    self::assertDatabaseCount('recipe_consumptions',2);
                    self::assertSame(0.25,(float)DB::table('ingredient_stocks')->sole()->quantity);
                    self::assertSame(0.25,(float)DB::table('ingredients')->where('id',$milk)->value('current_stock'));
                    self::assertSame(1.0,(float)DB::table('inventory_stocks')->where('product_id',$product->id)->value('quantity'));
                    self::assertSame(5.0,(float)DB::table('inventory_stocks')->where('product_id',$second->id)->value('quantity'));
                }
                Http::assertNothingSent();
                return;
            }
            $input->close();
            $process->wait();
            self::assertTrue($process->isSuccessful(),$process->getErrorOutput());
            $event=json_decode(substr($process->getOutput(),strlen($hello)),true,512,JSON_THROW_ON_ERROR);
        } finally {
            if ($process->isRunning()) $process->stop(1);
        }
        if ($held) {
            $this->checkHeldPrice($company,$lease,$snapshot,$recipe ? $event[0] : $event,$stamp,$recipe);
            return;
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
        if ($stock) {
            $bad=$event;
            $bad['event_id']=$bad['idempotency_key']='changed-second-stock-lot';
            $bad['payload']['sale']['offline_uuid']=(string) Str::uuid();
            $bad['payload']['sale']['counter_offer'][1]['journal']=(string) Str::uuid();
            $send($bad)->assertOk()->assertJsonPath('results.0.status','rejected');
            if (!$exempt) {
                foreach (['basis','snapshot','totals'] as $key) {
                    $bad=$event;
                    $bad['event_id']=$bad['idempotency_key']='changed-tax-'.$key;
                    $bad['payload']['sale']['offline_uuid']=(string) Str::uuid();
                    if ($key==='basis') $bad['payload']['sale']['counter_offer'][0]['cash_tax']['basis']=1;
                    if ($key==='snapshot') $bad['payload']['sale']['items'][0]['tax_snapshot']['exempt']=true;
                    if ($key==='totals') $bad['payload']['sale']['totals']['tax_amount']=0;
                    $send($bad)->assertOk()->assertJsonPath('results.0.status','rejected');
                }
            }
            self::assertSame(0,DB::table('pos_counter_offer_units')->whereNotNull('sale_uuid')->count());
            self::assertDatabaseCount('pos_payments',0);
        }
        $first=$send($event)->assertOk()->json('results.0');
        self::assertSame('projected',$first['status'],json_encode($first));
        $send($event)->assertOk()->assertJsonPath('duplicate_count',1)->assertJsonPath('results.0',$first);
        $this->assertDatabaseHas('pos_transaction_items',['transaction_id'=>$first['transaction_id'],
            'promotion_discount'=>10,'subtotal'=>90,'quantity'=>2]);
        $this->assertDatabaseHas('pos_payments',['transaction_id'=>$first['transaction_id'],'amount'=>$amount]);
        $this->assertDatabaseHas('pos_transactions',['id'=>$first['transaction_id'],'tax_amount'=>$tax,
            'total_amount'=>$amount,'subtotal'=>$base]);
        if ($mixed) {
            $this->assertDatabaseHas('pos_transaction_items',['transaction_id'=>$first['transaction_id'],
                'promotion_snapshot'=>null,'subtotal'=>100,'quantity'=>2]);
        }
        if ($stock) {
            self::assertSame(9.0,(float)DB::table('inventory_stocks')->sum('quantity'));
            self::assertSame(2,DB::table('inventory_movements')->where('type','sale')->count());
            self::assertSame(2,DB::table('pos_counter_offer_units')->whereNotNull('sale_uuid')->count());
            $bad=$event;
            $bad['event_id']=$bad['idempotency_key']='new-stock-event';
            $bad['payload']['sale']['offline_uuid']=(string) Str::uuid();
            $send($bad)->assertOk()->assertJsonPath('results.0.status','rejected');
            self::assertDatabaseCount('pos_payments',1);
            self::assertSame(9.0,(float)DB::table('inventory_stocks')->sum('quantity'));
            $writer = DB::table('pos_counter_writer_days')->where('journal_id',$journal)->sole();
            $release=fn()=>DB::transaction(fn()=>\App\Services\CounterOfferStock::releaseUnused(
                $company->id,$branch,$writer->business_date));
            $release();
            self::assertSame(9.0,(float)DB::table('inventory_stocks')->sum('quantity'));
            DB::table('pos_counter_writer_days')->where('id',$writer->id)->update([
                'challenge'=>(string)Str::uuid(),'sealed_lease_id'=>$lease['lease_id'],
                'sealed_sequence'=>1,'sealed_hash'=>str_repeat('a',64)]);
            $release();
            $release();
            self::assertSame(11.0,(float)DB::table('inventory_stocks')->sum('quantity'));
            self::assertSame(1,DB::table('pos_counter_offer_units')->whereNotNull('released_at')->count());
            Http::assertNothingSent();
            return;
        }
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
