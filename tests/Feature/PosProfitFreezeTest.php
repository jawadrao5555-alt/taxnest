<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Company;
use App\Models\User;
use App\Models\PosProduct;
use App\Models\PosTransaction;
use App\Models\PosTransactionItem;
use App\Services\PosFeatureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Carbon\Carbon;

/**
 * PRA POS PROFIT FREEZE (Task 423, owner decision Aug 2026)
 *
 * Guarantees that editing a product's purchase rate NEVER retro-rewrites
 * past profit figures — both in the range-analytics report and on the
 * dashboard BI panel. Mirrors FBR POS Task 416.
 *
 * Unit/reflection tests:
 *   1. buildReportRangeAnalytics reads frozen snapshot — not live cost.
 *   2. Range profit stays identical before and after a rate edit.
 *   3. Lines without a snapshot are excluded; coverage < 100%.
 *   4. When cost_price column is absent, range analytics falls back to
 *      live pos_products.cost_price (pre-migration PROD compatibility).
 *   5. Dashboard profitRow uses costed revenue, not all-lines revenue.
 *
 * Request-level (HTTP) tests:
 *   6. storeInvoice() freezes pos_products.cost_price onto item rows.
 *   7. storeInvoice() leaves cost_price NULL when product has no cost.
 *   8. updateTransaction() re-freezes cost_price on re-created item rows.
 *   9. Editing product rate after store does NOT change the item snapshot.
 */
class PosProfitFreezeTest extends TestCase
{
    private int $companyId;
    private int $nextInvoiceNumber = 10000;
    private Company $company;
    private User $posAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(now()->setTime(12, 0));
        PosFeatureService::flushGateCaches();
        Schema::dropAllTables();
        $this->buildSchema();
        [$this->company, $this->posAdmin] = $this->seedShop();
        $this->companyId = $this->company->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // UNIT / REFLECTION TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_pdf_menu_order_is_stable_and_includes_every_sold_product(): void
    {
        for ($i = 18; $i >= 1; $i--) {
            $product = $this->makeProduct(cost: 10);
            $product->update(['category' => 'Drinks']);
            $this->makeSaleItem($product->id, qty: 1, subtotal: 100 + $i, frozenCost: 10);
            PosTransactionItem::where('item_id', $product->id)->update(['item_name' => 'Item '.$i]);
        }
        $ranked = $this->runRangeAnalytics();
        $pdf = $this->runRangeAnalytics(true);
        $this->assertCount(15, $ranked->categories['Drinks']->products);
        $this->assertCount(18, $pdf->categories['Drinks']->products);
        $this->assertSame('Item 1', $pdf->categories['Drinks']->products->keys()->first());
        $this->assertSame('Item 18', $pdf->categories['Drinks']->products->keys()->last());
        $this->assertEquals($ranked->categories['Drinks']->revenue, $pdf->categories['Drinks']->revenue);
        $this->assertEquals($ranked->categories['Drinks']->tax, $pdf->categories['Drinks']->tax);
        $this->assertEquals($ranked->profit, $pdf->profit);
    }

    /** Range analytics profit is stable after a cost edit (frozen snapshot). */
    public function test_range_analytics_profit_unchanged_after_rate_edit(): void
    {
        $product = $this->makeProduct(cost: 50.00);
        $this->makeSaleItem($product->id, qty: 2, subtotal: 200.00, frozenCost: 50.00);

        $before = $this->runRangeAnalytics();
        // Profit = 200 - (50*2) = 100
        $this->assertEquals(100.0, $before->profit->profit);

        $product->update(['cost_price' => 90.00]);   // rate edit — must not shift past profit

        $after = $this->runRangeAnalytics();
        $this->assertEquals(
            $before->profit->profit,
            $after->profit->profit,
            'Range-analytics profit must be identical before and after a rate edit'
        );
    }

    /** Lines without a snapshot are excluded; coverage reflects that. */
    public function test_lines_without_snapshot_are_excluded_and_lower_coverage(): void
    {
        $tx = $this->makeTransaction();
        PosTransactionItem::create([
            'transaction_id' => $tx, 'item_type' => 'product',
            'item_id' => $this->makeProduct(cost: 30.00)->id,
            'item_name' => 'With Cost', 'quantity' => 1, 'unit_price' => 100,
            'subtotal' => 100, 'cost_price' => 30.00, 'is_tax_exempt' => false,
            'tax_rate' => 0, 'tax_amount' => 0,
        ]);
        PosTransactionItem::create([
            'transaction_id' => $tx, 'item_type' => 'product',
            'item_id' => $this->makeProduct(cost: 0.00)->id,
            'item_name' => 'No Cost', 'quantity' => 1, 'unit_price' => 80,
            'subtotal' => 80, 'cost_price' => null, 'is_tax_exempt' => false,
            'tax_rate' => 0, 'tax_amount' => 0,
        ]);

        $ra = $this->runRangeAnalytics();

        $this->assertNotNull($ra->profit);
        $this->assertEquals(100.0, $ra->profit->revenue, 'Only costed lines count toward costed revenue');
        $this->assertEquals(30.0,  $ra->profit->cost);
        $this->assertEquals(70.0,  $ra->profit->profit);
        $this->assertEquals(50, $ra->profit->coverage_pct); // 1 of 2 product lines
    }

