<?php

namespace Tests\Feature;

use App\Http\Controllers\PosArchiveController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PosLocalBillsController;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\PlanLimitService;
use App\Services\PosBusinessDay;
use App\Services\PosFeatureService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * BRANCH ISOLATION LOCK (Task 1355) — one branch's money must never leak into
 * another branch's figures.
 *
 * Multi-branch v1 shipped with manual (curl + dev DB) verification only. The
 * expensive failure is SILENT: someone adds a new report query or a new
 * bill-creating route and forgets the branch filter / branch stamp. From that
 * day on, Gulberg's bills quietly join Main Shop's reports, day-close and tax
 * figures — the shopkeeper reconciles a drawer against the wrong number and
 * files PRA/FBR returns with the wrong sales.
 *
 * PosMultiBranchScopeTest already locks the two DASHBOARDS. This suite locks
 * everything downstream of them:
 *
 *   1. READS — the four money surfaces that funnel through applyReportFilters
 *      / the day-close preview: Transactions list, Sales Reports, Tax Reports
 *      and the Day Close preview. A branch A bill is invisible on branch B.
 *   2. ALL-BRANCHES — the owner's company-wide view sums BOTH branches plus
 *      legacy pre-branch (branch_id NULL) rows on every one of those surfaces.
 *   3. WRITES — every bill-creating route stamps a branch: the normal sale
 *      (storeInvoice), the restaurant pay-order (payOrder), and the offline
 *      replay, which must book on the branch it was RUNG UP on, not the branch
 *      that happens to be syncing. A foreign company's branch id is rejected.
 *   4. LOCK + QUOTA — a cashier is welded to their own branch (no switch, and
 *      a hand-edited session cannot move their reports), and a branch beyond
 *      the package limit is refused.
 *
 * Pattern: APP_ENV=testing + sqlite :memory: + minimal Schema::create. Reads
 * go through the controllers directly (PosDayCloseReturnNettingTest style);
 * the write/switch/quota paths go over real HTTP so their middleware chain is
 * exercised too (PosMonthlyBillQuotaPathsTest style). Companies stay
 * reporting-OFF — no network.
 */
class PosBranchIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        User::flushScopeColumnCache();
        // planAllows/restaurantAllowed cache per company id statically — ids
        // restart at 1 after dropAllTables, so stale verdicts would leak.
        PosFeatureService::flushGateCaches();
        // Same trap for the branch-stock memos (branch list + "already healed"
        // flags, both keyed by the recycled company id).
        \App\Services\BranchStockService::flushMemo();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->nullable();
            $table->string('status')->nullable();
            $table->string('default_language')->nullable();
            $table->string('pos_dayclose_provisional_action')->nullable();
            $table->string('pos_dayclose_final_local_action')->nullable();
            $table->boolean('pos_customer_spend_persist')->default(true);
            $table->string('pos_business_day_cutoff')->nullable();
            $table->boolean('is_internal_account')->default(false);
            $table->integer('invoice_limit_override')->nullable();
            $table->integer('user_limit_override')->nullable();
            // Admin bypass for the branch quota under test.
            $table->integer('branch_limit_override')->nullable();
            $table->boolean('pra_reporting_enabled')->default(false);
            $table->boolean('agent_enabled')->default(false);
            $table->boolean('agent_submits_pra')->nullable();
            $table->string('pra_connection_mode')->nullable();
            $table->string('pra_environment')->nullable();
            $table->text('pra_production_token')->nullable();
            $table->string('pra_proxy_url')->nullable();
            $table->string('pra_pos_id')->nullable();
            $table->decimal('pos_tax_rate_cash', 8, 2)->nullable();
            $table->decimal('pos_tax_rate_card', 8, 2)->nullable();
            $table->decimal('cashier_discount_limit', 8, 2)->nullable();
            $table->boolean('inventory_enabled')->default(false);
            $table->string('pos_tax_pricing_mode')->nullable();
            $table->boolean('pos_tax_inclusive')->default(false);
            // Branch scoping is what's under test, not cashier isolation.
            $table->boolean('pos_cashier_own_sales_only')->nullable();
            $table->boolean('pos_setup_completed')->default(true);
            // Opt-in 6 AM sweep (per-branch since Task 1360).
            $table->boolean('pos_auto_dayclose_24h')->default(false);
            $table->text('feature_flags')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('role')->nullable();
            $table->string('pos_role')->nullable();
            $table->string('pos_billing_scope')->nullable();
            $table->unsignedBigInteger('default_branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('language')->nullable();
            // NULLABLE on purpose: NULL = inherit the company flag.
            $table->boolean('pra_reporting_enabled')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('city')->nullable();
            $table->boolean('is_head_office')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branch_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });

        // Creating a branch adopts any pre-branch stock onto head office, and
        // that housekeeping query is NOT schema-guarded — the two inventory
        // tables must exist even though this suite never puts stock in them.
        Schema::create('inventory_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->decimal('quantity', 15, 2)->default(0);
            $table->decimal('min_stock_level', 15, 2)->default(0);
            $table->decimal('max_stock_level', 15, 2)->nullable();
            $table->decimal('avg_purchase_price', 15, 2)->default(0);
            $table->decimal('last_purchase_price', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('type', 30)->nullable();
            $table->decimal('quantity', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('pos_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('terminal_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('invoice_number');
            $table->string('transaction_type')->nullable()->default('sale');
            $table->unsignedBigInteger('parent_transaction_id')->nullable();
            $table->string('business_date')->nullable();
            $table->string('status');
            $table->string('invoice_mode')->nullable();
            $table->string('pra_status')->nullable();
            $table->string('pra_invoice_number')->nullable();
            $table->string('pra_response_code')->nullable();
            $table->text('pra_qr_code')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('archived_by_report_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('delivery_address')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->string('discount_type')->nullable();
            $table->decimal('discount_value', 12, 2)->nullable();
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('exempt_amount', 12, 2)->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('payment_method')->nullable();
            $table->string('order_type')->nullable();
            $table->decimal('cash_received', 12, 2)->nullable();
            $table->decimal('change_due', 12, 2)->nullable();
            $table->string('submission_hash')->nullable();
            // storeInvoice's insert always carries this key (only the replay
            // lookup is hasColumn-guarded) — and offline_branch_id is only
            // honoured while it exists, so the column must be here.
            $table->string('offline_uuid')->nullable()->unique();
            $table->boolean('tax_inclusive')->default(false);
            $table->decimal('tax_menu_rate', 8, 2)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->string('delivery_status')->nullable();
            $table->unsignedBigInteger('rider_settlement_id')->nullable();
            $table->timestamp('rider_settled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id');
            $table->string('item_type')->nullable();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->string('item_name');
            $table->text('special_notes')->nullable();
            $table->text('deal_snapshot')->nullable();
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->boolean('is_tax_exempt')->default(false);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->nullable();
            $table->string('item_discount_type')->nullable();
            $table->decimal('item_discount_value', 12, 2)->nullable();
            $table->decimal('item_discount_amount', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('pos_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id');
            $table->string('payment_method')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('reference_number')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('category')->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('cost_price', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('pos_day_close_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            // Task 1360: 0 = company-wide (branch-less shop / pre-branch history).
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->date('report_date');
            $table->string('report_number')->nullable();
            $table->integer('deleted_final_count')->default(0);
            $table->integer('deleted_provisional_count')->default(0);
            $table->text('local_summary')->nullable();
            $table->text('rider_summary')->nullable();
            $table->text('returns_detail')->nullable();
            $table->integer('total_invoices')->default(0);
            $table->integer('pra_invoices')->default(0);
            $table->integer('local_invoices')->default(0);
            $table->integer('offline_invoices')->default(0);
            $table->decimal('gross_sales', 14, 2)->default(0);
            $table->decimal('total_discount', 14, 2)->default(0);
            $table->decimal('net_sales', 14, 2)->default(0);
            $table->decimal('total_tax', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('cash_amount', 14, 2)->default(0);
            $table->decimal('card_amount', 14, 2)->default(0);
            $table->decimal('other_amount', 14, 2)->default(0);
            $table->integer('returns_count')->default(0);
            $table->decimal('returns_amount', 14, 2)->default(0);
            $table->string('first_invoice_number')->nullable();
            $table->string('last_invoice_number')->nullable();
            $table->timestamp('first_invoice_time')->nullable();
            $table->timestamp('last_invoice_time')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->text('notes')->nullable();
            $table->string('hash')->nullable();
            $table->decimal('opening_float', 14, 2)->nullable();
            $table->decimal('counted_cash', 14, 2)->nullable();
            $table->decimal('expected_cash', 14, 2)->nullable();
            $table->decimal('cash_variance', 14, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('pos_day_openings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id')->default(0); // Task 1360
            $table->date('business_date');
            $table->decimal('opening_cash', 14, 2)->default(0);
            $table->unsignedBigInteger('entered_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_riders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('restaurant_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('order_number')->nullable();
            $table->unsignedBigInteger('table_id')->nullable();
            $table->string('order_type')->nullable();
            $table->string('status')->nullable();
            $table->string('source')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('delivery_address')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->string('discount_type')->nullable();
            $table->decimal('discount_value', 12, 2)->nullable();
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('payment_method')->nullable();
            $table->text('kitchen_notes')->nullable();
            $table->unsignedBigInteger('pos_transaction_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('restaurant_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('item_type')->nullable();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->string('item_name');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->boolean('is_tax_exempt')->default(false);
            $table->string('item_discount_type')->nullable();
            $table->decimal('item_discount_value', 12, 2)->nullable();
            $table->decimal('item_discount_amount', 12, 2)->nullable();
            $table->timestamps();
        });

        // payOrder's stock validation queries recipes for product lines even
        // when inventory is OFF — the table must exist (and stays empty here).
        Schema::create('product_recipes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->decimal('quantity_needed', 12, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('pricing_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->default('pos');
            $table->boolean('is_trial')->default(false);
            $table->integer('invoice_limit')->nullable();
            $table->integer('user_limit')->nullable();
            // The package's branch allowance (NULL/-1 = unlimited).
            $table->integer('branch_limit')->nullable();
            $table->boolean('restaurant_enabled')->default(true);
            $table->boolean('deals_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('pricing_plan_id')->nullable();
            $table->boolean('active')->default(true);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->string('override_type')->default('none');
            $table->timestamp('override_until')->nullable();
            $table->timestamp('override_granted_at')->nullable();
            $table->integer('free_invoice_limit')->nullable();
            $table->timestamps();
        });

        // effectiveRules() reads this table before applying the company
        // overrides, so it must exist even when the overrides win.
        Schema::create('pos_tax_rules', function (Blueprint $table) {
            $table->id();
            $table->string('payment_method');
            $table->decimal('tax_rate', 8, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('pra_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->text('request_payload')->nullable();
            $table->text('response_payload')->nullable();
            $table->string('response_code')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        session()->forget(BranchContextService::SESSION_KEY);
        Auth::guard('pos')->logout();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function hazriHttpOwner(): User
    {
        Schema::table('pricing_plans', function (Blueprint $table) {
            $table->boolean('hazri_enabled')->default(false);
        });
        Schema::create('pos_user_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->dateTime('login_at');
            $table->dateTime('logout_at')->nullable();
            $table->dateTime('last_activity_at')->nullable();
            $table->string('ip')->nullable();
            $table->timestamps();
        });
        $company = $this->makeCompany();
        $this->subscribe($company, ['hazri_enabled' => true]);
        $owner = $this->makeUser($company);
        $this->actingAs($owner, 'pos');
        return $owner;
    }

    private function hazriPayrollReads(): int
    {
        // The daily panel legitimately reads bills. Only the payroll summary
        // groups the same ledger by creator AND business day.
        return collect(DB::getQueryLog())->filter(static function ($entry) {
            $sql = strtolower(str_replace(['"', chr(96)], '', $entry['query']));
            return str_contains($sql, 'pos_transactions')
                && preg_match('/group\s+by\s+created_by\s*,\s*business_date/', $sql);
        })->count();
    }

    public function test_hazri_daily_get_has_no_payroll_range_or_download(): void
    {
        $owner = $this->hazriHttpOwner();
        DB::enableQueryLog();
        $page = $this->get(route('pos.reports.hazri'))->assertOk()->assertViewIs('pos.reports-hazri');
        $this->assertSame(PosBusinessDay::current($owner->company_id), $page->viewData('date'));
        foreach (['rangeRows', 'rangeBioRows', 'rangeError', 'dateFrom', 'dateTo'] as $key) {
            $page->assertViewHas($key, fn ($value) => $value === null);
        }
        $page->assertDontSee(route('pos.reports.hazri.payroll-pdf'), false);
        $this->get(route('pos.reports.hazri.payroll-pdf'))->assertStatus(400);
        $this->assertSame(0, $this->hazriPayrollReads());
    }

    public function test_hazri_invalid_pairs_do_not_query_payroll_or_offer_an_export(): void
    {
        $this->hazriHttpOwner();
        DB::enableQueryLog();
        foreach ([
            ['date_from' => '2024-02-29'], ['date_to' => '2024-02-29'],
            ['date_from' => '', 'date_to' => ''],
            ['date_from' => '2025-02-29', 'date_to' => '2025-03-01'],
            ['date_from' => '2024-02-01', 'date_to' => '2024-02-30'],
            ['date_from' => '2024-2-01', 'date_to' => '2024-02-29'],
            ['date_from' => ['2024-02-01'], 'date_to' => '2024-02-29'],
        ] as $query) {
            $page = $this->get(route('pos.reports.hazri', $query))->assertOk();
            $page->assertViewHas('rangeError', __('pos.payroll_range_invalid'))
                ->assertSee(__('pos.payroll_range_invalid'))
                ->assertDontSee(route('pos.reports.hazri.payroll-pdf'), false);
            foreach (['rangeRows', 'rangeBioRows'] as $key) {
                $page->assertViewHas($key, fn ($value) => $value === null);
            }
            $pdf = $this->get(route('pos.reports.hazri.payroll-pdf', $query))->assertStatus(400);
            $this->assertFalse($pdf->headers->has('Content-Disposition'));
            $this->assertSame(0, $this->hazriPayrollReads());
        }
    }

    public function test_hazri_leap_day_http_report_and_pdf_share_scoped_rows(): void
    {
        $owner = $this->hazriHttpOwner();
        $foreign = $this->makeUser($this->makeCompany(), ['name' => 'Foreign staff']);
        $outside = $this->makeUser($owner->company_id, ['name' => 'Outside window']);
        foreach ([[$owner, '2024-02-29'], [$foreign, '2024-02-29'], [$outside, '2024-03-01']] as [$actor, $date]) {
            DB::table('pos_user_sessions')->insert([
                'company_id' => $actor->company_id, 'user_id' => $actor->id,
                'login_at' => $date.' 09:00:00', 'logout_at' => $date.' 10:00:00',
            ]);
            $id = $this->makeBill($actor->company_id, 'HZ-'.$actor->id, 100, null);
            DB::table('pos_transactions')->where('id', $id)->update([
                'business_date' => $date, 'created_by' => $actor->id,
            ]);
        }
        $range = ['date_from' => '2024-02-29', 'date_to' => '2024-02-29'];
        $url = route('pos.reports.hazri.payroll-pdf', $range);
        DB::enableQueryLog();
        $page = $this->get(route('pos.reports.hazri', $range))->assertOk()->assertSee($url);
        foreach ($range as $name => $value) {
            $page->assertSee('type="date" name="'.$name.'" value="'.$value.'"', false);
        }
        $rows = $page->viewData('rangeRows');
        $this->assertCount(1, $rows);
        $this->assertSame((int) $owner->id, (int) $rows[0]->user_id);
        $this->assertSame(1, $rows[0]->total_bills);
        $this->assertSame(110.0, $rows[0]->total_revenue);
        $this->assertSame(1, $this->hazriPayrollReads());
        $rendered = null;
        \Illuminate\Support\Facades\View::composer('pos.reports-hazri-payroll-pdf', function ($view) use (&$rendered) {
            $rendered = $view->getData()['rangeRows'];
        });
        $pdf = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('Payroll-Hazri-2024-02-29-to-2024-02-29.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertEquals($rows, $rendered);
        $this->assertSame(2, $this->hazriPayrollReads());
    }

    public function test_hazri_cashier_is_denied_before_date_validation_or_payroll_query(): void
    {
        $owner = $this->hazriHttpOwner();
        $this->actingAs($this->makeUser($owner->company_id, [
            'role' => 'user', 'pos_role' => 'pos_cashier',
        ]), 'pos');
        DB::enableQueryLog();
        foreach (['pos.reports.hazri', 'pos.reports.hazri.payroll-pdf'] as $name) {
            foreach ([['date_from' => 'invalid'], ['date_from' => '2024-02-29', 'date_to' => '2024-02-29']] as $query) {
                $this->getJson(route($name, $query))->assertForbidden();
            }
        }
        $this->assertSame(0, $this->hazriPayrollReads());
    }

    /** Reporting-OFF POS company that survives PosAuth + company.approval. */
    private function makeCompany(array $attrs = []): int
    {
        return (int) DB::table('companies')->insertGetId(array_merge([
            'name' => 'Do Dukan Karyana',
            'product_type' => 'pos',
            'status' => 'active',
            'pos_dayclose_provisional_action' => 'save',
            'pos_dayclose_final_local_action' => 'save',
            'pos_setup_completed' => true,
            'is_internal_account' => false,
            'pra_reporting_enabled' => false,
            'agent_enabled' => false,
            'pra_connection_mode' => 'cloud',
            'pra_environment' => 'sandbox',
            'inventory_enabled' => false,
            // Company-level rate overrides → PosTaxRule table never consulted.
            'pos_tax_rate_cash' => 16.00,
            'pos_tax_rate_card' => 16.00,
            // Branch scoping under test, NOT per-cashier isolation.
            'pos_cashier_own_sales_only' => false,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    private function subscribe(int $companyId, array $planAttrs = []): int
    {
        $planId = (int) DB::table('pricing_plans')->insertGetId(array_merge([
            'name' => 'Business',
            'product_type' => 'pos',
            'is_trial' => false,
            'invoice_limit' => -1,
            'user_limit' => null,
            'branch_limit' => -1,
            'restaurant_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ], $planAttrs));

        DB::table('subscriptions')->insert([
            'company_id' => $companyId,
            'pricing_plan_id' => $planId,
            'active' => true,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'override_type' => 'none',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $planId;
    }

    private function makeBranch(int $companyId, string $name, bool $head = false): int
    {
        return (int) DB::table('branches')->insertGetId([
            'company_id' => $companyId,
            'name' => $name,
            'is_head_office' => $head,
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function makeUser(int $companyId, array $attrs = []): User
    {
        static $seq = 0;
        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'POS Owner',
            'email' => 'u' . $companyId . '-' . (++$seq) . '@taxnest.test',
            'password' => bcrypt('Secret@12345'),
            'company_id' => $companyId,
            'role' => 'company_admin',
            'pos_role' => 'pos_admin',
            'pos_billing_scope' => 'both',
            'is_active' => true,
            'language' => 'en',
            'pra_reporting_enabled' => null,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));

        return User::find($id);
    }

    /** A completed PRA bill of $subtotal (+10% tax) on $branchId (null = legacy row). */
    private function makeBill(int $companyId, string $number, float $subtotal, ?int $branchId): int
    {
        $tax = round($subtotal * 0.1, 2);
        $id = (int) DB::table('pos_transactions')->insertGetId([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'invoice_number' => $number,
            'transaction_type' => 'sale',
            'business_date' => PosBusinessDay::current($companyId),
            'status' => 'completed',
            'invoice_mode' => 'pra',
            'pra_status' => 'submitted',
            'pra_invoice_number' => 'PRA-' . $number,
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'tax_rate' => 10,
            'tax_amount' => $tax,
            'total_amount' => $subtotal + $tax,
            'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('pos_transaction_items')->insert([
            'transaction_id' => $id,
            'item_type' => 'product',
            'item_name' => 'Item ' . $number,
            'quantity' => 1,
            'unit_price' => $subtotal,
            'subtotal' => $subtotal,
            'is_tax_exempt' => false,
            'tax_rate' => 10,
            'tax_amount' => $tax,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * The canonical two-branch shop:
     *   Main Shop  P-MAIN  1000 + 100 tax = 1100
     *   Gulberg    P-CITY   500 +  50 tax =  550
     *   legacy     P-OLD    200 +  20 tax =  220  (rung up before branches existed)
     *
     * @return array{0:int,1:int,2:int} [companyId, mainBranchId, cityBranchId]
     */
    private function seedTwoBranchShop(array $companyAttrs = [], array $planAttrs = []): array
    {
        $companyId = $this->makeCompany($companyAttrs);
        $this->subscribe($companyId, $planAttrs);
        $mainId = $this->makeBranch($companyId, 'Main Shop', true);
        $cityId = $this->makeBranch($companyId, 'Gulberg');

        $this->makeBill($companyId, 'P-MAIN', 1000, $mainId);
        $this->makeBill($companyId, 'P-CITY', 500, $cityId);
        $this->makeBill($companyId, 'P-OLD', 200, null);

        return [$companyId, $mainId, $cityId];
    }

    // ── surface helpers (reads) ──────────────────────────────────────────────

    /**
     * Look at the shop's books as $user, standing on $branch
     * (a branch id, or BranchContextService::ALL for the company-wide view).
     */
    private function standOn(int $companyId, User $user, $branch): void
    {
        Auth::guard('pos')->setUser($user);
        app()->instance('currentCompanyId', $companyId);
        session([BranchContextService::SESSION_KEY => $branch]);
    }

    public function test_branch_manager_team_view_excludes_other_branch_and_owner_accounts(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);
        $manager = $this->makeUser($companyId, [
            'name' => 'Main manager', 'role' => 'employee', 'pos_role' => 'pos_manager',
            'default_branch_id' => $mainId,
        ]);
        $this->makeUser($companyId, [
            'name' => 'City cashier', 'role' => 'employee', 'pos_role' => 'pos_cashier',
            'default_branch_id' => $cityId,
        ]);
        $this->makeUser($companyId, [
            'name' => 'Main cashier', 'role' => 'employee', 'pos_role' => 'pos_cashier',
            'default_branch_id' => $mainId,
        ]);

        $this->standOn($companyId, $manager, $mainId);
        app()->forgetInstance(BranchContextService::class);
        $view = (new PosController())->posTeam(Request::create('/pos/team', 'GET'));
        $names = $view->getData()['team']->pluck('name')->all();
        $this->assertContains('Main cashier', $names);
        $this->assertNotContains('City cashier', $names);
        $this->assertNotContains('POS Owner', $names);
        $this->assertSame([], $view->getData()['teamPasswords']);

        $this->standOn($companyId, $owner, BranchContextService::ALL);
        app()->forgetInstance(BranchContextService::class);
        $ownerNames = (new PosController())->posTeam(Request::create('/pos/team', 'GET'))
            ->getData()['team']->pluck('name')->all();
        $this->assertContains('City cashier', $ownerNames);
        $this->assertContains('Main cashier', $ownerNames);
    }

    /** Invoice numbers on the Transactions page, sorted. */
    private function transactionNumbers(): array
    {
        $data = (new PosController())->transactions(Request::create('/pos/transactions', 'GET'))->getData();

        return collect($data['transactions']->items())->pluck('invoice_number')->sort()->values()->all();
    }

    /** Today's row of the Sales Reports daily table (null when the branch had no sales). */
    private function reportsToday(int $companyId)
    {
        $data = (new PosController())->reports(Request::create('/pos/reports', 'GET'))->getData();

        return $data['dailySales']->firstWhere('date', PosBusinessDay::current($companyId));
    }

    /** Tax Reports screen data (summary + paginated rows). */
    private function taxReportData(): array
    {
        return (new PosController())->taxReports(Request::create('/pos/tax-reports', 'GET'))->getData();
    }

    /** Day Close preview stats for the open business day. */
    private function dayCloseStats(int $companyId)
    {
        $request = Request::create('/pos/day-close', 'GET', ['date' => PosBusinessDay::current($companyId)]);

        return (new PosController())->dayCloseReport($request)->getData()['stats'];
    }

    // ── surface helpers (the two isolated portals) ───────────────────────────

    /** A day-close-washed (archived) bill on $branchId — what the Archive portal shows. */
    private function makeArchivedBill(int $companyId, string $number, float $subtotal, ?int $branchId): int
    {
        $id = $this->makeBill($companyId, $number, $subtotal, $branchId);
        DB::table('pos_transactions')->where('id', $id)->update([
            'is_archived' => true,
            'archived_at' => now(),
        ]);

        return $id;
    }

    /**
     * A completed LOCAL (never-reported) bill on $branchId — the "local" triple
     * (completed + local + local). This is both what the Local Bills portal
     * shows and the kind of bill the day-close wash sweeps; keep ONE helper for
     * the two, or the file stops parsing ("Cannot redeclare …").
     */
    private function makeLocalBill(int $companyId, string $number, float $subtotal, ?int $branchId): int
    {
        $id = $this->makeBill($companyId, $number, $subtotal, $branchId);
        DB::table('pos_transactions')->where('id', $id)->update([
            'invoice_mode' => 'local',
            'pra_status' => 'local',
            'pra_invoice_number' => null,
        ]);

        return $id;
    }

    /**
     * The canonical two-branch shop PLUS the money the two portals show:
     * an archived and a local bill on each branch, and one of each from
     * before branches existed.
     *
     * @return array{0:int,1:int,2:int} [companyId, mainBranchId, cityBranchId]
     */
    private function seedTwoBranchPortalShop(): array
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();

        $this->makeArchivedBill($companyId, 'A-MAIN', 1000, $mainId);
        $this->makeArchivedBill($companyId, 'A-CITY', 500, $cityId);
        $this->makeArchivedBill($companyId, 'A-OLD', 200, null);

        $this->makeLocalBill($companyId, 'L-MAIN', 1000, $mainId);
        $this->makeLocalBill($companyId, 'L-CITY', 500, $cityId);
        $this->makeLocalBill($companyId, 'L-OLD', 200, null);

        return [$companyId, $mainId, $cityId];
    }

    /** Archive portal screen: paginated invoice numbers (sorted) + its headline stats. */
    private function archiveScreen(): array
    {
        $data = (new PosArchiveController())->index(Request::create('/pos/archive', 'GET'))->getData();

        return [
            'numbers' => collect($data['bills']->items())->pluck('invoice_number')->sort()->values()->all(),
            'stats' => $data['stats'],
        ];
    }

    /** Local Bills portal screen: paginated invoice numbers (sorted) + its headline stats. */
    private function localScreen(): array
    {
        $data = (new PosLocalBillsController())->index(Request::create('/pos/local-bills', 'GET'))->getData();

        return [
            'numbers' => collect($data['bills']->items())->pluck('invoice_number')->sort()->values()->all(),
            'stats' => $data['stats'],
        ];
    }

    /**
     * Drain a streamed CSV export into ['numbers' => [...], 'total' => float]
     * — the same two things the screen states, so the two can be compared.
     */
    private function csvRows(StreamedResponse $response): array
    {
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        array_shift($rows); // header

        return [
            'numbers' => collect($rows)->pluck(0)->sort()->values()->all(),
            'total' => (float) collect($rows)->sum(fn ($r) => (float) $r[8]), // 'Total' column
        ];
    }

    // ── surface helpers (writes) ─────────────────────────────────────────────

    private function storePayload(array $overrides = []): array
    {
        return array_merge([
            'items' => [[
                'type' => 'product',
                'name' => 'Chai',
                'quantity' => 1,
                'unit_price' => 100,
                'is_tax_exempt' => false,
                '_manual' => 1, // ad-hoc line — no product master involved
            ]],
            'payment_method' => 'cash',
            'discount_type' => 'amount',
            'discount_value' => 0,
        ], $overrides);
    }

    /** Ring up a sale over real HTTP while standing on $branchId; returns the new bill's branch_id. */
    private function sellFromBranch(User $user, int $branchId, array $payloadOverrides = []): ?int
    {
        $response = $this->actingAs($user, 'pos')
            ->withSession([BranchContextService::SESSION_KEY => $branchId])
            ->postJson('/pos/invoice/store', $this->storePayload($payloadOverrides));
        $response->assertStatus(200)->assertJson(['success' => true]);
        $branch = DB::table('pos_transactions')->where('id', $response->json('transaction_id'))->value('branch_id');

        return $branch === null ? null : (int) $branch;
    }

    /** Close the open business day over real HTTP while standing on $branch. */
    private function closeDayFrom(User $user, $branch, array $payload = [])
    {
        return $this->actingAs($user, 'pos')
            ->withSession([BranchContextService::SESSION_KEY => $branch])
            ->post('/pos/day-close', $payload);
    }

    /** The saved Z-report row for a branch (null branch = the company-wide row). */
    private function savedReport(int $companyId, ?int $branchId)
    {
        return $this->reportOn($companyId, $branchId, PosBusinessDay::current($companyId));
    }

    /** The saved Z-report row for a branch on a given date. */
    private function reportOn(int $companyId, ?int $branchId, string $date)
    {
        return DB::table('pos_day_close_reports')
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId ?: 0)
            ->whereDate('report_date', $date)
            ->first();
    }

    /** Restaurant-featured company (RestaurantOnly middleware + plan module). */
    private function makeRestaurantOrder(int $companyId): int
    {
        $orderId = (int) DB::table('restaurant_orders')->insertGetId([
            'company_id' => $companyId,
            'order_number' => 'ORD-001',
            'order_type' => 'takeaway',
            'status' => 'pending',
            'subtotal' => 100,
            'discount_type' => 'amount',
            'discount_value' => 0,
            'discount_amount' => 0,
            'total_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('restaurant_order_items')->insert([
            'order_id' => $orderId,
            'item_type' => 'product',
            'item_id' => 9001, // no recipe rows → stock validation is a no-op
            'item_name' => 'Karahi',
            'quantity' => 1,
            'unit_price' => 100,
            'subtotal' => 100,
            'is_tax_exempt' => false,
            'item_discount_type' => 'percentage',
            'item_discount_value' => 0,
            'item_discount_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $orderId;
    }

    // ════════════════════════════════════════════════════════════════════════
    // 1. READS — branch A's bill is invisible from branch B
    // ════════════════════════════════════════════════════════════════════════

    public function test_transactions_list_hides_the_other_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, $mainId);
        $this->assertSame(['P-MAIN', 'P-OLD'], $this->transactionNumbers(),
            "Gulberg's bill must never appear in Main Shop's Transactions list");

        $this->standOn($companyId, $owner, $cityId);
        $this->assertSame(['P-CITY', 'P-OLD'], $this->transactionNumbers(),
            "Main Shop's bill must never appear in Gulberg's Transactions list");
    }

    public function test_sales_reports_figures_exclude_the_other_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, $mainId);
        $today = $this->reportsToday($companyId);
        $this->assertNotNull($today);
        $this->assertSame(2, (int) $today->count, 'Main Shop bill + legacy bill');
        $this->assertSame(1320.0, (float) $today->revenue, '1100 + 220 legacy — never Gulberg 550');

        $this->standOn($companyId, $owner, $cityId);
        $today = $this->reportsToday($companyId);
        $this->assertSame(2, (int) $today->count);
        $this->assertSame(770.0, (float) $today->revenue, '550 + 220 legacy — never Main Shop 1100');
    }

    public function test_tax_report_figures_exclude_the_other_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        // Tax figures are the most expensive to get wrong — they are filed.
        $this->standOn($companyId, $owner, $mainId);
        $data = $this->taxReportData();
        $this->assertSame(['P-MAIN', 'P-OLD'],
            collect($data['transactions']->items())->pluck('invoice_number')->sort()->values()->all());
        $this->assertSame(2, (int) $data['summary']->total_invoices);
        $this->assertSame(1320.0, (float) $data['summary']->total_sales);
        $this->assertSame(120.0, (float) $data['summary']->total_tax, 'Gulberg tax must never be filed under Main Shop');

        $this->standOn($companyId, $owner, $cityId);
        $data = $this->taxReportData();
        $this->assertSame(['P-CITY', 'P-OLD'],
            collect($data['transactions']->items())->pluck('invoice_number')->sort()->values()->all());
        $this->assertSame(770.0, (float) $data['summary']->total_sales);
        $this->assertSame(70.0, (float) $data['summary']->total_tax);
    }

    public function test_day_close_preview_excludes_the_other_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        // The drawer is counted per branch — a foreign bill here means the
        // cashier is short (or over) by exactly the other shop's takings.
        $this->standOn($companyId, $owner, $mainId);
        $stats = $this->dayCloseStats($companyId);
        $this->assertSame(2, (int) $stats->total_invoices);
        $this->assertSame(1320.0, (float) $stats->total_amount);
        $this->assertSame(1320.0, (float) $stats->cash_amount, 'expected drawer cash is per branch');

        $this->standOn($companyId, $owner, $cityId);
        $stats = $this->dayCloseStats($companyId);
        $this->assertSame(2, (int) $stats->total_invoices);
        $this->assertSame(770.0, (float) $stats->total_amount);
        $this->assertSame(770.0, (float) $stats->cash_amount);
    }

    // ════════════════════════════════════════════════════════════════════════
    // 1b. DAY CLOSE — what the branch previewed is what the branch freezes
    // ════════════════════════════════════════════════════════════════════════

    public function test_saved_day_close_report_matches_the_branch_preview(): void
    {
        // THE bug (Task 1360): Gulberg's cashier previewed Rs 770 and the
        // saved Z-report froze Rs 1,870 — both branches plus legacy history.
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, $cityId);
        $preview = $this->dayCloseStats($companyId);

        $this->closeDayFrom($owner, $cityId)->assertSessionHas('success');

        $saved = $this->savedReport($companyId, $cityId);
        $this->assertNotNull($saved, "Gulberg's close must save a report stamped with Gulberg");
        $this->assertSame((float) $preview->total_amount, (float) $saved->total_amount,
            'the frozen total must be the previewed total, never the company-wide one');
        $this->assertSame(770.0, (float) $saved->total_amount);
        $this->assertSame(770.0, (float) $saved->cash_amount, 'the drawer is reconciled against this branch only');
        $this->assertSame(2, (int) $saved->total_invoices, 'Gulberg bill + legacy bill');
        $this->assertNull($this->savedReport($companyId, null),
            'a branch close must not also mint a company-wide report');
    }

    public function test_closing_one_branch_leaves_the_other_branch_open(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        $this->closeDayFrom($owner, $cityId)->assertSessionHas('success');

        // Main Shop's day is untouched: no report, page still shows its figures.
        $this->assertNull($this->savedReport($companyId, $mainId));
        $this->standOn($companyId, $owner, $mainId);
        $data = (new PosController())->dayCloseReport(
            Request::create('/pos/day-close', 'GET', ['date' => PosBusinessDay::current($companyId)])
        )->getData();
        $this->assertNull($data['existingReport'], "Gulberg's close must not close Main Shop's day");
        $this->assertSame(1320.0, (float) $data['stats']->total_amount);

        // ...and Main Shop can still close its own day afterwards.
        $this->closeDayFrom($owner, $mainId)->assertSessionHas('success');
        $this->assertSame(1320.0, (float) $this->savedReport($companyId, $mainId)->total_amount);
    }

    public function test_day_close_wash_only_touches_its_own_branchs_local_bills(): void
    {
        // Standing policy = archive local bills at close. One branch's close
        // must not sweep the other branch's still-open local bills away.
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);
        $mainLocal = $this->makeLocalBill($companyId, 'L-MAIN', 300, $mainId);
        $cityLocal = $this->makeLocalBill($companyId, 'L-CITY', 400, $cityId);

        $this->closeDayFrom($owner, $cityId)->assertSessionHas('success');

        $this->assertTrue((bool) DB::table('pos_transactions')->where('id', $cityLocal)->value('is_archived'),
            "Gulberg's own local bill is washed by Gulberg's close");
        $this->assertFalse((bool) DB::table('pos_transactions')->where('id', $mainLocal)->value('is_archived'),
            "Main Shop's local bill must survive Gulberg's close — it is still a live, uncounted bill");
    }

    public function test_report_number_and_opening_cash_are_per_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        // Each branch counts its own drawer float at day start.
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $mainId])
            ->post('/pos/day-opening', ['opening_cash' => 5000])->assertSessionHas('success');
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $cityId])
            ->post('/pos/day-opening', ['opening_cash' => 2000])->assertSessionHas('success');

        $this->closeDayFrom($owner, $cityId)->assertSessionHas('success');
        $this->closeDayFrom($owner, $mainId)->assertSessionHas('success');

        $city = $this->savedReport($companyId, $cityId);
        $main = $this->savedReport($companyId, $mainId);

        $this->assertSame(2000.0, (float) $city->opening_float, "Gulberg's Z-report opens with Gulberg's float");
        $this->assertSame(5000.0, (float) $main->opening_float);

        // Each branch keeps its OWN Z sequence — Main Shop's first close is #1
        // even though Gulberg closed first.
        $this->assertSame('ZRPT-POS-B' . $cityId . '-00001', $city->report_number);
        $this->assertSame('ZRPT-POS-B' . $mainId . '-00001', $main->report_number);
    }

    public function test_all_branches_view_cannot_close_the_day(): void
    {
        // Half-branch-aware is the dangerous state: a company-wide close from
        // the reporting view would belong to no branch while every branch's
        // own page still said "not closed".
        [$companyId, , ] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        $this->closeDayFrom($owner, BranchContextService::ALL)->assertSessionHas('error');

        $this->assertSame(0, DB::table('pos_day_close_reports')->where('company_id', $companyId)->count(),
            'no report may be saved from the company-wide view');

        // Opening cash has no single drawer there either.
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => BranchContextService::ALL])
            ->post('/pos/day-opening', ['opening_cash' => 1000])->assertSessionHas('error');
        $this->assertSame(0, DB::table('pos_day_openings')->where('company_id', $companyId)->count());
    }

    public function test_a_branch_less_shop_still_closes_company_wide(): void
    {
        // Regression guard: the per-branch rule must be invisible to the
        // (majority) single-branch shops — one report, old number format.
        $companyId = $this->makeCompany();
        $this->subscribe($companyId);
        $this->makeBill($companyId, 'P-1', 1000, null);
        $owner = $this->makeUser($companyId);

        $this->actingAs($owner, 'pos')->post('/pos/day-close')->assertSessionHas('success');

        $report = $this->savedReport($companyId, null);
        $this->assertNotNull($report);
        $this->assertSame('ZRPT-POS-00001', $report->report_number, 'branch-less shops keep the original numbering');
        $this->assertSame(1100.0, (float) $report->total_amount);
    }

    public function test_auto_close_closes_each_branch_separately(): void
    {
        // The 6 AM sweep follows the same rule — one Z-report per branch, each
        // with its own figures, instead of a single company-wide report.
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop(['pos_auto_dayclose_24h' => true]);
        $this->makeUser($companyId); // the sweep records the company admin as closer
        $yesterday = Carbon::parse(PosBusinessDay::current($companyId))->subDay()->toDateString();
        DB::table('pos_transactions')->where('company_id', $companyId)
            ->update(['business_date' => $yesterday, 'created_at' => Carbon::parse($yesterday)->setTime(13, 0)]);

        $this->artisan('pos:auto-dayclose')->assertExitCode(0);

        $main = $this->reportOn($companyId, $mainId, $yesterday);
        $city = $this->reportOn($companyId, $cityId, $yesterday);
        $this->assertNotNull($main, 'Main Shop gets its own auto-close report');
        $this->assertNotNull($city, 'Gulberg gets its own auto-close report');
        $this->assertSame(1320.0, (float) $main->total_amount);
        $this->assertSame(770.0, (float) $city->total_amount);
        $this->assertNull($this->reportOn($companyId, null, $yesterday),
            'the sweep must not also write a company-wide report for a branched shop');
    }

    // ════════════════════════════════════════════════════════════════════════
    // 2. ALL-BRANCHES — the owner sees both branches AND legacy rows
    // ════════════════════════════════════════════════════════════════════════

    public function test_owner_all_branches_view_shows_both_branches_and_legacy_rows(): void
    {
        [$companyId, , ] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, BranchContextService::ALL);

        $this->assertSame(['P-CITY', 'P-MAIN', 'P-OLD'], $this->transactionNumbers(),
            'company-wide view = both branches + pre-branch history');

        $today = $this->reportsToday($companyId);
        $this->assertSame(3, (int) $today->count);
        $this->assertSame(1870.0, (float) $today->revenue, '1100 + 550 + 220');

        $tax = $this->taxReportData();
        $this->assertSame(3, (int) $tax['summary']->total_invoices);
        $this->assertSame(1870.0, (float) $tax['summary']->total_sales);
        $this->assertSame(170.0, (float) $tax['summary']->total_tax, '100 + 50 + 20');

        $stats = $this->dayCloseStats($companyId);
        $this->assertSame(3, (int) $stats->total_invoices);
        $this->assertSame(1870.0, (float) $stats->total_amount);
    }

    public function test_a_shop_that_never_made_branches_still_sees_everything(): void
    {
        // The upgrade path: multi-branch code now runs for EVERY shop. A
        // single-branch (branch-less) company must keep seeing all its money.
        $companyId = $this->makeCompany();
        $this->subscribe($companyId);
        $this->makeBill($companyId, 'P-1', 1000, null);
        $this->makeBill($companyId, 'P-2', 500, null);

        Auth::guard('pos')->setUser($this->makeUser($companyId));
        app()->instance('currentCompanyId', $companyId);

        $this->assertSame(['P-1', 'P-2'], $this->transactionNumbers());
        $this->assertSame(1650.0, (float) $this->reportsToday($companyId)->revenue);
    }

    // ════════════════════════════════════════════════════════════════════════
    // 3. WRITES — every bill-creating route stamps a branch
    // ════════════════════════════════════════════════════════════════════════

    public function test_normal_sale_books_on_the_branch_it_was_rung_up_on(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        $this->assertSame($cityId, $this->sellFromBranch($owner, $cityId),
            'a sale rung up in Gulberg must book to Gulberg');
    }

    public function test_sale_in_the_company_wide_view_still_books_on_a_real_branch(): void
    {
        [$companyId, $mainId, ] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        // "All branches" is a REPORTING view. A bill rung up while it is
        // selected must not become branch-less (invisible to every branch).
        $response = $this->actingAs($owner, 'pos')
            ->withSession([BranchContextService::SESSION_KEY => BranchContextService::ALL])
            ->postJson('/pos/invoice/store', $this->storePayload());
        $response->assertStatus(200);
        $this->assertSame($mainId, (int) DB::table('pos_transactions')
            ->where('id', $response->json('transaction_id'))->value('branch_id'),
            'company-wide view falls back to head office, never NULL');
    }

    public function test_restaurant_pay_order_books_on_the_active_branch(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchShop([
            'feature_flags' => json_encode(['tables' => true, 'kot' => true, 'kitchen' => true]),
        ]);
        $user = $this->makeUser($companyId);
        $orderId = $this->makeRestaurantOrder($companyId);

        $response = $this->actingAs($user, 'pos')
            ->withSession([BranchContextService::SESSION_KEY => $cityId])
            ->postJson("/pos/restaurant/orders/{$orderId}/pay", ['payment_method' => 'cash']);
        $response->assertStatus(200)->assertJson(['success' => true]);
        $this->assertSame($cityId, (int) DB::table('pos_transactions')
            ->where('id', $response->json('transaction_id'))->value('branch_id'),
            'dine-in / takeaway bills must not fall out of their branch reports');
    }

    public function test_offline_bill_syncs_onto_its_own_branch_not_the_syncing_one(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        // Rung up offline at Main Shop; the queue drains later while the
        // session is standing in Gulberg. The bill belongs to Main Shop.
        $branch = $this->sellFromBranch($owner, $cityId, [
            'offline_uuid' => 'uuid-offline-main-1',
            'offline_branch_id' => $mainId,
        ]);

        $this->assertSame($mainId, $branch, 'an offline bill must replay onto the branch that sold it');
    }

    public function test_offline_branch_id_from_another_company_is_ignored(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);

        // A branch id belonging to a DIFFERENT shop is not a branch of ours —
        // accepting it would post our money into somebody else's books. Two
        // layers stop it today (Branch's CompanyScope + the explicit
        // company_id filter on the lookup); this locks the OUTCOME, so losing
        // either layer alone stays safe but losing both is caught here.
        $otherCompanyId = $this->makeCompany(['name' => 'Padosi Store']);
        $foreignBranchId = $this->makeBranch($otherCompanyId, 'Padosi Main', true);

        $branch = $this->sellFromBranch($owner, $cityId, [
            'offline_uuid' => 'uuid-offline-foreign-1',
            'offline_branch_id' => $foreignBranchId,
        ]);

        $this->assertSame($cityId, $branch, 'a foreign branch id must fall back to the session branch');
    }

    public function test_fresh_offline_bill_cannot_choose_an_unassigned_own_company_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $cashier = $this->makeUser($companyId, [
            'role' => 'user', 'pos_role' => 'pos_cashier', 'default_branch_id' => $cityId,
        ]);
        $uuid = 'uuid-unassigned-branch';
        $this->actingAs($cashier, 'pos')->withSession([BranchContextService::SESSION_KEY => $cityId])
            ->postJson('/pos/invoice/store', $this->storePayload([
                'offline_uuid' => $uuid, 'offline_branch_id' => $mainId,
            ]))->assertForbidden();
        $this->assertDatabaseMissing('pos_transactions', ['company_id' => $companyId, 'offline_uuid' => $uuid]);
    }

    public function test_foreign_offline_branch_tag_never_reveals_existing_receipt_identity(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchShop();
        $owner = $this->makeUser($companyId);
        $uuid = 'uuid-foreign-replay';
        $this->sellFromBranch($owner, $cityId, ['offline_uuid' => $uuid, 'offline_branch_id' => $cityId]);
        $foreignCompanyId = $this->makeCompany(['name' => 'Synthetic foreign shop']);
        $foreignBranchId = $this->makeBranch($foreignCompanyId, 'Foreign branch', true);
        $this->actingAs($owner, 'pos')->withSession([BranchContextService::SESSION_KEY => $cityId])
            ->postJson('/pos/invoice/store', $this->storePayload([
                'offline_uuid' => $uuid, 'offline_branch_id' => $foreignBranchId,
            ]))->assertForbidden()->assertJsonMissingPath('transaction_id')->assertJsonMissingPath('invoice_number');
        $this->assertSame(1, DB::table('pos_transactions')->where('company_id', $companyId)
            ->where('offline_uuid', $uuid)->count());
    }

    // ════════════════════════════════════════════════════════════════════════
    // 4. CASHIER LOCK + PACKAGE QUOTA
    // ════════════════════════════════════════════════════════════════════════

    public function test_cashier_is_locked_to_their_own_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $cashier = $this->makeUser($companyId, [
            'role' => 'user',
            'pos_role' => 'pos_cashier',
            'default_branch_id' => $cityId,
        ]);

        Auth::guard('pos')->setUser($cashier);
        app()->instance('currentCompanyId', $companyId);
        $svc = app(BranchContextService::class);

        $this->assertSame([$cityId], $svc->accessibleBranches()->pluck('id')->all(), 'one branch only');
        $this->assertFalse($svc->canSwitch(), 'the switcher must not even offer a second branch');
        $this->assertFalse($svc->canAccess($mainId));
        $this->assertFalse($svc->setActiveBranch($mainId), 'switching to Main Shop must be refused');
        $this->assertFalse($svc->setActiveBranch(BranchContextService::ALL), 'the company-wide view is owner-only');
        $this->assertSame($cityId, $svc->getActiveBranchId(), 'the cashier stays on Gulberg');
        $this->assertSame($cityId, $svc->stampBranchId(), 'and their bills stay on Gulberg');
    }

    public function test_branch_switch_endpoint_refuses_a_cashier(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $cashier = $this->makeUser($companyId, [
            'role' => 'user',
            'pos_role' => 'pos_cashier',
            'default_branch_id' => $cityId,
        ]);

        $response = $this->actingAs($cashier, 'pos')->post('/branch/switch', ['branch_id' => $mainId]);

        $response->assertSessionHas('error');
        $this->assertNotSame($mainId, session(BranchContextService::SESSION_KEY),
            'a refused switch must not leave the cashier standing in another branch');
    }

    public function test_hand_edited_session_cannot_move_a_cashier_to_another_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $cashier = $this->makeUser($companyId, [
            'role' => 'user',
            'pos_role' => 'pos_cashier',
            'default_branch_id' => $cityId,
        ]);

        // Session tampered with Main Shop's id: the context service must throw
        // it away and the cashier's reports must stay on their own branch.
        $this->standOn($companyId, $cashier, $mainId);

        $this->assertSame($cityId, app(BranchContextService::class)->getActiveBranchId());
        $this->assertSame(['P-CITY', 'P-OLD'], $this->transactionNumbers());
    }

    public function test_branch_beyond_the_package_limit_is_refused(): void
    {
        // Package allows 2 branches; the shop already has Main Shop + Gulberg.
        [$companyId, , ] = $this->seedTwoBranchShop([], ['branch_limit' => 2]);
        $owner = $this->makeUser($companyId);

        $this->assertFalse(PlanLimitService::canAddBranch($companyId)['allowed']);

        $response = $this->actingAs($owner, 'pos')->post('/pos/branches', ['name' => 'Johar Town']);
        $response->assertSessionHas('error');
        $this->assertSame(2, DB::table('branches')->where('company_id', $companyId)->count(),
            'a third branch must not be created beyond the package limit');
    }

    public function test_branch_within_the_package_limit_is_created(): void
    {
        [$companyId, , ] = $this->seedTwoBranchShop([], ['branch_limit' => 3]);
        $owner = $this->makeUser($companyId);

        $response = $this->actingAs($owner, 'pos')->post('/pos/branches', ['name' => 'Johar Town']);

        $response->assertSessionHas('success');
        $this->assertSame(3, DB::table('branches')->where('company_id', $companyId)->count());
        $this->assertTrue((bool) DB::table('branches')
            ->where('company_id', $companyId)->where('name', 'Johar Town')->value('is_active'));
    }

    // ════════════════════════════════════════════════════════════════════════
    // 5. THE TWO ISOLATED PORTALS (Task 1361)
    //
    // Archive (day-close-washed bills) and Local Bills (never-reported bills)
    // live outside the main POS reports — they are the other two places where
    // real bills and real amounts are listed, and both can be exported. The
    // export must always agree with the screen; a CSV that carries rows the
    // page refuses to show is the same leak, one click further away.
    // ════════════════════════════════════════════════════════════════════════

    public function test_archive_portal_hides_the_other_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchPortalShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, $mainId);
        $screen = $this->archiveScreen();
        $this->assertSame(['A-MAIN', 'A-OLD'], $screen['numbers'],
            "Gulberg's archived bill must never appear in Main Shop's archive");
        $this->assertSame(2, (int) $screen['stats']['total']);
        $this->assertSame(1320.0, (float) $screen['stats']['sum'], '1100 + 220 legacy — never Gulberg 550');

        $this->standOn($companyId, $owner, $cityId);
        $screen = $this->archiveScreen();
        $this->assertSame(['A-CITY', 'A-OLD'], $screen['numbers']);
        $this->assertSame(770.0, (float) $screen['stats']['sum'], '550 + 220 legacy — never Main Shop 1100');
    }

    public function test_archive_filtered_export_includes_every_page_within_viewer_scope(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchPortalShop();
        $viewer = $this->makeUser($companyId, [
            'role' => 'employee', 'pos_role' => 'archive_viewer', 'default_branch_id' => $cityId,
        ]);
        $cashier = $this->makeUser($companyId, ['role' => 'employee', 'pos_role' => 'pos_cashier']);
        $day = PosBusinessDay::current($companyId);
        $report = DB::table('pos_day_close_reports')->insertGetId([
            'company_id' => $companyId, 'branch_id' => $cityId,
            'report_date' => $day, 'report_number' => 'CITY-A',
        ]);
        $match = [
            'customer_name' => 'Buyer 0', 'created_by' => $cashier->id,
            'archived_by_report_id' => $report, 'business_date' => $day,
        ];
        $expected = [];
        foreach (range(1, 51) as $i) {
            $number = sprintf('MATCH-%02d', $i);
            $expected[] = $number;
            $id = $this->makeArchivedBill($companyId, $number, 10, $cityId);
            DB::table('pos_transactions')->where('id', $id)->update($match);
        }
        // Each distractor fails exactly one predicate, including the branch lock.
        foreach ([
            'A-MAIN' => [],
            'A-CITY' => ['customer_name' => 'Other'],
            'A-OLD' => ['created_by' => null],
            'NO-REPORT' => ['archived_by_report_id' => null],
            'EARLY' => ['business_date' => '2001-01-01'],
            'LATE' => ['business_date' => '2099-01-01'],
        ] as $number => $override) {
            if (!str_starts_with($number, 'A-')) {
                $this->makeArchivedBill($companyId, $number, 10, $cityId);
            }
            DB::table('pos_transactions')->where('company_id', $companyId)
                ->where('invoice_number', $number)->update($override + $match);
        }

        $filters = [
            'q' => '0', 'cashier' => $cashier->id, 'report' => $report,
            'from' => $day, 'to' => $day, 'page' => 2,
        ];
        $this->actingAs($viewer, 'pos')->withSession([BranchContextService::SESSION_KEY => $mainId]);
        $screen = $this->get(route('pos.archive.index', $filters))->assertOk();
        $this->assertSame(51, $screen->viewData('bills')->total());
        $this->assertCount(1, $screen->viewData('bills')->items());
        $this->assertSame(561.0, (float) $screen->viewData('stats')['sum']);
        $export = route('pos.archive.export', $filters);
        $header = route('pos.archive.export');
        $screen->assertSee('href="'.e($export).'"', false)->assertSee('href="'.e($header).'"', false);
        $csv = $this->csvRows($this->get($export)->assertOk()->baseResponse);
        $this->assertSame($expected, $csv['numbers']);
        $this->assertSame(561.0, $csv['total']);

        $all = $this->csvRows($this->get($header)->assertOk()->baseResponse);
        $this->assertCount(56, $all['numbers']);
        $this->assertContains('A-OLD', $all['numbers']);
        $this->assertNotContains('A-MAIN', $all['numbers']);

        $this->actingAs($cashier, 'pos');
        // PosAuth aborts with 404. The POS exception renderer redirects HTML clients.
        foreach ([$export, $header] as $url) {
            $this->getJson($url)->assertNotFound()
                ->assertExactJson(['error' => 'Resource not found.']);
            $this->get($url)->assertRedirect('/pos/dashboard')
                ->assertSessionHas('error', 'Page not found or has been deleted.');
        }
    }

    public function test_archive_csv_export_carries_exactly_what_the_screen_shows(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchPortalShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, $cityId);
        $csv = $this->csvRows((new PosArchiveController())->exportCsv(Request::create('/pos/archive/export', 'GET')));

        $this->assertSame(['A-CITY', 'A-OLD'], $csv['numbers'],
            'the export must not hand over rows the archive page refuses to show');
        $this->assertSame(770.0, $csv['total'], 'exported money = the branch\'s own money');
    }

    public function test_archive_bill_page_refuses_another_branch_bill(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchPortalShop();
        $owner = $this->makeUser($companyId);
        $mainBillId = DB::table('pos_transactions')->where('invoice_number', 'A-MAIN')->value('id');

        // Hiding a row from the list is worthless if its id still opens.
        $this->standOn($companyId, $owner, $cityId);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        (new PosArchiveController())->show($mainBillId);
    }

    public function test_local_bills_portal_hides_the_other_branch(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchPortalShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, $mainId);
        $screen = $this->localScreen();
        $this->assertSame(['L-MAIN', 'L-OLD'], $screen['numbers'],
            "Gulberg's local bill must never appear in Main Shop's local portal");
        $this->assertSame(1320.0, (float) $screen['stats']['sum']);
        $this->assertSame(2, (int) $screen['stats']['today'], "today's counter is per branch too");
        $this->assertSame(1320.0, (float) $screen['stats']['today_sum']);

        $this->standOn($companyId, $owner, $cityId);
        $screen = $this->localScreen();
        $this->assertSame(['L-CITY', 'L-OLD'], $screen['numbers']);
        $this->assertSame(770.0, (float) $screen['stats']['sum']);
        $this->assertSame(770.0, (float) $screen['stats']['today_sum']);
    }

    public function test_local_bills_filtered_download_matches_branch_viewer_screen(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchPortalShop();
        $viewer = $this->makeUser($companyId, [
            'role' => 'employee', 'pos_role' => 'local_viewer', 'default_branch_id' => $cityId,
        ]);
        $cashier = $this->makeUser($companyId, ['role' => 'employee', 'pos_role' => 'pos_cashier']);
        $this->makeLocalBill($companyId, 'L-0', 100, $cityId);
        DB::table('pos_transactions')->whereIn('invoice_number', ['L-CITY', 'L-MAIN', 'L-0'])
            ->update(['created_by' => $cashier->id]);
        DB::table('pos_transactions')->whereIn('invoice_number', ['L-CITY', 'L-MAIN', 'L-OLD'])
            ->update(['customer_name' => 'Exact']);
        $this->actingAs($viewer, 'pos')->withSession([BranchContextService::SESSION_KEY => $mainId]);
        $day = PosBusinessDay::current($companyId);
        foreach ([
            [['q' => 'Exact'], ['L-CITY', 'L-OLD'], 770.0],
            [['cashier' => $cashier->id], ['L-0', 'L-CITY'], 660.0],
            [['q' => '0'], ['L-0'], 110.0],
            [['from' => '2099-12-31'], [], 0.0],
            [['q' => 'Exact', 'cashier' => $cashier->id, 'from' => $day, 'to' => $day], ['L-CITY'], 550.0],
        ] as [$filters, $expected, $sum]) {
            $page = $this->get(route('pos.local.index', $filters))->assertOk();
            $export = route('pos.local.export', $filters);
            $page->assertSee('href="'.e($export).'"', false);
            $list = $page->viewData('bills')->pluck('invoice_number')->sort()->values()->all();
            $csv = $this->csvRows($this->get($export)->assertOk()->baseResponse);
            $this->assertSame($expected, $list);
            $this->assertSame($expected, $csv['numbers']);
            $this->assertSame($sum, $csv['total']);
            $this->assertSame($sum, (float) $page->viewData('stats')['sum']);
            $this->assertSame(880.0, (float) $page->viewData('stats')['today_sum']);
        }
    }

    public function test_local_bills_csv_export_carries_exactly_what_the_screen_shows(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchPortalShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, $cityId);
        $csv = $this->csvRows((new PosLocalBillsController())->exportCsv(Request::create('/pos/local-bills/export', 'GET')));

        $this->assertSame(['L-CITY', 'L-OLD'], $csv['numbers']);
        $this->assertSame(770.0, $csv['total']);
    }

    public function test_local_bill_page_refuses_another_branch_bill(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchPortalShop();
        $owner = $this->makeUser($companyId);
        $mainBillId = DB::table('pos_transactions')->where('invoice_number', 'L-MAIN')->value('id');

        $this->standOn($companyId, $owner, $cityId);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        (new PosLocalBillsController())->show($mainBillId);
    }

    public function test_owner_all_branches_view_shows_every_branch_in_both_portals(): void
    {
        [$companyId, , ] = $this->seedTwoBranchPortalShop();
        $owner = $this->makeUser($companyId);

        $this->standOn($companyId, $owner, BranchContextService::ALL);

        $archive = $this->archiveScreen();
        $this->assertSame(['A-CITY', 'A-MAIN', 'A-OLD'], $archive['numbers']);
        $this->assertSame(1870.0, (float) $archive['stats']['sum'], '1100 + 550 + 220');

        $local = $this->localScreen();
        $this->assertSame(['L-CITY', 'L-MAIN', 'L-OLD'], $local['numbers']);
        $this->assertSame(1870.0, (float) $local['stats']['sum']);

        $csv = $this->csvRows((new PosArchiveController())->exportCsv(Request::create('/pos/archive/export', 'GET')));
        $this->assertSame(['A-CITY', 'A-MAIN', 'A-OLD'], $csv['numbers']);
        $this->assertSame(1870.0, $csv['total']);
    }

    public function test_company_wide_portal_login_still_sees_every_branch(): void
    {
        // The super-admin provisions these portal logins WITHOUT a branch, and
        // they can open nothing else — pinning such an account to head office
        // would look like the shop's archived / local history had vanished.
        [$companyId, , ] = $this->seedTwoBranchPortalShop();

        $archiveViewer = $this->makeUser($companyId, ['role' => 'employee', 'pos_role' => 'archive_viewer']);
        Auth::guard('pos')->setUser($archiveViewer);
        app()->instance('currentCompanyId', $companyId);
        session()->forget(BranchContextService::SESSION_KEY);

        $this->assertNull(app(BranchContextService::class)->getActiveBranchId(),
            'a branch-less audit login is company-wide, not silently pinned to head office');
        $this->assertSame(['A-CITY', 'A-MAIN', 'A-OLD'], $this->archiveScreen()['numbers']);

        $localViewer = $this->makeUser($companyId, ['role' => 'employee', 'pos_role' => 'local_viewer']);
        Auth::guard('pos')->setUser($localViewer);
        session()->forget(BranchContextService::SESSION_KEY);

        $this->assertSame(['L-CITY', 'L-MAIN', 'L-OLD'], $this->localScreen()['numbers']);
    }

    public function test_portal_login_assigned_to_a_branch_is_welded_to_it(): void
    {
        // Give a portal login a branch and it becomes that branch's viewer:
        // one branch's money only, and a hand-edited session cannot move it.
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchPortalShop();

        $branchViewer = $this->makeUser($companyId, [
            'role' => 'employee',
            'pos_role' => 'archive_viewer',
            'default_branch_id' => $cityId,
        ]);
        $this->standOn($companyId, $branchViewer, $mainId);

        $svc = app(BranchContextService::class);
        $this->assertSame($cityId, $svc->getActiveBranchId());
        $this->assertFalse($svc->setActiveBranch(BranchContextService::ALL),
            'a branch-locked portal login must not reach the company-wide view');
        $this->assertSame(['A-CITY', 'A-OLD'], $this->archiveScreen()['numbers']);

        $csv = $this->csvRows((new PosArchiveController())->exportCsv(Request::create('/pos/archive/export', 'GET')));
        $this->assertSame(['A-CITY', 'A-OLD'], $csv['numbers']);
    }
    public static function otherPanelTenants(): array
    {
        return ['different tenant' => [false], 'same tenant' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherPanelTenants')]
    public function test_active_pos_panel_retains_branch_with_another_guard_signed_in(bool $sameTenant): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $cashier = $this->makeUser($companyId, [
            'role' => 'user', 'pos_role' => 'pos_cashier', 'default_branch_id' => $cityId,
        ]);
        $otherCompany = $sameTenant ? $companyId : $this->makeCompany(['product_type' => 'fbrpos']);
        $otherBranch = $this->makeBranch($otherCompany, 'Other tenant HQ', true);
        $otherUser = $this->makeUser($otherCompany, ['default_branch_id' => $otherBranch]);
        $this->standOn($companyId, $cashier, $cityId);
        Auth::guard('fbrpos')->setUser($otherUser);

        try {
            $request = Request::create('/pos/dashboard', 'GET');
            app()->instance('request', $request);
            app()->forgetInstance(BranchContextService::class);
            (new \App\Http\Middleware\PosAuth())->handle($request, function () use ($cityId, $mainId) {
                $this->assertSame($cityId, app('currentBranchId'),
                    'another panel session must not remove the POS cashier branch filter');
                $this->assertFalse(app(BranchContextService::class)->canAccess($mainId));
                return response('ok');
            });
        } finally {
            Auth::guard('fbrpos')->logout();
        }
    }

    public function test_manager_auto_selection_cannot_return_a_default_outside_its_pivot(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $manager = $this->makeUser($companyId, [
            'role' => 'employee', 'pos_role' => 'pos_manager', 'default_branch_id' => $mainId,
        ]);
        DB::table('branch_user')->insert([
            'user_id' => $manager->id, 'branch_id' => $cityId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->standOn($companyId, $manager, $mainId);
        session()->forget(BranchContextService::SESSION_KEY);
        app()->forgetInstance(BranchContextService::class);
        $svc = app(BranchContextService::class);

        $this->assertSame([$cityId], $svc->accessibleBranches()->pluck('id')->all());
        $this->assertFalse($svc->canAccess($mainId));
        $this->assertSame($cityId, $svc->getActiveBranchId(),
            'a rejected default must not be returned as the active manager branch');
        $this->assertSame($cityId, $svc->stampBranchId());
    }

    public function test_manager_without_an_accessible_assignment_cannot_become_company_wide(): void
    {
        [$companyId, $mainId] = $this->seedTwoBranchShop();
        $manager = $this->makeUser($companyId, [
            'role' => 'employee', 'pos_role' => 'pos_manager', 'default_branch_id' => null,
        ]);
        $this->standOn($companyId, $manager, $mainId);
        session()->forget(BranchContextService::SESSION_KEY);
        $svc = app(BranchContextService::class);
        $this->assertSame(\App\Services\BranchStockService::DENIED_BRANCH_ID, $svc->getActiveBranchId());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('No accessible branch assigned.');
        $svc->stampBranchId();
    }

    public function test_shared_switch_uses_the_requested_authenticated_panel(): void
    {
        [$companyId, $mainId, $cityId] = $this->seedTwoBranchShop();
        $cashier = $this->makeUser($companyId, [
            'role' => 'user', 'pos_role' => 'pos_cashier', 'default_branch_id' => $cityId,
        ]);
        $otherCompany = $this->makeCompany(['product_type' => 'fbrpos']);
        $otherBranch = $this->makeBranch($otherCompany, 'Other HQ', true);
        $otherOwner = $this->makeUser($otherCompany);
        $this->standOn($companyId, $cashier, $cityId);
        Auth::guard('fbrpos')->setUser($otherOwner);
        try {
            $this->post('/branch/switch', ['panel_guard' => 'pos', 'branch_id' => 'all'])
                ->assertSessionHas('error');
            $this->assertSame($cityId, session(BranchContextService::SESSION_KEY));
            $this->post('/branch/switch', ['panel_guard' => 'pos', 'branch_id' => $mainId])
                ->assertSessionHas('error');
            $this->post('/branch/switch', ['panel_guard' => 'fbrpos', 'branch_id' => $otherBranch])
                ->assertSessionHas('success');
            $this->assertSame($otherBranch, session(BranchContextService::SESSION_KEY));
            $this->assertSame($otherCompany, app('currentCompanyId'));
        } finally {
            Auth::guard('fbrpos')->logout();
        }
    }

    public function test_shared_switch_rejects_an_unauthenticated_panel(): void
    {
        [$companyId, $mainId] = $this->seedTwoBranchShop();
        $this->actingAs($this->makeUser($companyId), 'pos')
            ->post('/branch/switch', ['panel_guard' => 'fbrpos', 'branch_id' => $mainId])
            ->assertForbidden();
    }

    public function test_legacy_single_panel_switch_still_works(): void
    {
        [$companyId, , $cityId] = $this->seedTwoBranchShop();
        $this->actingAs($this->makeUser($companyId), 'pos')
            ->post('/branch/switch', ['branch_id' => $cityId])
            ->assertSessionHas('success');
        $this->assertSame($cityId, session(BranchContextService::SESSION_KEY));
    }

}
