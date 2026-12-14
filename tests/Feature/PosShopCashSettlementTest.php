<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PosRiderSettlement;
use App\Models\User;
use App\Services\PosRiderKhataAlert;
use App\Services\PosShopCashSettlement;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosShopCashSettlementTest extends TestCase
{
    private User $actor;
    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\B02NativeDatabase::configure();
        User::flushScopeColumnCache();
        Schema::dropAllTables();
        Schema::create('companies', function (Blueprint $t) { $t->id(); $t->string('name'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->string('role');
            $t->string('pos_role'); $t->string('pos_billing_scope')->nullable(); $t->timestamps();
        });
        Schema::create('pos_rider_settlements', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('rider_id')->nullable();
            $t->unsignedBigInteger('settled_by'); $t->decimal('total_amount', 12, 2); $t->integer('bill_count');
            $t->string('notes')->nullable(); $t->string('receipt_kind'); $t->uuid('receipt_key');
            $t->string('panel'); $t->date('business_date'); $t->unsignedBigInteger('branch_id')->nullable();
            $t->json('allocation'); $t->text('scope_snapshot')->nullable(); $t->timestamps(); $t->unique(['company_id', 'receipt_key']);
        });
        Schema::create('pos_transactions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('invoice_number'); $t->string('status');
            $t->string('transaction_type')->nullable(); $t->string('invoice_mode')->nullable();
            $t->string('pra_status')->nullable(); $t->string('pra_invoice_number')->nullable();
            $t->string('order_type'); $t->string('payment_method'); $t->decimal('total_amount', 12, 2);
            $t->date('business_date')->nullable(); $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('rider_id')->nullable(); $t->unsignedBigInteger('rider_settlement_id')->nullable();
            $t->timestamp('rider_settled_at')->nullable(); $t->string('delivery_status')->nullable();
            $t->timestamp('delivered_at')->nullable(); $t->boolean('is_archived')->default(false); $t->timestamps();
        });
        $this->companyId = Company::create(['name' => 'Synthetic Shop'])->id;
        $this->actor = User::forceCreate(['company_id' => $this->companyId, 'name' => 'QA Cashier', 'role' => 'user', 'pos_role' => 'pos_cashier']);
        auth('pos')->setUser($this->actor);
        app()->instance('currentCompanyId', $this->companyId);
    }

    private function bill(array $attributes = []): int
    {
        return DB::table('pos_transactions')->insertGetId(array_merge([
            'company_id' => $this->companyId, 'invoice_number' => 'QA-' . Str::uuid(), 'status' => 'completed',
            'transaction_type' => 'sale', 'invoice_mode' => 'pra', 'order_type' => 'delivery',
            'payment_method' => 'cash', 'total_amount' => 125.5, 'business_date' => now()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    public function test_selected_receipt_retries_once_without_changing_delivery_or_fiscal_identity(): void
    {
        $one = $this->bill(['is_archived' => true]); $two = $this->bill(); $omitted = $this->bill();
        $key = (string) Str::uuid();
        $receipt = PosShopCashSettlement::receive($this->companyId, $this->actor, [$one, $two], 251, $key);
        $again = PosShopCashSettlement::receive($this->companyId, $this->actor, [$two, $one], 251, $key);
        $this->assertSame($receipt->id, $again->id);
        $this->assertSame(1, PosRiderSettlement::count());
        $this->assertNull($receipt->rider_id);
        $this->assertSame('shop', $receipt->receipt_kind);
        $this->assertEquals($this->actor->id, $receipt->settled_by);
        $this->assertSame(3, $receipt->scope_snapshot['open_bill_count']);
        $this->assertSame(2, $receipt->scope_snapshot['selected_bill_count']);
        $this->assertSame('selected', $receipt->scope_snapshot['selection_mode']);
        $this->assertArrayNotHasKey('company_id', $receipt->scope_snapshot);
        $this->assertArrayNotHasKey('reference', $receipt->scope_snapshot);
        foreach ([$one, $two] as $id) {
            $bill = DB::table('pos_transactions')->find($id);
            $this->assertEquals($receipt->id, $bill->rider_settlement_id);
            $this->assertNull($bill->delivery_status);
            $this->assertNull($bill->delivered_at);
            $this->assertSame('pra', $bill->invoice_mode);
        }
        $this->assertNull(DB::table('pos_transactions')->find($omitted)->rider_settlement_id);
        $this->expectException(\LogicException::class);
        $receipt->update(['total_amount' => 1]);
    }

    public function test_invalid_selection_is_atomic_and_never_silently_drops_bills(): void
    {
        $eligible = $this->bill();
        foreach ([['payment_method' => 'card'], ['status' => 'draft'], ['invoice_mode' => 'local'],
            ['transaction_type' => 'return'], ['company_id' => 999], ['rider_id' => 44],
            ['rider_settlement_id' => 77], ['delivery_status' => 'returned']] as $attributes) {
            $invalid = $this->bill($attributes);
            try {
                PosShopCashSettlement::receive($this->companyId, $this->actor, [$eligible, $invalid], 251, (string) Str::uuid());
                $this->fail('An ineligible selected bill must reject the complete receipt.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('bill_ids', $e->errors());
            }
        }
        $this->assertSame(0, PosRiderSettlement::count());
        $this->assertNull(DB::table('pos_transactions')->find($eligible)->rider_settlement_id);
    }

    public function test_changed_amount_and_second_receipt_key_do_not_receive_again(): void
    {
        $bill = $this->bill();
        try {
            PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 120, (string) Str::uuid());
            $this->fail('Stale preview must fail.');
        } catch (ValidationException $e) { $this->assertSame(0, PosRiderSettlement::count()); }
        PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 125.5, (string) Str::uuid());
        try {
            PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 125.5, (string) Str::uuid());
            $this->fail('A second receipt must fail.');
        } catch (ValidationException $e) { $this->assertSame(1, PosRiderSettlement::count()); }
    }
    public function test_read_only_and_foreign_actors_cannot_receive_cash(): void
    {
        $bill = $this->bill();
        foreach (['pos_waiter', 'pos_kitchen', 'archive_viewer', 'local_viewer'] as $role) {
            $this->actor->pos_role = $role;
            try { PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 125.5, (string) Str::uuid()); $this->fail('Read-only role received cash.'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        }
        $this->actor->pos_role = 'pos_admin'; $this->actor->company_id = 999;
        try { PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 125.5, (string) Str::uuid()); $this->fail('Foreign company received cash.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        $this->assertSame(0, PosRiderSettlement::count());
    }

    public function test_impersonation_and_revoked_billing_scope_cannot_replay_receipt(): void
    {
        $bill = $this->bill(); $key = (string) Str::uuid();
        PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 125.5, $key);
        session(['impersonation' => ['company_id' => $this->companyId]]);
        try { PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 125.5, $key); $this->fail('Impersonation replayed receipt.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        session()->forget('impersonation');
        $this->actor->pos_billing_scope = 'pra';
        try { PosShopCashSettlement::receive($this->companyId, $this->actor, [$bill], 125.5, $key); $this->fail('Revoked stream replayed receipt.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        $this->assertSame(1, PosRiderSettlement::count());
    }

    public function test_bulk_preview_settles_a_thousand_matching_bills_once_across_pages(): void
    {
        $selected = [];
        for ($i = 0; $i < 1001; $i++) {
            $selected[] = $this->bill(['business_date' => '2026-12-04']);
        }
        $otherDay = $this->bill(['business_date' => '2026-12-05']);
        $prepaid = $this->bill(['business_date' => '2026-12-04', 'payment_method' => 'card']);
        $query = PosShopCashSettlement::eligible($this->companyId, $this->actor)->where('business_date', '2026-12-04');
        $preview = PosShopCashSettlement::previewAll($query, $this->companyId, $this->actor);
        $this->assertSame(1001, $preview['count']);
        $this->assertEquals(125625.50, $preview['amount']);

        $lateArrival = $this->bill(['business_date' => '2026-12-04']);
        $receipt = PosShopCashSettlement::receiveAll($this->companyId, $this->actor, $preview['token']);
        $retry = PosShopCashSettlement::receiveAll($this->companyId, $this->actor, $preview['token']);

        $this->assertSame($receipt->id, $retry->id);
        $this->assertSame(1, PosRiderSettlement::count());
        $this->assertCount(1001, $receipt->allocation);
        $this->assertSame($selected, array_column($receipt->allocation, 'bill_id'));
        $this->assertEquals(1001, DB::table('pos_transactions')->where('rider_settlement_id', $receipt->id)->count());
        foreach ([$otherDay, $prepaid, $lateArrival] as $id) {
            $this->assertNull(DB::table('pos_transactions')->find($id)->rider_settlement_id);
        }
    }

    public function test_bulk_preview_detects_changed_bill_amounts_even_if_total_did_not_change(): void
    {
        $one = $this->bill();
        $two = $this->bill();
        $query = PosShopCashSettlement::eligible($this->companyId, $this->actor);
        $preview = PosShopCashSettlement::previewAll($query, $this->companyId, $this->actor);
        DB::table('pos_transactions')->where('id', $one)->update(['total_amount' => 100]);
        DB::table('pos_transactions')->where('id', $two)->update(['total_amount' => 151]);

        try {
            PosShopCashSettlement::receiveAll($this->companyId, $this->actor, $preview['token']);
            $this->fail('The cash must match the amounts reviewed for each bill.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('bill_ids', $e->errors());
        }
        $this->assertSame(0, PosRiderSettlement::count());
    }

    public function test_native_simultaneous_shop_receipts_receive_selected_cash_once(): void
    {
        if(DB::getDriverName()!=='mysql')$this->markTestSkipped('Covered by the required isolated B02 native MariaDB lane.');
        $bill=$this->bill();$key=(string)Str::uuid();
        $command=['kind'=>'cash','company'=>$this->companyId,'actor'=>$this->actor->id,'bill'=>$bill,'key'=>$key];
        $results=\Tests\Support\B02NativeDatabase::race($this->companyId,[$command,$command]);
        $this->assertSame(['received','received'],array_column($results,'result'));
        $this->assertSame($results[0]['id'],$results[1]['id']);$this->assertSame(1,PosRiderSettlement::count());
        $this->assertEquals(125.5,PosRiderSettlement::sum('total_amount'));
        $second=$this->bill();$command['bill']=$second;$command['key']=(string)Str::uuid();$other=$command;$other['key']=(string)Str::uuid();
        $results=\Tests\Support\B02NativeDatabase::race($this->companyId,[$command,$other]);
        $out=array_column($results,'result');sort($out);$this->assertSame(['received','rejected'],$out);
        $this->assertSame(2,PosRiderSettlement::count());$this->assertEquals(251,PosRiderSettlement::sum('total_amount'));
    }


    public function test_bulk_cash_matches_literal_bill_references(): void
    {
        $this->bill(['invoice_number' => 'OTHER']);
        $controller = app(\App\Http\Controllers\PosRiderController::class);
        foreach (['0', '%', '_', '!'] as $reference) {
            $id = $this->bill(['invoice_number' => 'REF'.$reference.'END']);
            $request = \Illuminate\Http\Request::create('/', 'GET', [
                'reference' => $reference, 'preview_all' => '1',
            ]);
            $data = $controller->shopCash($request)->getData();
            $this->assertSame([$id], $data['bills']->pluck('id')->all());
            $this->assertEquals(['count' => 1, 'amount' => 125.50], $data['summary']);
            $this->assertEquals(1, $data['allPreview']['count']);
            $receipt = PosShopCashSettlement::receiveAll($this->companyId, $this->actor, $data['allPreview']['token']);
            $this->assertEquals(1, $receipt->bill_count);
        }
    }

    public function test_filtered_cash_reconciles_across_pages_after_partial_selection(): void
    {
        $ids = [];
        for ($i = 0; $i < 97; $i++) {
            $ids[] = $this->bill(['invoice_number' => "MATCH-$i"]);
        }
        $this->bill(['invoice_number' => 'MATCH-card', 'payment_method' => 'card']);
        $this->bill(['invoice_number' => 'MATCH-rider', 'rider_id' => 12]);
        $this->bill(['invoice_number' => 'MATCH-other', 'company_id' => $this->companyId + 1]);
        $this->bill(['invoice_number' => 'outside']);
        $query = PosShopCashSettlement::eligible($this->companyId, $this->actor)
            ->where('invoice_number', 'like', 'MATCH-%');
        $summary = fn () => PosShopCashSettlement::cashSummary($query);
        $this->assertEquals(['count'=>97, 'amount'=>12173.50], $summary());
        $first = PosShopCashSettlement::receive($this->companyId, $this->actor, array_slice($ids, 0, 50), 6275, (string) Str::uuid(), null, ['reference' => 'MATCH-']);
        $this->assertSame(97, $first->scope_snapshot['open_bill_count']);
        $this->assertSame(50, $first->scope_snapshot['selected_bill_count']);
        $this->assertTrue($first->scope_snapshot['reference_filtered']);
        $this->assertEquals(['count'=>47, 'amount'=>5898.50], $summary());
        $preview = PosShopCashSettlement::previewAll($query, $this->companyId, $this->actor);
        $this->assertEquals($summary()['amount'], $preview['amount']);
        PosShopCashSettlement::receiveAll($this->companyId, $this->actor, $preview['token']);
        $this->assertEquals(['count'=>0, 'amount'=>0], $summary());
    }

    public function test_dashboard_reminder_is_a_subset_of_shop_cash_for_mixed_bill_ages(): void
    {
        $this->actor->forceFill(['pos_role' => 'pos_manager'])->save();
        $selected = [];
        for ($i = 0; $i < 50; $i++) {
            $selected[] = $this->bill();
        }
        for ($i = 0; $i < 37; $i++) {
            $this->bill(['created_at' => now()->subDays(8)]);
        }
        for ($i = 0; $i < 10; $i++) {
            $this->bill();
        }
        $this->bill(['company_id' => $this->companyId + 1]);
        $eligible = PosShopCashSettlement::eligible($this->companyId, $this->actor);
        $this->assertSame(97, (clone $eligible)->count());
        $key = (string) Str::uuid();
        $receipt = PosShopCashSettlement::receive($this->companyId, $this->actor, $selected, 6275, $key);
        $retry = PosShopCashSettlement::receive($this->companyId, $this->actor, $selected, 6275, $key);
        $this->assertSame($receipt->id, $retry->id);
        $this->assertSame(97, $receipt->scope_snapshot['open_bill_count']);
        $this->assertSame(50, $receipt->scope_snapshot['selected_bill_count']);
        $this->assertSame(1, DB::table('pos_rider_settlements')->count());
        $this->assertEquals(['count' => 47, 'amount' => 5898.50], PosShopCashSettlement::cashSummary($eligible));
        $reminder = PosRiderKhataAlert::unassigned($this->companyId);
        $this->assertSame(10, $reminder['count']);
        $this->assertEquals(1255, $reminder['amount']);
    }
}
