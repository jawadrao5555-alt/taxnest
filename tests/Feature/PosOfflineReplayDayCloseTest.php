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
        return ['same signed batch twice' => [false], 'locked line changed before settlement' => [true],
            'delivery hold, no offline collection' => [false, true], 'address changed during outage' => [true, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cashierReplayScenarios')]
    public function test_signed_inclusive_cash_journal_replays_once_through_real_checkout(bool $conflict, bool $delivery = false): void
    {
        Http::preventStrayRequests();
        $company = $this->company();
        $company->forceFill(['pos_tax_inclusive' => true, 'pos_tax_pricing_mode' => 'inclusive',
            'pos_tax_rate_cash' => 16, 'agent_enabled' => true, 'agent_core_enabled' => true])->save();
        $branch = $this->branch($company, 'Test counter');
        $owner = $this->actor($company, $branch);
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch]);
        $taxable = $this->product($company, $branch);
        $exempt = $this->product($company, $branch);
        $exempt->forceFill(['is_tax_exempt' => true, 'name' => 'Exempt sample'])->save();
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => 'counter']);
        $leases = app(\App\Services\AgentCoreScopeLeaseService::class);
        $lease = $leases->issue($company, $owner, $branch, 'counter');
        $process = new \Symfony\Component\Process\Process(['node', 'tests/Fixtures/counter-inclusive-replay.cjs'], base_path());
        $process->setInput(json_encode([
            'lease' => $lease, 'day' => today()->toDateString(),
            'customer' => $delivery ? \App\Models\PosCustomer::create(['company_id'=>$company->id,'name'=>'Sample',
                'phone'=>'03000000000','address'=>'Test street','is_active'=>true])->toArray() : null,
            'products' => array_map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'price' => 150,
                'is_tax_exempt' => (bool) $p->is_tax_exempt], [$taxable, $exempt]),
        ], JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $wire = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        if ($delivery && $conflict) DB::table('pos_customers')->update(['address'=>'Other street']);
        $this->assertSame($delivery ? ['order.held'] : ['order.held','order.settled'], array_column($wire, 'event_type'));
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
                    DB::table('restaurant_order_items')->where('item_id', $taxable->id)->increment('subtotal', 1);
                }
                if ($conflict && $event['event_type'] === 'order.settled') {
                    $this->assertSame('rejected', $result->status);
                    $this->assertSame('settlement_drift', $result->result['code']);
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
                $this->assertSame(40.0, (float) DB::table('inventory_stocks')->sum('quantity'));
                $this->assertSame(1, DB::table('pos_print_jobs')->where('type','kot')->count());
                continue;
            }
            $txn = DB::table('pos_transactions')->sole();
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

}
