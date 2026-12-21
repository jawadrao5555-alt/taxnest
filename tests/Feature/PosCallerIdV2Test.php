<?php

namespace Tests\Feature;

use App\Http\Controllers\PosCallerIdController;
use App\Models\Company;
use App\Models\User;
use App\Services\PosFeatureService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * CALLER ID v2 (Task 1101) — multi-device pairing, repeat-order and
 * recent-calls endpoints, khata in match.
 *
 * Invariants locked here:
 *   1. Multi-device: two app logins yield two WORKING tokens (second login
 *      does NOT log out the first phone); logout removes ONLY its own device;
 *      cap: the least-recently-seen device is bumped at the limit.
 *   2. Legacy backward-compat: an old companies-row token keeps working after
 *      the devices table exists.
 *   3. Device revoke is admin-only (cashier 403, no delete).
 *   4. caller-recent: last-24h rows only, plan-locked → enabled:false.
 *   4b. caller-clear (Task 1380): a cleared ring leaves the recent list AND the
 *       poll for EVERY counter of that shop, uncleared rings survive, and the
 *       ring cursor keeps moving so the next call still arrives.
 *   5. caller-last-order: last completed bill's product lines; deal/manual
 *      lines reported as skipped; disabled/plan-locked → 403.
 *   6. matchCustomer surfaces khata_balance as an int.
 *
 * Pattern: sqlite :memory: + minimal Schema::create, controller invoked
 * directly (same as PosCallerIdPlanGateTest).
 */
