<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AgentCoreSnapshotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        Schema::create('companies', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('agent_api_key'); $t->boolean('agent_enabled')->default(true);
            $t->json('pos_printer_settings')->nullable();
            $t->json('invoice_display_prefs')->nullable();
            $t->boolean('agent_core_enabled')->default(true); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->string('role')->default('cashier');
            $t->string('pos_role')->nullable(); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('pos_agent_devices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('device_uid'); $t->timestamp('last_seen_at')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2027_01_08_090000_order_agent_core_device_snapshots.php'))->up();
        Schema::create('agent_core_scope_leases', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('device_uid'); $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('user_id'); $t->string('token_hash', 64); $t->string('nonce')->nullable();
            $t->json('allowed_actions'); $t->string('permission_version', 64); $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable(); $t->text('signing_secret')->nullable(); $t->unsignedBigInteger('last_sequence')->default(0);
            $t->string('last_chain_hash', 64)->nullable(); $t->timestamps();
        });
        Schema::create('inventory_stocks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('product_id'); $t->decimal('quantity', 12, 4); $t->timestamps();
        });
        // Shape-contract fixtures: ingredients (stock on the row itself),
        // active + retired recipe parts, floors/tables and an open held order
        // sitting on table 1.
        Schema::create('ingredients', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->decimal('current_stock', 15, 2)->default(0);
            $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('product_recipes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('product_id'); $t->unsignedBigInteger('ingredient_id');
            $t->decimal('quantity_needed', 15, 4); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('restaurant_floors', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->timestamps();
        });
        Schema::create('restaurant_tables', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('floor_id'); $t->string('table_number');
            $t->string('status')->default('available'); $t->timestamps();
        });
        Schema::create('restaurant_orders', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('order_number'); $t->string('status')->default('held');
            $t->unsignedBigInteger('table_id')->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        DB::table('ingredients')->insert([
            ['id' => 3, 'company_id' => 1, 'name' => 'Milk', 'current_stock' => 12.5, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'company_id' => 2, 'name' => 'Other tenant', 'current_stock' => 555, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('product_recipes')->insert([
            ['company_id' => 1, 'product_id' => 5, 'ingredient_id' => 3, 'quantity_needed' => 2, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => 1, 'product_id' => 5, 'ingredient_id' => 4, 'quantity_needed' => 9, 'is_active' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('restaurant_floors')->insert(['id' => 1, 'company_id' => 1, 'name' => 'Hall', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('restaurant_tables')->insert([
            ['id' => 1, 'company_id' => 1, 'floor_id' => 1, 'table_number' => 'T1', 'status' => 'occupied', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'company_id' => 1, 'floor_id' => 1, 'table_number' => 'T2', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'company_id' => 1, 'floor_id' => 1, 'table_number' => 'T3', 'status' => 'occupied', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('restaurant_orders')->insert([
            ['id' => 40, 'company_id' => 1, 'order_number' => 'W-40', 'status' => 'held', 'table_id' => 1, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 41, 'company_id' => 1, 'order_number' => 'W-41', 'status' => 'paid', 'table_id' => 2, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('companies')->insert([
            ['id' => 1, 'name' => 'One', 'agent_api_key' => 'key-one', 'agent_enabled' => 1, 'agent_core_enabled' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Two', 'agent_api_key' => 'key-two', 'agent_enabled' => 1, 'agent_core_enabled' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([1, 2] as $id) {
            // The permission version must use the same second stored on the user.
            $userTimestamp = now()->startOfSecond();
            DB::table('users')->insert(['id' => $id, 'company_id' => $id, 'name' => "User $id", 'role' => 'company_admin',
                'is_active' => 1, 'created_at' => $userTimestamp, 'updated_at' => $userTimestamp]);
            DB::table('pos_agent_devices')->insert(['company_id' => $id, 'device_uid' => "device-$id",
                'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $version = hash('sha256', implode('|', [$userTimestamp->getTimestamp(), 1, 'company_admin']));
            DB::table('agent_core_scope_leases')->insert(['id' => $id, 'company_id' => $id, 'device_uid' => "device-$id",
                'branch_id' => 10 + $id, 'user_id' => $id, 'token_hash' => hash('sha256', "token-$id"),
                'allowed_actions' => json_encode(['*']), 'permission_version' => $version, 'expires_at' => now()->addHour(),
                'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('inventory_stocks')->insert([
            ['company_id' => 1, 'branch_id' => 11, 'product_id' => 5, 'quantity' => 7, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => 1, 'branch_id' => 99, 'product_id' => 5, 'quantity' => 999, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => 2, 'branch_id' => 12, 'product_id' => 5, 'quantity' => 222, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function test_registered_pos_one_enrolls_only_a_proven_head_office_and_refreshes_scoped_stock(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->string('product_type')->default('pos');
            $t->string('status')->default('approved');
            $t->string('company_status')->default('active');
            $t->boolean('is_internal_account')->default(true);
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->boolean('is_active')->default(false);
            $t->boolean('is_head_office')->default(false); $t->softDeletes();
        });
        Schema::create('branch_user', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('branch_id');
        });
        DB::table('branches')->insert(['id'=>9,'company_id'=>2,'is_active'=>true]);
        DB::table('inventory_stocks')->insert(['company_id'=>1,'branch_id'=>0,'product_id'=>55,'quantity'=>8]);
        \App\Services\PosFeatureService::flushGateCaches();
        $this->actingAs(\App\Models\User::findOrFail(1), 'pos');
        app()->instance('currentCompanyId', 1);
        $this->withoutMiddleware();
        $url = '/pos/desktop/local-core-scope';
        $headers = ['X-NestPOS-Counter-Resume'=>'1','X-NestPOS-Device-Uid'=>'device-1'];
        $this->getJson($url, $headers)->assertStatus(422);
        $headers['X-NestPOS-Head-Office'] = '1';
        $this->getJson($url, ['X-NestPOS-Device-Uid'=>'device-2'] + $headers)->assertForbidden();
        $this->withSession(['active_branch_id'=>'all'])->getJson($url, $headers)->assertStatus(422);
        session()->forget('active_branch_id');
        $lease = $this->getJson($url, $headers)->assertOk()->assertJsonPath('branch_id','0')
            ->assertJsonPath('lease.head_office',true)->json('lease');
        $this->assertContains('order.settle', $lease['allowed_actions']);
        $this->assertNotContains('stock.adjust', $lease['allowed_actions']);

        // Drive the HTTPS Desktop controller with a real Laravel session. The
        // initial route call above deliberately disabled session middleware.
        $desktop = \Illuminate\Http\Request::create('https://counter.invalid'.$url);
        $desktop->setLaravelSession(app('session.store'));
        $desktop->session()->put(auth('pos')->getName(), 1);
        foreach ($headers as $key => $value) $desktop->headers->set($key, $value);
        $controller = app(\App\Http\Controllers\PosController::class);
        $issuer = app(\App\Services\AgentCoreScopeLeaseService::class);
        $original = $controller->desktopLocalCoreScope($desktop, $issuer)->getData(true);
        $this->assertTrue($original['success']);
        $id = (string) $original['lease']['lease_id'];
        $desktop->headers->set('X-NestPOS-Renew', $id);
        $this->assertSame(403, $controller->desktopLocalCoreScope($desktop, $issuer)->getStatusCode());
        $desktop->headers->set('X-NestPOS-Renew-Proof', hash_hmac('sha256', 'renew:'.$id, $original['desktop_resume']['key']));
        $rotated = $controller->desktopLocalCoreScope($desktop, $issuer)->getData(true);
        $this->assertSame($id, $rotated['renewed_from']);
        $this->assertGreaterThan((int) $id, $rotated['lease']['lease_id']);
        $this->assertSame($original['lease']['scope'], $rotated['lease']['scope']);
        $this->assertSame($original['desktop_resume'], $rotated['desktop_resume']);
        DB::table('agent_core_scope_leases')->where('id', $id)->update(['expires_at'=>now()->subMinute()]);
        $this->assertSame(403, $controller->desktopLocalCoreScope($desktop, $issuer)->getStatusCode());

        $this->assertSame(0, DB::table('branches')->where('company_id',1)->count());
        $this->withMiddleware();
        $body = ['device_uid'=>'device-1','branch_id'=>'0','lease_id'=>$lease['lease_id'],'lease_token'=>$lease['token']];
        $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', $body)->assertOk()
            ->assertJsonPath('scope.branch_id','0')->assertJsonPath('payload.stock.55',8)
            ->assertJsonMissingPath('payload.stock.5');
        $this->withToken('key-two')->postJson('/api/agent/v2/snapshot', $body)->assertForbidden();
        DB::table('branches')->insert(['company_id'=>1,'deleted_at'=>now()]);
        $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', $body)->assertForbidden();
        $this->withoutMiddleware()->getJson($url, $headers)->assertForbidden();
        \App\Services\PosFeatureService::flushGateCaches();
    }

    public function test_secondary_counter_cannot_inherit_a_fallback_outlet_from_a_reporting_view_or_removed_selection(): void
    {
        Schema::create('branches', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->boolean('is_active')->default(true);
            $t->string('name'); $t->boolean('is_head_office')->default(false); $t->softDeletes();
        });
        DB::table('branches')->insert(['id' => 11, 'company_id' => 1, 'name' => 'Shop']);
        $this->actingAs(\App\Models\User::findOrFail(1), 'pos');
        app()->instance('currentCompanyId', 1);
        $this->withoutMiddleware();
        $url = '/pos/desktop/local-core-scope';
        $headers = ['X-NestPOS-Device-Uid' => 'device-1'];
        $before = DB::table('agent_core_scope_leases')->count();
        foreach (['all', 99] as $invalid) {
            $this->withSession([\App\Services\BranchContextService::SESSION_KEY => $invalid])
                ->getJson($url, $headers)->assertStatus(422)->assertJsonMissingPath('lease');
        }
        $this->assertSame($before, DB::table('agent_core_scope_leases')->count());
        $this->withSession([\App\Services\BranchContextService::SESSION_KEY => 11])
            ->getJson($url, $headers)->assertOk()->assertJsonPath('lease.scope.branch_id', '11')
            ->assertJsonPath('lease.scope.user_id', '1')->assertJsonMissingPath('desktop_resume');
    }

    public function test_snapshot_limits_active_offer_to_selected_outlet_products_and_refreshes_on_revocation(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->string('product_type')->default('pos');
            $t->boolean('is_internal_account')->default(true);
        });
        Schema::create('pos_products', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('branch_id');
            $t->string('name'); $t->decimal('price', 12, 2); $t->boolean('is_active')->default(true);
        });
        (require database_path('migrations/2026_12_21_000005_add_pos_scheduled_promotions.php'))->up();
        foreach ([11, 12] as $branch) {
            DB::table('pos_products')->insert(['id' => $branch, 'company_id' => 1, 'branch_id' => $branch,
                'name' => 'Sample', 'price' => 50]);
        }
        \App\Services\PosFeatureService::flushGateCaches();
        $offer = \App\Models\PosPromotion::create(['company_id' => 1, 'title' => 'Sample offer', 'percent' => 10,
            'applies_to' => 'all', 'product_ids' => [], 'priority' => 1, 'timezone' => 'Asia/Karachi',
            'starts_at' => now('UTC')->subHour()->format('Y-m-d H:i:s'),
            'ends_at' => now('UTC')->addHour()->format('Y-m-d H:i:s'), 'is_active' => true]);
        $fetch = fn () => $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-1', 'branch_id' => 11, 'lease_id' => 1, 'lease_token' => 'token-1',
        ])->assertOk();
        $first = $fetch()->assertJsonCount(1, 'payload.catalog.counter_offers')
            ->assertJsonPath('payload.catalog.counter_offers.0.product_id', 11)
            ->assertJsonPath('payload.catalog.counter_offers.0.version', $offer->fresh()->version())->json();
        $start = now('UTC')->addMinute()->startOfSecond();
        $offer->update(['starts_at' => $start->format('Y-m-d H:i:s')]);
        $fetch()->assertJsonMissingPath('payload.catalog.counter_offers')
            ->assertJsonCount(1, 'payload.catalog.offer_starts')
            ->assertJsonPath('payload.catalog.offer_starts.0.product_id', 11)
            ->assertJsonPath('payload.catalog.offer_starts.0.at_ms', $start->timestamp * 1000);
        $offer->update(['is_active' => false]);
        $next = $fetch()->assertJsonMissingPath('payload.catalog.counter_offers')->assertJsonMissingPath('payload.catalog.offer_starts')->json();
        $this->assertGreaterThan($first['revision'], $next['revision']);
        \App\Services\PosFeatureService::flushGateCaches();
    }

    public function test_ambiguous_direct_product_balance_is_unavailable_instead_of_summed(): void
    {
        DB::table('inventory_stocks')->insert(['company_id'=>1,'branch_id'=>11,'product_id'=>5,'quantity'=>70]);
        $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid'=>'device-1', 'branch_id'=>11, 'lease_id'=>1, 'lease_token'=>'token-1',
        ])->assertOk()->assertJsonPath('payload.stock.5', 0);
    }

    public function test_counter_recipe_cannot_reserve_a_sibling_outlets_ingredient_balance(): void
    {
        Schema::create('ingredient_stocks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('ingredient_id');
            $t->unsignedBigInteger('branch_id'); $t->decimal('quantity', 15, 4); $t->timestamps();
        });
        $read = fn () => $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-1', 'branch_id' => 11, 'lease_id' => 1, 'lease_token' => 'token-1',
        ])->assertOk()->json();
        $row = ['ingredient_id' => 3, 'branch_id' => 12, 'quantity' => 12.5];
        DB::table('ingredient_stocks')->insert(['company_id' => 2] + $row);
        $original = $read();
        $this->assertSame(12.5, $original['payload']['stock']['ingredient-3']);
        DB::table('ingredient_stocks')->insert(['company_id' => 1] + $row);
        $missing = $read();
        $this->assertSame(0, $missing['payload']['stock']['ingredient-3']);
        $this->assertGreaterThan($original['revision'], $missing['revision']);
        DB::table('ingredient_stocks')->insert(['company_id' => 1, 'branch_id' => 11, 'quantity' => 3.5] + $row);
        $this->assertSame(3.5, $read()['payload']['stock']['ingredient-3']);
        DB::table('ingredients')->where('id', 3)->update(['current_stock' => 1.5]);
        $this->assertSame(1.5, $read()['payload']['stock']['ingredient-3']);
    }

    public function test_snapshot_is_hash_authenticated_and_company_branch_scoped(): void
    {
        $response = $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-1', 'branch_id' => 11, 'lease_id' => 1, 'lease_token' => 'token-1',
        ])
            ->assertOk()->assertJsonPath('schema', 'local-core.snapshot.v1')
            ->assertJsonPath('scope.company_id', '1')->assertJsonPath('scope.branch_id', '11')
            ->assertJsonPath('payload.stock.5', 7);
        $body = $response->json();
        $payload = $body['payload'];
        // Stock + recipes use the CLIENT keying ('ingredient-<id>' / bare product id).
        $this->assertSame(12.5, (float) $payload['stock']['ingredient-3']);
        $this->assertArrayNotHasKey('product:5', $payload['stock']);
        $this->assertEquals([['stock_id' => 'ingredient-3', 'quantity' => 2, 'version' => 1]], $payload['recipes']['5'],
            'only active recipe parts, keyed like the sale screens bake them');
        $ingredientIds = array_column($payload['catalog']['ingredients'], 'id');
        $this->assertContains('ingredient-3', $ingredientIds, 'ingredient rows are a findEntity target');
        $this->assertContains('5', $ingredientIds, 'direct product consumption resolves through catalog.ingredients too');
        $this->assertNotContains('ingredient-4', $ingredientIds, 'other tenant ingredients never leak');
        // Tables: rows live in the catalog; the top level carries CLAIMS only.
        $this->assertSame(['1', '2', '3'], array_map(fn ($t) => (string) $t['id'], $payload['catalog']['tables']));
        $this->assertSame('Hall', $payload['catalog']['floors'][0]['name']);
        $this->assertSame(['1', '3'], array_map('strval', array_keys($payload['tables'])), 'open order on T1 + manually occupied T3 are claimed; free T2 is not');
        $this->assertSame('40', $payload['tables']['1']['order_id']);
        $this->assertNull($payload['tables']['3']['order_id']);
        $this->assertArrayNotHasKey('table_number', $payload['tables']['1'], 'claims are not table rows');
        // Open orders only — settled history never rides in the snapshot.
        $this->assertArrayHasKey('40', $payload['orders']);
        $this->assertArrayNotHasKey('41', $payload['orders']);
        // Offline KOT routing block is always present (defaults when unset).
        $this->assertSame(['silent_print_enabled', 'kot_printer', 'kot_printer_device', 'counter_kot_enabled', 'counter_kot_printer',
            'counter_kot_printer_device', 'kot_compact', 'kot_align_center', 'kot_left_margin_mm'], array_keys($payload['settings']['print']));
        $this->assertFalse($payload['settings']['print']['silent_print_enabled']);
        $this->assertNull($payload['settings']['print']['counter_kot_printer_device']);
        $canonical = ['schema' => $body['schema'], 'revision' => $body['revision'], 'scope' => $body['scope'], 'payload' => $body['payload']];
        $this->assertSame($body['hash'], hash('sha256', \App\Services\AgentCoreSnapshotService::canonicalJson($canonical)));
        $this->assertStringNotContainsString('999', json_encode($body['payload']['stock']));
        $this->assertStringNotContainsString('222', json_encode($body['payload']['stock']));
    }

    public function test_snapshot_keeps_counter_kot_queue_with_its_assigned_device(): void
    {
        $settings = [
            'silent_print_enabled' => true,
            'kot_printer' => 'Kitchen',
            'kot_printer_device' => 'device-1',
            'counter_kot_enabled' => true,
            'counter_kot_printer' => 'Counter',
        ];
        DB::table('companies')->where('id', 1)->update([
            'invoice_display_prefs' => json_encode(['kot_paper' => '58mm']),
            'pos_printer_settings' => json_encode($settings + ['counter_kot_printer_device' => 'counter-device-1']),
        ]);
        DB::table('companies')->where('id', 2)->update([
            'pos_printer_settings' => json_encode(array_replace($settings, ['kot_printer_device' => 'device-2'])),
        ]);

        $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-1', 'branch_id' => 11, 'lease_id' => 1, 'lease_token' => 'token-1',
        ])->assertOk()
            ->assertJsonPath('payload.settings.print.kot_paper', '58mm')
            ->assertJsonPath('payload.settings.print.kot_printer_device', 'device-1')
            ->assertJsonPath('payload.settings.print.counter_kot_printer', 'Counter')
            ->assertJsonPath('payload.settings.print.counter_kot_printer_device', 'counter-device-1');

        $this->withToken('key-two')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-2', 'branch_id' => 12, 'lease_id' => 2, 'lease_token' => 'token-2',
        ])->assertOk()
            ->assertJsonPath('payload.settings.print.kot_paper', null)
            ->assertJsonPath('payload.settings.print.kot_printer_device', 'device-2')
            ->assertJsonPath('payload.settings.print.counter_kot_printer', 'Counter')
            ->assertJsonPath('payload.settings.print.counter_kot_printer_device', null);
    }

    public function test_registered_counter_imports_same_second_settings_and_idle_midnight_in_order(): void
    {
        $this->travelTo(now()->setTime(23, 59, 59), function () {
            DB::table('pos_agent_devices')->where('company_id', 1)->update(['last_seen_at' => now()]);
            DB::table('agent_core_scope_leases')->where('id', 1)->update(['expires_at' => now()->addHour()]);
            $company = \App\Models\Company::findOrFail(1);
            $save = static fn (string $roll) => $company->mergeJsonColumn('invoice_display_prefs',
                static fn (array $prefs) => array_replace($prefs, ['kot_paper' => $roll]));
            $fetch = fn () => $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
                'device_uid' => 'device-1', 'branch_id' => 11, 'lease_id' => 1, 'lease_token' => 'token-1',
            ])->assertOk()->getContent();

            $save('58mm');
            $first = $fetch();
            $save('80mm');
            $second = $fetch();
            $repeat = $fetch();
            $this->travel(1)->seconds();
            $midnight = $fetch();
            $this->assertNull(DB::table('pos_agent_devices')->where('company_id', 2)->value('core_snapshot_revision'));

            // Use the exact wire bytes to retain JSON object/list distinctions.
            $import = new \Symfony\Component\Process\Process(['node', base_path('scripts/tests/import-counter-snapshots.cjs')]);
            $import->setInput('['.implode(',', [$first, $second, $repeat, $midnight]).']');
            $import->mustRun();
            $this->assertSame('ordered', trim($import->getOutput()));
        });
    }

    public function test_snapshot_rejects_a_permission_version_one_second_out_of_date(): void
    {
        $read = fn () => $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-1', 'branch_id' => 11, 'lease_id' => 1, 'lease_token' => 'token-1',
        ]);
        $read()->assertOk();
        $user = DB::table('users')->where('company_id', 1)->where('id', 1);
        $updated = \Illuminate\Support\Carbon::parse((clone $user)->value('updated_at'));
        $user->update(['updated_at' => $updated->addSecond()]);
        $read()->assertForbidden()->assertJsonPath('error', 'snapshot_scope_denied');
    }

    public function test_snapshot_refuses_cross_tenant_lease_and_stale_heartbeat(): void
    {
        $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-2', 'branch_id' => 12, 'lease_id' => 2, 'lease_token' => 'token-2',
        ])
            ->assertForbidden()->assertJsonPath('error', 'snapshot_scope_denied');
        DB::table('pos_agent_devices')->where('company_id', 1)->update(['last_seen_at' => now()->subMinutes(3)]);
        $this->withToken('key-one')->postJson('/api/agent/v2/snapshot', [
            'device_uid' => 'device-1', 'branch_id' => 11, 'lease_id' => 1, 'lease_token' => 'token-1',
        ])
            ->assertForbidden()->assertJsonPath('error', 'snapshot_scope_denied');
    }
}
