<?php

namespace Tests\Feature;

use App\Services\PosBusinessDay;
use App\Services\PosFeatureService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Task 1369 — the JOINT between Task 1356's two halves.
 *
 * The "bill final ho to KOT zaroor jaye" safety net is two pieces bolted
 * together: the server tells the sale screen a ticket is still owed through
 * two response keys (`kot_pending` + `kot_order_id`), and the sale screen's
 * auto-print chain prints the delta slip when it sees them.
 *
 * Both halves already had their own guard — KotPrintService has
 * PosKotOnFinalSafetyNetTest, the print chain has scripts/kot-on-final-check.mjs
 * — but NOTHING tested the wire between them: the actual JSON the payment
 * endpoints return. A refactor that dropped those two keys from a response, or
 * renamed them, would sail through every existing test and only surface in a
 * real shop, at the worst possible moment: the kitchen silently stops getting
 * orders. That is the exact silence that hid the bug the first time.
 *
 * So this file drives the REAL endpoints over HTTP and reads the response body:
 *
 *   • POST /pos/restaurant/orders/{id}/pay   — dine-in cart straight to CASH,
 *     the already-printed held order, the shop toggle, and the lost-response
 *     replay (same pay_uuid).
 *   • POST /pos/invoice/store                — the cashier settling a waiter's
 *     order (the only restaurant order that endpoint ever finalises).
 *
 * Every assertion checks the KEYS EXIST (assertJsonStructure) before checking
 * their values, so a rename fails loudly here instead of in a kitchen.
 *
 * NEVER "fix" a failure here by deleting the assertion or by reading the signal
 * off restaurant_orders.kot_sent_at — hold stamps kot_sent_at on every held
 * order, which is precisely why the original bug was invisible. The orders
 * seeded below carry kot_sent_at on purpose so that shortcut fails.
 *
 * Pattern: APP_ENV=testing + sqlite :memory: + minimal Schema::create, real
 * routes and middleware (same shape as PosPayUuidReplayGuardTest, whose
 * payOrder schema this extends). Companies stay reporting-OFF (no network).
 *
 * Run:
 *   php vendor/bin/phpunit tests/Feature/PosKotOnFinalPayResponseTest.php --testdox
 */
class PosKotOnFinalPayResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // planAllows/restaurantAllowed cache per company id statically — ids
        // restart at 1 after dropAllTables, so stale verdicts would leak.
        PosFeatureService::flushGateCaches();

        Schema::dropAllTables();

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('product_type')->nullable();
            $t->string('status')->nullable();
            $t->string('company_status')->nullable();
            $t->string('default_language')->nullable();
            $t->boolean('is_internal_account')->default(false);
            $t->integer('invoice_limit_override')->nullable();
            $t->integer('user_limit_override')->nullable();
            $t->boolean('pra_reporting_enabled')->default(false);
            $t->boolean('agent_enabled')->default(false);
            $t->boolean('agent_submits_pra')->nullable();
            $t->string('pra_connection_mode')->nullable();
            $t->string('pra_environment')->nullable();
            $t->text('pra_production_token')->nullable();
            $t->string('pra_proxy_url')->nullable();
            $t->string('pra_pos_id')->nullable();
            $t->decimal('pos_tax_rate_cash', 8, 2)->nullable();
            $t->decimal('pos_tax_rate_card', 8, 2)->nullable();
            $t->string('pos_business_day_cutoff')->nullable();
            $t->boolean('inventory_enabled')->default(false);
            $t->decimal('cashier_discount_limit', 8, 2)->nullable();
            $t->string('pos_tax_pricing_mode')->nullable();
            $t->boolean('pos_tax_inclusive')->default(false);
            // The kitchen-flow trio the safety net reads.
            $t->boolean('restaurant_mode')->default(true);
            $t->boolean('kot_on_final_if_unsent')->default(true);
            $t->boolean('delivery_kot_after_payment')->default(false);
            $t->text('feature_flags')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable()->unique();
            $t->string('password')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('role')->nullable();
            $t->string('pos_role')->nullable();
            $t->boolean('is_active')->default(true);
            $t->string('language')->nullable();
            // NULLABLE on purpose: NULL = inherit the company flag
            // (User::praReportingEnabled) — a false default would override it.
            $t->boolean('pra_reporting_enabled')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('pos_transactions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('terminal_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('invoice_number');
            $t->string('business_date')->nullable();
            $t->string('status');
            $t->string('invoice_mode')->nullable();
            $t->string('order_type')->nullable();
            $t->string('pra_status')->nullable();
            $t->string('pra_invoice_number')->nullable();
            $t->string('pra_response_code')->nullable();
            $t->text('pra_qr_code')->nullable();
            $t->boolean('is_archived')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->unsignedBigInteger('archived_by_report_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('delivery_address')->nullable();
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->string('discount_type')->nullable();
            $t->decimal('discount_value', 12, 2)->nullable();
            $t->decimal('discount_amount', 12, 2)->default(0);
            $t->decimal('tax_rate', 8, 2)->nullable();
            $t->decimal('tax_amount', 12, 2)->default(0);
            $t->decimal('exempt_amount', 12, 2)->nullable();
            $t->decimal('total_amount', 12, 2)->default(0);
            $t->string('payment_method')->nullable();
            $t->decimal('cash_received', 12, 2)->nullable();
            $t->decimal('change_due', 12, 2)->nullable();
            $t->string('submission_hash')->nullable();
            $t->string('offline_uuid', 64)->nullable();
            $t->boolean('tax_inclusive')->default(false);
            $t->decimal('tax_menu_rate', 8, 2)->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            // Mirrors PROD: the race-window safety net behind both replay guards.
            $t->unique(['company_id', 'offline_uuid'], 'pos_txn_offline_uuid_unique');
        });

        Schema::create('pos_transaction_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('transaction_id');
            $t->string('item_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_name');
            $t->text('special_notes')->nullable();
            $t->text('deal_snapshot')->nullable();
            $t->decimal('quantity', 12, 3)->default(1);
            $t->decimal('unit_price', 12, 2)->default(0);
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->boolean('is_tax_exempt')->default(false);
            $t->decimal('tax_rate', 8, 2)->nullable();
            $t->decimal('tax_amount', 12, 2)->nullable();
            $t->string('item_discount_type')->nullable();
            $t->decimal('item_discount_value', 12, 2)->nullable();
            $t->decimal('item_discount_amount', 12, 2)->nullable();
            $t->timestamps();
        });

        Schema::create('pos_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('transaction_id');
            $t->string('payment_method')->nullable();
            $t->decimal('amount', 12, 2)->default(0);
            $t->string('reference_number')->nullable();
            $t->timestamps();
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_head_office')->default(false);
            $t->timestamps();
        });

        Schema::create('pra_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('transaction_id')->nullable();
            $t->text('request_payload')->nullable();
            $t->text('response_payload')->nullable();
            $t->string('response_code')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });

        // Monthly quota adds back finals hard-deleted by the day-close DELETE policy.
        Schema::create('pos_day_close_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->date('report_date');
            $t->integer('deleted_final_count')->default(0);
            $t->timestamps();
        });

        Schema::create('pricing_plans', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('product_type')->default('pos');
            $t->boolean('is_trial')->default(false);
            $t->integer('invoice_limit')->nullable();
            $t->integer('user_limit')->nullable();
            $t->boolean('restaurant_enabled')->default(true);
            $t->boolean('offline_enabled')->default(true);
            $t->boolean('deals_enabled')->default(false);
            $t->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('pricing_plan_id')->nullable();
            $t->boolean('active')->default(true);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('trial_ends_at')->nullable();
            $t->string('override_type')->default('none');
            $t->timestamp('override_until')->nullable();
            $t->timestamp('override_granted_at')->nullable();
            $t->integer('free_invoice_limit')->nullable();
            $t->timestamps();
        });

        Schema::create('restaurant_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('order_number')->nullable();
            $t->unsignedBigInteger('table_id')->nullable();
            $t->string('order_type')->nullable();
            $t->string('status')->nullable();
            $t->string('source')->default('pos');
            $t->unsignedBigInteger('assigned_cashier_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('delivery_address')->nullable();
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->string('discount_type')->nullable();
            $t->decimal('discount_value', 12, 2)->nullable();
            $t->decimal('discount_amount', 12, 2)->default(0);
            $t->decimal('tax_amount', 12, 2)->default(0);
            $t->decimal('total_amount', 12, 2)->default(0);
            $t->string('payment_method')->nullable();
            $t->text('kitchen_notes')->nullable();
            $t->string('kitchen_status')->nullable();
            // Stamped by hold on EVERY held order — never a "kitchen saw it" signal.
            $t->timestamp('kot_sent_at')->nullable();
            $t->timestamp('kitchen_cleared_at')->nullable();
            $t->unsignedBigInteger('pos_transaction_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('restaurant_order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('item_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_name');
            $t->decimal('quantity', 12, 3)->default(1);
            $t->decimal('unit_price', 12, 2)->default(0);
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->boolean('is_tax_exempt')->default(false);
            $t->string('item_discount_type')->nullable();
            $t->decimal('item_discount_value', 12, 2)->nullable();
            $t->decimal('item_discount_amount', 12, 2)->nullable();
            // The ONLY trustworthy "the kitchen printed this line" stamp.
            $t->timestamp('kot_printed_at')->nullable();
            $t->integer('kot_batch_no')->nullable();
            $t->timestamps();
        });

        Schema::create('restaurant_tables', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('table_number')->nullable();
            $t->integer('seats')->default(4);
            $t->string('status')->default('occupied');
            $t->unsignedBigInteger('locked_by_user_id')->nullable();
            $t->timestamp('locked_at')->nullable();
            $t->timestamp('occupied_since')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        // payOrder's stock validation queries recipes for product lines even
        // when inventory is OFF — the table must exist (and stays empty here).
        Schema::create('product_recipes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('ingredient_id');
            $t->decimal('quantity_needed', 12, 4)->default(0);
            $t->timestamps();
        });
    }

    // ── fixtures ────────────────────────────────────────────────────────────

    /**
     * A reporting-OFF restaurant shop that really uses kitchen tickets:
     * restaurant_mode ON, KOT feature ON (it depends on 'kitchen'), safety-net
     * toggle ON, unlimited plan so the quota gate never interferes.
     */
    private function makeShop(array $attrs = []): int
    {
        $companyId = (int) DB::table('companies')->insertGetId(array_merge([
            'name' => 'KOT Contract Co',
            'product_type' => 'pos',
            'status' => 'active',
            'company_status' => 'active',
            'is_internal_account' => true, // restaurantAllowed() without plan columns
            'pra_reporting_enabled' => false,
            'agent_enabled' => false,
            'pra_connection_mode' => 'cloud',
            'pra_environment' => 'sandbox',
            'inventory_enabled' => false,
            'restaurant_mode' => true,
            'kot_on_final_if_unsent' => true,
            'feature_flags' => json_encode(['tables' => true, 'kot' => true, 'kitchen' => true]),
            // Company-level rate overrides → the PosTaxRule table is never consulted.
            'pos_tax_rate_cash' => 16.00,
            'pos_tax_rate_card' => 16.00,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));

        PosBusinessDay::forgetCutoff($companyId);
        PosFeatureService::flushGateCaches();

        $planId = (int) DB::table('pricing_plans')->insertGetId([
            'name' => 'Business',
            'product_type' => 'pos',
            'is_trial' => false,
            'invoice_limit' => -1, // unlimited
            'restaurant_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscriptions')->insert([
            'company_id' => $companyId,
            'pricing_plan_id' => $planId,
            'active' => true,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'override_type' => 'none',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $companyId;
    }

    private function makeCashier(int $companyId): \App\Models\User
    {
        static $seq = 0;
        $id = DB::table('users')->insertGetId([
            'name' => 'POS Owner',
            'email' => 'owner' . $companyId . '-' . (++$seq) . '@taxnest.test',
            'password' => bcrypt('Secret@12345'),
            'company_id' => $companyId,
            'role' => 'company_admin',
            'is_active' => true,
            'language' => 'en',
            'pra_reporting_enabled' => null, // inherit the company flag
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return \App\Models\User::find($id);
    }

    private function makeTable(int $companyId): int
    {
        return (int) DB::table('restaurant_tables')->insertGetId([
            'company_id' => $companyId,
            'table_number' => '02', // the owner's video table
            'status' => 'occupied',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A held restaurant order.
     *
     * @param  array<int, bool>  $linesPrinted  one entry per line; true = the kitchen printed it
     */
    private function makeOrder(int $companyId, array $linesPrinted, array $attrs = []): int
    {
        $orderId = (int) DB::table('restaurant_orders')->insertGetId(array_merge([
            'company_id' => $companyId,
            'order_number' => 'ORD-' . uniqid(),
            'order_type' => 'dine_in',
            'status' => 'held',
            'source' => 'pos',
            'subtotal' => 100 * max(1, count($linesPrinted)),
            'discount_type' => 'amount',
            'discount_value' => 0,
            'discount_amount' => 0,
            'total_amount' => 100 * max(1, count($linesPrinted)),
            // Deliberately stamped, exactly like holdOrder does on EVERY held
            // order: any implementation that trusts kot_sent_at fails here.
            'kot_sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));

        foreach ($linesPrinted as $i => $printed) {
            DB::table('restaurant_order_items')->insert([
                'order_id' => $orderId,
                'item_type' => 'product',
                'item_id' => 9001 + $i, // no recipe rows → stock validation is a no-op
                'item_name' => 'Karahi ' . ($i + 1),
                'quantity' => 1,
                'unit_price' => 100,
                'subtotal' => 100,
                'is_tax_exempt' => false,
                'item_discount_type' => 'percentage',
                'item_discount_value' => 0,
                'item_discount_amount' => 0,
                'kot_printed_at' => $printed ? now() : null,
                'kot_batch_no' => $printed ? 1 : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $orderId;
    }

    /** The kitchen printed the whole order — what a real KOT render stamps. */
    private function stampKitchenPrinted(int $orderId): void
    {
        DB::table('restaurant_order_items')
            ->where('order_id', $orderId)
            ->whereNull('kot_printed_at')
            ->update(['kot_printed_at' => now(), 'kot_batch_no' => 1]);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function pay(int $orderId, \App\Models\User $user, array $body = [])
    {
        return $this->actingAs($user, 'pos')
            ->postJson("/pos/restaurant/orders/{$orderId}/pay", array_merge([
                'payment_method' => 'cash',
            ], $body));
    }

    private function settleWaiterOrderAtCounter(int $orderId, \App\Models\User $user)
    {
        return $this->actingAs($user, 'pos')->postJson('/pos/invoice/store', [
            'items' => [[
                'type' => 'product',
                'item_id' => null,
                '_manual' => true,
                'name' => 'Karahi 1',
                'quantity' => 1,
                'unit_price' => 100,
                'is_tax_exempt' => false,
            ]],
            'payment_method' => 'cash',
            'discount_type' => 'amount',
            'discount_value' => 0,
            'incoming_order_id' => $orderId,
        ]);
    }

    /**
     * The whole point of this file: BOTH keys must be present in the body and
     * carry exactly these values. Structure first, so a rename/removal fails
     * with "missing key" rather than a confusing value mismatch.
     */
    private function assertKotSignal($response, bool $pending, ?int $orderId): void
    {
        $response->assertJsonStructure(['kot_pending', 'kot_order_id']);
        $this->assertSame(
            $pending,
            $response->json('kot_pending'),
            'kot_pending is the sale screen\'s ONLY instruction to print a rescue ticket'
        );
        $this->assertSame(
            $orderId,
            $response->json('kot_order_id'),
            'kot_order_id tells the sale screen WHICH order to print — a wrong/absent id prints nothing'
        );
    }

    // ── 1. payOrder: the owner's Table 02 bill ──────────────────────────────

    public function test_provisional_delivery_accepts_zero_fee_and_rejects_stale_fee(): void
    {
        Schema::table('pos_transactions', function (Blueprint $t) {
            $t->decimal('fbr_service_charge', 12, 2)->default(0);
        });
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $body = [
            'items' => [['type' => 'product', 'item_id' => null, '_manual' => true,
                'name' => 'Synthetic delivery', 'quantity' => 1, 'unit_price' => 100,
                'is_tax_exempt' => true]],
            'payment_method' => 'cash', 'order_type' => 'delivery',
            'delivery_address' => 'Synthetic test address',
            'save_as_provisional' => true, 'fbr_service_charge' => 0,
            'discount_type' => 'amount', 'discount_value' => 0,
        ];
        $response = $this->actingAs($user, 'pos')->postJson('/pos/invoice/store', $body);
        $response->assertOk()->assertJson(['success' => true]);
        $sale = DB::table('pos_transactions')->find($response->json('transaction_id'));
        $this->assertNotNull($sale);
        $this->assertEquals(0, $sale->fbr_service_charge);
        $this->assertEquals(100, $sale->total_amount);
        $body['fbr_service_charge'] = 1;
        $this->postJson('/pos/invoice/store', $body)->assertUnprocessable()
            ->assertJsonValidationErrors('fbr_service_charge');
        $this->assertSame(1, DB::table('pos_transactions')->count());
    }

    public function test_held_order_finalization_preserves_original_fiscal_line_facts(): void
    {
        Schema::table('pos_transaction_items',function(Blueprint $t){
            $t->decimal('taxable_base',12,2)->nullable(); $t->decimal('exempt_base',12,2)->nullable();
        });
        $companyId=$this->makeShop(); $user=$this->makeCashier($companyId);
        $orderId=$this->makeOrder($companyId,[false,false],['table_id'=>$this->makeTable($companyId)]);
        $this->pay($orderId,$user)->assertOk()->assertJson(['success'=>true]);
        $lines=DB::table('pos_transaction_items')->get();
        $this->assertNotEmpty($lines);
        foreach($lines as $line) {
            $this->assertNotNull($line->taxable_base); $this->assertNotNull($line->exempt_base);
            $this->assertEqualsWithDelta((float)$line->subtotal,(float)$line->taxable_base+(float)$line->exempt_base,0.01);
        }
    }

    public function test_production_ims_fee_is_collected_once_and_never_added_to_pra_tax(): void
    {
        [$companyId, $user] = $this->imsShop();
        $orderId=$this->makeOrder($companyId,[false,false],['table_id'=>$this->makeTable($companyId)]);
        $this->pay($orderId,$user,['pay_uuid'=>'synthetic-ims-fee-once'])->assertOk()->assertJson(['success'=>true]);
        $bill=\App\Models\PosTransaction::where('company_id',$companyId)->sole();
        $this->assertSame(233.0,(float)$bill->total_amount);
        $this->assertSame(32.0,(float)$bill->tax_amount);
        $this->assertSame(1.0,(float)$bill->fbr_service_charge);
        $payload=(new \App\Services\PraIntegrationService(\App\Models\Company::find($companyId)))->generatePayload($bill);
        $this->assertSame(232.0,(float)$payload['TotalBillAmount']);
        $this->assertSame(32.0,(float)$payload['TotalTaxCharged']);
        $ghost=$this->makeOrder($companyId,[false,false]);
        $this->pay($ghost,$user,['pay_uuid'=>'synthetic-ims-fee-once'])->assertOk();
        $this->assertSame(1,\App\Models\PosTransaction::where('company_id',$companyId)->count());
        $this->assertSame(1.0,(float)$bill->fresh()->fbr_service_charge);
        $second=$this->makeOrder($companyId,[false],['source'=>'waiter']);
        $this->settleWaiterOrderAtCounter($second,$user)->assertOk();
        $counter=\App\Models\PosTransaction::where('company_id',$companyId)->where('id','!=',$bill->id)->sole();
        $this->assertSame(117.0,(float)$counter->total_amount);
        $this->assertSame(1.0,(float)$counter->fbr_service_charge);
        $this->assertSame(16.0,(float)$counter->tax_amount);
        DB::table('pos_di_sandbox_profiles')->insert(['company_id'=>$companyId,'enabled'=>true]);
        $this->assertSame(0.0,\App\Services\PosImsFee::quote($companyId),'Ambiguous DI/IMS configuration cannot collect a POS fee');
        DB::table('pos_di_sandbox_profiles')->where('company_id',$companyId)->delete();
        $this->assertSame(0.0,\App\Services\PosImsFee::quote($companyId+1000));
        \App\Models\PosImsProfile::where('company_id',$companyId)->update(['environment'=>'sandbox']);
        $this->assertSame(0.0,\App\Services\PosImsFee::quote($companyId));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    private function imsShop(): array
    {
        Schema::table('pos_transactions',fn(Blueprint $t)=>$t->decimal('fbr_service_charge',12,2)->default(0));
        Schema::create('pos_di_sandbox_profiles',function(Blueprint $t){$t->id();$t->unsignedBigInteger('company_id');$t->boolean('enabled')->default(false);});
        Schema::create('pos_ims_profiles',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('company_id');$t->boolean('enabled')->default(true);
            $t->string('environment');$t->string('connection_mode');$t->string('production_pos_id');
            $t->string('device_uid');$t->string('local_ims_url');$t->timestamp('production_confirmed_at')->nullable();$t->timestamps();
        });
        (require database_path('migrations/2026_11_04_160000_create_pos_federal_automation.php'))->up();
        config([
            'pra_di_sandbox.production_enabled' => true,
            'pra_di_sandbox.automatic_enabled' => true,
            'pra_di_sandbox.paid_addon_policy_starts_at' => null,
        ]);
        $companyId=$this->makeShop(['status'=>'approved','pra_reporting_enabled'=>true,'agent_enabled'=>true,'pra_connection_mode'=>'fiscal_device','pra_pos_id'=>'12345']);
        $user=$this->makeCashier($companyId);
        \App\Models\PosImsProfile::create(['company_id'=>$companyId,'environment'=>'production','connection_mode'=>'fiscal_device',
            'production_pos_id'=>'54321','device_uid'=>'fictional-device','local_ims_url'=>'http://127.0.0.1:8524/TcpService/IMSHttp','production_confirmed_at'=>now()]);
        $this->assertSame(0.0, \App\Services\PosImsFee::quote($companyId), 'A connected device is not an active federal reporting route');
        \App\Models\PosFederalRule::create([
            'company_id' => $companyId, 'channel' => 'ims', 'environment' => 'production',
            'enabled' => true, 'version' => 1, 'mapping' => [],
            'reviewed_by' => $user->id, 'reviewed_at' => now(),
        ]);
        return [$companyId, $user];
    }

    private function reviewedShop(bool $on = false): array
    {
        [$companyId, $user] = $this->imsShop();
        $this->actingAs($user, 'pos');
        Schema::table('companies', fn (Blueprint $t) => $t->string('ntn')->nullable());
        DB::table('companies')->where('id', $companyId)->update(['ntn' => '1112223']);
        foreach (['2027_01_02_140000_create_pos_ims_registration_evidence',
            '2027_01_02_140100_create_pos_ims_registration_fact_revocations',
            '2027_01_05_120000_create_pos_ims_checkout_decisions'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
        $at = now()->utc();
        $binding = DB::table('pos_ims_registration_bindings')->insertGetId([
            'company_id' => $companyId, 'branch_id' => 0, 'reviewed_by' => 101,
            'scope_hash' => \App\Services\PosImsRegistrationEvidence::productionScopeHash($companyId, 0, 'NTN:1112223', '54321'),
            'evidence_reference' => 'vault:fictional-binding', 'reviewed_at_utc' => $at->copy()->subDays(3),
        ]);
        DB::table('pos_ims_registration_facts')->insert([
            'binding_id' => $binding, 'invoice_scope' => 'retail_bill', 'fact' => 'tier1_pos_fee',
            'reviewed_by' => 102, 'applicable' => $on, 'evidence_reference' => 'vault:fictional-finding',
            'authority_reference' => 'fictional:authority', 'reviewed_at_utc' => $at->copy()->subDays(2),
            'effective_from_utc' => $at->copy()->subDay(), 'effective_until_utc' => $at->copy()->addDay(),
        ]);
        return [$companyId, $user];
    }

    private function reportingShop(): array
    {
        [$id, $user] = $this->reviewedShop();
        $this->withoutVite();
        config(['pra_di_sandbox.enabled' => true, 'pra_di_sandbox.reviewed_online_fee' => false]);
        (require database_path('migrations/2027_01_06_120000_create_pos_ims_fee_activations.php'))->up();
        Schema::create('admin_users', function (Blueprint $table): void {
            $table->id();
            $table->string('role');
        });
        DB::table('admin_users')->insert([['id' => 1, 'role' => 'super_admin'], ['id' => 2, 'role' => 'admin']]);
        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->string('action');
            $table->string('target_type');
            $table->unsignedBigInteger('target_id');
            $table->text('metadata');
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            foreach (['company_id','user_id','entity_id'] as $field) $t->unsignedBigInteger($field);
            foreach (['action','entity_type','sha256_hash','ip_address','new_values','created_at'] as $field) $t->text($field)->nullable();
        });
        if (!Schema::hasTable('pos_ims_submissions')) {
            Schema::create('pos_ims_submissions', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->timestamps();
            });
        }
        return [$id, $user];
    }

    public function test_full_setup_checks_the_original_production_registration_before_switching_it_off(): void
    {
        [$id, $user] = $this->reportingShop();
        Schema::table('pos_ims_profiles', function (Blueprint $t) {
            foreach (['production_url','sandbox_url','production_token','sandbox_token','sandbox_pos_id'] as $key) {
                $t->text($key)->nullable();
            }
            $t->unsignedBigInteger('updated_by')->nullable();
        });
        Schema::table('pos_di_sandbox_profiles', fn (Blueprint $t) => $t->timestamps());
        $screen = route('pos.tax-integrations.ims');
        $save = fn ($fields) => $this->actingAs($user, 'pos')->withSession(['_token' => 'synthetic-token'])
            ->post(route('pos.tax-integrations.ims.save'), $fields + [
                '_token' => 'synthetic-token', 'enabled' => 0, 'environment' => 'production',
                'connection_mode' => 'fiscal_device', 'production_pos_id' => '54321',
                'confirm_setup' => 1, 'confirm_production' => 1,
            ]);
        $profile = fn () => \App\Models\PosImsProfile::where('company_id', $id)->firstOrFail();
        $details = fn () => view('saas-admin.companies.reporting-controls',
            ['company' => \App\Models\Company::findOrFail($id)])->render();
        $before = $profile()->getRawOriginal();
        $save([])->assertConflict();
        $save(['environment' => 'sandbox', 'production_pos_id' => '65432'])->assertConflict();
        $save(['enabled' => 1, 'environment' => 'sandbox', 'sandbox_pos_id' => '999'])->assertConflict();
        $this->assertSame($before, $profile()->getRawOriginal());
        $fact = (array) DB::table('pos_ims_registration_facts')->first();
        unset($fact['id']);
        $fact['fact'] = 'income_tax_reporting';
        $fact['applicable'] = true;
        DB::table('pos_ims_registration_facts')->insert($fact);
        $save([])->assertConflict();
        $save(['enabled' => 1, 'production_token' => 'synthetic-rotation'])->assertRedirect($screen);
        $this->assertSame('synthetic-rotation', $profile()->production_token);
        $this->assertTrue($profile()->enabled);
        $this->assertStringContainsString('Production IMS cannot be switched off', $details());
        $this->get($screen)->assertOk()->assertSee('Production IMS cannot be switched off');
        DB::table('pos_ims_registration_facts')->where('fact', 'income_tax_reporting')->update(['applicable' => false]);
        $save([])->assertRedirect($screen);
        $this->assertFalse($profile()->enabled);
        $this->assertSame('synthetic-rotation', $profile()->production_token);
        $this->assertStringContainsString('Turn On FBR Reporting', $details());
        $this->get($screen)->assertOk()->assertSee('Turn On FBR POS / IMS reporting');
        $this->assertDatabaseHas('audit_logs', ['action' => 'pos_reporting_changed', 'company_id' => $id]);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_inline_fee_checks_authority_and_intent_without_requiring_classification(): void
    {
        [$id, $user] = $this->reportingShop();
        (require database_path('migrations/2027_01_10_120000_create_pos_ims_fee_preferences.php'))->up();
        $company = \App\Models\Company::findOrFail($id);
        $admin = \App\Models\AdminUser::findOrFail(1);
        $url = route('saas.admin.companies.ims-fee-review.toggle', $id);
        $fields = function () use ($company, $id) {
            $html = view('saas-admin.companies.reporting-controls', ['company' => $company->fresh()])->render();
            preg_match('/data-revision="([a-f0-9]{64})"/', $html, $revision);
            preg_match('/data-action="(activate|stop|check)"/', $html, $action);
            return ['_token' => 'test-session', 'company_id' => $id, 'revision' => $revision[1], 'action' => $action[1]];
        };
        $post = fn ($data, $actor = null) => $this->actingAs($actor ?? $admin, 'admin')
            ->withSession(['_token' => 'test-session'])->postJson($url, $data);
        $off = $fields();
        $post($off, \App\Models\AdminUser::findOrFail(2))->assertForbidden();
        $post(['_token' => 'wrong'] + $off)->assertStatus(419);
        $post(['company_id' => $id + 1] + $off)->assertForbidden();
        $post(['revision' => str_repeat('0', 64)] + $off)->assertConflict();
        $post(['action' => 'stop'] + $off)->assertConflict();
        $this->travel(61)->seconds();
        $profile = DB::table('pos_ims_profiles')->where('company_id', $id);
        $profile->update(['production_pos_id' => '99999']);
        $post($off)->assertConflict();
        $profile->update(['production_pos_id' => '54321']);
        $other = $this->makeShop(['status' => 'approved']);
        $facts = DB::table('pos_ims_registration_facts');
        $facts->delete();
        DB::table('pos_ims_registration_bindings')->delete();
        $off = $fields();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $post($off)->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertStringNotContainsString('pos_ims_registration_', implode(' ', array_column($queries, 'query')));
        $this->assertDatabaseMissing('pos_ims_fee_preferences', ['company_id' => $other]);
        $this->assertDatabaseCount('pos_ims_fee_activations', 0);
        $this->assertDatabaseCount('pos_ims_registration_facts', 0);
        $audit = \App\Models\AdminAuditLog::where('action', 'ims_fee_outlet_activated')->firstOrFail();
        $this->assertSame(1, (int) $audit->admin_id);
        $this->assertTrue($audit->metadata['before']);
        $this->assertFalse($audit->metadata['after']);
        $this->assertSame('54321', $audit->metadata['production_pos_id']);
        $this->actingAs($user, 'pos')->get(route('pos.tax-integrations.ims'))->assertOk()
            ->assertSee('Not verified')->assertSee('Saved preference · Off');
        $preview = fn () => \App\Services\PosImsOnlineFee::preview($company->fresh());
        $order = fn () => $this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]);
        $this->assertSame(0, $preview()['fee']);
        $this->pay($order(), $user, ['pay_uuid' => 'explicit-owner', 'ims_fee_revision' => $preview()['revision'],
            'fbr_service_charge' => 0])->assertOk()->assertJson(['total_amount' => 116]);
        $this->assertDatabaseHas('pos_ims_checkout_decisions', ['finding' => 'unknown', 'fact_id' => null, 'binding_id' => null,
            'policy_revision' => 'ims_owner_preference_v1', 'fee_rupees' => 0]);
        $this->assertDatabaseCount('pos_federal_outbox', 1);
        $post($off)->assertConflict();
        $on = $fields();
        $this->assertSame('stop', $on['action']);
        $this->travel(61)->seconds();
        $profile->update(['production_pos_id' => '99999']);
        $post($on)->assertConflict();
        $this->assertDatabaseHas('pos_ims_fee_preferences', ['company_id' => $id, 'fee_on' => false]);
        $profile->update(['production_pos_id' => '54321']);
        $post($on)->assertOk();
        $post($off)->assertConflict();
        $this->assertDatabaseHas('pos_ims_fee_preferences', ['company_id' => $id, 'fee_on' => true]);
        $this->assertDatabaseCount('pos_ims_fee_activations', 0);
        foreach (['ims_fee_outlet_activated', 'ims_fee_outlet_stopped'] as $event) {
            $this->assertSame(1, DB::table('admin_audit_logs')->where('action', $event)->where('target_id', $id)->count());
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_manage_company_switches_round_trip_and_preserve_federal_work(): void
    {
        [$id, $user] = $this->reportingShop();
        (require database_path('migrations/2027_01_10_120000_create_pos_ims_fee_preferences.php'))->up();
        $other = $this->makeShop(['status' => 'approved', 'pra_reporting_enabled' => true]);
        $company = \App\Models\Company::findOrFail($id);
        $super = \App\Models\AdminUser::findOrFail(1);
        $state = fn ($channel) => \App\Services\PosReportingPreference::state($company->fresh(), $channel);
        $details = fn () => view('saas-admin.companies.reporting-controls', ['company' => $company->fresh()])->render();
        $fields = fn ($channel, $enabled) => ['company_id' => $id, 'enabled' => $enabled, 'confirm_reporting' => 'yes',
            'revision' => $state($channel)['revision'], '_token' => 'synthetic-token'];
        $disable = fn ($channel, $override = []) => $this->actingAs($super, 'admin')
            ->post(route('saas.admin.companies.reporting', [$id, $channel]), $override + $fields($channel, 0));
        $enable = fn ($channel, $override = []) => $this->actingAs($user, 'pos')->withSession(['_token' => 'synthetic-token'])
            ->post(route('pos.reporting.preference', $channel), $override + $fields($channel, 1));
        $ims = route('pos.tax-integrations.ims');
        $binding = DB::table('pos_ims_registration_bindings')->first();
        $fact = (array) DB::table('pos_ims_registration_facts')->first();
        $toolbar = $details();
        $this->assertSame(3, substr_count($toolbar, 'class="tn-toggle"'));
        $this->assertSame(3, substr_count($toolbar, 'role="switch"'));
        $this->assertStringNotContainsString('type="checkbox"', $toolbar);
        $this->assertStringContainsString('aria-label="PRA Reporting"', $toolbar);
        $this->assertStringContainsString('aria-label="FBR Reporting"', $toolbar);
        $this->assertStringContainsString('aria-label="IMS Fee Rs. 1"', $toolbar);
        $this->assertStringNotContainsString('tn-help', $toolbar);
        $this->assertStringNotContainsString('confirm_outlet', $toolbar);
        $this->assertStringContainsString('data-action="activate"', $toolbar);
        $this->assertStringContainsString('Production IMS cannot be switched off', $toolbar);
        $this->assertSame(1, preg_match('/data-revision="([a-f0-9]{64})"/', $toolbar, $matches));
        $url = route('saas.admin.companies.ims-fee-review.toggle', $id);
        $this->assertStringContainsString('data-url="'.$url.'"', $toolbar);
        $this->actingAs($super, 'admin')->withSession(['_token' => 'synthetic-token'])->postJson($url, [
            '_token' => 'synthetic-token', 'action' => 'activate', 'company_id' => $id, 'revision' => $matches[1],
        ])->assertOk()->assertExactJson(['saved' => true]);
        $this->assertDatabaseHas('pos_ims_fee_preferences', ['company_id' => $id, 'production_pos_id' => '54321',
            'scope_hash' => $binding->scope_hash, 'fee_on' => false, 'branch_id' => 0]);
        $this->assertStringContainsString('Turn On IMS Fee Rs. 1', $details());
        $this->assertStringContainsString('data-action="stop"', $details());
        $this->actingAs($user, 'pos')->get($ims)->assertOk()->assertSee('restore standard fee policy');
        $order = fn () => $this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]);
        $preview = fn () => \App\Services\PosImsOnlineFee::preview($company->fresh());
        foreach (['queue', 'uncertain'] as $key) {
            $this->pay($order(), $user, ['pay_uuid' => $key, 'ims_fee_revision' => $preview()['revision'],
                'fbr_service_charge' => 0])->assertOk()->assertJson(['total_amount' => 116]);
        }
        $rows = fn () => DB::table('pos_federal_outbox')->orderBy('id')->get();
        $this->assertCount(2, $rows());
        [$queued, $uncertain] = $rows()->all();
        DB::table('pos_federal_outbox')->where('id', $uncertain->id)->update(['state' => 'verification_required']);
        $before = $rows();
        $history = DB::table('pos_transactions')->orderBy('id')->get();
        $worker = app(\App\Services\PosFederalAutomation::class);
        $disable('ims')->assertConflict();
        $disable('ims', ['company_id' => $other])->assertForbidden();
        $this->actingAs(\App\Models\AdminUser::findOrFail(2), 'admin')
            ->post(route('saas.admin.companies.reporting', [$id, 'pra']), $fields('pra', 0))->assertForbidden();
        $negative = $fact;
        unset($negative['id']);
        $negative['fact'] = 'income_tax_reporting';
        DB::table('pos_ims_registration_facts')->insert($negative);
        $profile = fn () => (array) DB::table('pos_ims_profiles')->first();
        $original = $profile();
        $disable('ims')->assertRedirect(route('saas.admin.companies.show', $id));
        $this->actingAs($user, 'pos')->get($ims)->assertOk()->assertSee('Turn On FBR POS / IMS reporting');
        $this->assertTrue($user->praReportingEnabled($company->fresh()));
        $this->assertDatabaseHas('pos_ims_fee_preferences', ['company_id' => $id, 'fee_on' => false]);
        $this->assertStringContainsString('aria-label="IMS Fee Rs. 1 · Unknown"', $details());
        $this->assertStringContainsString('data-action="check"', $details());
        $this->assertStringContainsString('Saved Off is inactive', \App\Services\PosImsFeePreference::toolbar(
            $company->fresh(), \App\Services\PosImsFeePreference::describe($company->fresh()))['reason']);
        $this->assertNull($worker->selected($id));
        $this->artisan('pos:federal-outbox', ['--limit' => 1])->assertExitCode(0);
        $worker->process($queued->id);
        $worker->process($uncertain->id);
        $this->assertEquals($before, $rows());
        $this->pay($order(), $user)->assertOk()->assertJson(['total_amount' => 116]);
        $this->assertEquals($before, $rows());
        DB::table('pos_di_sandbox_profiles')->insert(['company_id' => $id, 'enabled' => true]);
        $enable('ims')->assertConflict();
        $this->assertSame('di', $worker->selected($id)[0]);
        $this->assertFalse($state('ims')['enabled']);
        $this->assertStringContainsString('cannot replace DI', $details());
        DB::table('pos_di_sandbox_profiles')->where('company_id', $id)->delete();
        $enable('ims', ['company_id' => $other])->assertForbidden();
        $enable('ims')->assertRedirect($ims);
        $this->assertStringContainsString('Turn Off FBR Reporting', $details());
        $this->assertSame('ims', $worker->selected($id)[0]);
        $this->assertSame($original, array_replace($profile(), ['updated_at' => $original['updated_at']]));
        $worker->process($uncertain->id);
        $this->assertEquals($before, $rows());
        $this->assertEquals($history, DB::table('pos_transactions')->orderBy('id')->limit(2)->get());
        $disable('pra')->assertRedirect();
        $this->assertStringContainsString('Turn On PRA reporting', view('pos.partials.reporting-preference',
            ['company' => $company->fresh(), 'channel' => 'pra', 'superAdmin' => false])->render());
        $this->assertFalse($user->praReportingEnabled($company->fresh()));
        $this->assertTrue($state('ims')['enabled']);
        $this->assertDatabaseHas('pos_ims_fee_preferences', ['company_id' => $id, 'fee_on' => false]);
        $this->pay($order(), $user)->assertOk();
        // Reporting Off still creates a final bill. 'local' would be a provisional.
        $final = DB::table('pos_transactions')->latest('id')->first();
        $this->assertSame('completed', $final->status);
        $this->assertSame('pra', $final->invoice_mode);
        $this->assertNull($final->pra_status);
        $this->assertDatabaseHas('pos_federal_outbox', ['company_id' => $id,
            'source_transaction_id' => $final->id, 'channel' => 'ims', 'state' => 'queued']);
        $enable('pra')->assertRedirect(route('pos.pra-settings'));
        $this->assertStringContainsString('Turn Off PRA Reporting', $details());
        $this->assertTrue($user->praReportingEnabled($company->fresh()));
        $this->assertNotNull($preview());
        // The denial probes and both admin panels share the one-minute
        // write throttle in this fixture. Restore in the next window.
        $this->travel(61)->seconds();
        $this->assertSame(1, preg_match('/data-revision="([a-f0-9]{64})"/', $details(), $matches));
        $this->actingAs($user, 'pos')->withSession(['_token' => 'synthetic-token'])
            ->post(route('pos.tax-integrations.ims.toggle-fee'), ['action' => 'stop', 'company_id' => $id,
                '_token' => 'synthetic-token', 'revision' => $matches[1]])->assertRedirect($ims);
        $this->assertStringContainsString('Turn Off IMS Fee Rs. 1', $details());
        $this->pay($order(), $user)->assertOk()->assertJson(['total_amount' => 117]);
        $this->assertDatabaseHas('companies', ['id' => $other, 'pra_reporting_enabled' => true]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pos_reporting_changed', 'company_id' => $id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'pos_reporting_changed', 'target_id' => $id]);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_company_click_cannot_override_a_mandatory_charge_or_write_for_another_company(): void
    {
        [$id, $user] = $this->reportingShop();
        (require database_path('migrations/2027_01_10_120000_create_pos_ims_fee_preferences.php'))->up();
        DB::table('pos_ims_registration_facts')->update(['applicable' => true]);
        $company = \App\Models\Company::findOrFail($id);
        $screen = route('pos.tax-integrations.ims');
        $html = $this->actingAs($user, 'pos')->get($screen)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="revision" value="([a-f0-9]{64})"[^<>]*>\s*<button class="button" name="action"/', $html, $m));
        $post = fn ($target) => $this->withSession(['_token' => 'test-session'])->post(route('pos.tax-integrations.ims.toggle-fee'),
            ['company_id' => $target, '_token' => 'test-session', 'action' => 'activate', 'revision' => $m[1]]);
        $post($id + 1)->assertForbidden();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $post($id)->assertRedirect($screen);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertStringNotContainsString('pos_ims_registration_', implode(' ', array_column($queries, 'query')));
        $this->get($screen)->assertSee('Saved preference · Off')->assertSee('Mandatory Rs 1 still applies');
        $this->assertStringContainsString('Mandatory Rs 1 still applies',
            view('saas-admin.companies.reporting-controls', compact('company'))->render());
        $preview = \App\Services\PosImsOnlineFee::preview($company);
        $this->assertSame(1, $preview['fee']);
        $order = $this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]);
        $this->pay($order, $user, ['pay_uuid' => 'mandatory', 'ims_fee_revision' => $preview['revision'],
            'fbr_service_charge' => 1])->assertOk()->assertJson(['total_amount' => 117]);
        $this->assertDatabaseHas('pos_ims_checkout_decisions', ['finding' => 'applicable', 'fee_rupees' => 1]);
        $this->assertDatabaseCount('pos_federal_outbox', 1);
        DB::table('pos_ims_registration_facts')->update(['effective_until_utc' => now()->utc()->subMinute()]);
        $this->get($screen)->assertSee('Unresolved fee review');
        $this->assertSame(1, \App\Services\PosImsOnlineFee::preview($company)['fee']);
        DB::table('pos_ims_profiles')->update(['production_pos_id' => '99887']);
        $this->assertNull(\App\Services\PosImsOnlineFee::preview($company));
        $html = $this->get($screen)->assertSee('Inactive for this route')->getContent();
        preg_match('/name="revision" value="([a-f0-9]{64})"[^<>]*>\s*<button class="button" name="action"/', $html, $stale);
        $this->withSession(['_token' => 'test-session'])->post(route('pos.tax-integrations.ims.toggle-fee'),
            ['company_id' => $id, '_token' => 'test-session', 'action' => 'stop', 'revision' => $stale[1]])->assertRedirect($screen);
        $this->assertDatabaseHas('pos_ims_fee_preferences', ['company_id' => $id, 'production_pos_id' => '54321', 'fee_on' => true]);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_company_and_super_admin_share_one_preference_and_cannot_override_mandatory_fees(): void
    {
        [$id, $user] = $this->reportingShop();
        $binding = DB::table('pos_ims_registration_bindings')->get()->sole();
        $factId = DB::table('pos_ims_registration_facts')->value('id');
        $screen = route('pos.tax-integrations.ims');
        $companyUrl = route('pos.tax-integrations.ims.fee', [0, $factId]);
        $adminUrl = route('saas.admin.companies.ims-fee-review.activation', [$id, 0, $factId]);
        $super = \App\Models\AdminUser::findOrFail(1);
        $input = ['expected_scope_hash' => $binding->scope_hash, 'confirm_outlet' => 'yes',
            'production_pos_id' => '54321', 'action' => 'activate', 'company_id' => $id];
        $owner = fn ($fields) => $this->actingAs($user, 'pos')->withSession(['_token' => 'synthetic-token'])
            ->post($companyUrl, $fields + ['_token' => 'synthetic-token']);
        $this->get($screen)->assertOk()->assertSee('Activate reviewed Rs 0');
        $owner(['company_id' => $id + 1] + $input)->assertForbidden();
        $owner(['production_pos_id' => '65432'] + $input)->assertConflict();
        $owner($input)->assertRedirect($screen);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'company_id' => $id, 'action' => 'ims_fee_outlet_activated']);
        $this->assertDatabaseHas('pos_ims_fee_activations', ['company_id' => $id, 'actor_type' => 'pos']);
        $this->get($screen)->assertOk()->assertSee('restore standard fee policy');
        $this->actingAs($super, 'admin')->post($adminUrl, ['action' => 'stop'] + $input)->assertRedirect();
        $this->post($adminUrl, $input)->assertRedirect();
        $this->assertDatabaseHas('pos_ims_fee_activations', ['company_id' => $id, 'actor_type' => 'admin']);
        $owner(['action' => 'stop'] + $input)->assertRedirect($screen);
        DB::table('pos_ims_registration_facts')->update(['applicable' => true]);
        $this->get($screen)->assertOk()->assertSee('On · required')->assertDontSee('Activate reviewed Rs 0');
        $owner($input)->assertConflict();
        $this->actingAs($super, 'admin')->post($adminUrl, $input)->assertConflict();
        $this->assertDatabaseCount('pos_ims_fee_activations', 0);
        $this->assertSame(1.0, \App\Services\PosImsFee::quote($id));
        $this->assertDatabaseCount('pos_transactions', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_one_company_grant_cannot_discount_another_company_or_a_mixed_registration(): void
    {
        [$id, $user] = $this->reviewedShop();
        config(['pra_di_sandbox.reviewed_online_fee' => false]);
        (require database_path('migrations/2027_01_06_120000_create_pos_ims_fee_activations.php'))->up();
        $binding = DB::table('pos_ims_registration_bindings')->get()->sole();
        $fact = DB::table('pos_ims_registration_facts')->get()->sole();
        DB::table('pos_ims_fee_activations')->insert(['company_id' => $id, 'branch_id' => 0,
            'production_pos_id' => '54321', 'scope_hash' => $binding->scope_hash,
            'binding_id' => $binding->id, 'fact_id' => $fact->id,
            'actor_type' => 'admin', 'activated_by' => 111, 'activated_at_utc' => now()->utc()]);
        $first = \App\Models\Company::findOrFail($id);
        $this->assertSame(0, \App\Services\PosImsOnlineFee::preview($first)['fee']);
        $other = $this->makeShop(['name' => 'Second Company', 'status' => 'approved',
            'pra_reporting_enabled' => true, 'agent_enabled' => true, 'pra_connection_mode' => 'fiscal_device',
            'pra_pos_id' => '12346', 'ntn' => '2223334']);
        $cashier = $this->makeCashier($other);
        $profile = (array) DB::table('pos_ims_profiles')->where('company_id', $id)->first();
        $rule = (array) DB::table('pos_federal_rules')->where('company_id', $id)->first();
        unset($profile['id'], $rule['id']);
        DB::table('pos_ims_profiles')->insert(array_replace($profile, ['company_id' => $other, 'production_pos_id' => '65432']));
        DB::table('pos_federal_rules')->insert(array_replace($rule, ['company_id' => $other, 'reviewed_by' => $cashier->id]));
        $this->actingAs($cashier, 'pos');
        $this->assertSame(1.0, \App\Services\PosImsFee::quote($other));
        $this->assertNull(\App\Services\PosImsOnlineFee::preview(\App\Models\Company::findOrFail($other)));
        $this->pay($this->makeOrder($other, [false], ['table_id' => $this->makeTable($other)]), $cashier)
            ->assertOk()->assertJson(['total_amount' => 117]);
        $this->assertDatabaseHas('pos_transactions', ['company_id' => $other, 'fbr_service_charge' => 1]);
        $this->actingAs($user, 'pos');
        // This direct preview follows a second tenant's HTTP request.
        // Bind the original company's POS guard as request middleware would.
        app(\App\Services\BranchContextService::class)->useGuard('pos');
        // An extra production profile makes the company-wide route ambiguous.
        DB::table('pos_ims_profiles')->insert(array_replace($profile, ['production_pos_id' => '54322']));
        $this->assertSame(1.0, \App\Services\PosImsFee::quote($id));
        $this->assertNull(\App\Services\PosImsOnlineFee::preview($first));
        $this->assertDatabaseCount('pos_ims_checkout_decisions', 0);
        $this->assertDatabaseCount('pos_ims_fee_activations', 1);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_scoped_activation_applies_only_to_the_exact_online_registration_and_review(): void
    {
        [$id, $user] = $this->reviewedShop();
        config(['pra_di_sandbox.reviewed_online_fee' => false]);
        (require database_path('migrations/2027_01_06_120000_create_pos_ims_fee_activations.php'))->up();
        $company = \App\Models\Company::findOrFail($id);
        $preview = fn () => \App\Services\PosImsOnlineFee::preview($company->fresh());
        $order = fn () => $this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]);
        $this->pay($order(), $user)->assertOk()->assertJson(['total_amount' => 117]);
        $binding = DB::table('pos_ims_registration_bindings')->get()->sole();
        $fact = DB::table('pos_ims_registration_facts')->get()->sole();
        $grant = ['company_id' => $id, 'branch_id' => 0, 'scope_hash' => $binding->scope_hash,
            'production_pos_id' => '54321', 'binding_id' => $binding->id, 'fact_id' => $fact->id,
            'actor_type' => 'admin', 'activated_by' => 111, 'activated_at_utc' => now()->utc()];
        $table = fn () => DB::table('pos_ims_fee_activations');
        $table()->insert($grant);
        foreach (['company_id' => $id + 1, 'branch_id' => 42, 'scope_hash' => str_repeat('0', 64),
            'production_pos_id' => '54322', 'binding_id' => 234, 'fact_id' => 345] as $column => $foreign) {
            $table()->update([$column => $foreign]);
            $this->assertNull($preview(), $column);
            $table()->update([$column => $grant[$column]]);
        }
        $revision = $preview()['revision'];
        $held = $order();
        $this->getJson("/pos/restaurant/orders/{$held}/payment-quote?payment_method=cash")
            ->assertOk()->assertJson(['total_amount' => 116, 'fbr_service_charge' => 0]);
        $this->pay($held, $user, ['pay_uuid' => 'scoped-sale', 'ims_fee_revision' => $revision,
            'fbr_service_charge' => 0])->assertOk()->assertJson(['total_amount' => 116]);
        $this->actingAs($user, 'pos')->postJson('/pos/invoice/store', [
            'items' => [['type' => 'product', '_manual' => true, 'item_id' => null, 'name' => 'Tea',
                'quantity' => 1, 'unit_price' => 100, 'is_tax_exempt' => false]],
            'payment_method' => 'cash', 'discount_type' => 'amount', 'discount_value' => 0,
            'offline_uuid' => 'scoped-cart', 'ims_fee_revision' => $revision, 'fbr_service_charge' => 0,
        ])->assertOk();
        $this->assertDatabaseCount('pos_ims_checkout_decisions', 2);
        foreach (DB::table('pos_ims_checkout_decisions')->get() as $decision) {
            $this->assertEquals(0, $decision->fee_rupees);
            $this->assertEquals(116, $decision->original_total);
            $this->assertDatabaseHas('pos_federal_outbox', ['source_transaction_id' => $decision->transaction_id,
                'company_id' => $id, 'channel' => 'ims', 'environment' => 'production']);
        }
        $offline = \Illuminate\Http\Request::create('/', 'POST', ['offline_queued_at' => '2026-12-01']);
        $this->assertNull(\App\Services\PosImsOnlineFee::finalize($company, $offline, true));
        $local = \Illuminate\Http\Request::create('/', 'POST');
        $local->attributes->set('agent_core_sale_branch_id', null);
        $this->assertNull(\App\Services\PosImsOnlineFee::finalize($company, $local, true));
        DB::table('pos_ims_registration_facts')->update(['effective_until_utc' => now()->utc()->subMinute()]);
        $this->assertNull($preview());
        $table()->delete();
        $this->pay($order(), $user, ['ims_fee_revision' => $revision, 'fbr_service_charge' => 0])->assertUnprocessable();
        $this->pay($held, $user, ['pay_uuid' => 'scoped-sale'])->assertOk()->assertJson(['replayed' => true, 'total_amount' => 116]);
        $this->pay($order(), $user)->assertOk()->assertJson(['total_amount' => 117]);
        $this->assertFalse(config('pra_di_sandbox.reviewed_online_fee'));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_ordinary_counter_can_recover_a_committed_reviewed_payment_without_a_second_post(): void
    {
        [$id, $user] = $this->reviewedShop();
        config(['pra_di_sandbox.reviewed_online_fee' => true]);
        DB::table('companies')->where('id', $id)->update(['restaurant_mode' => false]);
        $revision = \App\Services\PosImsOnlineFee::preview(\App\Models\Company::findOrFail($id))['revision'];
        // Ignore the first response body entirely. No table, waiter or held order.
        $this->actingAs($user, 'pos')->postJson('/pos/invoice/store', [
            'items' => [['type' => 'product', '_manual' => true, 'item_id' => null,
                'name' => 'Counter item', 'quantity' => 1, 'unit_price' => 100, 'is_tax_exempt' => false]],
            'payment_method' => 'cash', 'discount_type' => 'amount', 'discount_value' => 0,
            'offline_uuid' => 'counter-lost', 'ims_fee_revision' => $revision, 'fbr_service_charge' => 0,
        ])->assertOk();
        $sale = \App\Models\PosTransaction::sole();
        $this->assertSame(0.0, (float) $sale->fbr_service_charge);
        $capture = DB::table('pos_federal_outbox')->where('channel', 'ims')->get()->sole();
        $this->assertEquals($sale->id, $capture->source_transaction_id);
        $get = fn ($key, $counter) => $this->getJson('/pos/api/todays-bills',
            ['X-Reviewed-Attempt' => $key, 'X-Reviewed-Counter' => $counter]);
        $get('counter-lost', '7')->assertNotFound();
        $get('unknown', '0')->assertNotFound();
        config(['pra_di_sandbox.reviewed_online_fee' => false]);
        $get('counter-lost', '0')->assertOk()->assertExactJson(['id' => $sale->id,
            'invoice_number' => $sale->invoice_number, 'total_amount' => 116]);
        $this->assertDatabaseCount('pos_transactions', 1);
        $this->assertDatabaseCount('pos_ims_checkout_decisions', 1);
        $this->assertEquals($capture, DB::table('pos_federal_outbox')->where('channel', 'ims')->get()->sole());
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_default_outlet_fee_off_is_prospective_and_does_not_disable_reporting_or_change_replay(): void
    {
        [$id, $user] = $this->reviewedShop();
        $order = fn () => $this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]);
        $this->pay($order(), $user)->assertOk();
        $original = \App\Models\PosTransaction::sole();
        $this->assertSame(117.0, (float) $original->total_amount);
        $this->assertDatabaseCount('pos_ims_checkout_decisions', 0);
        config(['pra_di_sandbox.reviewed_online_fee' => true]);
        $held = $order();
        $this->getJson("/pos/restaurant/orders/{$held}/payment-quote?payment_method=cash")
            ->assertOk()->assertJson(['total_amount' => 116, 'fbr_service_charge' => 0]);
        $this->pay($held, $user, ['pay_uuid' => 'reviewed-sale', 'fbr_service_charge' => 0])->assertOk();
        $this->settleWaiterOrderAtCounter($this->makeOrder($id, [false], ['source' => 'waiter']), $user)->assertOk();
        $sales = \App\Models\PosTransaction::where('id', '!=', $original->id)->get();
        $this->assertCount(2, $sales);
        foreach ($sales as $sale) {
            $this->assertSame(116.0, (float) $sale->total_amount);
            $this->assertSame(0.0, (float) $sale->fbr_service_charge);
            $this->assertSame(16.0, (float) $sale->tax_amount);
            $this->assertDatabaseHas('pos_ims_checkout_decisions', ['transaction_id' => $sale->id,
                'company_id' => $id, 'branch_id' => null, 'outlet_kind' => 'company_default',
                'production_pos_id' => '54321', 'finding' => 'not_applicable', 'fee_rupees' => 0, 'original_total' => 116]);
            $this->assertDatabaseHas('pos_federal_outbox', ['source_transaction_id' => $sale->id,
                'company_id' => $id, 'channel' => 'ims', 'environment' => 'production']);
        }
        // The first response never reached the cashier. Retry the exact held sale
        // and then retry after a registration change using a different order URL.
        $stored = \App\Models\PosTransaction::where('offline_uuid', 'reviewed-sale')->sole();
        $outbox = fn () => DB::table('pos_federal_outbox')->where('source_transaction_id', $stored->id)
            ->where('channel', 'ims')->get()->sole();
        $capture = $outbox();
        $receipt = ['replayed' => true, 'transaction_id' => $stored->id,
            'invoice_number' => $stored->invoice_number, 'total_amount' => 116];
        $this->pay($held, $user, ['pay_uuid' => 'reviewed-sale', 'fbr_service_charge' => 0])
            ->assertOk()->assertJson($receipt);
        DB::table('pos_ims_profiles')->update(['production_pos_id' => '54322']);
        $this->pay($order(), $user, ['pay_uuid' => 'reviewed-sale'])->assertOk()->assertJson($receipt);
        $this->assertDatabaseCount('pos_transactions', 3);
        $this->assertEquals($capture, $outbox());
        $this->assertDatabaseCount('pos_ims_checkout_decisions', 2);
        $this->assertSame(117.0, (float) $original->fresh()->total_amount);
        $this->assertSame(116.0, (float) $sales->first()->fresh()->total_amount);
        try {
            \App\Services\PosImsOnlineFee::assertOriginalRoute(\App\Models\Company::findOrFail($id),
                $sales->first()->id, \App\Models\PosImsProfile::sole());
            $this->fail('A new POS registration cannot replace the original.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_stale_or_missing_authority_and_changed_registration_never_waive_a_fee(): void
    {
        [$id, $user] = $this->reviewedShop();
        config(['pra_di_sandbox.reviewed_online_fee' => true]);
        $company = \App\Models\Company::findOrFail($id);
        $preview = fn () => \App\Services\PosImsOnlineFee::preview($company->fresh());
        $revision = $preview()['revision'];
        DB::table('pos_ims_profiles')->update(['production_pos_id' => '54322']);
        $held = $this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]);
        $this->pay($held, $user, ['ims_fee_revision' => $revision, 'fbr_service_charge' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('fbr_service_charge');
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertSame(1, $preview()['fee']);
        DB::table('pos_ims_profiles')->update(['production_pos_id' => '54321']);
        DB::table('companies')->where('id', $id)->update(['ntn' => '1112224']);
        $this->assertSame(1, $preview()['fee']);
        DB::table('companies')->where('id', $id)->update(['ntn' => '1112223']);
        DB::table('pos_ims_registration_facts')->update(['effective_until_utc' => now()->utc()->subMinute()]);
        $this->pay($held, $user, ['fbr_service_charge' => 1])->assertOk();
        $this->assertDatabaseHas('pos_ims_checkout_decisions', ['finding' => 'unknown', 'fee_rupees' => 1]);
    }

    public function test_one_real_branch_requires_its_own_review_and_never_inherits_the_company_default(): void
    {
        [$id, $user] = $this->reviewedShop();
        config(['pra_di_sandbox.reviewed_online_fee' => true]);
        $company = \App\Models\Company::findOrFail($id);
        $branch = DB::table('branches')->insertGetId(['company_id' => $id, 'name' => 'One', 'is_head_office' => true]);
        $this->assertSame(1, \App\Services\PosImsOnlineFee::preview($company)['fee']);
        // A distinct registration with separately reviewed evidence.
        DB::table('pos_ims_profiles')->update(['production_pos_id' => '54323']);
        $binding = DB::table('pos_ims_registration_bindings')->insertGetId([
            'company_id' => $id, 'branch_id' => $branch, 'reviewed_by' => 103,
            'scope_hash' => \App\Services\PosImsRegistrationEvidence::productionScopeHash($id, $branch, 'NTN:1112223', '54323'),
            'evidence_reference' => 'vault:fictional-new-route', 'reviewed_at_utc' => now()->utc()->subDays(3),
        ]);
        $fact = (array) DB::table('pos_ims_registration_facts')->first();
        unset($fact['id']);
        DB::table('pos_ims_registration_facts')->insert(array_replace($fact, [
            'binding_id' => $binding, 'evidence_reference' => 'vault:fictional-new-fact',
        ]));
        $this->assertSame(0, \App\Services\PosImsOnlineFee::preview($company)['fee']);
        $held = $this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]);
        $this->pay($held, $user, ['fbr_service_charge' => 0])->assertOk();
        $this->assertDatabaseHas('pos_ims_checkout_decisions', ['company_id' => $id, 'branch_id' => $branch,
            'binding_id' => $binding, 'outlet_kind' => 'branch', 'fee_rupees' => 0]);
    }

    public function test_reviewed_fee_on_and_all_branches_do_not_turn_a_default_finding_into_a_branch_waiver(): void
    {
        [$id, $user] = $this->reviewedShop(true);
        config(['pra_di_sandbox.reviewed_online_fee' => true]);
        $this->pay($this->makeOrder($id, [false], ['table_id' => $this->makeTable($id)]), $user, ['fbr_service_charge' => 1])->assertOk();
        $this->assertDatabaseHas('pos_ims_checkout_decisions', ['finding' => 'applicable', 'fee_rupees' => 1]);
        $company = \App\Models\Company::findOrFail($id);
        $preview = fn () => \App\Services\PosImsOnlineFee::preview($company);
        DB::table('branches')->insert(['company_id' => $id, 'name' => 'One', 'is_head_office' => true]);
        session([\App\Services\BranchContextService::SESSION_KEY => \App\Services\BranchContextService::ALL]);
        $this->assertNull($preview());
        DB::table('branches')->insert(['company_id' => $id, 'name' => 'Two']);
        session()->forget(\App\Services\BranchContextService::SESSION_KEY);
        $this->assertNull($preview());
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_dine_in_cart_paid_straight_to_cash_returns_a_pending_kitchen_ticket(): void
    {
        // The owner's video: cashier hits CASH on a dine-in cart without ever
        // pressing "Send to Kitchen". The response MUST ask for the slip.
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [false, false], ['table_id' => $this->makeTable($companyId)]);

        $res = $this->pay($orderId, $user);

        $res->assertOk()->assertJson(['success' => true]);
        $this->assertKotSignal($res, true, $orderId);
    }

    public function test_held_order_whose_ticket_already_printed_asks_for_no_second_slip(): void
    {
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [true, true], ['table_id' => $this->makeTable($companyId)]);

        $res = $this->pay($orderId, $user);

        $res->assertOk()->assertJson(['success' => true]);
        $this->assertKotSignal($res, false, null);
    }

    // ── 2. payOrder: the shop-level switch ──────────────────────────────────

    public function test_shop_toggle_off_silences_the_signal_in_the_pay_response(): void
    {
        // Same unseen-lines cart as the first test — only the switch differs.
        $companyId = $this->makeShop(['kot_on_final_if_unsent' => false]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [false, false], ['table_id' => $this->makeTable($companyId)]);

        $res = $this->pay($orderId, $user);

        $res->assertOk()->assertJson(['success' => true]);
        $this->assertKotSignal($res, false, null);
    }

    // ── 3. storeInvoice: the cashier settling a waiter's order ──────────────

    public function test_settling_a_waiter_order_the_kitchen_already_cooked_asks_for_no_slip(): void
    {
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [true], ['source' => 'waiter']);

        $res = $this->settleWaiterOrderAtCounter($orderId, $user);

        $res->assertOk()->assertJson(['success' => true, 'waiter_order_settled' => true]);
        $this->assertKotSignal($res, false, null);
    }

    public function test_settling_a_waiter_order_the_kitchen_never_saw_still_owes_a_slip(): void
    {
        // Without this case a refactor could hardcode kot_pending=false on the
        // storeInvoice path and every other test here would still pass.
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [false], ['source' => 'waiter']);

        $res = $this->settleWaiterOrderAtCounter($orderId, $user);

        $res->assertOk()->assertJson(['success' => true, 'waiter_order_settled' => true]);
        $this->assertKotSignal($res, true, $orderId);
    }

    // ── 4. replayPayByUuid: the lost response ───────────────────────────────

    public function test_replay_of_a_lost_pay_response_repeats_the_same_kot_signal(): void
    {
        // The first pay SUCCEEDED but its response never reached the terminal,
        // so the print chain never ran — the slip is still owed and the replay
        // must say so, pointing at the ORIGINAL order.
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $uuid = 'uuid-kot-lost-response';
        $orderId = $this->makeOrder($companyId, [false, false], ['table_id' => $this->makeTable($companyId)]);

        $first = $this->pay($orderId, $user, ['pay_uuid' => $uuid]);
        $first->assertOk();
        $this->assertKotSignal($first, true, $orderId);

        // Lost response → the cashier's terminal re-held the cart (ghost) and
        // retried the same sale attempt with the same uuid.
        $ghostId = $this->makeOrder($companyId, [false, false]);
        $retry = $this->pay($ghostId, $user, ['pay_uuid' => $uuid]);

        $retry->assertOk()->assertJson(['success' => true, 'replayed' => true]);
        $this->assertKotSignal($retry, true, $orderId);
        $this->assertSame(
            1,
            (int) DB::table('pos_transactions')->where('company_id', $companyId)->where('offline_uuid', $uuid)->count(),
            'the replay must never bill the sale twice'
        );
    }

    public function test_replay_after_the_ticket_printed_does_not_ask_for_a_second_slip(): void
    {
        // Same lost response, but this time the kitchen slip DID print before
        // the response went missing — the retry must print nothing.
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $uuid = 'uuid-kot-printed-then-lost';
        $orderId = $this->makeOrder($companyId, [false], ['table_id' => $this->makeTable($companyId)]);

        $this->pay($orderId, $user, ['pay_uuid' => $uuid])->assertOk();
        $this->stampKitchenPrinted($orderId);

        $retry = $this->pay($orderId, $user, ['pay_uuid' => $uuid]);

        $retry->assertOk()->assertJson(['success' => true, 'replayed' => true]);
        $this->assertKotSignal($retry, false, null);
    }
}