class PosCallerIdV2Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        PosFeatureService::flushGateCaches();
        Schema::dropAllTables();

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('product_type')->default('pos');
            $t->boolean('is_internal_account')->default(false);
            $t->boolean('caller_id_enabled')->default(false);
            $t->string('caller_app_token')->nullable();
            $t->unsignedBigInteger('caller_app_user_id')->nullable();
            $t->string('caller_app_device')->nullable();
            $t->timestamp('caller_app_last_seen_at')->nullable();
            $t->string('status')->default('active');
            $t->string('company_status')->default('active');
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('pricing_plans', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('product_type')->default('pos');
            $t->boolean('is_trial')->default(false);
            $t->boolean('caller_id_enabled')->default(false);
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
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->boolean('is_active')->default(true);
            $t->string('role')->nullable();
            $t->string('pos_role')->nullable();
            $t->text('pos_custom_access')->nullable();
            $t->timestamps();
        });
        Schema::create('pos_caller_devices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('device', 120)->nullable();
            $t->string('token_hash', 64);
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
        });
        Schema::create('pos_caller_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('phone')->nullable();
            $t->string('caller_name')->nullable();
            $t->string('source')->default('sim');
            $t->timestamp('ring_at')->nullable();
            $t->timestamp('cleared_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('pos_customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('name')->nullable();
            $t->string('phone')->nullable();
            $t->string('address')->nullable();
            $t->decimal('khata_balance', 12, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('pos_transactions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('status')->nullable();
            $t->string('transaction_type')->nullable();
            $t->decimal('total_amount', 12, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('pos_transaction_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('transaction_id');
            $t->string('item_type')->default('product');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_name')->nullable();
            $t->decimal('quantity', 12, 2)->default(1);
            $t->timestamps();
        });
    }

    // ─── Helpers (PosCallerIdPlanGateTest pattern) ──────────────────────────

    private function makeCompany(array $companyAttrs = []): Company
    {
        $companyId = DB::table('companies')->insertGetId(array_merge([
            'name' => 'Test Shop', 'product_type' => 'pos',
            'caller_id_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ], $companyAttrs));
        $planId = DB::table('pricing_plans')->insertGetId([
            'name' => 'Unlimited', 'product_type' => 'pos',
            'caller_id_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('subscriptions')->insert([
            'company_id' => $companyId, 'pricing_plan_id' => $planId, 'active' => true,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'override_type' => 'none', 'created_at' => now(), 'updated_at' => now(),
        ]);
        return Company::findOrFail($companyId);
    }

    /** Downgrade the company's plan to a locked one. */
    private function lockPlan(Company $company): void
    {
        DB::table('pricing_plans')
            ->whereIn('id', DB::table('subscriptions')->where('company_id', $company->id)->pluck('pricing_plan_id'))
            ->update(['name' => 'Business', 'caller_id_enabled' => false]);
        PosFeatureService::flushGateCaches();
    }

    private function makeUser(int $companyId, string $posRole = 'pos_admin', string $email = 'admin@shop.test'): User
    {
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'U ' . $posRole, 'email' => $email,
            'password' => Hash::make('secret123'), 'is_active' => true, 'pos_role' => $posRole,
        ]);
        Auth::guard('pos')->setUser($user);
        return $user;
    }

    private function login(string $email = 'admin@shop.test', string $device = 'Phone'): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/api/caller-app/v1/login', 'POST', [
            'email' => $email, 'password' => 'secret123', 'device' => $device,
        ]);
        app()->instance('request', $request);
        return app(PosCallerIdController::class)->appLogin($request);
    }

    private function me(string $token): array
    {
        $request = Request::create('/api/caller-app/v1/me', 'GET');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        app()->instance('request', $request);
        return app(PosCallerIdController::class)->appMe($request)->getData(true);
    }

    private function logout(string $token): void
    {
        $request = Request::create('/api/caller-app/v1/logout', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        app()->instance('request', $request);
        app(PosCallerIdController::class)->appLogout($request);
    }

    private function posGet(string $method, array $query = []): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/pos/api/x', 'GET', $query);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        return app(PosCallerIdController::class)->{$method}($request);
    }

    private function panelGet(string $name, array $query = []): array
    {
        $route = app('router')->getRoutes()->getByName($name);
        $this->assertNotNull($route);
        $request = Request::create('/'.$route->uri(), 'GET', $query);
        $request->setLaravelSession(app('session.store'));
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
        $response = $route->getController()->{$route->getActionMethod()}($request);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getData(true);
    }

    // ─── 1. Multi-device ─────────────────────────────────────────────────────

    public function test_second_login_does_not_kill_first_device(): void
    {
        $company = $this->makeCompany();
        $this->makeUser((int) $company->id);

        $t1 = $this->login('admin@shop.test', 'SIM Phone')->getData(true)['token'];
        $t2 = $this->login('admin@shop.test', 'WhatsApp Phone')->getData(true)['token'];

        $this->assertSame(2, DB::table('pos_caller_devices')->count());
        $this->assertTrue($this->me($t1)['ok'] ?? false, 'first phone must stay paired');
        $this->assertTrue($this->me($t2)['ok'] ?? false);
    }

    public function test_logout_removes_only_own_device(): void
    {
        $company = $this->makeCompany();
        $this->makeUser((int) $company->id);
        $t1 = $this->login()->getData(true)['token'];
        $t2 = $this->login()->getData(true)['token'];

        $this->logout($t1);
        $this->assertSame(1, DB::table('pos_caller_devices')->count());
        $this->assertTrue($this->me($t2)['ok'] ?? false, 'other phone unaffected');
    }

    public function test_device_cap_bumps_least_recently_seen(): void
    {
        $company = $this->makeCompany();
        $this->makeUser((int) $company->id);
        $t1 = $this->login('admin@shop.test', 'oldest')->getData(true)['token'];
        DB::table('pos_caller_devices')->update(['last_seen_at' => now()->subDays(3)]);
        $this->login('admin@shop.test', 'two');
        $this->login('admin@shop.test', 'three');
        $this->login('admin@shop.test', 'four'); // cap 3 → 'oldest' bumped

        $this->assertSame(3, DB::table('pos_caller_devices')->count());
        $this->assertNull(DB::table('pos_caller_devices')->where('device', 'oldest')->first());
        // Bumped token no longer authenticates (companyFromToken aborts 401).
        try {
            $this->me($t1);
            $this->fail('bumped device token must be rejected');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(401, $e->getResponse()->getStatusCode());
        }
    }

    public function test_legacy_company_row_token_still_works(): void
    {
        $company = $this->makeCompany();
        $plain = $company->id . '|' . str_repeat('x', 48);
        DB::table('companies')->where('id', $company->id)
            ->update(['caller_app_token' => hash('sha256', $plain)]);

        $this->assertTrue($this->me($plain)['ok'] ?? false, 'beta phone must keep working without re-login');
    }

    public function test_revoke_is_admin_only(): void
    {
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $admin = $this->makeUser((int) $company->id);
        $this->login();
        $deviceId = (int) DB::table('pos_caller_devices')->value('id');

        // Cashier → 403, row survives.
        $this->makeUser((int) $company->id, 'pos_cashier', 'cash@shop.test');
        $request = Request::create('/pos/settings/caller-devices/revoke', 'POST', ['device_id' => $deviceId]);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        $res = app(PosCallerIdController::class)->revokeDevice($request);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame(1, DB::table('pos_caller_devices')->count());

        // Admin → deleted.
        Auth::guard('pos')->setUser($admin);
        $request = Request::create('/pos/settings/caller-devices/revoke', 'POST', ['device_id' => $deviceId]);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        $res = app(PosCallerIdController::class)->revokeDevice($request);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(0, DB::table('pos_caller_devices')->count());
    }

    // ─── 2. Recent calls ─────────────────────────────────────────────────────

    public function test_recent_calls_returns_last_24h_only_and_plan_locks(): void
    {
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);

        DB::table('pos_caller_events')->insert([
            ['company_id' => $company->id, 'phone' => '923001112223', 'source' => 'sim', 'ring_at' => now(), 'created_at' => now()],
            ['company_id' => $company->id, 'phone' => '923004445556', 'source' => 'sim', 'ring_at' => now()->subHours(30), 'created_at' => now()->subHours(30)],
        ]);

        $data = $this->posGet('recentCalls')->getData(true);
        $this->assertTrue($data['enabled']);
        $this->assertCount(1, $data['calls']);

        $this->lockPlan($company);
        $data = $this->posGet('recentCalls')->getData(true);
        $this->assertFalse($data['enabled']);
        $this->assertSame([], $data['calls']);
    }

    public function test_same_name_callers_match_their_exact_phone_and_shared_phones_are_unassigned(): void
    {
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);
        $expected = [];
        foreach ([
            ['XYZ', '0334-0000111', '923340000111'],
            ['XYZ', '+923340000222', '923340000222'],
            ['Ali', '923340000333', '923340000333'],
            ['Ali', '03340000444', '923340000444'],
        ] as [$name, $storedPhone, $callerPhone]) {
            $expected[$callerPhone] = DB::table('pos_customers')->insertGetId([
                'company_id' => $company->id, 'name' => $name, 'phone' => $storedPhone, 'address' => "Lane {$callerPhone}",
            ]);
            DB::table('pos_caller_events')->insert([
                'company_id' => $company->id, 'phone' => $callerPhone, 'caller_name' => $name,
                'source' => 'whatsapp', 'ring_at' => now(), 'created_at' => now(),
            ]);
        }

        foreach ($this->posGet('recentCalls')->getData(true)['calls'] as $call) {
            $phone = \App\Services\PkPhone::normalize($call['phone']);
            $this->assertSame($expected[$phone], $call['match']['customer_id']);
            $this->assertSame("Lane {$phone}", $call['match']['address']);
        }
        DB::table('pos_customers')->insert([
            'company_id' => $company->id, 'name' => 'Another saved customer', 'phone' => '+92 334 0000111',
        ]);
        $calls = collect($this->posGet('recentCalls')->getData(true)['calls'])
            ->keyBy(fn ($call) => \App\Services\PkPhone::normalize($call['phone']));
        $this->assertCount(4, $calls);
        $this->assertNull($calls['923340000111']['match']);
        $this->assertTrue($calls['923340000111']['ambiguous']);
        $this->assertFalse($calls['923340000111']['inactive']);
        $this->assertSame($expected['923340000222'], $calls['923340000222']['match']['customer_id']);
    }

    public function test_delayed_recovery_does_not_move_an_older_call_above_the_current_ring(): void
    {
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);
        $now = now()->startOfSecond();
        foreach ([0, 480] as $delay) {
            $ids[] = DB::table('pos_caller_events')->insertGetId([
                'company_id' => $company->id, 'phone' => '923000000055', 'source' => 'sim',
                'ring_at' => $now->copy()->subSeconds($delay), 'created_at' => $now,
            ]);
        }
        $calls = $this->posGet('recentCalls')->getData(true)['calls'];
        $this->assertSame($ids, array_column($calls, 'id'));
        $this->assertSame($now->getTimestamp() * 1000, $calls[0]['at_ms']);
        $this->assertSame([$ids[0]], array_column($this->posGet('events')->getData(true)['events'], 'id'));
    }

    public function test_live_and_recent_calls_share_lan_identity_and_callback_status(): void
    {
        Schema::table('pos_caller_events', function (Blueprint $t) {
            $t->string('offline_uuid', 64)->nullable();
            $t->timestamp('called_back_at')->nullable();
        });
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);
        $uuid = '65baf410-7af0-4aaf-ad91-a3fe8e01d252';
        $backAt = now();
        DB::table('pos_caller_events')->insert([
            'company_id' => $company->id, 'phone' => '923000000055', 'source' => 'sim',
            'ring_at' => $backAt->copy()->subSeconds(15), 'created_at' => $backAt,
            'offline_uuid' => $uuid, 'called_back_at' => $backAt,
        ]);

        $live = $this->posGet('events')->getData(true)['events'];
        $recent = $this->posGet('recentCalls')->getData(true)['calls'];
        $this->assertCount(1, $live);
        $this->assertSame($live, $recent);
        $this->assertSame($uuid, $live[0]['uuid']);
        $this->assertTrue($live[0]['called_back']);
        $this->assertSame($backAt->format('h:i A'), $live[0]['called_back_at']);
    }

    public function test_live_and_recent_calls_keep_shared_inactive_and_unknown_numbers_distinct(): void
    {
        // The other fixtures also exercise legacy installations without is_active.
        Schema::table('pos_customers', fn (Blueprint $t) => $t->boolean('is_active')->default(true));
        $company = $this->makeCompany();
        $other = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);

        foreach ([
            [$company->id, '0300-0000011', true],
            [$company->id, '+92 300 0000011', false],
            [$company->id, '0300 0000022', false],
            [$other->id, '0300 0000033', false],
        ] as [$shop, $phone, $active]) {
            DB::table('pos_customers')->insert([
                'company_id' => $shop, 'phone' => $phone, 'is_active' => $active,
                'name' => 'Private profile', 'address' => 'Private address', 'khata_balance' => 111,
            ]);
        }
        $activeId = DB::table('pos_customers')->insertGetId([
            'company_id' => $company->id, 'phone' => '00923000000033', 'name' => 'Active customer',
        ]);
        foreach (['923000000011', '923000000022'] as $phone) {
            DB::table('pos_transactions')->insert([
                'company_id' => $company->id, 'customer_phone' => $phone, 'customer_name' => 'Private history',
                'status' => 'completed', 'total_amount' => 150, 'created_at' => now(),
            ]);
        }
        foreach (['923000000011', '923000000022', '923000000033', '923000000044', null] as $phone) {
            DB::table('pos_caller_events')->insert([
                'company_id' => $company->id, 'phone' => $phone, 'caller_name' => 'Incoming caller',
                'source' => $phone ? 'sim' : 'whatsapp', 'ring_at' => now(), 'created_at' => now(),
            ]);
        }

        foreach (['events' => 'events', 'recentCalls' => 'calls'] as $method => $key) {
            $rows = $this->posGet($method)->getData(true)[$key];
            $this->assertCount(5, $rows);
            $this->assertStringNotContainsString('Private', json_encode($rows, JSON_THROW_ON_ERROR));
            $calls = collect($rows)->keyBy(fn ($call) => $call['phone'] ?? 'name-only');
            $this->assertSame($activeId, $calls['0300-0000033']['match']['customer_id']);
            foreach (['0300-0000011', '0300-0000022', '0300-0000033', '0300-0000044', 'name-only'] as $number) {
                $this->assertNull($calls[$number]['uuid']);
                $this->assertFalse($calls[$number]['called_back']);
                $this->assertNull($calls[$number]['called_back_at']);
                $this->assertSame($number === '0300-0000011', $calls[$number]['ambiguous']);
                $this->assertSame($number === '0300-0000022', $calls[$number]['inactive']);
                $this->assertSame('Incoming caller', $calls[$number]['name']);
                if ($number !== '0300-0000033') {
                    $this->assertNull($calls[$number]['match']);
                }
            }
        }
    }

    public function test_calls_only_match_customers_by_the_full_number_in_the_current_company(): void
    {
        $company = $this->makeCompany();
        $otherCompany = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);

        $customerId = DB::table('pos_customers')->insertGetId([
            'company_id' => $company->id,
            'name' => 'Same Name',
            'phone' => '0300-0000001',
            'address' => 'First address',
        ]);
        DB::table('pos_customers')->insert([
            'company_id' => $otherCompany->id,
            'name' => 'Same Name',
            'phone' => '0300-0000002',
            'address' => 'Other company address',
        ]);
        foreach ([null, '923000000002', '923000000001'] as $phone) {
            DB::table('pos_caller_events')->insert([
                'company_id' => $company->id,
                'phone' => $phone,
                'caller_name' => 'Same Name',
                'source' => 'whatsapp',
                'ring_at' => now(),
                'created_at' => now(),
            ]);
        }

        foreach (['events' => 'events', 'recentCalls' => 'calls'] as $method => $key) {
            $data = $this->posGet($method)->getData(true);
            $calls = collect($data[$key])->mapWithKeys(fn (array $call) => [$call['phone'] ?? 'name-only' => $call]);
            $this->assertSame('Same Name', $calls['name-only']['name']);
            $this->assertNull($calls['name-only']['match']);
            $this->assertNull($calls['0300-0000002']['match']);
            $this->assertSame($customerId, $calls['0300-0000001']['match']['customer_id']);
            $this->assertSame('First address', $calls['0300-0000001']['match']['address']);
        }
    }

    // ─── 2b. Clearing handled calls (Task 1380) ──────────────────────────────

    private function posPost(string $method, array $body = []): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/pos/api/caller-clear', 'POST', $body);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        return app(PosCallerIdController::class)->{$method}($request);
    }

    public function test_cleared_call_leaves_the_list_and_the_poll_but_new_rings_still_arrive(): void
    {
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id, 'pos_cashier', 'cash@shop.test'); // cashier may clear

        $handled = DB::table('pos_caller_events')->insertGetId([
            'company_id' => $company->id, 'phone' => '923001112223', 'source' => 'sim',
            'ring_at' => now(), 'created_at' => now(),
        ]);
        $other = DB::table('pos_caller_events')->insertGetId([
            'company_id' => $company->id, 'phone' => '923004445556', 'source' => 'sim',
            'ring_at' => now(), 'created_at' => now(),
        ]);

        $res = $this->posPost('clearCalls', ['id' => $handled])->getData(true);
        $this->assertTrue($res['ok']);
        $this->assertSame(1, $res['cleared']);

        // Row kept (retention purge owns deletion), just flagged.
        $this->assertNotNull(DB::table('pos_caller_events')->where('id', $handled)->value('cleared_at'));

        // Gone from the list on EVERY counter; the untouched ring survives.
        $calls = $this->posGet('recentCalls')->getData(true)['calls'];
        $this->assertSame([$other], array_map(fn ($c) => (int) $c['id'], $calls));

        // Gone from the popup poll too — but the cursor still advances past it,
        // so a fresh ring after the cleared one is delivered normally.
        $poll = $this->posGet('events', ['after' => 0])->getData(true);
        $this->assertSame([$other], array_map(fn ($e) => (int) $e['id'], $poll['events']));
        $this->assertSame($other, (int) $poll['last_id']);

        $fresh = DB::table('pos_caller_events')->insertGetId([
            'company_id' => $company->id, 'phone' => '923007778889', 'source' => 'sim',
            'ring_at' => now(), 'created_at' => now(),
        ]);
        $poll = $this->posGet('events', ['after' => $other])->getData(true);
        $this->assertSame([$fresh], array_map(fn ($e) => (int) $e['id'], $poll['events']));
    }

    public function test_clear_all_empties_the_list_and_is_company_scoped(): void
    {
        $company = $this->makeCompany();
        $otherShop = $this->makeCompany(['name' => 'Other Shop']);
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);

        DB::table('pos_caller_events')->insert([
            ['company_id' => $company->id, 'phone' => '92300111', 'source' => 'sim', 'ring_at' => now(), 'created_at' => now()],
            ['company_id' => $company->id, 'phone' => '92300222', 'source' => 'sim', 'ring_at' => now(), 'created_at' => now()],
            ['company_id' => $otherShop->id, 'phone' => '92300333', 'source' => 'sim', 'ring_at' => now(), 'created_at' => now()],
        ]);

        $res = $this->posPost('clearCalls', ['all' => true])->getData(true);
        $this->assertSame(2, $res['cleared']);
        $this->assertSame([], $this->posGet('recentCalls')->getData(true)['calls']);
        // Another shop's ring is untouched.
        $this->assertNull(DB::table('pos_caller_events')->where('company_id', $otherShop->id)->value('cleared_at'));

        // Nothing to clear / no target → no silent success.
        $this->assertSame(422, $this->posPost('clearCalls', [])->getStatusCode());
    }

    public function test_clear_is_refused_when_caller_id_is_off_or_plan_locked(): void
    {
        $company = $this->makeCompany(['caller_id_enabled' => false]);
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);
        $id = DB::table('pos_caller_events')->insertGetId([
            'company_id' => $company->id, 'phone' => '92300111', 'source' => 'sim',
            'ring_at' => now(), 'created_at' => now(),
        ]);

        $this->assertSame(403, $this->posPost('clearCalls', ['id' => $id])->getStatusCode());

        DB::table('companies')->where('id', $company->id)->update(['caller_id_enabled' => true]);
        $this->lockPlan(Company::findOrFail($company->id));
        $this->assertSame(403, $this->posPost('clearCalls', ['id' => $id])->getStatusCode());
        $this->assertNull(DB::table('pos_caller_events')->where('id', $id)->value('cleared_at'));
    }

    // ─── 3. Repeat last order + khata ────────────────────────────────────────

    public function test_fbr_caller_uses_only_its_own_final_bills_and_products_within_the_active_branch(): void
    {
        Schema::create('fbr_pos_transactions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('invoice_mode')->nullable()->default('fbr');
            $t->string('status')->default('completed');
            $t->string('transaction_type')->default('sale');
            $t->decimal('total_amount', 12, 2);
            $t->timestamps();
        });
        Schema::create('fbr_pos_transaction_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('transaction_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->string('item_name');
            $t->string('deal_group')->nullable();
            $t->integer('loose_units')->nullable();
            $t->decimal('quantity', 12, 3)->default(1);
        });

        $company = $this->makeCompany();
        $other = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        app()->instance('currentBranchId', 7);
        $this->makeUser((int) $company->id);
        $phone = '923000000055';
        $customerId = DB::table('pos_customers')->insertGetId([
            'company_id' => $company->id, 'name' => 'Customer', 'phone' => $phone,
        ]);
        DB::table('pos_caller_events')->insert([
            'company_id' => $company->id, 'phone' => $phone, 'ring_at' => now(), 'created_at' => now(),
        ]);

        // Same transaction ID in each ledger. Choosing only the correct customer
        // is insufficient if the item lookup subsequently reads the wrong table.
        $sale = [
            'id' => 41, 'company_id' => $company->id, 'customer_id' => $customerId,
            'status' => 'completed', 'total_amount' => 800, 'created_at' => now()->subHour(),
        ];
        DB::table('pos_transactions')->insert($sale);
        DB::table('pos_transaction_items')->insert([
            'transaction_id' => 41, 'item_type' => 'service', 'item_id' => 19, 'item_name' => 'PRA service',
        ]);
        $fbr = array_replace($sale, ['branch_id' => 7, 'total_amount' => 350]);
        DB::table('fbr_pos_transactions')->insert($fbr);
        foreach ([
            ['id' => 42, 'company_id' => $other->id],
            ['id' => 43, 'branch_id' => 8],
            ['id' => 44, 'invoice_mode' => 'local'],
            ['id' => 45, 'status' => 'held'],
            ['id' => 46, 'transaction_type' => 'return', 'total_amount' => 25],
        ] as $override) {
            DB::table('fbr_pos_transactions')->insert(array_replace($fbr, ['created_at' => now()], $override));
        }
        foreach ([
            ['product_id' => 87, 'item_name' => 'FBR product', 'quantity' => 2],
            ['product_id' => 88, 'item_name' => 'Deal component', 'deal_group' => 'D1'],
            ['product_id' => 89, 'item_name' => 'Loose unit', 'loose_units' => 3],
            ['item_name' => 'Manual'],
        ] as $line) {
            DB::table('fbr_pos_transaction_items')->insert($line + ['transaction_id' => 41]);
        }

        foreach (['caller-events' => 'events', 'caller-recent' => 'calls'] as $endpoint => $key) {
            $match = $this->panelGet("fbrpos.api.$endpoint", ['branch_id' => 8])[$key][0]['match'];
            $this->assertSame(1, $match['visits']);
            $this->assertSame(325, $match['total_spent']);
            $this->assertSame(350, $match['last_order_amount']);
            $this->assertSame(800, $this->panelGet("pos.api.$endpoint", ['fbr' => 1])[$key][0]['match']['total_spent']);
        }

        $query = ['customer_id' => $customerId, 'expected_phone' => '0300-0000055', 'branch_id' => 8];
        $order = $this->panelGet('fbrpos.api.caller-last-order', $query);
        $this->assertSame([87], array_column($order['items'], 'item_id'));
        $this->assertSame('product', $order['items'][0]['item_type']);
        $this->assertSame('FBR product', $order['items'][0]['name']);
        $this->assertSame(2.0, (float) $order['items'][0]['quantity']);
        $this->assertSame(['Deal component', 'Loose unit', 'Manual'], $order['skipped']);
        $this->assertSame([19], array_column($this->panelGet('pos.api.caller-last-order', $query)['items'], 'item_id'));
        app()->instance('currentBranchId', -1);
        $this->assertSame([], $this->panelGet('fbrpos.api.caller-last-order', $query)['items']);
    }

    public function test_repeat_rechecks_the_saved_identity_without_expanding_id_only_history_to_walk_ins(): void
    {
        Schema::table('pos_customers', fn (Blueprint $t) => $t->boolean('is_active')->default(true));
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);
        $customer = ['company_id' => $company->id, 'phone' => '0300-0000055', 'name' => 'Customer'];
        $id = DB::table('pos_customers')->insertGetId($customer);
        $walkIn = DB::table('pos_transactions')->insertGetId([
            'company_id' => $company->id, 'customer_phone' => '923000000055',
            'status' => 'completed', 'total_amount' => 100, 'created_at' => now(),
        ]);
        DB::table('pos_transaction_items')->insert([
            'transaction_id' => $walkIn, 'item_type' => 'product', 'item_id' => 71, 'item_name' => 'Walk-in order',
        ]);
        $query = ['customer_id' => $id, 'expected_phone' => '+92 300 0000055'];
        $this->assertSame([], $this->posGet('lastOrder', $query)->getData(true)['items']);
        $this->assertSame(71, $this->posGet('lastOrder', ['phone' => $customer['phone']])->getData(true)['items'][0]['item_id']);

        DB::table('pos_customers')->where('id', $id)->update(['phone' => '0300-0000066']);
        $this->assertSame(409, $this->posGet('lastOrder', $query)->getStatusCode());
        DB::table('pos_customers')->where('id', $id)->update(['phone' => $customer['phone'], 'is_active' => false]);
        $this->assertSame(409, $this->posGet('lastOrder', ['customer_id' => $id])->getStatusCode());
        DB::table('pos_customers')->where('id', $id)->update(['is_active' => true]);
        DB::table('pos_customers')->insert(array_replace($customer, ['phone' => '00923000000055']));
        $this->assertSame(409, $this->posGet('lastOrder', $query)->getStatusCode());
    }

    public function test_last_order_returns_latest_completed_bill_lines(): void
    {
        $company = $this->makeCompany();
        app()->instance('currentCompanyId', (int) $company->id);
        $this->makeUser((int) $company->id);

        $custId = DB::table('pos_customers')->insertGetId([
            'company_id' => $company->id, 'name' => 'Ahmad', 'phone' => '923001234567',
            'khata_balance' => 450.40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $old = DB::table('pos_transactions')->insertGetId([
            'company_id' => $company->id, 'customer_id' => $custId, 'status' => 'completed',
            'total_amount' => 100, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
        ]);
        $latest = DB::table('pos_transactions')->insertGetId([
            'company_id' => $company->id, 'customer_id' => $custId, 'status' => 'completed',
            'total_amount' => 900, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);
        // A newer but NON-completed bill must be ignored.
        DB::table('pos_transactions')->insert([
            'company_id' => $company->id, 'customer_id' => $custId, 'status' => 'held',
            'total_amount' => 50, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('pos_transaction_items')->insert([
            ['transaction_id' => $old, 'item_type' => 'product', 'item_id' => 1, 'item_name' => 'Old Burger', 'quantity' => 1],
            ['transaction_id' => $latest, 'item_type' => 'product', 'item_id' => 7, 'item_name' => 'Zinger', 'quantity' => 2],
            ['transaction_id' => $latest, 'item_type' => 'service', 'item_id' => 3, 'item_name' => 'Delivery Svc', 'quantity' => 1],
            ['transaction_id' => $latest, 'item_type' => 'deal', 'item_id' => 9, 'item_name' => 'Mega Deal', 'quantity' => 1],
            ['transaction_id' => $latest, 'item_type' => 'manual', 'item_id' => null, 'item_name' => 'Extra Sauce', 'quantity' => 1],
        ]);

        $data = $this->posGet('lastOrder', ['customer_id' => $custId])->getData(true);
        $this->assertTrue($data['ok']);
        $this->assertSame(
            [['product', 7, 2.0], ['service', 3, 1.0]],
            array_map(fn ($i) => [$i['item_type'], $i['item_id'], (float) $i['quantity']], $data['items'])
        );
        $this->assertSame(['Mega Deal', 'Extra Sauce'], $data['skipped']);

        // Khata balance surfaces (int) in matchCustomer output via events path:
        $match = (new \ReflectionMethod(PosCallerIdController::class, 'matchCustomer'))
            ->invoke(app(PosCallerIdController::class), (int) $company->id, '923001234567');
        $this->assertSame(450, $match['khata_balance']);

        // Plan lock → 403.
        $this->lockPlan($company);
        $res = $this->posGet('lastOrder', ['customer_id' => $custId]);
        $this->assertSame(403, $res->getStatusCode());
    }
}