    /** Pre-migration bills (all-NULL snapshots): coverage drops to 0%, no fake profit. */
    public function test_coverage_pct_is_zero_when_all_snapshots_null(): void
    {
        $tx = $this->makeTransaction();
        foreach ([['Old A', 100], ['Old B', 80]] as [$name, $price]) {
            PosTransactionItem::create([
                'transaction_id' => $tx, 'item_type' => 'product',
                'item_id' => $this->makeProduct(cost: 45.00)->id,
                'item_name' => $name, 'quantity' => 1, 'unit_price' => $price,
                'subtotal' => $price, 'cost_price' => null, 'is_tax_exempt' => false,
                'tax_rate' => 0, 'tax_amount' => 0,
            ]);
        }

        $ra = $this->runRangeAnalytics();

        $this->assertNotNull($ra->profit);
        $this->assertEquals(0, $ra->profit->coverage_pct, 'Pre-migration bills (NULL snapshots) must show 0% coverage');
        $this->assertEquals(0.0, $ra->profit->revenue, 'No costed revenue when no line has a snapshot');
        $this->assertEquals(0.0, $ra->profit->cost);
        $this->assertEquals(0.0, $ra->profit->profit, 'Must not invent profit from live product cost');
    }

    /** Pre-migration fallback: when cost_price column is absent, reads live product cost. */
    public function test_range_analytics_falls_back_to_live_cost_when_column_absent(): void
    {
        // Drop the column to simulate a PROD schema before the migration ran.
        Schema::table('pos_transaction_items', function (Blueprint $t) {
            $t->dropColumn('cost_price');
        });

        $product = $this->makeProduct(cost: 40.00);
        // Seed an item row WITHOUT cost_price (column doesn't exist)
        DB::table('pos_transaction_items')->insert([
            'transaction_id' => $this->makeTransaction(),
            'item_type' => 'product', 'item_id' => $product->id,
            'item_name' => 'Chai', 'quantity' => 2,
            'unit_price' => 100, 'subtotal' => 200,
            'is_tax_exempt' => 0, 'tax_rate' => 0, 'tax_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $ra = $this->runRangeAnalytics();

        // Fallback should compute cost from live product cost_price (40 * 2 = 80)
        $this->assertNotNull($ra->profit);
        $this->assertEquals(80.0, $ra->profit->cost, 'Fallback must read live product cost_price');
        $this->assertEquals(120.0, $ra->profit->profit);

        // Re-add column so tearDown / other tests are not affected
        Schema::table('pos_transaction_items', function (Blueprint $t) {
            $t->decimal('cost_price', 12, 4)->nullable()->after('unit_price');
        });
    }

    /**
     * Dashboard profitRow uses costed-lines revenue only.
     * Exercises the actual dashboard() controller method via HTTP so the
     * production selectRaw query (not a hand-written duplicate) is verified.
     */
    public function test_dashboard_profit_uses_costed_revenue_only(): void
    {
        $product = $this->makeProduct(cost: 60.00);
        $tx = $this->makeTransaction();
        // Costed line: revenue 150, cost 60, profit 90
        PosTransactionItem::create([
            'transaction_id' => $tx, 'item_type' => 'product',
            'item_id' => $product->id, 'item_name' => 'Item A',
            'quantity' => 1, 'unit_price' => 150, 'subtotal' => 150,
            'cost_price' => 60.00, 'is_tax_exempt' => false,
            'tax_rate' => 0, 'tax_amount' => 0,
        ]);
        // Uncosted line: revenue 100, no cost — must NOT count toward costed revenue
        PosTransactionItem::create([
            'transaction_id' => $tx, 'item_type' => 'product',
            'item_id' => $this->makeProduct(cost: 0)->id, 'item_name' => 'Item B',
            'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100,
            'cost_price' => null, 'is_tax_exempt' => false,
            'tax_rate' => 0, 'tax_amount' => 0,
        ]);

        $stats = $this->dashboardProfitViaHttp();

        $this->assertEquals(150.0, $stats['revenue'],
            'Dashboard revenue must be costed-lines only (150), not all-lines (250)');
        $this->assertEquals(90.0,  $stats['profit'],
            'Dashboard profit must be costed revenue minus cost (150-60=90)');
    }

    /**
     * Dashboard profit stays unchanged after a rate edit.
     * Exercises the actual dashboard() controller via HTTP.
     */
    public function test_dashboard_profit_unchanged_after_rate_edit(): void
    {
        $product = $this->makeProduct(cost: 60.00);
        $this->makeSaleItem($product->id, qty: 1, subtotal: 150.00, frozenCost: 60.00);

        $before = $this->dashboardProfitViaHttp()['profit'];
        $this->assertEquals(90.0, $before);

        $product->update(['cost_price' => 120.00]);   // rate edit

        $after = $this->dashboardProfitViaHttp()['profit'];
        $this->assertEquals($before, $after, 'Dashboard profit must be stable after a rate edit');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // REQUEST-LEVEL (HTTP) TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public static function mixedDealModes(): array
    {
        return [
            'exclusive' => ['exclusive', 'cash', 812, 92, 576, 92.16],
            'exclusive item discount' => ['exclusive', 'cash', 812, 92, 576, 92.16, true],
            'inclusive item discount' => ['inclusive', 'cash', 720, 79.45, 496.55, 79.45, true],
            'card saving item discount' => ['inclusive_card_save', 'debit_card', 665, 24.83, 496.55, 24.83, true],
            'inclusive cash' => ['inclusive', 'cash', 720, 79.45, 496.55, 79.45],
            'inclusive card saving' => ['inclusive_card_save', 'debit_card', 665, 24.83, 496.55, 24.83],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedDealModes')]
    public function test_mixed_deal_freezes_component_tax_discount_cost_and_payload(string $mode, string $method, float $total, float $headerTax, float $taxable, float $lineTax, bool $itemDiscount = false): void
    {
        (require database_path('migrations/2026_07_14_200000_add_pos_deals.php'))->up();
        (require database_path('migrations/2026_12_21_000003_add_pos_deal_allocated_bases.php'))->up();
        DB::table('pricing_plans')->update(['deals_enabled' => true]);
        PosFeatureService::flushGateCaches();
        Schema::table('pos_transactions', fn (Blueprint $t) => $t->decimal('tax_menu_rate', 8, 2)->nullable());
        $this->company->update(['pos_tax_rate_cash' => 16, 'pos_tax_rate_card' => 5, 'pos_tax_pricing_mode' => $mode, 'pos_tax_inclusive' => $mode !== 'exclusive']);
        $food = $this->makeProduct(cost: 300);
        $food->update(['price' => 800, 'category' => 'Food']);
        $drink = $this->makeProduct(cost: 30);
        $drink->update(['price' => 200, 'category' => 'Drinks', 'is_tax_exempt' => true, 'is_third_schedule' => true]);
        $deal = \App\Models\PosDeal::create(['company_id' => $this->companyId, 'name' => 'Mixed meal', 'price' => 800, 'is_active' => true]);
        foreach ([$food, $drink] as $product) {
            DB::table('pos_deal_items')->insert(['deal_id' => $deal->id, 'pos_product_id' => $product->id, 'quantity' => 1]);
        }
        $response = $this->actingAs($this->posAdmin, 'pos')->postJson('/pos/invoice/store', [
            'items' => [['type' => 'deal', 'item_id' => $deal->id, 'name' => $deal->name,
                'quantity' => 1, 'unit_price' => 800, 'is_tax_exempt' => true,
                'item_discount_type' => 'percentage', 'item_discount_value' => $itemDiscount ? 10 : 0]],
            'payment_method' => $method, 'discount_type' => 'percentage', 'discount_value' => $itemDiscount ? 0 : 10,
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJson(['success' => true]);
        $tx = PosTransaction::findOrFail($response->json('transaction_id'));
        $line = $tx->items->sole();
        $this->assertEquals($total, $tx->total_amount);
        $this->assertEquals($headerTax, $tx->tax_amount);
        $this->assertEquals(144, $tx->exempt_amount);
        $this->assertEquals($taxable, $line->taxable_base);
        $this->assertEquals(144, $line->exempt_base);
        $this->assertEquals(330, $line->cost_price);
        $this->assertEquals($itemDiscount ? 80 : 0, $line->item_discount_amount ?? 0);
        $this->assertEquals($itemDiscount ? 80 : 0, \App\Services\PosDealAllocation::sum($line->deal_snapshot, 'item_discount'));
        $this->assertEquals($lineTax, $line->tax_amount);
        $this->assertFalse($line->is_tax_exempt, 'Client parent toggle cannot erase taxable component tax.');
        $summary = new \ReflectionMethod(\App\Http\Controllers\PosController::class, 'buildItemLevelSummary');
        $controller = new \App\Http\Controllers\PosController();
        $scope = PosTransaction::query()
            ->where('pos_transactions.company_id', $tx->company_id)
            ->whereKey($tx->id);
        $exemptSummary = $summary->invoke($controller, $scope, 'exempt');
        $taxSummary = $summary->invoke($controller, $scope, $method === 'cash' ? '16' : '5');
        $this->assertEquals(144, $exemptSummary->total_sales);
        $this->assertEquals(144, $exemptSummary->total_third_schedule);
        $this->assertEquals(0, $exemptSummary->total_tax);
        $this->assertEquals($taxable, $taxSummary->total_sales);
        $this->assertEquals($lineTax, $taxSummary->total_tax);
        $valuesMethod = new \ReflectionMethod($controller, 'getItemLevelValuesForTransactions');
        $exportValues = $valuesMethod->invoke($controller, collect([$tx]), 'exempt');
        $this->assertEquals($exemptSummary->total_sales, $exportValues[$tx->id]['item_subtotal']);
        $this->assertEquals(0, $exportValues[$tx->id]['item_tax']);

        $service = new \App\Services\PraIntegrationService($this->company);
        $before = $service->generatePayload($tx);
        $this->assertCount(2, $before['Items']);
        $this->assertEquals(0, $before['Items'][1]['TaxRate']);
        $this->assertEquals(144, $before['Items'][1]['SaleValue']);
        $this->assertEquals($total, $before['TotalBillAmount']);
        $food->update(['price' => 5000, 'cost_price' => 4000, 'is_tax_exempt' => true]);
        $drink->update(['is_tax_exempt' => false]);
        $deal->update(['price' => 9999]);
        $this->company->update(['pos_tax_rate_cash' => 30]);
        $this->assertSame($before, $service->generatePayload($tx->fresh()->load('items')));
        $analytics = $this->runRangeAnalytics(false, 'local');
        $this->assertEquals(330, $analytics->profit->cost);
        $this->assertEquals(round($taxable + 144 - 330, 2), round($analytics->profit->profit, 2));
        $this->assertEquals(100, $analytics->profit->coverage_pct);

    }

    /** storeInvoice() must freeze pos_products.cost_price onto the item row. */
    public function test_store_invoice_freezes_cost_price_on_item(): void
    {
        $product = $this->makeProduct(cost: 45.00);

        $response = $this->actingAs($this->posAdmin, 'pos')
            ->postJson('/pos/invoice/store', [
                'items' => [[
                    'type' => 'product',
                    'item_id' => $product->id,
                    'name' => $product->name,
                    'quantity' => 2,
                    'unit_price' => 200,
                    'is_tax_exempt' => false,
                ]],
                'payment_method' => 'cash',
                'discount_type' => 'amount',
                'discount_value' => 0,
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $txId = $response->json('transaction_id');
        $item = PosTransactionItem::where('transaction_id', $txId)->first();

        $this->assertNotNull($item, 'Item row must exist after store');
        $this->assertNotNull($item->cost_price, 'cost_price must be frozen at sale time');
        $this->assertEquals('45.000000', $item->cost_price, 'Frozen cost must match product cost at sale time');
    }

    /** storeInvoice() must leave cost_price NULL when product has no cost set. */
    public function test_store_invoice_leaves_cost_price_null_when_product_has_none(): void
    {
        $product = $this->makeProduct(cost: 0.00);

        $response = $this->actingAs($this->posAdmin, 'pos')
            ->postJson('/pos/invoice/store', [
                'items' => [[
                    'type' => 'product',
                    'item_id' => $product->id,
                    'name' => $product->name,
                    'quantity' => 1,
                    'unit_price' => 100,
                    'is_tax_exempt' => false,
                ]],
                'payment_method' => 'cash',
                'discount_type' => 'amount',
                'discount_value' => 0,
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $item = PosTransactionItem::where('transaction_id', $response->json('transaction_id'))->first();
        $this->assertNull($item->cost_price, 'Zero-cost product must leave cost_price NULL');
    }

    /** updateTransaction() must re-freeze cost_price from the product at edit time. */
    public function test_update_transaction_freezes_cost_price_on_edit(): void
    {
        // Create an initial bill (product cost 30 at sale time)
        $product = $this->makeProduct(cost: 30.00);
        $storeResp = $this->actingAs($this->posAdmin, 'pos')
            ->postJson('/pos/invoice/store', [
                'items' => [[
                    'type' => 'product',
                    'item_id' => $product->id,
                    'name' => $product->name,
                    'quantity' => 1,
                    'unit_price' => 100,
                    'is_tax_exempt' => false,
                ]],
                'payment_method' => 'cash',
                'discount_type' => 'amount',
                'discount_value' => 0,
            ]);
        $storeResp->assertOk();
        $txId = $storeResp->json('transaction_id');

        // Product rate changes before the edit
        $product->update(['cost_price' => 70.00]);

        // Edit the bill — updateTransaction should re-freeze at the NEW rate
        $editResp = $this->actingAs($this->posAdmin, 'pos')
            ->putJson("/pos/transaction/{$txId}", [
                'items' => [[
                    'type' => 'product',
                    'item_id' => $product->id,
                    'name' => $product->name,
                    'quantity' => 1,
                    'unit_price' => 100,
                    'is_tax_exempt' => false,
                ]],
                'payment_method' => 'cash',
                'discount_type' => 'amount',
                'discount_value' => 0,
            ]);
        $editResp->assertOk()->assertJson(['success' => true]);

        $item = PosTransactionItem::where('transaction_id', $txId)->first();
        $this->assertNotNull($item->cost_price);
        $this->assertEquals('70.000000', $item->cost_price, 'Edit must re-freeze cost at current product rate');
    }

    /** Editing the product rate after a sale must not change the stored snapshot. */
    public function test_product_rate_edit_after_store_does_not_change_snapshot(): void
    {
        $product = $this->makeProduct(cost: 55.00);

        $storeResp = $this->actingAs($this->posAdmin, 'pos')
            ->postJson('/pos/invoice/store', [
                'items' => [[
                    'type' => 'product',
                    'item_id' => $product->id,
                    'name' => $product->name,
                    'quantity' => 1,
                    'unit_price' => 150,
                    'is_tax_exempt' => false,
                ]],
                'payment_method' => 'cash',
                'discount_type' => 'amount',
                'discount_value' => 0,
            ]);
        $storeResp->assertOk();
        $txId = $storeResp->json('transaction_id');

        $snapshotBefore = PosTransactionItem::where('transaction_id', $txId)->value('cost_price');

        // Shopkeeper edits the purchase rate
        $product->update(['cost_price' => 99.00]);

        // Item row must be untouched — snapshot stays 55, not 99
        $snapshotAfter = PosTransactionItem::where('transaction_id', $txId)->value('cost_price');
        $this->assertEquals($snapshotBefore, $snapshotAfter,
            'Stored cost_price snapshot must not change when product rate is edited');
    }

    // ═════════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════════

    private function preparePromotion(array $attributes = []): \App\Models\PosPromotion
    {
        (require database_path('migrations/2026_12_21_000005_add_pos_scheduled_promotions.php'))->up();
        DB::table('pricing_plans')->update(['deals_enabled'=>true]);
        PosFeatureService::flushGateCaches();
        return \App\Models\PosPromotion::create(array_replace(['company_id'=>$this->companyId,'title'=>'Lunch offer','percent'=>10,
            'applies_to'=>'all','product_ids'=>[],'priority'=>1,'timezone'=>'Asia/Karachi','starts_at'=>now('UTC')->subHour()->format('Y-m-d H:i:s'),
            'ends_at'=>now('UTC')->addHour()->format('Y-m-d H:i:s'),'is_active'=>true], $attributes));
    }

    public static function promotionModes(): array
    {
        return [['exclusive','cash',209],['inclusive','cash',180],['inclusive_card_save','debit_card',163]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('promotionModes')]
    public function test_promotion_posting_freezes_offer_and_tax_without_repricing_paid_history(string $mode, string $method, int $total): void
    {
        $offer=$this->preparePromotion(); $product=$this->makeProduct(50);
        Schema::table('pos_transactions', fn(Blueprint $t)=>$t->decimal('tax_menu_rate',8,2)->nullable());
        $this->company->update(['pos_tax_rate_cash'=>16,'pos_tax_rate_card'=>5,'pos_tax_pricing_mode'=>$mode,'pos_tax_inclusive'=>$mode!=='exclusive']);
        $quote=\App\Services\PosPromotions::quotes($this->company,[$product])[$product->id];
        $response=$this->actingAs($this->posAdmin,'pos')->postJson('/pos/invoice/store',[
            'items'=>[['type'=>'product','item_id'=>$product->id,'name'=>$product->name,'quantity'=>1,'unit_price'=>200,'promotion_quote'=>$quote]],
            'payment_method'=>$method,'discount_type'=>'percentage','discount_value'=>0]);
        $this->assertSame(200,$response->status(),$response->getContent());
        $tx=PosTransaction::findOrFail($response->json('transaction_id'));$line=$tx->items->sole();
        $this->assertEquals($total,$tx->total_amount);$this->assertEquals(20,$line->promotion_discount);$this->assertEquals(180,$line->subtotal);
        $this->assertSame('Lunch offer',$line->promotion_snapshot['title']);$this->assertEquals(50,$line->cost_price);
        $service=new \App\Services\PraIntegrationService($this->company);$payload=$service->generatePayload($tx);
        $offer->update(['title'=>'Changed','percent'=>50,'is_active'=>false]);$product->update(['price'=>999,'cost_price'=>900]);
        $this->assertSame($payload,$service->generatePayload($tx->fresh()->load('items')));
        $this->assertSame('Lunch offer',$line->fresh()->promotion_snapshot['title']);
    }

    public static function invalidPromotionCarts(): array
    {
        return [['missing'],['expired'],['changed'],['forged_percent'],['forged_price'],['foreign'],['manual_item'],['manual_bill'],['offline']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPromotionCarts')]
    public function test_promotion_rejects_invalid_cart_without_writing_a_bill(string $case): void
    {
        $offer=$this->preparePromotion();$product=$this->makeProduct(50);
        $quote=\App\Services\PosPromotions::quotes($this->company,[$product])[$product->id];
        $item=['type'=>'product','item_id'=>$product->id,'name'=>$product->name,'quantity'=>1,'unit_price'=>200,'promotion_quote'=>$quote];
        $payload=['items'=>[$item],'payment_method'=>'cash','discount_type'=>'percentage','discount_value'=>0];
        if($case==='missing') unset($payload['items'][0]['promotion_quote']);
        if($case==='expired') $offer->update(['ends_at'=>now('UTC')->format('Y-m-d H:i:s')]);
        if($case==='changed') $offer->update(['percent'=>50]);
        if($case==='forged_percent') $payload['items'][0]['promotion_quote']['percent']=99;
        if($case==='forged_price') $payload['items'][0]['unit_price']=1;
        if($case==='foreign') $offer->update(['company_id'=>$this->companyId+999]);
        if($case==='manual_item') $payload['items'][0]['item_discount_value']=5;
        if($case==='manual_bill') $payload['discount_value']=5;
        if($case==='offline') $payload['offline_queued_at']=now()->toIso8601String();
        $response=$this->actingAs($this->posAdmin,'pos')->postJson('/pos/invoice/store',$payload);
        $this->assertSame(422,$response->status(),$response->getContent());$response->assertJsonValidationErrors($case === 'manual_bill' ? 'discount_value' : 'items');$this->assertSame(0,PosTransaction::count());
    }

    public function test_counter_snapshot_uses_the_scheduled_offer_and_expires_before_any_priority_change(): void
    {
        $product = $this->makeProduct(50);
        $foreign = $this->makeProduct(30);
        $foreign->update(['company_id' => $this->companyId + 999]);
        $at = \Carbon\CarbonImmutable::parse('2026-10-30 12:00:00', 'Asia/Karachi');
        $first = $this->preparePromotion(['starts_at' => '2026-10-30 07:00:00', 'ends_at' => '2026-10-30 08:00:00']);
        $rows = [$product->getAttributes(), $foreign->getAttributes()];
        $read = fn ($now, $end) => \App\Services\PosPromotions::counterQuotes($this->company, $rows, $end->timestamp, $now);
        $this->assertSame([], $read($at->subSecond(), $at->addHour()));
        $this->assertSame([], $read($at, $at));
        $this->assertSame($at->addMinute()->timestamp * 1000, $read($at, $at->addMinute())[0]['valid_before_ms']);
        $later = $first->replicate();
        $later->priority = 4;
        $later->starts_at = '2026-10-30 07:10:00';
        $later->save();
        $scheduled = fn ($expiry) => \App\Services\PosPromotions::counterOfferStarts($this->company, $rows, $expiry->timestamp, $at);
        $this->assertSame([], $scheduled($at->addMinutes(10)));
        $this->assertSame([['product_id' => $product->id, 'at_ms' => $at->addMinutes(10)->timestamp * 1000]],
            $scheduled($at->addHours(2)));
        $offers = $read($at, $at->addHours(2));
        $this->assertCount(1, $offers);
        $this->assertSame($first->id, $offers[0]['id']);
        $this->assertSame($product->id, $offers[0]['product_id']);
        $this->assertSame($at->addMinutes(10)->timestamp * 1000, $offers[0]['valid_before_ms']);
        $replacement = $read($at->addMinutes(10), $at->addHours(2))[0];
        $this->assertSame($later->id, $replacement['id']);
        $this->assertNotSame($offers[0]['version'], $replacement['version']);
        $this->assertSame($at->addHour()->timestamp * 1000, $replacement['valid_before_ms']);
        $this->assertSame([], $read($at->addHour(), $at->addHours(2)));
        DB::table('pricing_plans')->update(['deals_enabled' => false]);
        PosFeatureService::flushGateCaches();
        $this->assertSame([], $read($at, $at->addHours(2)));
    }

    public function test_promotion_schedule_overlap_selection_and_plan_revocation(): void
    {
        $product=$this->makeProduct(50);$other=$this->makeProduct(30);$foreign=$this->makeProduct(10);$foreign->update(['company_id'=>$this->companyId+999]);
        $first=$this->preparePromotion(['starts_at'=>'2026-10-30 07:00:00','ends_at'=>'2026-10-30 08:00:00']);
        $at=\Carbon\CarbonImmutable::parse('2026-10-30 12:00:00','Asia/Karachi');
        $quotes=fn($time)=>\App\Services\PosPromotions::quotes($this->company,[$product,$other,$foreign],$time);
        $this->assertSame([],$quotes($at->subSecond()));$this->assertCount(2,$quotes($at));$this->assertSame([],$quotes($at->addHour()));
        $second=$first->replicate();$second->percent=20;$second->applies_to='selected';$second->product_ids=[$product->id];$second->save();
        $this->assertSame($second->id,$quotes($at)[$product->id]['id']);$this->assertSame($first->id,$quotes($at)[$other->id]['id']);
        $third=$second->replicate();$third->save();$this->assertSame($second->id,$quotes($at)[$product->id]['id']);
        $first->update(['priority'=>2]);$this->assertSame($first->id,$quotes($at)[$product->id]['id']);
        DB::table('pricing_plans')->update(['deals_enabled'=>false]);PosFeatureService::flushGateCaches();
        $this->assertSame([],$quotes($at));
    }

    public function test_promotion_crud_validates_local_times_tenant_ids_and_admin_permission(): void
    {
        $offer=$this->preparePromotion();$product=$this->makeProduct(10);
        $input=['title'=>'Evening','percent'=>15,'priority'=>3,'timezone'=>'Asia/Karachi','starts_at'=>'2026-11-01T18:00','ends_at'=>'2026-11-01T20:00','applies_to'=>'selected','product_ids'=>[$product->id],'is_active'=>1];
        $this->actingAs($this->posAdmin,'pos')->post('/pos/promotions',$input)->assertRedirect();
        $saved=\App\Models\PosPromotion::where('title','Evening')->sole();$this->assertSame('2026-11-01 13:00:00',$saved->starts_at);
        $this->putJson('/pos/promotions/'.$saved->id,array_replace($input,['ends_at'=>$input['starts_at']]))->assertUnprocessable();
        $this->postJson('/pos/promotions',array_replace($input,['product_ids'=>[999999]]))->assertUnprocessable();
        $offer->update(['company_id'=>$this->companyId+999]);$this->putJson('/pos/promotions/'.$offer->id,$input)->assertNotFound();
        $this->postJson('/pos/api/promotion-quotes',['product_ids'=>[$product->id,999999]])->assertOk();
        auth('admin')->setUser(new \App\Models\AdminUser(['id'=>999,'name'=>'Synthetic admin']));
        $this->withSession(['impersonation'=>['company_id'=>$this->companyId,'guard'=>'pos','read_only'=>true]])->putJson('/pos/promotions/'.$saved->id,array_replace($input,['percent'=>99]))->assertForbidden();
        $this->assertEquals(15,$saved->fresh()->percent);
        auth('admin')->forgetUser();
        $this->flushSession();$this->posAdmin->update(['role'=>'pos_user','pos_role'=>'pos_cashier']);
        $count=\App\Models\PosPromotion::count();
        $this->actingAs($this->posAdmin->fresh(),'pos')->postJson('/pos/promotions',$input)->assertRedirect(route('pos.dashboard'));
        $this->assertSame($count,\App\Models\PosPromotion::count());
    }

    public function test_recipe_sale_freezes_base_unit_cost_with_waste_and_keeps_unconfigured_cost_unknown(): void
    {
        Schema::create('ingredients',function(Blueprint $t){$t->id();$t->unsignedBigInteger('company_id');$t->string('name');$t->boolean('is_active');$t->decimal('cost_per_unit',18,6)->nullable();$t->decimal('current_stock',18,4)->default(10000);$t->string('unit')->default('g');$t->timestamps();});
        Schema::create('product_recipes',function(Blueprint $t){$t->id();$t->unsignedBigInteger('company_id');$t->unsignedBigInteger('product_id');$t->unsignedBigInteger('ingredient_id');$t->decimal('quantity_needed',18,4);$t->decimal('waste_percent',8,2);$t->boolean('is_active')->default(true);});
        $product=$this->makeProduct(99);
        $ingredient=\App\Models\Ingredient::create(['company_id'=>$this->companyId,'name'=>'Flour','is_active'=>true,'cost_per_unit'=>.125]);
        DB::table('product_recipes')->insert(['company_id'=>$this->companyId,'product_id'=>$product->id,'ingredient_id'=>$ingredient->id,'quantity_needed'=>100,'waste_percent'=>10]);
        $payload=['items'=>[['type'=>'product','item_id'=>$product->id,'name'=>$product->name,'quantity'=>2,'unit_price'=>200]],'payment_method'=>'cash','discount_type'=>'amount','discount_value'=>0];
        $response=$this->actingAs($this->posAdmin,'pos')->postJson('/pos/invoice/store',$payload);$this->assertSame(200,$response->status(),$response->getContent());
        $line=PosTransaction::findOrFail($response->json('transaction_id'))->items->sole();$this->assertEquals(13.75,$line->cost_price);
        $ingredient->update(['cost_per_unit'=>0]);
        $this->assertEquals(13.75,$line->fresh()->cost_price);
        $response=$this->postJson('/pos/invoice/store',$payload);$response->assertOk();
        $this->assertNull(PosTransaction::findOrFail($response->json('transaction_id'))->items->sole()->cost_price);
        $ingredient->update(['cost_per_unit'=>.000001]);
        $response=$this->postJson('/pos/invoice/store',$payload);$response->assertOk();
        $this->assertEquals(.000110,(float)PosTransaction::findOrFail($response->json('transaction_id'))->items->sole()->cost_price, 'Sub-rupee base-unit recipe cost must not lose precision.');
        $ingredient->update(['company_id'=>$this->companyId+999,'cost_per_unit'=>1]);
        $this->assertNull(\App\Services\PosProductCost::map($this->companyId,[$product])[$product->id]);
    }

    private function makeProduct(float $cost): PosProduct
    {
        return PosProduct::create([
            'company_id' => $this->companyId,
            'name' => 'Product-' . uniqid(),
            'price' => 200,
            'cost_price' => $cost > 0 ? $cost : null,
            'is_active' => true,
            'show_on_sale' => true,
            'category' => 'Test',
        ]);
    }

    private function makeTransaction(): int
    {
        return PosTransaction::create([
            'company_id'    => $this->companyId,
            'invoice_number' => 'POS-2026-' . $this->nextInvoiceNumber++,
            'invoice_mode'  => 'pra',
            'status'        => 'completed',
            // applyReportFilters('pra') requires pra_status NOT NULL or
            // pra_invoice_number NOT NULL — use 'offline' (valid PRA pipeline status)
            'pra_status'    => 'offline',
            'business_date' => today()->toDateString(),
            'subtotal'      => 100,
            'discount_amount' => 0,
            'tax_amount'    => 0,
            'total_amount'  => 100,
            'payment_method' => 'cash',
        ])->id;
    }

    private function makeSaleItem(int $productId, float $qty, float $subtotal, ?float $frozenCost): void
    {
        $tx = $this->makeTransaction();
        PosTransaction::where('id', $tx)->update(['subtotal' => $subtotal, 'total_amount' => $subtotal]);
        PosTransactionItem::create([
            'transaction_id' => $tx, 'item_type' => 'product', 'item_id' => $productId,
            'item_name' => 'Product', 'quantity' => $qty,
            'unit_price' => $subtotal / $qty, 'subtotal' => $subtotal,
            'cost_price' => ($frozenCost && $frozenCost > 0) ? $frozenCost : null,
            'is_tax_exempt' => false, 'tax_rate' => 0, 'tax_amount' => 0,
        ]);
    }

    private function runRangeAnalytics(bool $menuOrder = false, string $tab = 'pra'): object
    {
        $user = new class { public function isPosAdmin(): bool { return true; } };
        $ctrl = new \App\Http\Controllers\PosController();
        $ref  = new \ReflectionMethod($ctrl, 'buildReportRangeAnalytics');
        $ref->setAccessible(true);
        return $ref->invoke($ctrl, $this->companyId,
            Carbon::today()->startOfDay(), Carbon::today()->endOfDay(),
            $tab, 'all', $this->company, $user, $menuOrder);
    }

    /**
     * Hit GET /pos/dashboard and return the profitStats array the controller
     * passes to the view. assertViewHas captures the data before Blade renders,
     * so view-layer issues don't interfere.
     */
    private function dashboardProfitViaHttp(): array
    {
        $response = $this->actingAs($this->posAdmin, 'pos')
            ->get('/pos/dashboard');
        $response->assertOk();
        $response->assertViewHas('profitStats');
        return $response->viewData('profitStats');
    }

    // ─── Schema + seed ───────────────────────────────────────────────────────

    private function seedShop(): array
    {
        $planId = DB::table('pricing_plans')->insertGetId([
            'name' => 'Business', 'product_type' => 'pos',
            'is_trial' => false, 'invoice_limit' => -1,
            'deals_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $company = Company::create([
            'name' => 'Test PRA Shop', 'product_type' => 'pos',
            'status' => 'active', 'company_status' => 'active',
            'is_internal_account' => false,
            'pra_reporting_enabled' => false,
            'inventory_enabled' => false,
            'pos_setup_completed' => true, // skip the first-run setup wizard redirect
        ]);

        DB::table('subscriptions')->insert([
            'company_id' => $company->id, 'pricing_plan_id' => $planId,
            'active' => true, 'override_type' => 'none',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@test.pk',
            'password' => bcrypt('secret'), 'company_id' => $company->id,
            'role' => 'company_admin', 'pos_role' => 'pos_admin',
            'is_active' => true,
        ]);

        return [$company, $user];
    }

    private function buildSchema(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('product_type')->default('pos');
            $t->string('status')->default('active');
            $t->string('company_status')->default('active');
            $t->boolean('is_internal_account')->default(false);
            $t->integer('invoice_limit_override')->nullable();
            $t->boolean('pra_reporting_enabled')->default(false);
            $t->boolean('inventory_enabled')->default(false);
            $t->text('feature_flags')->nullable();
            $t->string('business_category')->nullable();
            $t->decimal('cashier_discount_limit', 8, 2)->nullable();
            $t->decimal('pos_tax_rate_cash', 8, 2)->nullable();
            $t->decimal('pos_tax_rate_card', 8, 2)->nullable();
            $t->boolean('pos_tax_inclusive')->default(false);
            $t->string('pos_tax_pricing_mode')->nullable();
            $t->string('default_language')->nullable();
            $t->boolean('pos_setup_completed')->default(false);
            $t->string('pos_dashboard_style')->nullable();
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
            $t->boolean('pra_reporting_enabled')->default(false);
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('pricing_plans', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('product_type')->default('pos');
            $t->boolean('is_trial')->default(false);
            $t->boolean('deals_enabled')->default(false);
            $t->integer('invoice_limit')->nullable();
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

        Schema::create('pos_products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('name');
            $t->decimal('price', 12, 2)->default(0);
            $t->decimal('cost_price', 12, 4)->nullable();
            $t->string('category')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('show_on_sale')->default(true);
            $t->boolean('is_tax_exempt')->default(false);
            $t->boolean('is_third_schedule')->default(false);
            $t->string('barcode')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('pos_transactions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('terminal_id')->nullable();
            $t->string('invoice_number');
            $t->string('invoice_mode')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('delivery_address')->nullable();
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->string('discount_type')->nullable();
            $t->decimal('discount_value', 12, 2)->default(0);
            $t->decimal('discount_amount', 12, 2)->default(0);
            $t->decimal('tax_rate', 8, 2)->default(0);
            $t->decimal('tax_amount', 12, 2)->default(0);
            $t->decimal('exempt_amount', 12, 2)->nullable();
            $t->decimal('total_amount', 12, 2)->default(0);
            $t->string('payment_method')->nullable();
            $t->decimal('cash_received', 12, 2)->nullable();
            $t->decimal('change_due', 12, 2)->nullable();
            $t->string('status');
            $t->string('pra_status')->nullable();
            $t->string('pra_invoice_number')->nullable();
            $t->string('submission_hash')->nullable();
            $t->string('offline_uuid', 64)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('locked_by_terminal_id')->nullable();
            $t->timestamp('lock_time')->nullable();
            $t->text('notes')->nullable();
            $t->boolean('is_archived')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->string('business_date')->nullable();
            $t->boolean('tax_inclusive')->default(false);
            $t->timestamps();
            $t->unique(['company_id', 'invoice_number']);
        });

        Schema::create('pos_transaction_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('transaction_id');
            $t->string('item_type')->default('product');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_name');
            $t->text('special_notes')->nullable();
            $t->text('deal_snapshot')->nullable();
            $t->decimal('quantity', 12, 3)->default(1);
            $t->decimal('unit_price', 12, 2)->default(0);
            $t->decimal('cost_price', 12, 4)->nullable(); // profit-freeze snapshot
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->boolean('is_tax_exempt')->default(false);
            $t->boolean('is_third_schedule')->default(false);
            $t->decimal('tax_rate', 8, 2)->default(0);
            $t->decimal('tax_amount', 12, 2)->default(0);
            $t->string('item_discount_type')->nullable();
            $t->decimal('item_discount_value', 12, 2)->nullable();
            $t->decimal('item_discount_amount', 12, 2)->nullable();
            $t->timestamps();
        });

        Schema::create('pos_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('transaction_id');
            $t->string('payment_method');
            $t->decimal('amount', 12, 2)->default(0);
            $t->string('reference_number')->nullable();
            $t->timestamps();
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('name')->nullable();
            $t->boolean('is_head_office')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('pos_tax_rules', function (Blueprint $t) {
            $t->id();
            $t->string('payment_method');
            $t->decimal('tax_rate', 8, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        DB::table('pos_tax_rules')->insert([
            ['payment_method' => 'cash',       'tax_rate' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['payment_method' => 'debit_card',  'tax_rate' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // restaurant_orders required by applyReportFilters (waiter attribution query)
        Schema::create('restaurant_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('transaction_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        // Required by dashboard() → Notification::where(company_id)
        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('type');
            $t->string('title');
            $t->text('message');
            $t->boolean('read')->default(false);
            $t->json('metadata')->nullable();
            $t->timestamps();
        });

        // Required by dashboard() → PosDayOpening::forDate()
        Schema::create('pos_day_openings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->date('business_date');
            $t->decimal('opening_cash', 15, 2)->default(0);
            $t->unsignedBigInteger('entered_by')->nullable();
            $t->string('notes', 500)->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'business_date']);
        });

        // Required by dashboard() → PosDayCloseReport::where(company_id, report_date)
        Schema::create('pos_day_close_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->date('report_date');
            $t->string('report_number', 50)->nullable();
            $t->integer('total_invoices')->default(0);
            $t->decimal('total_amount', 15, 2)->default(0);
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'report_date']);
        });
    }
}
