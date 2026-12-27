<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Http\Controllers\RestaurantWaiterController;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAITER DELIVERY/TAKEAWAY SERVER-SIDE GATES — Tasks 527 & 534 (12 Aug 2026).
 *
 * The waiter UI hides the Delivery option entirely and hides Takeaway when the
 * admin toggle is OFF, but the SECURITY BOUNDARY is server-side in
 * RestaurantWaiterController::storeOrder:
 *
 *   1. order_type=delivery  → ALWAYS 403 for pos_waiter; admins/managers on
 *      the same tablet are exempt.
 *   2. order_type=takeaway  → 403 for pos_waiter when the company's
 *      pos_waiter_takeaway_enabled toggle is FALSE; allowed when TRUE
 *      (default ON — missing/NULL column fails OPEN); admins/managers exempt.
 *
 * Pattern: APP_ENV=testing + sqlite :memory: + minimal Schema::create,
 * controller invoked directly (same approach as PosDineInTableRequiredTest).
 */
class PosWaiterDeliveryTakeawayGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        // PosFeatureService caches restaurantAllowed per company id in a
        // STATIC — earlier suites' verdicts leak into this one. Reset it.
        $prop = new \ReflectionProperty(\App\Services\PosFeatureService::class, 'restaurantAllowedCache');
        $prop->setAccessible(true);
        $prop->setValue(null, []);

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('product_type')->nullable();
            $table->boolean('is_internal_account')->default(false);
            $table->boolean('restaurant_mode')->default(false);
            $table->text('feature_flags')->nullable();
            $table->text('pos_printer_settings')->nullable();
            $table->boolean('agent_enabled')->default(false);
            $table->timestamp('agent_last_seen')->nullable();
            $table->boolean('pos_waiter_takeaway_enabled')->nullable();
            $table->boolean('pos_kot_full_mode')->default(false);
            $table->string('order_match_style')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('role')->nullable();
            $table->string('pos_role')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('restaurant_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('order_number');
            $table->string('token_no')->nullable();
            $table->unsignedBigInteger('table_id')->nullable();
            $table->string('order_type')->default('dine_in');
            $table->string('status')->default('held');
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('kitchen_notes')->nullable();
            $table->boolean('priority')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('assigned_cashier_id')->nullable();
            $table->string('source')->default('waiter');
            $table->timestamp('kot_sent_at')->nullable();
            $table->integer('kot_print_count')->nullable();
            $table->timestamps();
        });

        Schema::create('restaurant_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('item_type')->default('manual');
            $table->unsignedBigInteger('item_id')->nullable();
            $table->string('item_name');
            $table->decimal('quantity', 8, 2)->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->string('special_notes')->nullable();
            $table->timestamp('kot_printed_at')->nullable();
            $table->integer('kot_batch_no')->nullable();
            $table->timestamps();
        });
    }

    // ── Seed helpers ─────────────────────────────────────────────────────

    /** is_internal_account=true → restaurantAllowed() passes without a plan fixture. */
    private function makeCompany(array $attrs = []): Company
    {
        $company = Company::create(array_merge([
            'name' => 'Gate Co',
            'product_type' => 'pos',
            'is_internal_account' => true,
            'restaurant_mode' => true,
            // tables OFF so no table_id needed anywhere in these tests;
            // kot+kitchen keep restaurantOn() true.
            'feature_flags' => ['tables' => false, 'kot' => true, 'kitchen' => true],
        ], $attrs));
        app()->instance('currentCompanyId', null); // clear any earlier binding
        app()->bind('currentCompanyId', fn () => $company->id);
        return $company;
    }

    private function makeUser(Company $c, string $posRole): User
    {
        $u = User::create([
            'company_id' => $c->id, 'name' => ucfirst($posRole),
            'pos_role' => $posRole, 'is_active' => true,
        ]);
        Auth::guard('pos')->setUser($u);
        return $u;
    }

    private function punch(string $orderType)
    {
        $request = Request::create('/pos/waiter/orders', 'POST', [
            'items' => [['name' => 'Bottle', 'quantity' => 1, 'unit_price' => 100]],
            'order_type' => $orderType,
        ]);
        return app(RestaurantWaiterController::class)->storeOrder($request);
    }

    public function test_waiter_punch_persists_kot_while_the_print_agent_restarts(): void
    {
        (require database_path('migrations/2026_07_15_150000_add_pos_print_jobs_and_printer_settings.php'))->up();
        (require database_path('migrations/2026_07_16_150000_add_pos_stations.php'))->up();
        $company = $this->makeCompany([
            'agent_enabled' => true,
            'agent_last_seen' => now()->subMinutes(3),
            'pos_printer_settings' => ['silent_print_enabled' => true, 'kot_printer' => 'Kitchen USB'],
        ]);
        $this->makeUser($company, 'pos_waiter');

        $response = $this->punch('takeaway');
        $this->assertSame(200, $response->getStatusCode());
        $orderId = $response->getData(true)['order_id'];
        $this->assertDatabaseHas('pos_print_jobs', [
            'company_id' => $company->id,
            'restaurant_order_id' => $orderId,
            'type' => 'kot',
            'status' => 'pending',
            'target_printer' => 'Kitchen USB',
        ]);
        $this->assertDatabaseHas('restaurant_order_items', ['order_id' => $orderId, 'kot_printed_at' => null]);
    }

    public function test_offline_waiter_initial_and_each_addon_render_as_separate_slips_for_the_same_order(): void
    {
        (require database_path('migrations/2026_07_15_150000_add_pos_print_jobs_and_printer_settings.php'))->up();
        (require database_path('migrations/2026_07_16_150000_add_pos_stations.php'))->up();
        $company = $this->makeCompany([
            'agent_enabled' => true,
            'agent_last_seen' => now()->subMinutes(3),
            'pos_printer_settings' => ['silent_print_enabled' => true, 'kot_printer' => 'Kitchen USB'],
        ]);
        DB::table('companies')->where('id', $company->id)->update(['pos_kot_full_mode' => true]);
        $this->makeUser($company, 'pos_waiter');
        $order = $this->punch('takeaway')->getData(true);
        $orderId = $order['order_id'];
        foreach ([['Extra Naan', 'No butter'], ['Extra Tikka', 'Less spice']] as [$name, $note]) {
            $request = Request::create("/pos/waiter/orders/{$orderId}/items", 'POST', [
                'items' => [['name' => $name, 'quantity' => 2, 'unit_price' => 30, 'special_notes' => $note]],
            ]);
            $this->assertSame(200, app(RestaurantWaiterController::class)->appendItems($request, $orderId)->getStatusCode());
        }

        $this->assertTrue(\App\Services\KotPrintService::waiterSnapshotsCover(\App\Models\RestaurantOrder::findOrFail($orderId)));
        $auto = Request::create('/pos/api/print-jobs', 'POST', [
            'type' => 'kot', 'restaurant_order_id' => $orderId, 'kds_auto' => true,
        ]);
        $this->assertTrue(app(\App\Http\Controllers\PosController::class)->apiCreatePrintJob($auto)->getData(true)['deduped']);
        $fallback = Request::create("/pos/restaurant/orders/{$orderId}/kitchen-ticket?kds_auto=1", 'GET');
        $this->assertSame(204, app(\App\Http\Controllers\RestaurantPosController::class)->kitchenTicket($fallback, $orderId)->getStatusCode());

        $jobs = DB::table('pos_print_jobs')->where('restaurant_order_id', $orderId)->orderBy('id')->pluck('id');
        $this->assertCount(3, $jobs);
        $names = ['Bottle', 'Extra Naan', 'Extra Tikka'];
        foreach ($jobs as $i => $job) {
            $contentRequest = Request::create("/api/agent/print-jobs/{$job}/content");
            $contentRequest->attributes->set('agent_company', $company->fresh());
            $html = app(\App\Http\Controllers\AgentController::class)->printJobContent($contentRequest, $job)->getContent();
            $this->assertStringContainsString($order['order_number'], $html);
            foreach ($names as $j => $name) {
                if ($i === $j) {
                    $this->assertStringContainsString($name, $html);
                } else {
                    $this->assertStringNotContainsString($name, $html);
                }
            }
            if ($i > 0) {
                $this->assertStringContainsString(__('pos.kot_addon_marker'), $html);
                $this->assertStringContainsString($i === 1 ? 'No butter' : 'Less spice', $html);
            }
        }
    }

    // ── 1. Delivery: always blocked for waiters ──────────────────────────

    public function test_waiter_delivery_is_always_403(): void
    {
        $c = $this->makeCompany();
        $this->makeUser($c, 'pos_waiter');

        $res = $this->punch('delivery');

        $this->assertSame(403, $res->getStatusCode());
        $body = json_decode($res->getContent(), true);
        $this->assertFalse($body['success']);
        $this->assertSame(__('pos.waiter_delivery_not_allowed'), $body['message']);
        $this->assertSame(0, DB::table('restaurant_orders')->count(), 'no order/KOT may be created');
    }

    public function test_waiter_delivery_blocked_even_when_takeaway_toggle_on(): void
    {
        // Task 534: the takeaway toggle must have NO influence on delivery.
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => true]);
        $this->makeUser($c, 'pos_waiter');

        $res = $this->punch('delivery');

        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame(0, DB::table('restaurant_orders')->count());
    }

    public function test_admin_on_tablet_can_punch_delivery(): void
    {
        $c = $this->makeCompany();
        $this->makeUser($c, 'pos_admin');

        $res = $this->punch('delivery');

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_orders')->where('order_type', 'delivery')->count());
    }

    public function test_manager_on_tablet_can_punch_delivery(): void
    {
        $c = $this->makeCompany();
        $this->makeUser($c, 'pos_manager');

        $res = $this->punch('delivery');

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_orders')->where('order_type', 'delivery')->count());
    }

    // ── 2. Takeaway: admin-controlled toggle (waiters only) ─────────────

    public function test_waiter_takeaway_blocked_when_toggle_off(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => false]);
        $this->makeUser($c, 'pos_waiter');

        $res = $this->punch('takeaway');

        $this->assertSame(403, $res->getStatusCode());
        $body = json_decode($res->getContent(), true);
        $this->assertFalse($body['success']);
        $this->assertSame(__('pos.waiter_takeaway_not_allowed'), $body['message']);
        $this->assertSame(0, DB::table('restaurant_orders')->count(), 'no order/KOT may be created');
    }

    public function test_waiter_dine_in_after_parcel_requires_an_available_company_table(): void
    {
        Schema::create('restaurant_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('table_number');
            $table->boolean('is_active')->default(true);
            $table->string('status')->default('available');
            $table->timestamp('occupied_since')->nullable();
            $table->timestamps();
        });
        $company = $this->makeCompany([
            'pos_waiter_takeaway_enabled' => true,
            'feature_flags' => ['tables' => true, 'kot' => true, 'kitchen' => true],
        ]);
        $this->makeUser($company, 'pos_waiter');
        DB::table('restaurant_tables')->insert([
            ['id' => 7, 'company_id' => $company->id, 'table_number' => '07'],
            ['id' => 8, 'company_id' => $company->id + 1, 'table_number' => '08'],
        ]);
        $send = fn (int $id) => app(RestaurantWaiterController::class)->storeOrder(
            Request::create('/pos/waiter/orders', 'POST', [
                'order_type' => 'dine_in', 'table_id' => $id,
                'items' => [['name' => 'Fixture', 'quantity' => 2, 'unit_price' => 1]],
            ])
        );
        $this->assertSame(422, $send(8)->getStatusCode());
        $this->assertSame(0, DB::table('restaurant_orders')->count());
        $this->assertSame(200, $send(7)->getStatusCode());
        $this->assertDatabaseHas('restaurant_orders', [
            'company_id' => $company->id, 'order_type' => 'dine_in', 'table_id' => 7,
        ]);
        $this->assertSame(409, $send(7)->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_orders')->count());
        $this->assertDatabaseHas('restaurant_tables', ['id' => 8, 'status' => 'available']);
    }

    public function test_waiter_takeaway_allowed_when_toggle_on(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => true]);
        $this->makeUser($c, 'pos_waiter');

        $res = $this->punch('takeaway');

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_orders')->where('order_type', 'takeaway')->count());
    }

    public function test_waiter_takeaway_fails_open_when_toggle_null(): void
    {
        // Default ON: existing companies without the column/value keep the
        // current behavior (missing column reads NULL → ?? true).
        $c = $this->makeCompany(); // pos_waiter_takeaway_enabled left NULL
        $this->makeUser($c, 'pos_waiter');

        $res = $this->punch('takeaway');

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_orders')->where('order_type', 'takeaway')->count());
    }

    public function test_admin_takeaway_allowed_even_when_toggle_off(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => false]);
        $this->makeUser($c, 'pos_admin');

        $res = $this->punch('takeaway');

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_orders')->where('order_type', 'takeaway')->count());
    }

    public function test_manager_takeaway_allowed_even_when_toggle_off(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => false]);
        $this->makeUser($c, 'pos_manager');

        $res = $this->punch('takeaway');

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_orders')->where('order_type', 'takeaway')->count());
    }

    // ── 3. Append gate — Task 626 (13 Aug 2026) ──────────────────────────
    // Toggle OFF = waiter append to an EXISTING takeaway order is also 403
    // (Task 527's append-allow retired by owner decision). Dine-in appends
    // and admin/manager tablets stay untouched.

    private function seedHeldOrder(Company $c, string $orderType): int
    {
        return (int) DB::table('restaurant_orders')->insertGetId([
            'company_id' => $c->id,
            'order_number' => 'ORD-TEST-' . strtoupper(substr(md5($orderType . mt_rand()), 0, 5)),
            'order_type' => $orderType,
            'status' => 'held',
            'subtotal' => 100, 'tax_amount' => 0, 'total_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function append(int $orderId)
    {
        $request = Request::create('/pos/waiter/orders/' . $orderId . '/items', 'POST', [
            'items' => [['name' => 'Extra Bottle', 'quantity' => 1, 'unit_price' => 50]],
        ]);
        return app(RestaurantWaiterController::class)->appendItems($request, $orderId);
    }

    public function test_waiter_append_to_takeaway_403_when_toggle_off(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => false]);
        $this->makeUser($c, 'pos_waiter');
        $id = $this->seedHeldOrder($c, 'takeaway');

        $res = $this->append($id);

        $this->assertSame(403, $res->getStatusCode());
        $body = json_decode($res->getContent(), true);
        $this->assertFalse($body['success']);
        $this->assertSame(__('pos.waiter_takeaway_not_allowed'), $body['message']);
        $this->assertSame(0, DB::table('restaurant_order_items')->count(), 'no items may be appended');
        $this->assertEquals(100, DB::table('restaurant_orders')->where('id', $id)->value('subtotal'), 'totals untouched');
    }

    public function test_waiter_append_to_takeaway_allowed_when_toggle_on(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => true]);
        $this->makeUser($c, 'pos_waiter');
        $id = $this->seedHeldOrder($c, 'takeaway');

        $res = $this->append($id);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_order_items')->where('order_id', $id)->count());
    }

    public function test_waiter_append_to_dine_in_allowed_even_when_toggle_off(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => false]);
        $this->makeUser($c, 'pos_waiter');
        $id = $this->seedHeldOrder($c, 'dine_in');

        $res = $this->append($id);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_order_items')->where('order_id', $id)->count());
    }

    public function test_admin_append_to_takeaway_allowed_even_when_toggle_off(): void
    {
        $c = $this->makeCompany(['pos_waiter_takeaway_enabled' => false]);
        $this->makeUser($c, 'pos_admin');
        $id = $this->seedHeldOrder($c, 'takeaway');

        $res = $this->append($id);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(1, DB::table('restaurant_order_items')->where('order_id', $id)->count());
    }
}
