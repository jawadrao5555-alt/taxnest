<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PosProduct;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\PosBusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PosOfflineReplayDayCloseTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $policy = 'delete'): Company
    {
        $company = Company::create([
            'name' => 'Synthetic offline replay shop',
            'ntn' => Str::random(12),
            'email' => Str::uuid().'@shop.test',
            'status' => 'approved',
            'company_status' => 'active',
            'product_type' => 'pos',
            'is_internal_account' => true,
            'pra_reporting_enabled' => false,
            'inventory_enabled' => true,
        ]);
        $company->forceFill([
            'pos_dayclose_provisional_action' => $policy,
            'pos_dayclose_final_local_action' => $policy,
        ])->save();
        DB::table('subscriptions')->insert([
            'company_id' => $company->id,
            'active' => true,
            'start_date' => now()->toDateString(),
            'override_type' => 'lifetime',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PosBusinessDay::forgetCutoff($company->id);

        return $company;
    }

    private function branch(Company $company, string $name): int
    {
        return (int) DB::table('branches')->insertGetId([
            'company_id' => $company->id,
            'name' => $name,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function actor(Company $company, ?int $branch = null, bool $owner = true): User
    {
        return User::factory()->create([
            'company_id' => $company->id,
            'role' => $owner ? 'company_admin' : 'staff',
            'pos_role' => $owner ? 'pos_admin' : 'pos_cashier',
            'default_branch_id' => $branch,
            'is_active' => true,
        ]);
    }

    private function product(Company $company, ?int $branch = null): PosProduct
    {
        $product = PosProduct::create([
            'company_id' => $company->id,
            'name' => 'Synthetic stock item',
            'price' => 150,
            'stock_quantity' => 20,
            'is_active' => true,
        ]);
        // The MySQL migration drops the historical DI-product FK; SQLite
        // retains it. Supply a matching synthetic row rather than disabling FKs.
        DB::table('products')->insert([
            'id' => $product->id,
            'company_id' => $company->id,
            'name' => $product->name,
            'hs_code' => '00000000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventory_stocks')->insert([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'branch_id' => $branch,
            'quantity' => 20,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $product;
    }

    private function payload(PosProduct $product, ?int $branch = null): array
    {
        return [
            'offline_uuid' => (string) Str::uuid(),
            'offline_queued_at' => now()->subMinutes(10)->toIso8601String(),
            'offline_branch_id' => $branch,
            'items' => [[
                'type' => 'product',
                'item_id' => $product->id,
                'name' => $product->name,
                'unit_price' => 150,
                'quantity' => 2,
            ]],
            'discount_type' => 'amount',
            'discount_value' => 0,
            'payment_method' => 'cash',
            'cash_received' => 400,
            'save_as_provisional' => true,
        ];
    }

    private function sync(User $actor, array $payload, ?int $branch = null): TestResponse
    {
        return $this->actingAs($actor, 'pos')
            ->withSession([BranchContextService::SESSION_KEY => $branch])
            ->postJson('/pos/invoice/store', $payload);
    }

    private function close(User $actor, string $date, ?int $branch = null): void
    {
        $this->actingAs($actor, 'pos')
            ->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')
            ->post('/pos/day-close', ['date' => $date])
            ->assertSessionHas('success');
    }

    private function evidence(Company $company, PosProduct $product): array
    {
        return [
            'bills' => DB::table('pos_transactions')->where('company_id', $company->id)->orderBy('id')->get()->all(),
            'payments' => DB::table('pos_payments')->orderBy('id')->get()->all(),
            'lines' => DB::table('pos_transaction_items')->orderBy('id')->get()->all(),
            'history' => DB::table('pos_deleted_history_totals')->where('company_id', $company->id)->orderBy('id')->get()->all(),
            'z_reports' => DB::table('pos_day_close_reports')->where('company_id', $company->id)->orderBy('id')->get()->all(),
            'fiscal' => DB::table('pra_logs')->where('company_id', $company->id)->orderBy('id')->get()->all(),
            'stock' => $product->fresh()->stock_quantity,
            'stock_balances' => DB::table('inventory_stocks')->where('company_id', $company->id)->orderBy('id')->get()->all(),
            'print_jobs' => DB::table('pos_print_jobs')->where('company_id', $company->id)->orderBy('id')->get()->all(),
            'retry_markers' => DB::table('pos_sale_replays')->where('company_id', $company->id)->orderBy('retry_hash')->get()->all(),
            'stock_rows' => DB::table('inventory_movements')->where('company_id', $company->id)->orderBy('id')->get()->all(),
        ];
    }

    private function assertDeletedReceiptReplay(TestResponse $reply, array $original): void
    {
        $reply->assertOk()->assertJson([
            'success' => true,
            'replayed' => true,
            'receipt_unavailable' => true,
            'transaction_id' => $original['transaction_id'],
            'invoice_number' => $original['invoice_number'],
        ]);
        foreach (['receipt_url', 'redirect', 'redirect_url', 'share_url'] as $key) {
            $this->assertNull($reply->json($key), "Deleted replay must not expose a {$key}.");
        }
        foreach (['auto_print', 'print', 'kot_pending'] as $key) {
            $this->assertFalse((bool) $reply->json($key), "Deleted replay must not request {$key}.");
        }
    }

    public static function cashierReplayScenarios(): array
    {
        return ['noted pair head office'=>[false,false,true,true,true,1,2,true],
            'noted single branch'=>[false,false,true,false,false,1,1,true],
            'pair head office inclusive'=>[false,false,true,true,true,1,2],
            'pair branch exempt'=>[false,false,true,false,false,1,2],
            'multi-unit branch inclusive'=>[false,false,true,false,true,2],
            'multi-unit head office exempt'=>[false,false,true,true,false,2],
            'head office repeat inclusive'=>[false,false,true,true,true],
            'head office repeat exempt'=>[false,false,true,true],
            'repeat inclusive cash after restart'=>[false,false,true,false,true],
            'head office duplicate balance'=>[true,false,false,true],
            'head office direct stock'=>[false,false,false,true], 'repeat twice across restart'=>[false,false,true], 'same signed batch twice' => [false], 'locked line changed before settlement' => [true],
            'delivery hold, no offline collection' => [false, true], 'address changed during outage' => [true, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cashierReplayScenarios')]
    public function test_signed_inclusive_cash_journal_replays_once_through_real_checkout(bool $conflict, bool $delivery = false, bool $repeat = false, bool $office = false, bool $inclusiveRepeat = false, int $initial = 1, int $extra = 1, bool $noted = false): void
    {
        Http::preventStrayRequests();
        $company = $this->company();
        $company->forceFill(['pos_tax_inclusive' => true, 'pos_tax_pricing_mode' => 'inclusive',
            'pos_tax_rate_cash' => 16, 'agent_enabled' => true, 'agent_core_enabled' => true])->save();
        if ($inclusiveRepeat) $company->forceFill(['restaurant_mode'=>true])->save();
        elseif ($repeat) $company->forceFill(['restaurant_mode'=>true, 'pos_tax_inclusive'=>false,
            'pos_tax_pricing_mode'=>'exclusive','pos_tax_rate_cash'=>0])->save();
        $branch = $office ? null : $this->branch($company, 'Test counter');
        $owner = $this->actor($company, $branch);
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch]);
        $taxable = $this->product($company, $branch);
        // 3 x Rs 151 has Rs 62.48 inclusive tax, not 3 x Rs 20.83.
        if ($inclusiveRepeat) $taxable->forceFill(['price'=>151])->save();
        $exempt = $this->product($company, $branch);
        $exempt->forceFill(['is_tax_exempt' => true, 'name' => 'Exempt sample'])->save();
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => 'counter']);
        $leases = app(\App\Services\AgentCoreScopeLeaseService::class);
        $lease = $leases->issue($company, $owner, $branch ?? 0, 'counter');
        $process = new \Symfony\Component\Process\Process(['node', 'tests/Fixtures/counter-inclusive-replay.cjs'], base_path());
        $process->setInput(json_encode([
            'noted'=>$noted, 'extra'=>$extra, 'initial'=>$initial, 'repeat'=>$repeat, 'inclusiveRepeat'=>$inclusiveRepeat, 'lease' => $lease, 'day' => PosBusinessDay::current($company->id),
            'customer' => $delivery ? \App\Models\PosCustomer::create(['company_id'=>$company->id,'name'=>'Sample',
                'phone'=>'03000000000','address'=>'Test street','is_active'=>true])->toArray() : null,
            'products' => array_map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'price' => (float) $p->price,
                'is_tax_exempt' => (bool) $p->is_tax_exempt], [$taxable, $exempt]),
        ], JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $wire = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        if ($delivery && $conflict) DB::table('pos_customers')->update(['address'=>'Other street']);
        $this->assertSame($repeat ? ['order.held','print.completed','order.updated','print.completed','order.updated','print.completed','order.settled'] : ($delivery ? ['order.held'] : ['order.held','order.settled']), array_column($wire, 'event_type'));
        $original = null;
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $events = $wire;
            $leases->acceptBatch($company, 'counter', $events, app(\App\Services\AgentCoreEventInboxService::class));
            foreach ($events as $event) {
                $result = app(\App\Services\AgentCoreProjectionService::class)->project($company, 'counter', $event);
                if ($delivery) {
                    $this->assertSame($conflict ? 'rejected' : 'projected', $result->status, json_encode($result->result));
                    if ($conflict) $this->assertSame('delivery_conflict', $result->result['code']);
                    continue;
                }
                if ($conflict && $event['event_type'] === 'order.held' && !$attempt) {
                    if ($office) {
                        // The first product is valid. The second must roll the
                        // entire projection back, including the first deduction.
                        DB::table('inventory_stocks')->insert(['company_id'=>$company->id,
                            'branch_id'=>null,'product_id'=>$exempt->id,'quantity'=>7]);
                    } else {
                        DB::table('restaurant_order_items')->where('item_id', $taxable->id)->increment('subtotal', 1);
                    }
                }
                if ($conflict && $event['event_type'] === 'order.settled') {
                    $this->assertSame('rejected', $result->status);
                    $this->assertSame($office ? 'sale_rejected' : 'settlement_drift', $result->result['code']);
                    continue;
                }
                $this->assertSame('projected', $result->status, json_encode([$result->error, $result->result]));
            }
            if ($delivery) {
                $this->assertDatabaseCount('pos_transactions', 0);
                $this->assertDatabaseCount('pos_payments', 0);
                $this->assertDatabaseCount('restaurant_orders', $conflict ? 0 : 1);
                $this->assertDatabaseCount('pos_print_jobs', $conflict ? 0 : 1);
                if (!$conflict) $this->assertDatabaseHas('restaurant_orders', [
                    'delivery_collection_mode'=>'rider','delivery_address'=>'Test street','status'=>'held',
                    'customer_name'=>'Sample','order_type'=>'delivery','pos_transaction_id'=>null,
                ]);
                continue;
            }
            if ($conflict) {
                foreach (['pos_transactions','pos_transaction_items','pos_payments','inventory_movements'] as $table) {
                    $this->assertDatabaseCount($table, 0);
                }
                $this->assertSame('held', DB::table('restaurant_orders')->sole()->status);
                $this->assertSame($office ? 47.0 : 40.0, (float) DB::table('inventory_stocks')->sum('quantity'));
                if ($office) $this->assertSame(20.0, (float) DB::table('inventory_stocks')->where('product_id',$taxable->id)->sole()->quantity);
                $this->assertSame(1, DB::table('pos_print_jobs')->where('type','kot')->count());
                continue;
            }
            $txn = DB::table('pos_transactions')->sole();
            if ($repeat) {
                if ($office) {
                    $this->assertNull($txn->branch_id);
                    $this->assertDatabaseCount('branches', 0);
                    $this->assertSame(0, DB::table('inventory_movements')->whereNotNull('branch_id')->count());
                }
                $this->assertSame($wire[6]['payload']['data']['sale_snapshot']['offline_uuid'], $txn->offline_uuid);
                $this->assertSame($txn->id, DB::table('restaurant_orders')->sole()->pos_transaction_id);
                $this->assertSame(($initial + $extra + 1) * ($inclusiveRepeat ? 151.0 : 150.0), (float) $txn->total_amount);
                $this->assertSame(($initial + $extra + 1) * ($inclusiveRepeat ? 151.0 : 150.0), (float) DB::table('pos_payments')->sole()->amount);
                $this->assertSame(3, DB::table('restaurant_order_items')->whereNotNull('kot_printed_at')->count());
                $this->assertSame(3, DB::table('pos_print_jobs')->where('type','kot')->count());
                $this->assertSame($inclusiveRepeat ? ($initial + $extra === 3 ? 83.31 : 62.48) : 0.0, (float) $txn->tax_amount);
                $this->assertSame($inclusiveRepeat ? ($initial + $extra === 3 ? 520.69 : 390.52) : ($initial + $extra + 1) * 150.0, (float) $txn->subtotal);
                $this->assertSame($inclusiveRepeat ? 20.0 : 19.0 - $initial - $extra, (float) DB::table('inventory_stocks')->where('product_id',$exempt->id)->value('quantity'));
                $this->assertSame($inclusiveRepeat ? 19.0 - $initial - $extra : 20.0, (float) DB::table('inventory_stocks')->where('product_id',$taxable->id)->value('quantity'));
                if ($noted) {
                    $this->assertSame(['No nuts', 'No nuts, Less salt', 'No nuts'],
                        DB::table('restaurant_order_items')->orderBy('id')->pluck('special_notes')->all());
                }
                $this->assertSame([$initial, $extra, 1], DB::table('restaurant_order_items')->orderBy('id')
                    ->pluck('quantity')->map(fn ($qty) => (int) $qty)->all());
                continue;
            }
            if ($office) {
                $this->assertNull($txn->branch_id);
                $this->assertDatabaseCount('branches', 0);
                $this->assertDatabaseCount('inventory_stocks', 2);
                $this->assertSame(2, DB::table('inventory_movements')->whereNull('branch_id')->count());
                $this->assertSame(0, DB::table('inventory_movements')->whereNotNull('branch_id')->count());
            }
            $this->assertSame($wire[1]['payload']['data']['sale_snapshot']['offline_uuid'], $txn->offline_uuid);
            $this->assertNotEmpty($txn->invoice_number);
            $this->assertSame('cash', $txn->payment_method);
            $payment = DB::table('pos_payments')->sole();
            $this->assertSame($txn->id, $payment->transaction_id);
            $this->assertSame('cash', $payment->payment_method);
            $this->assertSame(270.0, (float) $payment->amount);
            $this->assertSame(270.0, (float) $txn->cash_received);
            $this->assertSame(2, DB::table('pos_transaction_items')->count());
            $this->assertSame(281.38, (float) $txn->subtotal);
            $this->assertSame(18.62, (float) $txn->tax_amount);
            $this->assertSame(30.0, (float) $txn->discount_amount);
            $this->assertSame(270.0, (float) $txn->total_amount);
            $this->assertSame(300.0, (float) DB::table('restaurant_order_items')->sum('subtotal'));
            $this->assertSame($txn->id, DB::table('restaurant_orders')->sole()->pos_transaction_id);
            $this->assertSame(2, DB::table('agent_core_events')->where('projection_status','projected')->count());
            $this->assertSame(1, DB::table('pos_print_jobs')->where('type','kot')->count());
            foreach ([$taxable, $exempt] as $p) {
                $this->assertSame(19.0, (float) DB::table('inventory_stocks')->where('product_id',$p->id)->where('branch_id',$branch)->value('quantity'));
            }
            $facts = $this->evidence($company, $taxable);
            if ($original !== null) $this->assertEquals($original, $facts);
            $original = $facts;
        }
        Http::assertNothingSent();
    }

    public function test_deleted_paid_local_sync_retry_preserves_frozen_evidence_and_stock_even_without_receipt_retention(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::fake();
        $company = $this->company();
        $owner = $this->actor($company);
        $product = $this->product($company);
        $payload = $this->payload($product);
        DB::table('saas_local_bill_retention')->insert([
            'company_id' => $company->id, 'retain' => false,
        ]);

        $original = $this->sync($owner, $payload)->assertOk()->assertJson(['success' => true])->json();
        $id = $original['transaction_id'];
        $this->assertDatabaseHas('pos_transactions', [
            'id' => $id, 'invoice_mode' => 'local', 'status' => 'completed',
            'payment_method' => 'cash', 'business_date' => '2026-11-29',
        ]);
        $this->assertDatabaseHas('pos_payments', ['transaction_id' => $id, 'amount' => $original['total_amount']]);
        $this->assertSame(18, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('inventory_movements', ['company_id' => $company->id, 'reference_id' => $id, 'type' => 'sale']);

        $this->close($owner, '2026-11-29');
        $this->assertDatabaseMissing('pos_transactions', ['id' => $id]);
        $this->assertDatabaseMissing('pos_payments', ['transaction_id' => $id]);
        $this->assertDatabaseMissing('pos_transaction_items', ['transaction_id' => $id]);
        $this->assertDatabaseMissing('saas_local_bill_records', ['company_id' => $company->id]);
        $frozen = $this->evidence($company, $product);
        $this->assertCount(1, $frozen['history']);
        $this->assertCount(1, $frozen['retry_markers']);
        $report = $frozen['z_reports'][0];
        $this->assertSame(1, (int) $report->deleted_provisional_count);
        $this->assertSame((float) $original['total_amount'],
            (float) json_decode($report->local_summary, true)['provisional']['amount']);

        $this->travelTo(now()->addDay());
        $this->assertDeletedReceiptReplay($this->sync($owner, $payload), $original);
        $this->assertEquals($frozen, $this->evidence($company, $product));

        // A new UUID is a genuine new payment, even if the Local series resets
        // and gives it the same human-visible reference as the deleted receipt.
        $new = $this->sync($owner, $this->payload($product))->assertOk()->assertJson(['success' => true])->json();
        $this->assertNotSame($id, $new['transaction_id']);
        $this->assertSame($original['invoice_number'], $new['invoice_number']);
        $this->assertDatabaseHas('pos_transactions', ['id' => $new['transaction_id'], 'business_date' => '2026-11-30']);
        $afterNew = $this->evidence($company, $product);
        $this->assertDeletedReceiptReplay($this->sync($owner, $payload), $original);
        $this->assertEquals($afterNew, $this->evidence($company, $product));
        Http::assertNothingSent();
    }

    public function test_deleted_receipt_replay_is_branch_and_tenant_scoped(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::fake();
        $company = $this->company();
        $branchA = $this->branch($company, 'Branch A');
        $branchB = $this->branch($company, 'Branch B');
        $owner = $this->actor($company, $branchA);
        $cashierA = $this->actor($company, $branchA, false);
        $cashierB = $this->actor($company, $branchB, false);
        $product = $this->product($company, $branchA);
        $payload = $this->payload($product, $branchA);
        $original = $this->sync($cashierA, $payload, $branchA)->assertOk()->json();
        $this->assertDatabaseHas('pos_transactions', ['id' => $original['transaction_id'], 'branch_id' => $branchA]);
        $this->close($owner, '2026-11-29', $branchA);
        $this->assertDatabaseMissing('pos_transactions', ['id' => $original['transaction_id']]);
        $frozen = $this->evidence($company, $product);
        $this->travelTo(now()->addDay());

        $this->assertDeletedReceiptReplay($this->sync($cashierA, $payload, $branchA), $original);
        // Even a crafted payload/session naming A cannot grant cashier B access.
        $denied = $this->sync($cashierB, $payload, $branchA);
        $this->assertContains($denied->status(), [403, 404]);
        $this->assertNull($denied->json('transaction_id'));
        $this->assertNull($denied->json('invoice_number'));
        $this->assertEquals($frozen, $this->evidence($company, $product));

        $foreign = $this->company();
        $foreignBranch = $this->branch($foreign, 'Foreign branch');
        $foreignOwner = $this->actor($foreign, $foreignBranch);
        $foreignPayload = $this->payload($this->product($foreign, $foreignBranch), $foreignBranch);
        $foreignPayload['offline_uuid'] = $payload['offline_uuid'];
        $foreignSale = $this->sync($foreignOwner, $foreignPayload, $foreignBranch)->assertOk()->assertJson(['success' => true])->json();
        $this->assertNotSame($original['transaction_id'], $foreignSale['transaction_id']);
        $this->assertDatabaseHas('pos_transactions', [
            'id' => $foreignSale['transaction_id'], 'company_id' => $foreign->id, 'branch_id' => $foreignBranch,
        ]);
        // Global payment/line array deliberately excluded here because the second
        // tenant did write its own payment, never a payment for the first tenant.
        $expectedOwn = array_diff_key($frozen, array_flip(['lines', 'payments']));
        $this->assertEquals($expectedOwn, array_intersect_key($this->evidence($company, $product), $expectedOwn));
        Http::assertNothingSent();
    }
    public function test_browser_first_sync_keeps_the_contact_proven_before_an_audited_correction(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::fake();
        $company = $this->company();
        $owner = $this->actor($company);
        $product = $this->product($company);
        $customer = \App\Models\PosCustomer::create([
            'company_id' => $company->id, 'name' => 'Synthetic historic contact', 'phone' => '03340001111',
        ]);
        $other = \App\Models\PosCustomer::create([
            'company_id' => $company->id, 'name' => 'Synthetic historic contact', 'phone' => '03340003333',
        ]);
        $original = $this->payload($product) + [
            'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_phone' => '+92 334 0001111',
        ];
        \App\Services\PosCustomerPhoneIdentity::updateProfile($customer, ['phone' => '03340002222'], $owner->id);

        $bad = array_replace($original, ['offline_uuid' => (string) Str::uuid(), 'customer_phone' => $other->phone]);
        $this->sync($owner, $bad)->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
        $this->assertDatabaseMissing('pos_transactions', ['company_id' => $company->id, 'offline_uuid' => $bad['offline_uuid']]);

        $receipt = $this->sync($owner, $original)->assertOk()->assertJsonPath('success', true)->json('transaction_id');
        $this->assertDatabaseHas('pos_transactions', [
            'id' => $receipt, 'customer_id' => $customer->id, 'customer_phone' => '+92 334 0001111',
        ]);
        $this->assertSame('03340002222', $customer->fresh()->phone);
        Http::assertNothingSent();
    }


    public function test_two_cashiers_reconciling_original_keys_do_not_reopen_the_closed_drawer(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = $this->company();
        $branch = $this->branch($company, 'Synthetic counter branch');
        $owner = $this->actor($company, $branch);
        $cashiers = [$this->actor($company, $branch, false), $this->actor($company, $branch, false)];
        $product = $this->product($company, $branch);
        $payloads = [$this->payload($product, $branch), $this->payload($product, $branch)];
        $payloads[1]['items'][0]['quantity'] = 1;
        $originals = [];
        foreach ([1, 0] as $index) {
            $originals[$index] = $this->sync($cashiers[$index], $payloads[$index], $branch)
                ->assertOk()->assertJson(['success' => true])->json();
            $this->assertDatabaseHas('pos_transactions', [
                'id' => $originals[$index]['transaction_id'], 'branch_id' => $branch, 'company_id' => $company->id,
                'offline_uuid' => $payloads[$index]['offline_uuid'], 'payment_method' => 'cash',
            ]);
        }
        $this->assertNotSame($originals[0]['transaction_id'], $originals[1]['transaction_id']);
        $this->assertNotSame($originals[0]['invoice_number'], $originals[1]['invoice_number']);
        $this->assertDatabaseCount('pos_payments', 2);
        $this->assertSame(17, (int) $product->fresh()->stock_quantity);
        $before = $this->evidence($company, $product);
        foreach ([0, 1] as $index) {
            $this->sync($cashiers[$index], $payloads[$index], $branch)->assertOk()
                ->assertJson(['replayed' => true, 'transaction_id' => $originals[$index]['transaction_id']]);
        }
        $this->assertEquals($before, $this->evidence($company, $product));
        // Only the owner closes, after both originals have reached the server.
        $this->close($owner, '2026-11-29', $branch);
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        $this->assertDatabaseCount('pos_payments', 0);
        $frozen = $this->evidence($company, $product);
        $this->travelTo(now()->addDay());
        foreach ([1, 0, 1] as $index) {
            $this->assertDeletedReceiptReplay($this->sync($cashiers[$index], $payloads[$index], $branch), $originals[$index]);
            $this->assertEquals($frozen, $this->evidence($company, $product));
        }
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cashierOutlets')]
    public function test_lan_cashier_online_redemption_binds_one_client_and_the_existing_host(bool $explicit): void
    {
        Http::preventStrayRequests();
        $company=$this->company('save');
        $company->forceFill(['agent_enabled'=>true,'agent_core_enabled'=>true,
            'restaurant_mode'=>true,'agent_api_key'=>'host-test-key'])->save();
        $branch=$explicit ? $this->branch($company,'Satellite test') : null;
        $owner=$this->actor($company,$branch);
        $cashier=$this->actor($company,$branch,false);
        foreach (['primary','satellite'] as $device) {
            DB::table('pos_agent_devices')->insert(['company_id'=>$company->id,'device_uid'=>$device,'last_seen_at'=>now()]);
        }
        $lease=app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company,$owner,$branch ?? 0,'primary');
        $journal=(string)Str::uuid();
        $this->withToken('host-test-key')->postJson('/api/agent/v2/snapshot',[
            'branch_id'=>$branch ?? 0,'device_uid'=>'primary','counter_journal'=>$journal,
            'lease_id'=>$lease['lease_id'],'lease_token'=>$lease['token'],
        ])->assertOk();
        $headers=['X-NestPOS-Head-Office'=>'1','X-NestPOS-Counter-Resume'=>'1',
            'X-NestPOS-Host'=>'primary','X-NestPOS-Journal'=>$journal,
            'X-NestPOS-Invitation'=>hash('sha256','invitation'),'X-NestPOS-Credential'=>hash('sha256','fixture')];
        $endpoint=fn ($user,$fields)=>$this->actingAs($user,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
            ->getJson('https://localhost/pos/desktop/local-core-scope',$fields+$headers);
        $request=['X-NestPOS-Device-Uid'=>'satellite','X-NestPOS-Cashier'=>'request'];
        $endpoint($cashier,['X-NestPOS-Device-Uid'=>'unregistered']+$request)->assertForbidden();
        $endpoint($owner,$request)->assertForbidden();
        $ticket=$endpoint($cashier,$request)->assertOk()->assertJsonMissingPath('lease')
            ->assertJsonStructure(['desktop_resume'=>['key']])->json('cashier_ticket');
        $this->assertDatabaseCount('agent_core_scope_leases',1);
        $redeem=fn ($mode,$previous='')=>['X-NestPOS-Cashier'=>$mode,'X-NestPOS-Device-Uid'=>'primary',
            'X-NestPOS-Primary'=>(string)$lease['lease_id'],'X-NestPOS-Previous'=>$previous,'X-NestPOS-Ticket'=>$ticket,
            'X-NestPOS-Host-Proof'=>hash_hmac('sha256',implode('|',['cashier-v1',$mode,$ticket,$previous]),$lease['chain']['signing_secret'])];
        foreach (['X-NestPOS-Host-Proof','X-NestPOS-Invitation','X-NestPOS-Credential','X-NestPOS-Journal'] as $field) {
            $endpoint($owner,[$field=>hash('sha256','wrong')]+$redeem('redeem'))->assertForbidden();
        }
        $endpoint($cashier,$redeem('redeem'))->assertForbidden();
        $grant=$endpoint($owner,$redeem('redeem'))->assertOk()
            ->assertJsonPath('lease.scope.device_id','primary')->assertJsonPath('lease.scope.user_id',(string)$cashier->id)
            ->assertJsonPath('client_uid','satellite')->assertJsonPath('shared_counter.journal',$journal)
            ->assertJsonPath('lease.allowed_actions',['order.hold','order.settle'])->json('lease.lease_id');
        $endpoint($owner,$redeem('redeem'))->assertForbidden();
        foreach ([[$owner,'satellite'],[$cashier,'primary'],[$cashier,'satellite']] as [$login,$uid]) {
            try {
                app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company,$login,$branch ?? 0,$uid);
                self::fail('A second writer was granted');
            } catch (\Illuminate\Validation\ValidationException $error) {
                self::assertArrayHasKey('scope',$error->errors());
            }
        }
        DB::table('pos_agent_devices')->where('device_uid','satellite')->update(['last_seen_at'=>now()->subHour()]);
        $check=$redeem('check',(string)$grant);
        $endpoint($owner,$check)->assertOk()->assertJsonPath('current_lease',$grant)->assertJsonMissingPath('lease');
        DB::table('agent_core_scope_leases')->where('id',$grant)->update(['revoked_at'=>now()]);
        $endpoint($owner,$check)->assertForbidden();
        $this->assertDatabaseCount('agent_core_scope_leases',2);
        Http::assertNothingSent();
    }

    public function test_paired_cashiers_need_distinct_registered_clients_actors_and_drawers(): void
    {
        Http::preventStrayRequests();
        $company = $this->company('save');
        $company->forceFill(['agent_enabled'=>true, 'agent_core_enabled'=>true,
            'restaurant_mode'=>true, 'agent_api_key'=>'paired-key'])->save();
        $branch = $this->branch($company, 'Registered outlet');
        $owner = $this->actor($company,$branch);
        $first = $this->actor($company,$branch,false);
        $second = $this->actor($company,$branch,false);
        $other = $this->actor($company,$this->branch($company,'Other outlet'),false);
        foreach (['primary','pc-a','pc-b'] as $uid) {
            DB::table('pos_agent_devices')->insert(['company_id'=>$company->id,'device_uid'=>$uid,'last_seen_at'=>now()]);
        }
        foreach (['A','B'] as $code) {
            $drawers[] = (string)DB::table('pos_terminals')->insertGetId(['company_id'=>$company->id,
                'terminal_name'=>$code,'terminal_code'=>$code,'is_active'=>true]);
        }
        [$a,$b] = $drawers;
        $lease = app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company,$owner,$branch,'primary');
        $journal = (string)Str::uuid();
        $this->withToken('paired-key')->postJson('/api/agent/v2/snapshot',[
            'branch_id'=>$branch, 'device_uid'=>'primary', 'counter_journal'=>$journal,
            'lease_id'=>$lease['lease_id'], 'lease_token'=>$lease['token'],
        ])->assertOk();
        $pair = function ($cashier,$client,$drawer) use ($branch,$owner,$lease,$journal) {
            $headers=['X-NestPOS-Host'=>'primary','X-NestPOS-Journal'=>$journal,
                'X-NestPOS-Drawer'=>$drawer,'X-NestPOS-Counter-Resume'=>'1',
                'X-NestPOS-Invitation'=>bin2hex(random_bytes(32)),'X-NestPOS-Credential'=>bin2hex(random_bytes(32))];
            $endpoint=fn ($user,$fields)=>$this->actingAs($user,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                ->getJson('https://localhost/pos/desktop/local-core-scope',$fields+$headers);
            $response=$endpoint($cashier,['X-NestPOS-Device-Uid'=>$client,'X-NestPOS-Cashier'=>'request']);
            if (!$response->isSuccessful()) return $response;
            $ticket=$response->json('cashier_ticket');
            return $endpoint($owner,['X-NestPOS-Cashier'=>'redeem','X-NestPOS-Device-Uid'=>'primary',
                'X-NestPOS-Primary'=>(string)$lease['lease_id'],'X-NestPOS-Previous'=>'','X-NestPOS-Ticket'=>$ticket,
                'X-NestPOS-Host-Proof'=>hash_hmac('sha256','cashier-v1|redeem|'.$ticket.'|',$lease['chain']['signing_secret'])]);
        };
        $pair($first,'pc-a',$a)->assertOk();
        $pair($second,'pc-a',$b)->assertForbidden();
        $pair($first,'pc-b',$b)->assertForbidden();
        $pair($second,'pc-b',$a)->assertForbidden();
        $pair($second,'pc-b','0'.$a)->assertForbidden();
        $pair($other,'pc-b',$b)->assertStatus(422)->assertJsonPath('error','branch_unavailable')->assertJsonMissingPath('lease');
        $plan = DB::table('pricing_plans')->insertGetId(['price'=>100,'name'=>'Counter limits','product_type'=>'pos',
            'invoice_limit'=>-1,'max_terminals'=>2,'user_limit'=>3,'max_users'=>3,'offline_enabled'=>true]);
        DB::table('subscriptions')->where('company_id',$company->id)->update(['pricing_plan_id'=>$plan]);
        $pair($second,'pc-b',$b)->assertForbidden();
        DB::table('pricing_plans')->where('id',$plan)->update(['max_terminals'=>3,'user_limit'=>2]);
        $pair($second,'pc-b',$b)->assertForbidden();
        DB::table('pricing_plans')->where('id',$plan)->update(['user_limit'=>3]);
        $pair($second,'pc-b',$b)->assertOk()->assertJsonPath('lease.allowed_actions',['order.hold','order.settle']);
        $this->assertDatabaseCount('agent_core_scope_leases',3);
        foreach (['pc-a'=>$a,'pc-b'=>$b] as $client=>$drawer) {
            $this->assertDatabaseHas('agent_core_scope_leases',['device_uid'=>'primary','cashier_client_uid'=>$client,
                'cashier_drawer'=>$drawer,'cashier_journal'=>$journal,'branch_id'=>$branch]);
        }
        Http::assertNothingSent();
    }

    public function test_second_cashier_requires_the_same_enrolled_journal_and_gets_only_hold_and_cash_authority(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        foreach ([false, true] as $withBranch) {
            $company = $this->company('save');
            $company->forceFill(['agent_enabled' => true, 'agent_core_enabled' => true,
                'restaurant_mode' => true, 'agent_api_key' => 'test-key-'.$company->id])->save();
            $branch = $withBranch ? $this->branch($company, 'Selected shop') : null;
            $primary = $this->actor($company, $branch);
            $secondary = $this->actor($company, $branch, false);
            $device = 'test-till-'.$company->id;
            DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device,
                'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $lease = app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company, $primary, $branch ?? 0, $device);
            $journal = (string) Str::uuid();
            $headers = ['X-NestPOS-Device-Uid' => $device, 'X-NestPOS-Shared-Counter' => $journal];
            $this->withToken('test-key-'.$company->id)->postJson('/api/agent/v2/snapshot', [
                'branch_id' => $branch ?? 0, 'device_uid' => $device, 'counter_journal' => $journal,
                'lease_id' => $lease['lease_id'], 'lease_token' => $lease['token'],
            ])->assertOk()->assertJsonPath('payload.settings.counter_fence.restaurant', true)
                ->assertJsonPath('payload.settings.counter_fence.append_extra_note', true);
            $this->actingAs($secondary, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch]);
            $url = '/pos/desktop/local-core-scope';
            $this->getJson($url, ['X-NestPOS-Shared-Counter' => (string) Str::uuid()] + $headers)
                ->assertForbidden()->assertJsonMissingPath('lease');
            $grant = $this->getJson($url, $headers)->assertOk()
                ->assertJsonPath('lease.scope.user_id', (string) $secondary->id)
                ->assertJsonPath('lease.scope.branch_id', (string) ($branch ?? 0))
                ->assertJsonPath('lease.allowed_actions', ['order.hold', 'order.settle'])
                ->assertJsonPath('shared_counter.journal', $journal)->assertJsonMissingPath('desktop_resume');
            $id = $grant->json('lease.lease_id');
            $check = ['X-NestPOS-Check-Shared' => (string) $id] + $headers;
            $before = DB::table('agent_core_scope_leases')->count();
            $this->getJson($url, $check)->assertOk()->assertJsonPath('current_lease', $id)
                ->assertJsonPath('shared_counter.journal', $journal)->assertJsonMissingPath('lease');
            $this->getJson($url, ['X-NestPOS-Check-Shared'=>(string)$lease['lease_id']] + $headers)
                ->assertForbidden()->assertJsonMissingPath('lease');
            $this->assertSame($before, DB::table('agent_core_scope_leases')->count());
            $renewal = $this->getJson($url, ['X-NestPOS-Renew'=>(string)$id] + $headers)
                ->assertOk()->assertJsonPath('shared_counter.check_version', 1)
                ->assertJsonPath('lease.allowed_actions', ['order.hold', 'order.settle'])->json('lease');
            $this->assertGreaterThan($id, $renewal['lease_id']);
            $this->assertSame($grant->json('lease.scope'), $renewal['scope']);
            $before++;
            DB::table('agent_core_scope_leases')->where('id', $id)->update(['revoked_at'=>now()]);
            $this->getJson($url, $check)->assertForbidden()->assertJsonMissingPath('lease');
            $this->getJson($url, ['X-NestPOS-Renew'=>(string)$id] + $headers)
                ->assertForbidden()->assertJsonMissingPath('lease');
            $this->assertSame($before, DB::table('agent_core_scope_leases')->count());
            $this->withSession([BranchContextService::SESSION_KEY => 'all'])
                ->getJson($url, $headers)->assertStatus(422)->assertJsonMissingPath('lease');
            $this->assertSame($withBranch ? 1 : 0, DB::table('branches')->where('company_id', $company->id)->count());
            session()->forget(BranchContextService::SESSION_KEY);
        }
        Http::assertNothingSent();
    }

    public function test_prior_day_hold_review_is_owner_scoped_and_keeps_rejected_chain_original(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = $this->company('save');
        $company->forceFill(['restaurant_mode' => true, 'agent_enabled' => true, 'agent_core_enabled' => true, 'agent_api_key' => 'synthetic-counter'])->save();
        $branch = $this->branch($company, 'Two tills');
        $owner = $this->actor($company, $branch);
        $date = PosBusinessDay::current($company->id);
        $this->sync($owner, $this->payload($product = $this->product($company, $branch), $branch), $branch)->assertOk();
        $enroll = function ($uid) use ($company, $owner, $branch) {
            DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $uid,
                'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $lease = app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company, $owner, $branch, $uid);
            return [['branch_id' => $branch, 'device_uid' => $uid, 'lease_id' => $lease['lease_id'],
                'lease_token' => $lease['token'], 'counter_journal' => (string) Str::uuid()], $lease['chain']['signing_secret']];
        };
        [$a, $keyA] = $enroll('till-a');
        $fetch = fn ($body) => $this->withToken('synthetic-counter')->postJson('/api/agent/v2/snapshot', $body);
        [$opens, $cutoff] = PosBusinessDay::windowFor($company->id, $date, $date);
        $fetch($a)->assertOk()
            ->assertJsonPath('payload.settings.counter_fence.opens_ms', $opens->getTimestamp() * 1000)
            ->assertJsonPath('payload.settings.counter_fence.cutoff_ms', $cutoff->getTimestamp() * 1000);
        $status = fn () => app(\App\Services\PosCounterWriterDay::class)->status($company->id, $branch, $date);
        $post = fn ($input) => $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')->post('/pos/day-close', ['date' => $date] + $input);
        $wire = ['event_id' => 'old-hold-event', 'event_type' => 'order.held', 'occurred_at' => now()->toIso8601String(),
            'idempotency_key' => 'original-hold', 'scope' => ['company_id' => (string) $company->id,
                'branch_id' => (string) $branch, 'device_id' => 'till-a', 'user_id' => (string) $owner->id],
            'payload' => ['schema' => 'local-core.order.v1', 'command_type' => 'order.hold',
                'aggregate_id' => 'old-order', 'aggregate_revision' => 1, 'data' => ['order_snapshot' => [
                    'order_type' => 'takeaway', 'order_id' => 'old-order', 'business_date' => '2026-11-28',
                    'lines' => [['line_id' => 'line-1', 'product_id' => $product->id, 'quantity' => 1, 'unit_price_cents' => 15000]],
                    'totals' => ['subtotal_cents' => 100, 'total_cents' => 100],
                ]]]];
        $chain = ['lease_id' => $a['lease_id'], 'sequence' => 1, 'prev_hash' => str_repeat('0', 64)];
        $signed = $wire + ['lease_chain' => $chain + ['signature' => hash_hmac('sha256',
            \App\Services\AgentCoreEventInboxService::canonicalJson($wire + $chain), $keyA)]];
        $this->withToken('synthetic-counter')->postJson('/api/agent/v2/events',
            ['version' => 1, 'device_uid' => 'till-a', 'events' => [$signed]])->assertOk();
        $original = DB::table('agent_core_events')->where('event_id', 'old-hold-event')->first();
        $this->assertSame('rejected', $original->projection_status);
        $this->assertSame('totals_mismatch', json_decode($original->projection_result, true)['code'] ?? null, $original->projection_result);
        $post(['writer_action' => 'request', 'writer_version' => $status()['version']])->assertSessionHas('success');
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->get('/pos/day-close?date='.$date)->assertOk()->assertSee('old-hold-event')->assertSee('2026-11-28');
        $decision = ['writer_action' => 'review', 'writer_version' => $status()['version'],
            'review_key' => array_key_first($status()['reviews']), 'unserved' => '1'];
        $manager = $this->actor($company, $branch, false);
        $manager->forceFill(['pos_role' => 'pos_manager'])->save();
        $this->actingAs($manager, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->post('/pos/day-close', ['date' => $date] + $decision)->assertForbidden();
        $post(['review_key' => str_repeat('a', 64)] + $decision)->assertSessionHas('error');
        $post(['unserved' => '0'] + $decision)->assertSessionHasErrors('unserved');
        $post($decision)->assertSessionHas('success');
        $post($decision)->assertSessionHas('error');
        $post([])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 0);
        $request = $fetch($a)->assertOk()->json("payload.settings.counter_fence.requests.$date");
        $this->assertSame('old-hold-event', $request['reviews'][0]['event']);
        $this->assertSame((string) $owner->id, $request['reviews'][0]['actor']);
        $firstChallenge = $request['challenge'];
        $post(['writer_action' => 'cancel', 'writer_version' => $status()['version']])->assertSessionHas('success');
        $post(['writer_action' => 'request', 'writer_version' => $status()['version']])->assertSessionHas('success');
        $request = $fetch($a)->assertOk()->json("payload.settings.counter_fence.requests.$date");
        $this->assertNotSame($firstChallenge, $request['challenge']);
        $this->assertSame(['old-hold-event'], array_column($request['reviews'], 'event'));
        $this->assertFalse($request['sealed']);
        $this->assertSame([], $status()['reviews']);
        $message = implode('|', ['counter.freeze.v1', $company->id, $branch, 'till-a', $a['counter_journal'],
            $date, $request['challenge'], $a['lease_id'], $owner->id, 1, $original->lease_chain_hash]);
        $fetch($a + ['counter_proof' => ['challenge' => $request['challenge'], 'signature' => hash_hmac('sha256', $message, $keyA)]])->assertOk();
        $this->assertSame(0, $status()['waiting']);
        $review = $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->get('/pos/day-close?date='.$date)->assertOk();
        $this->assertSame(1, preg_match('/name="counter_preview" value="([a-f0-9]{64})"/', $review->getContent(), $m));
        $post(['counter_preview' => $m[1]])->assertSessionHas('success');
        $post(['counter_preview' => $m[1]])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        $this->assertEquals($original, DB::table('agent_core_events')->find($original->id));
        $this->assertStringContainsString('confirmed_unserved', DB::table('pos_counter_writer_days')->value('history'));

        // Same encrypted journal, different business day and rotated lease.
        $this->travel(1)->days();
        $next = PosBusinessDay::current($company->id);
        $this->assertNotSame($date, $next);
        DB::table('pos_agent_devices')->where('company_id', $company->id)->update(['last_seen_at' => now()]);
        $lease = app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company, $owner, $branch, 'till-a');
        $body = ['lease_id' => $lease['lease_id'], 'lease_token' => $lease['token']] + $a;
        $fetch($body)->assertOk();
        $this->sync($owner, $this->payload($product, $branch), $branch)->assertOk();
        $tomorrow = fn () => app(\App\Services\PosCounterWriterDay::class)->status($company->id, $branch, $next);
        $close = fn ($input) => $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')->post('/pos/day-close', ['date' => $next] + $input);
        $close(['writer_action' => 'request', 'writer_version' => $tomorrow()['version']])->assertSessionHas('success');
        $new = $fetch($body)->assertOk()->json("payload.settings.counter_fence.requests.$next");
        $this->assertSame(['old-hold-event'], array_column($new['reviews'], 'event'));
        $this->assertNotSame($request['challenge'], $new['challenge']);
        $this->assertSame([], $tomorrow()['reviews']);
        $this->assertFalse($new['sealed']);
        $close(['counter_preview' => $m[1]])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        $message = implode('|', ['counter.freeze.v1', $company->id, $branch, 'till-a', $body['counter_journal'],
            $next, $new['challenge'], $body['lease_id'], $owner->id, 0, str_repeat('0', 64)]);
        $fetch($body + ['counter_proof' => ['challenge' => $new['challenge'],
            'signature' => hash_hmac('sha256', $message, $lease['chain']['signing_secret'])]])->assertOk();
        $preview = $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->get('/pos/day-close?date='.$next)->assertOk();
        $this->assertSame(1, preg_match('/name="counter_preview" value="([a-f0-9]{64})"/', $preview->getContent(), $match));
        $this->assertNotSame($m[1], $match[1]);
        $close(['counter_preview' => $match[1]])->assertSessionHas('success');
        $close(['counter_preview' => $match[1]])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 2);
        $this->assertEquals($original, DB::table('agent_core_events')->find($original->id));
        $this->assertSame(1, substr_count(DB::table('pos_counter_writer_days')->pluck('history')->implode(''), 'confirmed_unserved'));
        Http::assertNothingSent();
    }

    public static function cashierOutlets(): array
    {
        return ['head office'=>[false], 'branch'=>[true]];
    }

    public static function closeKitchenScenarios(): array
    {
        return self::cashierOutlets() + [
            'recipe kitchen void'=>[true,true,5,5,true,'',true],
            'recipe kitchen void waste drift'=>[true,true,5,5,true,'waste',true],
            'kitchen void late preparation'=>[true,true,2,2,false,'late',true],
            'kitchen void'=>[true,true,2,2,false,'',true],
            'recipe kitchen prepared'=>[true,true,5,3,true,'prepared'],
            'recipe kitchen stale version'=>[true,true,5,3,true,'version'],
            'recipe kitchen waste drift'=>[true,true,5,3,true,'waste'],
            'recipe kitchen reduction'=>[true,true,5,3,true], 'correction office'=>[false,true], 'correction branch'=>[true,true],
            'correction five to two'=>[false,true,5,3], 'correction seven to three'=>[true,true,7,4]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('closeKitchenScenarios')]
    public function test_cashier_reconnect_seals_only_after_original_cash_ack_and_closes_once(bool $explicit, bool $correct=false, int $initial=2, int $reduceBy=1, bool $recipe=false, string $conflict='', bool $voidAll=false): void
    {
        Http::preventStrayRequests();
        $company = $this->company('save');
        $company->forceFill(['agent_enabled'=>true, 'agent_core_enabled'=>true, 'agent_api_key'=>'test-counter',
            'restaurant_mode'=>true, 'pos_tax_inclusive'=>true, 'pos_tax_pricing_mode'=>'inclusive', 'pos_tax_rate_cash'=>16])->save();
        $branch = $explicit ? $this->branch($company, 'Shop') : null;
        $owner = $this->actor($company, $branch);
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY=>$branch]);
        $day = PosBusinessDay::current($company->id);
        $product = $this->product($company, $branch);
        $product->forceFill(['price'=>151])->save();
        DB::table('pos_agent_devices')->insert(['company_id'=>$company->id,'device_uid'=>'counter','last_seen_at'=>now()]);
        $lease = app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company, $owner, $branch ?? 0, 'counter');
        $input = new \Symfony\Component\Process\InputStream();
        $parts = [];
        if ($recipe || $voidAll) {
            $company->forceFill(['pos_printer_settings'=>['kot_printer'=>'Synthetic','silent_print_enabled'=>true]])->save();
            if (\Schema::hasColumn('pos_products','branch_id')) $product->forceFill(['branch_id'=>$branch])->save();
        }
        if ($recipe) {
            foreach ([['Milk',0.25,20,3,0.3],['Water',0.125,0,7,0.125]] as [$name,$needed,$waste,$version,$effective]) {
                $ingredient = DB::table('ingredients')->insertGetId(['company_id'=>$company->id,'name'=>$name,
                    'unit'=>'L','min_stock_level'=>0,'cost_per_unit'=>1,'current_stock'=>20]);
                DB::table('ingredient_stocks')->insert(['company_id'=>$company->id,'branch_id'=>$branch,
                    'ingredient_id'=>$ingredient,'quantity'=>20]);
                DB::table('product_recipes')->insert(['company_id'=>$company->id,'ingredient_id'=>$ingredient,
                    'product_id'=>$product->id,'quantity_needed'=>$needed,'waste_percent'=>$waste,'recipe_version'=>$version,'is_active'=>true]);
                $parts[]=['stock_id'=>'ingredient-'.$ingredient,'quantity'=>$effective,'version'=>$version];
            }
            self::assertSame($parts,\App\Services\CounterRecipeStock::current($company->id,$product->id));
        }
        $input->write(json_encode(['parts'=>$parts,'lease'=>$lease,'day'=>$day,'repeat'=>true,'correct'=>$correct,'voidAll'=>$voidAll,'initial'=>$correct?$initial:1,'reduceBy'=>$reduceBy,'inclusiveRepeat'=>true,'extra'=>2,'noted'=>$explicit,
            'products'=>[['id'=>$product->id,'name'=>$product->name,'price'=>151,'is_tax_exempt'=>false]]], JSON_THROW_ON_ERROR)."\n");
        $process = new \Symfony\Component\Process\Process(['node','tests/Fixtures/counter-inclusive-replay.cjs','--close'],base_path());
        $process->setInput($input);
        $process->start();
        try {
            $hello = '';
            if ($recipe || $voidAll) {
                $process->waitUntil(function ($type,$bytes) use (&$hello) {
                    if ($type==='out') $hello.=$bytes;
                    return str_contains($hello,"\n");
                });
                $this->assertNotEmpty($hello,$process->getErrorOutput());
                $journal = json_decode($hello,true,512,JSON_THROW_ON_ERROR)['counter_journal'];
                $snapshot = app(\App\Services\AgentCoreSnapshotService::class)
                    ->build($company,$branch,'counter',$lease['lease_id'],$lease['token'],$journal);
                $input->write(json_encode($snapshot,JSON_THROW_ON_ERROR)."\n");
            }
            $first = '';
            $process->waitUntil(function ($type,$bytes) use (&$first) {
                if ($type === 'out') $first .= $bytes;
                return str_contains($first,"\n");
            });
            $this->assertNotEmpty($first, $process->getErrorOutput());
            $wire = json_decode($first,true,512,JSON_THROW_ON_ERROR);
            $device = ['branch_id'=>$branch ?? 0,'device_uid'=>'counter','lease_id'=>$lease['lease_id'],
                'lease_token'=>$lease['token'],'counter_journal'=>$wire['journal']];
            $fetch = fn ($extra=[])=>$this->withToken('test-counter')->postJson('/api/agent/v2/snapshot',$device+$extra)->assertOk();
            $post = fn ($extra=[])=>$this->actingAs($owner,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                ->from('/pos/day-close')->post('/pos/day-close',['date'=>$day]+$extra);
            $send = fn ()=>$this->withToken('test-counter')->postJson('/api/agent/v2/events',
                ['version'=>1,'device_uid'=>'counter','events'=>$wire['events']])->assertOk();
            $initialSnapshot = $fetch()->json();
            if ($recipe) {
                self::assertTrue($initialSnapshot['payload']['settings']['counter_fence']['recipe_correction']);
                self::assertSame($parts,$initialSnapshot['payload']['recipes'][$product->id]);
                self::assertSame($parts,$wire['events'][0]['payload']['data']['order_snapshot']['lines'][0]['recipe_snapshot']);
                if (!$voidAll) self::assertSame($parts,$wire['events'][4]['payload']['data']['sale_snapshot']['items'][0]['recipe_snapshot']);
            }
            if ($conflict) {
                $batch = fn($events)=>$this->withToken('test-counter')->postJson('/api/agent/v2/events',
                    ['version'=>1,'device_uid'=>'counter','events'=>$events])->assertOk();
                $n = $voidAll || $conflict==='waste' ? 4 : 2;
                $batch(array_slice($wire['events'],0,$n))->assertJsonPath('results.'.($n-1).'.status','projected');
                if ($conflict==='late') DB::table('restaurant_order_items')->update(['prepared_quantity'=>1]);
                if ($conflict==='prepared') DB::table('restaurant_order_items')->update(['prepared_quantity'=>3]);
                if ($conflict==='version') DB::table('product_recipes')->increment('recipe_version');
                if ($conflict==='waste') DB::table('product_recipes')->update(['waste_percent'=>50]);
                $batch([$wire['events'][$n]])->assertJsonPath('results.0.status','rejected');
                if ($voidAll) {
                    self::assertSame('held',DB::table('restaurant_orders')->sole()->status);
                    self::assertSame(2,DB::table('pos_print_jobs')->where('status','done')->count());
                    self::assertSame(20.0,(float)DB::table('inventory_stocks')->sole()->quantity);
                }
                self::assertSame($voidAll ? $initial : ($n===4 ? 2 : 5),(int)DB::table('restaurant_order_items')->sole()->quantity);
                self::assertSame(0,DB::table('ingredient_movements')->count());
                self::assertSame(0,DB::table('pos_payments')->count());
                self::assertSame(0,DB::table('pos_day_close_reports')->count());
                $input->write(json_encode(['conflict'=>true])."\n");
                $input->close();
                $process->wait();
                self::assertTrue($process->isSuccessful(),$process->getErrorOutput());
                return;
            }
            $send(); // server committed, but the till received no reply
            $status = fn ()=>app(\App\Services\PosCounterWriterDay::class)->status($company->id,$branch,$day);
            $kept = $correct ? $initial - $reduceBy : 4;
            $cash = 151.0 * $kept;
            $tax = [0=>0.0,1=>20.83,2=>41.66,3=>62.48,4=>83.31][$kept];
            if ($correct) {
                $this->assertSame($initial, $wire['events'][0]['payload']['data']['order_snapshot']['lines'][0]['quantity']);
                $this->assertSame('order.line.correct',$wire['events'][2]['payload']['command_type']);
                $this->assertSame($reduceBy,$wire['events'][2]['payload']['data']['reduce_by']);
                $this->assertTrue($wire['events'][2]['payload']['data']['confirmed_unprepared']);
                if ($voidAll) {
                    $order = DB::table('restaurant_orders')->sole();
                    $this->assertSame('cancelled',$order->status, json_encode(DB::table('agent_core_events')->pluck('projection_result')));
                    $this->assertSame('Customer withdrew',$order->cancellation_reason);
                    $this->assertSame(0.0,(float)DB::table('restaurant_order_items')->sole()->prepared_quantity);
                    $this->assertNotNull(DB::table('restaurant_order_items')->sole()->prepared_quantity);
                    $this->assertSame(20.0,(float)DB::table('inventory_stocks')->sole()->quantity);
                }
                $this->assertSame($voidAll ? $initial : $kept, (int) DB::table('restaurant_order_items')->sole()->quantity);
                $this->assertSame(2,DB::table('pos_print_jobs')->where('status','done')->count());
            }
            $post(['writer_action'=>'request','writer_version'=>$status()['version']])->assertSessionHas('success');
            $post()->assertSessionHas('error');
            $this->assertDatabaseCount('pos_day_close_reports',0);
            $snapshot = $fetch()->json();
            $reply = $send()->json();
            $input->write(json_encode(compact('snapshot','reply'),JSON_THROW_ON_ERROR)."\n");
            $input->close();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $proof = json_decode(trim(substr($process->getOutput(),strlen($hello.$first))),true,512,JSON_THROW_ON_ERROR);
            $fetch(['counter_proof'=>$proof]);
            $this->assertSame(0,$status()['waiting']);
            $review = $this->actingAs($owner,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                ->get('/pos/day-close?date='.$day)->assertOk();
            if ($voidAll) {
                if ($recipe) {
                    $this->assertSame([20.0,20.0],DB::table('ingredient_stocks')->pluck('quantity')->map(fn($q)=>(float)$q)->all());
                    $this->assertDatabaseCount('ingredient_movements',0);
                }
                // No invoice means the existing close view has no report form.
                $review->assertDontSee('name="counter_preview"',false);
                $this->assertDatabaseCount('pos_transactions',0);
                $this->assertDatabaseCount('pos_payments',0);
                $this->assertDatabaseCount('pos_day_close_reports',0);
                $this->assertDatabaseCount('agent_core_events',5);
                $this->assertSame(2,DB::table('pos_print_jobs')->where('status','done')->count());
                $this->assertSame(20.0,(float)DB::table('inventory_stocks')->sole()->quantity);
                return;
            }
            $this->assertSame(1,preg_match('/name="counter_preview" value="([a-f0-9]{64})"/',$review->getContent(),$m));
            $post(['counter_preview'=>$m[1]])->assertSessionHas('success');
            $post(['counter_preview'=>$m[1]])->assertSessionHas('error');
            $this->assertDatabaseCount('pos_day_close_reports',1);
            $report = DB::table('pos_day_close_reports')->sole();
            $this->assertSame($branch ?? 0, (int) $report->branch_id);
            $this->assertSame(1, (int) $report->total_invoices);
            $this->assertSame($cash, (float) $report->cash_amount);
            $this->assertSame($cash, (float) $report->total_amount);
            $this->assertSame($tax, (float) $report->total_tax);
            $this->assertSame(round($cash - $tax, 2), (float) $report->net_sales);
            $this->assertSame(0, (int) $report->pra_invoices);
            $this->assertDatabaseCount('agent_core_events',$correct ? 5 : 7);
            $this->assertDatabaseCount('restaurant_orders',1);
            $this->assertSame($correct ? 2 : 3,DB::table('pos_print_jobs')->where('type','kot')->count());
            $this->assertSame($cash,(float)DB::table('pos_transactions')->sole()->total_amount);
            $this->assertSame($cash,(float)DB::table('pos_payments')->sole()->amount);
            $this->assertSame($recipe ? 20.0 : 20.0 - $kept,(float)DB::table('inventory_stocks')->sole()->quantity);
            if ($recipe) {
                self::assertSame(2,DB::table('ingredient_movements')->count());
                foreach ($parts as $part) {
                    $id = (int) substr($part['stock_id'],strlen('ingredient-'));
                    $balance = 20.0 - $kept*$part['quantity'];
                    self::assertSame($balance,(float)DB::table('ingredient_stocks')->where('ingredient_id',$id)->value('quantity'));
                    self::assertSame($balance,(float)DB::table('ingredients')->where('id',$id)->value('current_stock'));
                }
            }
            Http::assertNothingSent();
        } finally {
            $input->close();
            $process->wait();
        }
    }

    public static function lanCashierOutlets(): array
    {
        return self::cashierOutlets() + ['two numbered drawers'=>[true,true],'offline drawer close'=>[true,true,true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lanCashierOutlets')]
    public function test_lan_cashier_replay_seals_only_after_original_cash_ack_and_closes_once(bool $explicit, bool $dual=false, bool $offlineClose=false): void
    {
        Http::preventStrayRequests();
        $company = $this->company('save');
        $company->forceFill(['agent_enabled'=>true, 'agent_core_enabled'=>true, 'agent_api_key'=>'test-counter',
            'restaurant_mode'=>true, 'pos_printer_settings'=>['silent_print_enabled'=>true,'kot_printer'=>'Fixture'], 'pos_tax_inclusive'=>true, 'pos_tax_pricing_mode'=>'inclusive', 'pos_tax_rate_cash'=>16])->save();
        $branch = $explicit ? $this->branch($company, 'Shop') : null;
        $owner = $this->actor($company, $branch);
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY=>$branch]);
        $day = PosBusinessDay::current($company->id);
        $product = $this->product($company, $branch);
        $other=$this->product($company,$branch);
        $other->forceFill(['is_tax_exempt'=>true])->save();
        $cashier=$this->actor($company,$branch,false);
        DB::table('pos_agent_devices')->insert(['company_id'=>$company->id,'device_uid'=>'visitor','last_seen_at'=>now()]);
        DB::table('pos_agent_devices')->insert(['company_id'=>$company->id,'device_uid'=>'counter','last_seen_at'=>now()]);
        $lease = app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company, $owner, $branch ?? 0, 'counter');
        $drawers=[];
        $operators=[$cashier];
        if ($dual) {
            $operators[]=$this->actor($company,$branch,false);
            DB::table('pos_agent_devices')->insert(['company_id'=>$company->id,'device_uid'=>'visitor2','last_seen_at'=>now()]);
            foreach (['A','B'] as $code) {
                $drawers[]=DB::table('pos_terminals')->insertGetId(['company_id'=>$company->id,
                    'terminal_name'=>$code,'terminal_code'=>$code,'is_active'=>true]);
            }
        }
        $count=count($operators);
        $input = new \Symfony\Component\Process\InputStream();
        $input->write(json_encode(['offlineClose'=>$offlineClose,'drawers'=>$drawers,'lease'=>$lease,'day'=>$day,
            'products'=>[['id'=>$product->id,'name'=>$product->name,'price'=>150,'is_tax_exempt'=>false],
                ['id'=>$other->id,'name'=>$other->name,'price'=>150,'is_tax_exempt'=>true]]], JSON_THROW_ON_ERROR)."\n");
        $process = new \Symfony\Component\Process\Process(['node','tests/Fixtures/counter-inclusive-replay.cjs','--lan'],base_path());
        $process->setInput($input);
        $process->start();
        try {
            $read = function () use ($process,&$consumed) {
                $line='';
                $process->waitUntil(function ($type,$bytes) use (&$line) {
                    if ($type==='out') $line.=$bytes;
                    return str_contains($line,"\n");
                });
                $this->assertNotEmpty($line,$process->getErrorOutput());
                $consumed+=strlen($line);
                return json_decode($line,true,512,JSON_THROW_ON_ERROR);
            };
            $consumed=0;
            $write=fn ($data)=>$input->write(json_encode($data,JSON_THROW_ON_ERROR)."\n");
            $device=['branch_id'=>$branch ?? 0,'device_uid'=>'counter','lease_id'=>$lease['lease_id'],
                'lease_token'=>$lease['token']]+$read();
            $fetch=fn ($extra=[])=>$this->withToken('test-counter')->postJson('/api/agent/v2/snapshot',$device+$extra)->assertOk();
            $write($fetch()->json());
            foreach ($operators as $operator) foreach (['request'=>$operator,'redeem'=>$owner] as $mode=>$actor) {
                $headers=$read()['headers'];
                $this->assertSame($mode,$headers['X-NestPOS-Cashier']);
                $grant=$this->actingAs($actor,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                    ->getJson('https://localhost/pos/desktop/local-core-scope',$headers)->assertOk();
                $write($grant->json());
            }
            $wire=$read();
            $this->assertSame($device['counter_journal'],$wire['journal']);
            $this->assertCount(3*$count+(int)$offlineClose,$wire['events']);
            foreach ($operators as $index=>$operator) {
                $batch=array_slice($wire['events'],$index*3,3);
                $this->assertSame(['order.held','print.completed','order.settled'],array_column($batch,'event_type'));
                $this->assertSame([(string)$operator->id,(string)$owner->id,(string)$operator->id],
                    array_column(array_column($batch,'scope'),'user_id'));
            }
            $post = fn ($extra=[])=>$this->actingAs($owner,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                ->from('/pos/day-close')->post('/pos/day-close',['date'=>$day]+$extra);
            $send = fn ()=>$this->withToken('test-counter')->postJson('/api/agent/v2/events',
                ['version'=>1,'device_uid'=>'counter','events'=>$wire['events']])->assertOk();
            $fetch();
            $send(); // server committed, but the till received no reply
            $status = fn ()=>app(\App\Services\PosCounterWriterDay::class)->status($company->id,$branch,$day);
            $post(['writer_action'=>'request','writer_version'=>$status()['version']])->assertSessionHas('success');
            $post()->assertSessionHas('error');
            $this->assertDatabaseCount('pos_day_close_reports',0);
            $snapshot = $fetch()->json();
            $reply = $send()->json();
            $input->write(json_encode(compact('snapshot','reply'),JSON_THROW_ON_ERROR)."\n");
            $proof = $read();
            $fetch(['counter_proof'=>$proof]);
            $this->assertSame(0,$status()['waiting']);
            $review = $this->actingAs($owner,'pos')->withSession([BranchContextService::SESSION_KEY=>$branch])
                ->get('/pos/day-close?date='.$day)->assertOk();
            $this->assertSame(1,preg_match('/name="counter_preview" value="([a-f0-9]{64})"/',$review->getContent(),$m));
            $reviewed=['counter_preview'=>$m[1]];
            if ($offlineClose) {
                $counted=$wire['events'][6]['payload']['data']['counted_cents'];
                $this->assertSame(54000,$counted);
                $reviewed['counted_cash']=$counted/100;
            }
            $post($reviewed)->assertSessionHas('success');
            $post($reviewed)->assertSessionHas('error');
            if ($offlineClose) {
                $this->assertSame('day-close.created',$wire['events'][6]['event_type']);
                $last=$this->withToken('test-counter')->postJson('/api/agent/v2/events',
                    ['version'=>1,'device_uid'=>'counter','events'=>[$wire['events'][6]]])
                    ->assertOk()->assertJsonPath('results.0.status','projected')->json();
                $write($last);
            }
            $input->close();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertDatabaseCount('pos_day_close_reports',1);
            $report = DB::table('pos_day_close_reports')->sole();
            $this->assertSame($branch ?? 0, (int) $report->branch_id);
            $this->assertSame($count, (int) $report->total_invoices);
            $this->assertSame(270.0*$count, (float) $report->cash_amount);
            if ($offlineClose) {
                $this->assertSame(540.0,(float)$report->counted_cash);
                $this->assertSame(540.0,(float)$report->expected_cash);
                $this->assertNotNull($report->cash_variance);
                $this->assertSame(0.0,(float)$report->cash_variance);
            }
            $this->assertSame(270.0*$count, (float) $report->total_amount);
            $this->assertSame(18.62*$count, (float) $report->total_tax);
            $this->assertSame(251.38*$count, (float) $report->net_sales);
            $this->assertSame(0, (int) $report->pra_invoices);
            $this->assertDatabaseCount('agent_core_events',3*$count+(int)$offlineClose);
            $this->assertDatabaseCount('restaurant_orders',$count);
            $this->assertSame($count,DB::table('pos_print_jobs')->where('type','kot')->count());
            $this->assertDatabaseCount('pos_transactions',$count);
            $this->assertDatabaseCount('pos_payments',$count);
            $this->assertSame($count,DB::table('pos_transactions')->where('total_amount',270)->count());
            $this->assertSame($count,DB::table('pos_payments')->where('amount',270)->count());
            if ($dual) $this->assertEqualsCanonicalizing($drawers,DB::table('pos_transactions')->pluck('terminal_id')->all());
            $this->assertSame(2,DB::table('inventory_stocks')->where('quantity',20-$count)->count());
            Http::assertNothingSent();
        } finally {
            $input->close();
            $process->wait();
        }
    }

    public function test_authenticated_writer_journals_cannot_close_with_a_disconnected_till_or_late_signed_entry(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = $this->company('save');
        $company->forceFill(['agent_enabled' => true, 'agent_core_enabled' => true, 'agent_api_key' => 'synthetic-counter'])->save();
        $branch = $this->branch($company, 'Two tills');
        $owner = $this->actor($company, $branch);
        $date = PosBusinessDay::current($company->id);
        $this->sync($owner, $this->payload($this->product($company, $branch), $branch), $branch)->assertOk();
        $enroll = function ($uid) use ($company, $owner, $branch) {
            DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $uid,
                'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $lease = app(\App\Services\AgentCoreScopeLeaseService::class)->issue($company, $owner, $branch, $uid);
            return [['branch_id' => $branch, 'device_uid' => $uid, 'lease_id' => $lease['lease_id'],
                'lease_token' => $lease['token'], 'counter_journal' => (string) Str::uuid()], $lease['chain']['signing_secret']];
        };
        [$a, $keyA] = $enroll('till-a');
        [$b, $keyB] = $enroll('till-b');
        $fetch = fn ($body) => $this->withToken('synthetic-counter')->postJson('/api/agent/v2/snapshot', $body);
        [$opens, $cutoff] = PosBusinessDay::windowFor($company->id, $date, $date);
        $fetch($a)->assertOk()
            ->assertJsonPath('payload.settings.counter_fence.opens_ms', $opens->getTimestamp() * 1000)
            ->assertJsonPath('payload.settings.counter_fence.cutoff_ms', $cutoff->getTimestamp() * 1000);
        $status = fn () => app(\App\Services\PosCounterWriterDay::class)->status($company->id, $branch, $date);
        $this->assertSame(1, $status()['missing']);
        $this->assertSame(2, $status()['waiting']);
        $fetch($b)->assertOk();
        $this->assertSame(0, $status()['missing']);
        $post = fn ($input) => $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')->post('/pos/day-close', ['date' => $date] + $input);
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->get('/pos/day-close?date='.$date)->assertOk()->assertSee('Freeze counters for close');
        $request = ['writer_action' => 'request', 'writer_version' => $status()['version']];
        $post($request)->assertSessionHas('success');
        $post($request)->assertSessionHas('error');
        $freeze = function ($body, $secret) use ($company, $owner, $branch, $date, $fetch) {
            $challenge = $fetch($body)->assertOk()->json("payload.settings.counter_fence.requests.$date.challenge");
            $lease = DB::table('agent_core_scope_leases')->find($body['lease_id']);
            $message = implode('|', ['counter.freeze.v1', $company->id, $branch, $body['device_uid'],
                $body['counter_journal'], $date, $challenge, $lease->id, $owner->id, $lease->last_sequence,
                $lease->last_chain_hash ?: str_repeat('0', 64)]);
            return ['challenge' => $challenge, 'signature' => hash_hmac('sha256', $message, $secret)];
        };
        $proofA = $freeze($a, $keyA);
        $fetch($a + ['counter_proof' => $proofA])->assertOk();
        $fetch($a + ['counter_proof' => $proofA])->assertOk();
        $this->assertSame(1, $status()['waiting']);
        $post([])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 0);
        $fetch($b + ['counter_proof' => $freeze($b, $keyA)])->assertForbidden();
        $proofB = $freeze($b, $keyB);
        $fetch($b + ['counter_proof' => $proofB])->assertOk();
        $this->assertSame(0, $status()['waiting']);

        $wire = ['event_id' => 'till-b-original', 'event_type' => 'cash.opened', 'occurred_at' => now()->toIso8601String(),
            'idempotency_key' => 'original-b', 'scope' => ['company_id' => (string) $company->id,
                'branch_id' => (string) $branch, 'device_id' => 'till-b', 'user_id' => (string) $owner->id],
            'payload' => ['schema' => 'local-core.cash.v1', 'command_type' => 'cash.open',
                'aggregate_id' => 'order-b', 'aggregate_revision' => 1, 'data' => ['business_date' => $date, 'opening_cents' => 50025]]];
        $chain = ['lease_id' => $b['lease_id'], 'sequence' => 1, 'prev_hash' => str_repeat('0', 64)];
        $signed = $wire + ['lease_chain' => $chain + ['signature' => hash_hmac('sha256',
            \App\Services\AgentCoreEventInboxService::canonicalJson($wire + $chain), $keyB)]];
        $send = fn () => $this->withToken('synthetic-counter')->postJson('/api/agent/v2/events',
            ['version' => 1, 'device_uid' => 'till-b', 'events' => [$signed]]);
        $send()->assertOk();
        $this->travel(61)->seconds();
        $this->assertDatabaseHas('pos_day_openings', ['opening_cash' => 500.25]);
        $fetch($b + ['counter_proof' => $proofB])->assertOk();
        $this->assertSame(1, $status()['waiting']);
        $post(['clear_blockers' => 1])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 0);
        $fetch($b + ['counter_proof' => $freeze($b, $keyB)])->assertOk();
        $send()->assertOk();
        $this->assertDatabaseCount('agent_core_events', 1);
        $this->assertSame(0, $status()['waiting']);
        $post([])->assertSessionHas('error');
        $review = $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->get('/pos/day-close?date='.$date)->assertOk()->assertSee('Resume after sync');
        $this->assertSame(1, preg_match('/name="counter_preview" value="([a-f0-9]{64})"/', $review->getContent(), $m));
        $post(['counter_preview' => $m[1]])->assertSessionHas('success');
        $post(['counter_preview' => $m[1]])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        Http::assertNothingSent();
    }

    public function test_combined_clear_rolls_back_table_delivery_and_void_if_an_original_arrives_at_final_check(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = $this->company('save');
        $company->forceFill(['restaurant_mode' => true, 'agent_enabled' => true, 'agent_last_seen' => now(),
            'feature_flags' => ['customer_profile' => true, 'delivery' => true],
            'pos_printer_settings' => ['silent_print_enabled' => true, 'kot_printer' => 'Synthetic kitchen']])->save();
        \App\Services\PosFeatureService::flushGateCaches();
        $owner = $this->actor($company);
        $product = $this->product($company);
        $date = '2026-11-29';
        $scope = ['company_id' => $company->id];
        $rider = DB::table('pos_riders')->insertGetId($scope + ['name' => 'Synthetic rider', 'is_active' => true]);
        $original = $this->payload($product);
        $bill = $this->sync($owner, $original)->assertOk()->assertJsonPath('success', true)->json('transaction_id');
        $assignment = (string) Str::uuid();
        DB::table('pos_transactions')->where('id', $bill)->update(['order_type' => 'delivery',
            'delivery_status' => 'assigned', 'rider_id' => $rider, 'rider_assignment_revision' => $assignment]);
        $floor = DB::table('restaurant_floors')->insertGetId($scope + ['name' => 'Synthetic floor']);
        $table = DB::table('restaurant_tables')->insertGetId($scope + [
            'floor_id' => $floor, 'table_number' => '11', 'status' => 'occupied', 'occupied_since' => now()]);
        $order = DB::table('restaurant_orders')->insertGetId($scope + ['order_number' => 'SYNTHETIC-11',
            'table_id' => $table, 'order_type' => 'dine_in', 'status' => 'held', 'created_by' => $owner->id,
            'subtotal' => 150, 'total_amount' => 150, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('restaurant_order_items')->insert(['order_id' => $order, 'item_id' => $product->id,
            'item_name' => $product->name, 'quantity' => 1, 'unit_price' => 150, 'subtotal' => 150, 'kot_printed_at' => now()]);
        $before = $this->evidence($company, $product);
        $held = DB::table('restaurant_orders')->find($order);
        $occupied = DB::table('restaurant_tables')->find($table);
        $eventId = (string) Str::uuid();
        $entry = $scope + ['device_uid' => 'counter-b', 'event_id' => $eventId, 'idempotency_key' => $eventId,
            'event_type' => 'order.settled', 'occurred_at' => now(), 'content_hash' => hash('sha256', $eventId),
            'lease_id' => 22, 'lease_sequence' => 1, 'projection_status' => 'received',
            'event_scope' => json_encode(['branch_id' => '0', '_lease_id' => 22]),
            'payload' => json_encode(['command_type' => 'order.settle', 'data' => ['sale_snapshot' => ['business_date' => $date]]])];
        // A deterministic barrier at the post-clear blocker recheck. SQLite
        // cannot run two concurrent writers. Inject the inbox row here and
        // replay that same identity after rollback as a waiting writer would.
        $armed = true;
        $baseDepth = DB::transactionLevel();
        $depth = null;
        DB::listen(function ($query) use (&$armed, &$depth, $order, $bill, $entry) {
            if (!$armed || !str_contains($query->sql, 'restaurant_orders') ||
                !str_starts_with(strtolower($query->sql), 'select')) return;
            $armed = false;
            if (DB::table('pos_transactions')->find($bill)->delivery_status !== 'delivered') {
                $armed = true;
                return;
            }
            $this->assertSame('cancelled', DB::table('restaurant_orders')->find($order)->status);
            $this->assertSame(1, DB::table('pos_print_jobs')->where('type', 'kot_void')->count());
            $depth = DB::transactionLevel();
            DB::table('agent_core_events')->insert($entry);
        });
        $close = fn () => $this->actingAs($owner, 'pos')->from('/pos/day-close')
            ->post('/pos/day-close', ['date' => $date, 'clear_blockers' => 1]);
        $response = $close();
        $this->assertNotNull($depth, (string) session('error'));
        $response->assertSessionHas('error', fn ($reason) => str_contains($reason, 'counter'));
        $this->assertEquals($held, DB::table('restaurant_orders')->find($order));
        $this->assertEquals($occupied, DB::table('restaurant_tables')->find($table));
        $this->assertEquals($before, $this->evidence($company, $product));
        $this->assertGreaterThan($baseDepth, $depth);
        DB::table('agent_core_events')->insertOrIgnore($entry);
        $this->assertDatabaseCount('agent_core_events', 1);
        $this->sync($owner, $original)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('pos_payments', 1);
        DB::table('agent_core_events')->where('event_id', $eventId)->update(['projection_status' => 'projected']);
        $close()->assertSessionHas('success');
        $close()->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        $this->assertDatabaseHas('restaurant_tables', ['id' => $table, 'status' => 'available']);
        $this->assertDatabaseHas('pos_transactions', ['id' => $bill, 'rider_id' => $rider,
            'delivery_status' => 'delivered', 'rider_assignment_revision' => $assignment]);
        $this->assertSame(1, DB::table('pos_print_jobs')->where('type', 'kot_void')->count());
        $this->assertSame($before['stock'], $product->fresh()->stock_quantity);
        Http::assertNothingSent();
    }

    public function test_late_original_after_actual_owner_preview_requires_a_fresh_review_before_final_close(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = $this->company();
        $branch = $this->branch($company, 'Original outlet');
        $owner = $this->actor($company, $branch);
        $product = $this->product($company, $branch);
        $date = '2026-11-29';
        $this->sync($owner, $this->payload($product, $branch), $branch)->assertOk()->assertJsonPath('success', true);
        $preview = function () use ($owner, $branch, $date) {
            $response = $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
                ->get('/pos/day-close?date='.$date)->assertOk();
            $this->assertSame(1, preg_match('/name="counter_preview" value="([a-f0-9]{64})"/', $response->getContent(), $m));
            return $m[1];
        };
        $close = fn ($token) => $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')->post('/pos/day-close', ['date' => $date, 'counter_preview' => $token]);
        $old = $preview();
        $writer = $this->actor($company, $branch, false);
        $bill = $this->payload($product, $branch);
        $this->sync($writer, $bill, $branch)->assertOk()->assertJsonPath('success', true);
        $before = $this->evidence($company, $product);
        $close($old)->assertSessionHas('error', fn ($reason) => str_contains($reason, 'updated totals'));
        $this->post('/pos/day-close', ['date' => $date])->assertSessionHas('error');
        $controller = app(\App\Http\Controllers\PosController::class);
        $this->assertSame('preview_changed', $controller->performDayClose($company->id, $date, $owner->id,
            actionOverride: ['counter_preview' => $old], branchId: $branch)['status']);
        $this->assertEquals($before, $this->evidence($company, $product));
        $this->assertDatabaseCount('pos_day_close_reports', 0);
        $fresh = $preview();
        $this->assertNotSame($old, $fresh);
        $this->sync($writer, $bill, $branch)->assertOk()->assertJsonPath('replayed', true);
        $close($fresh)->assertSessionHas('success');
        $close($fresh)->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        Http::assertNothingSent();
    }

    public function test_received_signed_settlement_prevents_a_premature_owner_close_even_with_clear_requested(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = $this->company();
        $branch = $this->branch($company, 'Main counter');
        $other = $this->branch($company, 'Other outlet');
        $owner = $this->actor($company, $branch);
        $product = $this->product($company, $branch);
        $this->sync($owner, $this->payload($product, $branch), $branch)->assertOk()->assertJsonPath('success', true);
        $date = '2026-11-29';
        $arrive = function ($outlet, $day) use ($company) {
            $id = (string) Str::uuid();
            return DB::table('agent_core_events')->insertGetId([
                'company_id' => $company->id, 'device_uid' => 'counter-b', 'event_id' => $id,
                'idempotency_key' => $id, 'event_type' => 'order.settled', 'occurred_at' => now(),
                'content_hash' => hash('sha256', $id), 'lease_id' => 22, 'projection_status' => 'received',
                'event_scope' => json_encode(['branch_id' => (string) $outlet, '_lease_id' => 22]),
                'payload' => json_encode(['command_type' => 'order.settle', 'data' => ['sale_snapshot' => ['business_date' => $day]]]),
            ]);
        };
        $arrive($other, $date);
        $arrive($branch, '2026-11-28');
        $event = $arrive($branch, $date);
        $before = $this->evidence($company, $product);
        foreach (['received', 'retryable', 'blocked-dependency', 'reconciliation-required'] as $status) {
            DB::table('agent_core_events')->where('id', $event)->update(['projection_status' => $status]);
            $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
                ->from('/pos/day-close')->post('/pos/day-close', ['date' => $date, 'clear_blockers' => 1])
                ->assertSessionHas('error', fn ($reason) => str_contains($reason, 'counter'));
            $this->assertEquals($before, $this->evidence($company, $product));
        }
        $result = app(\App\Http\Controllers\PosController::class)
            ->performDayClose($company->id, $date, $owner->id, branchId: $branch);
        $this->assertSame('pending_counter', $result['status']);
        $this->assertDatabaseCount('pos_day_close_reports', 0);
        $this->sync($this->actor($company, $branch, false), $this->payload($product, $branch), $branch)
            ->assertOk()->assertJsonPath('success', true);
        DB::table('agent_core_events')->where('id', $event)->update(['projection_status' => 'projected']);
        $this->close($owner, $date, $branch);
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        Http::assertNothingSent();
    }

    public function test_disconnected_writer_and_late_original_require_reconciliation_and_new_preview(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::preventStrayRequests();
        $company = $this->company();
        $branch = $this->branch($company, 'Two offline counters');
        $owner = $this->actor($company, $branch);
        $a = $this->actor($company, $branch, false);
        $b = $this->actor($company, $branch, false);
        $product = $this->product($company, $branch);
        $day = '2026-11-29';
        $attempt = (string) Str::uuid();
        $first = $this->payload($product, $branch);
        $unseen = $this->payload($product, $branch);
        $late = $this->payload($product, $branch);
        $this->sync($a, $first, $branch)->assertOk()->assertJsonPath('success', true);

        // Synthetic trusted writer inputs, never supplied by the close form.
        $writers = [11 => $a->id, 22 => $b->id];
        $seal = fn ($id, $ids) => [
            'scope' => [$company->id, $branch, $day, $attempt, $id, $writers[$id]],
            'originals' => $ids,
        ];
        $seals = [11 => $seal(11, [$first['offline_uuid']])];
        $cutoff = app(\App\Services\PosOfflineCloseCutoff::class);
        $read = fn ($entries) => $cutoff->revision($company->id, $branch, $day, $attempt, $writers, $entries);
        $blocked = function ($operation, $reason) {
            try {
                $operation();
                $this->fail('An incomplete close passed the cutoff.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertStringContainsString($reason, $e->errors()['day_close'][0]);
            }
            $this->assertDatabaseCount('pos_day_close_reports', 0);
        };
        $blocked(fn () => $read($seals), 'Reconnect');
        $seals[22] = $seal(22, [$unseen['offline_uuid']]);
        $blocked(fn () => $read($seals), 'Wait for all original');
        $this->sync($b, $unseen, $branch)->assertOk()->assertJsonPath('success', true);
        $preview = $read($seals);
        $wrongScope = $seals;
        $wrongScope[22]['scope'][1] = null;
        $blocked(fn () => $read($wrongScope), 'this outlet');
        $this->sync($b, $late, $branch)->assertOk()->assertJsonPath('success', true);
        $blocked(fn () => $read($seals), 'changed invoice list');
        $seals[22]['originals'][] = $late['offline_uuid'];
        $blocked(fn () => $cutoff->assertUnchanged($preview, $read($seals)), 'day changed');
        $fresh = $read($seals);
        $this->sync($b, $late, $branch)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('pos_payments', 3);
        DB::transaction(function () use ($company, $cutoff, $fresh, $read, $seals, $owner, $day, $branch) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $cutoff->assertUnchanged($fresh, $read($seals));
            $this->close($owner, $day, $branch);
        });
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')->post('/pos/day-close', ['date' => $day])->assertSessionHas('error');
        $this->assertDatabaseCount('pos_day_close_reports', 1);
        Http::assertNothingSent();
    }
}
