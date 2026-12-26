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

class CounterHeldAllocationReplayTest extends TestCase
{
    use RefreshDatabase;

    public static function cases(): array
    {
        $cases = ['reduce'=>[true,false,false], 'stop first with receipt'=>[false,false,true],
            'replacement first with receipt'=>[false,true,true], 'unchanged after expiry'=>[false,false,false,true]];
        $out = [];
        foreach ([0,7] as $outlet) {
            $out["paired outlet $outlet"]=[$outlet,false,false,false,true,false,true];
            $out["paired mixed outlet $outlet"]=[$outlet,false,false,false,true,true,true];
            foreach ($cases as $name=>$args) {
                $out["outlet $outlet $name"]=[$outlet,...$args];
                $out["mixed outlet $outlet $name"]=[$outlet,...array_pad($args,4,false),true];
            }
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function test_signed_kitchen_reservations_and_once_only_cash(int $outlet,bool $reduce,bool $reverse,bool $evidence,bool $unchanged=false,bool $mixed=false,bool $paired=false): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = Company::create([
            'name' => 'Synthetic Agent replay shop', 'ntn' => Str::random(12),
            'email' => Str::uuid().'@shop.test', 'status' => 'approved',
            'company_status' => 'active', 'product_type' => 'pos',
            'is_internal_account' => true, 'pra_reporting_enabled' => false,
        ]);
        $company->forceFill([
            'agent_api_key' => 'synthetic-day-close-key', 'agent_enabled' => true,
            'agent_core_enabled' => true,'restaurant_mode'=>true,
            'pos_printer_settings'=>['kot_printer'=>'Synthetic','silent_print_enabled'=>true],
            'pos_dayclose_provisional_action' => 'delete', 'pos_dayclose_final_local_action' => 'delete',
        ])->save();
        $stamp = now();
        $branch = $outlet === 0 ? null : DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'id'=>7,'name' => 'Synthetic counter branch', 'is_active' => true,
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
            'is_active'=>true,'is_tax_exempt'=>false]);
        if (\Schema::hasColumn('pos_products','branch_id')) $product->forceFill(['branch_id'=>$branch])->save();
        $company->forceFill(['is_internal_account'=>true,'business_category'=>'restaurant','inventory_enabled'=>true,'pos_tax_pricing_mode'=>'exclusive','pos_tax_rate_cash'=>16])->save();
        \App\Services\PosFeatureService::flushGateCaches();
        $promo=\App\Models\PosPromotion::create(['company_id'=>$company->id,'title'=>'Short offer',
            'percent'=>10,'applies_to'=>'all','product_ids'=>[],'priority'=>1,'timezone'=>'Asia/Karachi',
            'starts_at'=>now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            'ends_at'=>now('UTC')->addMinute()->format('Y-m-d H:i:s'),'is_active'=>true]);
        self::assertTrue(\App\Services\PosPromotions::enabled($company));
        $second = $product->replicate();
        $second->name='Tea';
        $second->price=100;
        $second->save();
        $milk=DB::table('ingredients')->insertGetId(['company_id'=>$company->id,'name'=>'Milk','unit'=>'L','min_stock_level'=>0,'cost_per_unit'=>1,'current_stock'=>1.25]);
        DB::table('ingredient_stocks')->insert(['company_id'=>$company->id,'branch_id'=>$branch,'ingredient_id'=>$milk,'quantity'=>1.25]);
        DB::table('product_recipes')->insert(['company_id'=>$company->id,'ingredient_id'=>$milk,'product_id'=>$second->id,
            'quantity_needed'=>0.25,'recipe_version'=>3,'is_active'=>true]);
        $unused = $product->replicate();
        $unused->name='Juice';
        if ($mixed) {
            $unused->is_tax_exempt=true;
            $promo->update(['applies_to'=>'selected','product_ids'=>[$product->id,$second->id]]);
        }
        $unused->save();
        foreach ([$product,$second,$unused] as $row) {
            DB::table('products')->insert(['id'=>$row->id,'company_id'=>$company->id,'hs_code'=>'00000000','name'=>$row->name]);
            DB::table('inventory_stocks')->insert(['company_id'=>$company->id,'branch_id'=>$branch,'product_id'=>$row->id,'quantity'=>5]);
        }
        self::assertCount(1,\App\Services\PosPromotions::quotes($company,[$product]));
        if ($paired) {
            $cashier=User::factory()->create(['company_id'=>$company->id,'role'=>'staff','pos_role'=>'pos_cashier',
                'default_branch_id'=>$branch,'is_active'=>true]);
            $drawer=(string)DB::table('pos_terminals')->insertGetId(['company_id'=>$company->id,
                'terminal_name'=>'Paired','terminal_code'=>'P','is_active'=>true]);
        }
        $lease=app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company,$actor,$outlet,'synthetic-counter-a');
        DB::table('pos_agent_devices')->where('company_id',$company->id)->update(['last_seen_at'=>now()]);
        $input = new \Symfony\Component\Process\InputStream();
        $params=['lease'=>$lease,'day'=>\App\Services\PosBusinessDay::current($company->id),
            'now'=>$stamp->getTimestampMs(),'quantity'=>2,'mixed'=>$mixed,'unchanged'=>$unchanged,'reverse'=>$reverse,'evidence'=>$evidence];
        if ($reduce) $params['reduceBy']=1;
        $input->write(json_encode($params,JSON_THROW_ON_ERROR)."\n");
        $process=new \Symfony\Component\Process\Process(['node','pra-agent/test/held-stock-offer.test.js','--wire'],base_path());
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
                'device_uid'=>'synthetic-counter-a','branch_id'=>$outlet,'lease_id'=>$lease['lease_id'],
                'lease_token'=>$lease['token'],
            ]+json_decode($hello,true,512,JSON_THROW_ON_ERROR))->assertOk()->json();
            $journal=json_decode($hello,true)['counter_journal'];
            $this->actingAs($actor,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch]);
            if ($paired) {
                $headers=['X-NestPOS-Head-Office'=>'1','X-NestPOS-Counter-Resume'=>'1','X-NestPOS-Host'=>'synthetic-counter-a',
                    'X-NestPOS-Journal'=>$journal,'X-NestPOS-Drawer'=>$drawer,
                    'X-NestPOS-Invitation'=>bin2hex(random_bytes(32)),'X-NestPOS-Credential'=>bin2hex(random_bytes(32))];
                $endpoint=fn ($user,$fields)=>$this->actingAs($user,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                    ->getJson('https://localhost/pos/desktop/local-core-scope',$fields+$headers);
                $ticket=$endpoint($cashier,['X-NestPOS-Device-Uid'=>'synthetic-counter-b','X-NestPOS-Cashier'=>'request'])
                    ->assertOk()->json('cashier_ticket');
                $pair=$endpoint($actor,['X-NestPOS-Cashier'=>'redeem','X-NestPOS-Device-Uid'=>'synthetic-counter-a',
                    'X-NestPOS-Primary'=>(string)$lease['lease_id'],'X-NestPOS-Previous'=>'','X-NestPOS-Ticket'=>$ticket,
                    'X-NestPOS-Host-Proof'=>hash_hmac('sha256','cashier-v1|redeem|'.$ticket.'|',$lease['chain']['signing_secret'])])
                    ->assertOk()->assertJsonPath('lease.allowed_actions',['order.hold','order.settle'])->json();
                $delegate=(string)$pair['lease']['lease_id'];
                $refresh=fn()=>$this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/snapshot',[
                    'device_uid'=>'synthetic-counter-a','branch_id'=>$outlet,'lease_id'=>$lease['lease_id'],
                    'lease_token'=>$lease['token'],'counter_journal'=>$journal])->assertOk();
                $refresh()->assertJsonPath('payload.catalog.offer_delegates.0.lease_id',$delegate)
                    ->assertJsonMissingPath('payload.catalog.delegated_offers');
                DB::beginTransaction();
                try {
                    $conflict=\App\Models\AgentCoreScopeLease::findOrFail($delegate)->replicate();
                    $conflict->forceFill(['nonce'=>(string)Str::uuid(),'token_hash'=>bin2hex(random_bytes(32)),
                        'cashier_client_uid'=>'other-client','user_id'=>$actor->id,
                        'cashier_ticket_hash'=>bin2hex(random_bytes(32))])->save();
                    $refresh()->assertJsonMissingPath('payload.catalog.offer_delegates');
                } finally {
                    DB::rollBack();
                }
            }
            $offers=$snapshot['payload']['catalog']['counter_offers'];
            if ($mixed) $offers[]=['product_id'=>$unused->id,'unit_price'=>50,'percent'=>0,'version'=>'regular-v1'];
            foreach ($offers as $q) {
                $request=['journal'=>$journal,'lease_id'=>$lease['lease_id'],
                    'lease_token'=>$lease['token'],'units'=>5,'product_id'=>$q['product_id'],'price'=>$q['unit_price'],
                    'percent'=>$q['percent'],'version'=>$q['version']];
                $allocate=fn($override=[])=>$this->postJson('/pos/desktop/counter-offer-stock',$override+$request);
                if ($paired) {
                    foreach ([null,'',true,'0','01',(string)$lease['lease_id']] as $invalid) {
                        $allocate(['delegate_lease_id'=>$invalid])->assertUnprocessable();
                    }
                    $request['delegate_lease_id']=$delegate;
                    $allocate=fn($override=[])=>$this->postJson('/pos/desktop/counter-offer-stock',$override+$request);
                }
                if (!$mixed && !$outlet && $reduce && $q['product_id']===$product->id) {
                    $allocate(['lease_token'=>'wrong'])->assertForbidden();
                    $allocate(['journal'=>(string)Str::uuid()])->assertUnprocessable();
                    $foreign=$company->replicate(['account_code','product_company_id']);
                    $foreign->forceFill(['name'=>'Other tenant','email'=>Str::uuid().'@shop.test','ntn'=>Str::random(12),
                        'agent_api_key'=>Str::random(48)])->save();
                    $outsider=User::factory()->create(['role'=>'company_admin','pos_role'=>'pos_admin',
                        'company_id'=>$foreign->id,'is_active'=>true]);
                    $this->actingAs($outsider,'pos');
                    $allocate()->assertNotFound();
                    $this->actingAs($actor,'pos');
                    $alien=$product->replicate();
                    $alien->company_id=$foreign->id;
                    $alien->save();
                    $allocate(['product_id'=>$alien->id])->assertNotFound();
                    foreach (['duplicate','missing','new-branch'] as $fault) {
                        DB::beginTransaction();
                        try {
                            if ($fault==='new-branch') {
                                DB::table('branches')->insert(['company_id'=>$company->id,'name'=>'New outlet','is_active'=>true]);
                            } elseif ($fault==='duplicate') {
                                DB::table('inventory_stocks')->insert(['company_id'=>$company->id,'branch_id'=>null,
                                    'product_id'=>$product->id,'quantity'=>50]);
                            } else {
                                DB::table('inventory_stocks')->where('product_id',$product->id)->delete();
                            }
                            $allocate()->assertUnprocessable();
                            $this->assertDatabaseCount('pos_counter_offer_units',0);
                        } finally {
                            DB::rollBack();
                        }
                    }
                }
                if (!$mixed && !$outlet && $reduce && $q['product_id']===$second->id) {
                    DB::beginTransaction();
                    try {
                        DB::table('ingredient_stocks')->where('ingredient_id',$milk)->delete();
                        $allocate()->assertUnprocessable();
                        self::assertSame(1.25,(float)DB::table('ingredients')->find($milk)->current_stock);
                    } finally {
                        DB::rollBack();
                    }
                }
                $allocate()->assertOk();
                $allocate()->assertOk();
                if ($paired) {
                    $allocate(['units'=>4])->assertUnprocessable();
                    $noDelegate=$request;
                    unset($noDelegate['delegate_lease_id']);
                    $this->postJson('/pos/desktop/counter-offer-stock',$noDelegate)->assertUnprocessable();
                }
            }
            $snapshot=$this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/snapshot',[
                'device_uid'=>'synthetic-counter-a','branch_id'=>$outlet,'lease_id'=>$lease['lease_id'],
                'lease_token'=>$lease['token'],'counter_journal'=>$journal])->assertOk()->json();
            $signed=$snapshot['payload']['catalog'][$paired?'delegated_offers':'counter_offers'] ?? [];
            if ($paired) {
                self::assertSame([],array_column($snapshot['payload']['catalog']['counter_offers'] ?? [],'cash_proof'));
                self::assertSame([$delegate,$delegate,$delegate],array_column(array_column($signed,'delegate'),'lease_id'));
            }
            self::assertCount($mixed ? 2 : 3,array_column($signed,'held_proof'));
            if ($mixed) self::assertCount(3,array_column($signed,'basket_proof'));
            foreach ($signed as $q) {
                self::assertSame($outlet === 0,$q['head_office'] ?? false);
                self::assertSame($journal,$q['journal']);
            }
            if ($paired) $snapshot=['snapshot'=>$snapshot,'pair'=>$pair,'drawer'=>$drawer];
            $input->write(json_encode($snapshot,JSON_THROW_ON_ERROR)."\n");
            $input->close();
            $process->wait();
            self::assertTrue($process->isSuccessful(),$process->getErrorOutput());
            $events=json_decode(trim(substr($process->getOutput(),strlen($hello))),true,512,JSON_THROW_ON_ERROR)['events'];
            $send=fn($batch)=>$this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/events',[
                'version'=>1,'device_uid'=>'synthetic-counter-a','events'=>$batch])->assertOk()->json();
            $this->travel(2)->minutes();
            $initial=$unchanged?2:3;
            $reserved=($reduce || $unchanged ? 2 : 4) + (int)$mixed;
            $jobs=$unchanged ? 1 : ($reduce ? 2 : 3);
            $before=array_slice($events,0,$initial);
            $first=$send($before);
            self::assertSame(array_fill(0,$initial,'projected'),array_column($first['results'],'status'),json_encode($first));
            self::assertSame($reserved,(int)DB::table('pos_counter_offer_holds')->whereNull('settled_at')->sum('units'));
            $original=collect($signed)->firstWhere('product_id',$product->id);
            try {
                DB::transaction(fn()=>\App\Services\CounterOfferStock::redeem([$original],
                    ['items'=>[['quantity'=>5]],'offline_uuid'=>(string)Str::uuid()],$actor->id,$company->id,$branch));
                self::fail('An immediate sale spent units still reserved for the kitchen.');
            } catch (\Illuminate\Validation\ValidationException $conflict) {
                self::assertArrayHasKey('items',$conflict->errors());
            }
            $this->assertDatabaseCount('pos_counter_offer_debits',0);
            // Exercise the Day Close release service under a synthetic sealed
            // writer. The failed close must roll back its seal and every lot.
            $writer=DB::table('pos_counter_writer_days')->where('journal_id',$journal)->sole();
            $seal=fn()=>DB::table('pos_counter_writer_days')->where('id',$writer->id)->update([
                'challenge'=>(string)Str::uuid(),'sealed_lease_id'=>$lease['lease_id'],
                'sealed_sequence'=>count($events),'sealed_hash'=>str_repeat('a',64)]);
            $release=fn()=>DB::transaction(fn()=>\App\Services\CounterOfferStock::releaseUnused(
                $company->id,$branch,$writer->business_date));
            try {
                DB::transaction(function () use ($seal,$release) {
                    $seal();
                    $release();
                });
                self::fail('Day Close released an outstanding kitchen allocation.');
            } catch (\Illuminate\Validation\ValidationException $conflict) {
                self::assertSame(0,DB::table('pos_counter_offer_units')->whereNotNull('released_at')->count());
            }
            $id=DB::table('restaurant_orders')->sole()->id;
            $this->actingAs($actor,'pos')->postJson("/pos/restaurant/orders/$id/pay",['payment_method'=>'cash'])->assertConflict();
            $this->assertDatabaseCount('pos_transactions',0);
            $send($before);
            self::assertSame($jobs,DB::table('pos_print_jobs')->count());
            if (!$unchanged && !$reduce) {
                $partial=$send([$events[$initial++]]);
                self::assertSame('projected',$partial['results'][0]['status']);
                self::assertSame($reserved,(int)DB::table('pos_counter_offer_holds')->whereNull('settled_at')->sum('units'));
                $this->assertDatabaseCount('pos_transactions',0);
            }
            $tail=array_slice($events,$initial);
            if ($paired) {
                DB::beginTransaction();
                try {
                    DB::table('agent_core_scope_leases')->where('id',$delegate)->update(['revoked_at'=>now()]);
                    $denied=$send($tail);
                    self::assertSame('reconciliation-required',$denied['results'][0]['status'],json_encode($denied));
                    self::assertSame('scope-lease-review',$denied['results'][0]['dependency']);
                    self::assertSame([],$denied['acknowledged_ids']);
                    $this->assertDatabaseCount('pos_payments',0);
                    self::assertSame($reserved,(int)DB::table('pos_counter_offer_holds')->whereNull('settled_at')->sum('units'));
                } finally {
                    DB::rollBack();
                }
            }
            $result=$send($tail);
            self::assertSame(array_fill(0,count($tail),'projected'),array_column($result['results'],'status'),json_encode($result));
            $send($tail);
            self::assertSame(0,DB::table('pos_counter_offer_holds')->whereNull('settled_at')->count());
            $this->assertDatabaseCount('pos_transactions',1);
            self::assertSame(($reduce ? 52.0 : ($unchanged ? 104.0 : 209.0)) + ($mixed ? 50 : 0),(float)DB::table('pos_payments')->sole()->amount);
            self::assertSame(($reduce?1:2)+(int)$mixed,(int)DB::table('pos_counter_offer_debits')->sum('units'));
            self::assertSame($mixed ? 2 : 1,DB::table('pos_counter_offer_debits')->count());
            self::assertSame($reduce ? 7.0 : ($unchanged ? 14.0 : 29.0),(float)DB::table('pos_transactions')->sole()->tax_amount);
            self::assertSame($branch,DB::table('pos_transactions')->sole()->branch_id);
            self::assertSame('completed',DB::table('restaurant_orders')->sole()->status);
            self::assertSame(2,(int)DB::table('restaurant_order_items')->where('item_id',$product->id)->sole()->quantity);
            self::assertSame($mixed ? 2 : 1,DB::table('restaurant_order_items')->count());
            self::assertSame($jobs,DB::table('pos_print_jobs')->where('status','done')->count());
            self::assertSame(0.0,(float)DB::table('ingredient_stocks')->sole()->quantity);
            $seal();
            $release();
            $release();
            self::assertSame(3,DB::table('pos_counter_offer_units')->whereNotNull('released_at')->count());
            self::assertSame($reduce || $unchanged ? 1.25 : 0.75,(float)DB::table('ingredient_stocks')->sole()->quantity);
            self::assertSame($reduce ? 4 : ($unchanged ? 3 : 5),(int)DB::table('inventory_stocks')
                ->where('product_id',$product->id)->sole()->quantity);
            self::assertSame($mixed ? 4 : 5,(int)DB::table('inventory_stocks')
                ->where('product_id',$unused->id)->sole()->quantity);
            Http::assertNothingSent();
        } finally {
            $process->stop();
            $this->travelBack();
        }
    }
}
