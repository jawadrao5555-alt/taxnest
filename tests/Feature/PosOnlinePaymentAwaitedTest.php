<?php

namespace Tests\Feature;

use App\Services\PosBusinessDay;
use App\Services\PosFeatureService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "PAISAY ONLINE AA RAHAY HAIN" — the bill stays OPEN until someone sees the
 * money (owner batch, 26 Aug 2026).
 *
 * The counter prints a Proof Bill that says NOT PAID and then waits for cash.
 * When the customer says they will transfer the money online, two things must
 * be true or the shop loses the sale:
 *
 *   1. The slip must say ONLINE, not NOT PAID (proof-bill.blade.php).
 *   2. The bill must NOT be finalisable until a human at the counter confirms
 *      the transfer actually landed.
 *
 * Rule 2 is enforced on the SERVER — inside payOrder — precisely because the
 * sale screen is not the only way to close a bill: the table board tile, a
 * stale second tab and a crafted POST all reach the same endpoint. A
 * client-side "are you sure?" would leave every one of those doors open.
 *
 * This file drives the real endpoints over HTTP:
 *
 *   • POST /pos/restaurant/orders/{id}/online-payment — set / clear the mark.
 *   • POST /pos/restaurant/orders/{id}/pay            — refuse (422) without
 *     the confirmation, settle with it, and clear the mark on completion.
 *
 * NEVER "fix" a failure here by making the gate client-side, by turning the
 * mark into a new `status` value (held/preparing/ready drive the KDS, the
 * table board, the pending-bills tile and the day-close blocker), or by
 * letting recall + re-hold drop the mark — adding one bottle to the order
 * would then silently unlock the bill.
 *
 * Pattern: APP_ENV=testing + sqlite :memory: + minimal Schema::create, real
 * routes and middleware (same shape as PosKotOnFinalPayResponseTest, whose
 * payOrder schema this reuses). Company stays reporting-OFF (no network).
 *
 * Run:
 *   php vendor/bin/phpunit tests/Feature/PosOnlinePaymentAwaitedTest.php --testdox
 */
class PosOnlinePaymentAwaitedTest extends TestCase
{
    public function test_optional_cashier_approval_defaults_off_and_uses_current_database_policy(): void
    {
        (require database_path('migrations/2026_11_16_120000_create_pos_online_payment_policies_table.php'))->up();
        $companyId = $this->makeShop();
        $cashier = $this->makeCashier($companyId);
        DB::table('users')->where('id', $cashier->id)->update(['role' => 'employee', 'pos_role' => 'pos_cashier']);
        $cashier->refresh();
        $this->assertFalse(\App\Services\PosOnlinePaymentPolicy::requiresApproval($cashier, $companyId));
        DB::table('pos_online_payment_policies')->insert(['company_id' => $companyId, 'user_id' => $cashier->id, 'requires_approval' => true, 'updated_by' => $cashier->id]);
        $this->assertTrue(\App\Services\PosOnlinePaymentPolicy::requiresApproval($cashier, $companyId));
        $orderId = $this->makeOrder($companyId, ['online_payment_awaited_at' => now()]);
        $this->actingAs($cashier, 'pos')->postJson("/pos/restaurant/orders/{$orderId}/pay", ['payment_method' => 'cash', 'online_payment_confirmed' => true])->assertForbidden();
        $this->actingAs($cashier, 'pos')->postJson("/pos/restaurant/orders/{$orderId}/pay", ['payment_method' => 'qr_payment'])->assertForbidden();
        $this->assertSame(0, DB::table('pos_transactions')->count());
        $this->assertSame('held', DB::table('restaurant_orders')->find($orderId)->status);
        // Same authenticated object: no logout/login is needed after the admin changes policy.
        DB::table('pos_online_payment_policies')->update(['requires_approval' => false]);
        $this->assertFalse(\App\Services\PosOnlinePaymentPolicy::requiresApproval($cashier, $companyId));
        $this->assertTrue(\App\Services\PosOnlinePaymentPolicy::requiresApproval($cashier, $companyId + 100));
        DB::table('users')->where('id', $cashier->id)->update(['is_active' => false]);
        $this->assertTrue(\App\Services\PosOnlinePaymentPolicy::requiresApproval($cashier, $companyId));
    }

    public function test_only_company_admin_can_configure_cashier_policy_and_cannot_cross_company(): void
    {
        (require database_path('migrations/2026_11_16_120000_create_pos_online_payment_policies_table.php'))->up();
        $companyId = $this->makeShop();
        $cashier = $this->makeCashier($companyId);
        DB::table('users')->where('id', $cashier->id)->update(['role' => 'employee', 'pos_role' => 'pos_cashier']);
        $cashier->refresh();
        $this->actingAs($cashier, 'pos')->putJson("/pos/team/online-payment-policy/{$cashier->id}", ['requires_approval' => true]);
        $this->assertSame(0, DB::table('pos_online_payment_policies')->count());
        DB::table('users')->where('id', $cashier->id)->update(['role' => 'company_admin', 'pos_role' => 'pos_admin']);
        $admin = $cashier->fresh();
        $target = $this->makeCashier($companyId);
        DB::table('users')->where('id', $target->id)->update(['role' => 'employee', 'pos_role' => 'pos_cashier']);
        $target->refresh();
        $foreign = $this->makeCashier($this->makeShop());
        DB::table('users')->where('id', $admin->id)->update(['role' => 'employee', 'pos_role' => 'pos_admin']);
        $this->actingAs($admin->fresh(), 'pos')->putJson("/pos/team/online-payment-policy/{$target->id}", ['requires_approval' => true])->assertForbidden();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'company_admin']);
        $this->actingAs($admin, 'pos')->putJson("/pos/team/online-payment-policy/{$target->id}", ['requires_approval' => true])->assertRedirect();
        $this->assertTrue(\App\Services\PosOnlinePaymentPolicy::requiresApproval($target, $companyId));
        $this->assertFalse(\App\Services\PosOnlinePaymentPolicy::requiresApproval($admin, $companyId));
        foreach (['en', 'ur', 'rur'] as $locale) {
            app()->setLocale($locale);
            $html = view('pos.online-payment-policy', ['cashiers' => collect([$target]), 'enabled' => [$target->id]])->render();
            $this->assertStringContainsString(e(__('online_payment_policy.title')), $html);
            $this->assertStringNotContainsString('online_payment_policy.title', $html);
            $this->assertStringNotContainsString('type="password"', $html);
        }
        $this->actingAs($admin, 'pos')->putJson("/pos/team/online-payment-policy/{$foreign->id}", ['requires_approval' => true])->assertNotFound();
        $created = DB::table('pos_online_payment_policies')->where('user_id', $target->id)->value('created_at');
        $this->travel(1)->minute();
        $this->putJson("/pos/team/online-payment-policy/{$target->id}", ['requires_approval' => false])->assertRedirect();
        $this->assertFalse(\App\Services\PosOnlinePaymentPolicy::requiresApproval($target, $companyId));
        $this->assertSame(1, DB::table('pos_online_payment_policies')->count());
        $this->assertDatabaseHas('pos_online_payment_policies', ['user_id' => $target->id, 'created_at' => $created]);
    }

    public function test_silent_proof_queue_preserves_selected_method_and_does_not_reuse_another_method(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->timestamp('agent_last_seen')->nullable();
            $t->text('pos_printer_settings')->nullable();
        });
        Schema::create('pos_print_jobs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('type');
            $t->string('target_printer'); $t->string('device_uid')->nullable();
            $t->unsignedBigInteger('restaurant_order_id'); $t->string('render_query')->nullable();
            $t->string('status'); $t->unsignedBigInteger('created_by'); $t->timestamps();
            $t->uuid('print_attempt_uuid')->nullable();
            $t->unique(['company_id', 'print_attempt_uuid']);
        });
        $companyId = $this->makeShop(['agent_enabled' => true, 'agent_last_seen' => now(),
            'pos_printer_settings' => json_encode(['silent_print_enabled' => true, 'receipt_printer' => 'Fictional Receipt'])]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);
        $ids = [];
        $attempts = [];
        foreach (['cash', 'card', 'cash'] as $method) {
            $attempt = $attempts[] = (string) \Illuminate\Support\Str::uuid();
            $response = $this->actingAs($user, 'pos')->postJson('/pos/api/print-jobs', [
                'type' => 'proof', 'restaurant_order_id' => $orderId, 'proof_payment_method' => $method,
                'print_attempt_uuid' => $attempt,
                'proof_fee' => 1, // Untrusted client data must not affect a saved fee.
            ])->assertOk()->assertJson(['success' => true]);
            $ids[] = $response->json('job_id');
            $this->assertSame('payment_method='.$method.'&proof_fee=0&proof_online_marked=0',
                DB::table('pos_print_jobs')->find(end($ids))->render_query);
        }
        $this->assertCount(3, array_unique($ids));
        DB::table('pos_print_jobs')->where('id', $ids[0])->update(['status' => 'completed']);
        $this->actingAs($user, 'pos')->postJson('/pos/api/print-jobs', [
            'type' => 'proof', 'restaurant_order_id' => $orderId, 'proof_payment_method' => 'cash',
            'print_attempt_uuid' => $attempts[0],
        ])->assertOk()->assertJson(['job_id' => $ids[0], 'deduped' => true]);
        $this->postJson('/pos/api/print-jobs', [
            'type' => 'proof', 'restaurant_order_id' => $orderId, 'proof_payment_method' => 'card',
            'print_attempt_uuid' => $attempts[0],
        ])->assertConflict()->assertJson(['reason' => 'idempotency_conflict']);
        $this->assertSame(3, DB::table('pos_print_jobs')->count());
        $this->assertSame('held', DB::table('restaurant_orders')->find($orderId)->status);
    }

    public function test_browser_and_sessionless_agent_proofs_match_with_and_without_ims_fee(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->timestamp('agent_last_seen')->nullable();
            $t->string('agent_api_key')->nullable();
            $t->text('pos_printer_settings')->nullable();
        });
        Schema::create('pos_print_jobs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('type');
            $t->string('target_printer'); $t->string('device_uid')->nullable();
            $t->unsignedBigInteger('restaurant_order_id'); $t->string('render_query')->nullable();
            $t->unsignedBigInteger('transaction_id')->nullable(); $t->text('printed_item_ids')->nullable();
            $t->string('status'); $t->unsignedBigInteger('created_by'); $t->timestamps();
            $t->string('claim_token')->nullable(); $t->timestamp('content_fetched_at')->nullable();
            $t->unsignedInteger('attempts')->default(0); $t->text('error')->nullable();
        });
        foreach ([
            '2026_11_02_120000_create_pos_di_sandbox_submissions_table',
            '2026_11_03_100000_create_pos_di_sandbox_profiles_table',
            '2026_11_03_120000_add_environments_to_pos_di_reporting',
            '2026_11_03_150000_create_pos_fbr_integration_evidence',
            '2026_11_04_160000_create_pos_federal_automation',
            '2026_11_05_080000_add_pra_ims_service_fee',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
        config(['pra_di_sandbox.production_enabled' => true, 'pra_di_sandbox.automatic_enabled' => true,
            'pra_di_sandbox.paid_addon_policy_starts_at' => null]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $agentKey = str_repeat('f', 64);
        $companyId = $this->makeShop(['status' => 'approved', 'agent_enabled' => true, 'agent_last_seen' => now(),
            'agent_api_key' => $agentKey, 'pra_reporting_enabled' => true,
            'pos_tax_rate_cash' => 16, 'pos_tax_rate_card' => 8,
            'pos_printer_settings' => json_encode(['silent_print_enabled' => true, 'receipt_printer' => 'Fictional Receipt'])]);
        $cashier = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, ['subtotal' => 320, 'tax_amount' => 51, 'total_amount' => 371]);
        DB::table('restaurant_order_items')->where('order_id', $orderId)->update(['unit_price' => 320, 'subtotal' => 320]);
        $before = (array) DB::table('restaurant_orders')->find($orderId);
        \App\Models\PosImsProfile::create([
            'company_id' => $companyId, 'enabled' => true, 'environment' => 'production',
            'connection_mode' => 'cloud', 'production_pos_id' => 209999,
            'production_token' => 'fictional-proof-token', 'production_confirmed_at' => now(),
        ]);
        $rule = \App\Models\PosFederalRule::create([
            'company_id' => $companyId, 'channel' => 'ims', 'environment' => 'production',
            'enabled' => true, 'version' => 1, 'mapping' => [],
            'reviewed_by' => $cashier->id, 'reviewed_at' => now(),
        ]);
        $headers = ['Authorization' => 'Bearer '.$agentKey];
        $ids = [];
        foreach ([1, 0] as $fee) {
            $rule->update(['enabled' => $fee === 1]);
            $this->assertSame((float) $fee, \App\Services\PosImsFee::quote($companyId));
            foreach ([['cash', 'CASH', 51, 371], ['card', 'CARD', 26, 346], ['cash', 'CASH', 51, 371]] as [$method, $label, $tax, $total]) {
                $browser = $this->actingAs($cashier, 'pos')
                    ->get("/pos/restaurant/orders/{$orderId}/proof-bill?payment_method={$method}")->assertOk();
                $job = $this->postJson('/pos/api/print-jobs', [
                    'type' => 'proof', 'restaurant_order_id' => $orderId, 'proof_payment_method' => $method,
                ])->assertOk()->json('job_id');
                $ids[] = $job;
                auth('pos')->forgetUser();
                $this->app['session']->flush();
                \Illuminate\Support\Facades\Auth::forgetGuards();
                $this->assertNull(auth('pos')->user());
                $claim = $this->getJson('/api/agent/print-jobs', $headers)
                    ->assertOk()->assertJsonPath('jobs.0.id', $job)->json('jobs.0.claim_token');
                $agent = $this->getJson("/api/agent/print-jobs/{$job}/content", $headers + ['X-Print-Claim-Token' => $claim])
                    ->assertOk();
                foreach ([$browser, $agent] as $response) {
                    $response->assertSee($label)->assertSee('Rs '.$tax)->assertSee('Rs '.($total + $fee))
                        ->assertDontSee(__('pos.proof_online_awaited'));
                }
                $this->assertSame($before, (array) DB::table('restaurant_orders')->find($orderId));
            }
        }
        $this->assertCount(6, array_unique($ids));
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertDatabaseCount('pos_payments', 0);
        $this->assertDatabaseCount('pos_federal_outbox', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_proof_bill_requotes_each_selected_method_without_changing_the_held_order(): void
    {
        $companyId = $this->makeShop(['pos_tax_rate_cash' => 16, 'pos_tax_rate_card' => 8]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, ['subtotal' => 320, 'tax_amount' => 51, 'total_amount' => 371]);
        DB::table('restaurant_order_items')->where('order_id', $orderId)->update(['unit_price' => 320, 'subtotal' => 320]);
        $before = (array) DB::table('restaurant_orders')->find($orderId);

        foreach (['card' => '346', 'cash' => '371', 'debit_card' => '346'] as $method => $amount) {
            $this->actingAs($user, 'pos')->get("/pos/restaurant/orders/{$orderId}/proof-bill?payment_method={$method}")
                ->assertOk()->assertSee('Rs '.$amount)
                ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
            $this->assertSame($before, (array) DB::table('restaurant_orders')->find($orderId));
        }
        $this->assertSame(0, DB::table('pos_transactions')->count());
        $foreign = $this->makeOrder($this->makeShop());
        $this->actingAs($user, 'pos')->getJson("/pos/restaurant/orders/{$foreign}/proof-bill?payment_method=card")->assertNotFound();
        $this->actingAs($user, 'pos')->getJson("/pos/restaurant/orders/{$orderId}/proof-bill?payment_method=invalid")->assertUnprocessable();
    }

    public function test_online_mark_must_be_cleared_before_cash_and_card_proofs_and_never_settles_order(): void
    {
        $companyId = $this->makeShop(['pos_tax_rate_cash' => 16, 'pos_tax_rate_card' => 8]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, ['subtotal' => 320, 'tax_amount' => 51, 'total_amount' => 371]);
        DB::table('restaurant_order_items')->where('order_id', $orderId)->update(['unit_price' => 320, 'subtotal' => 320]);

        $first = $this->mark($orderId, $user, true)->assertOk();
        $stamp = $first->json('online_payment_awaited_at');
        $url = "/pos/restaurant/orders/{$orderId}";
        foreach (['cash', 'card'] as $staleMethod) {
            $this->actingAs($user, 'pos')->get($url."/proof-bill?payment_method={$staleMethod}")
                ->assertOk()->assertSee(__('pos.proof_online_method'))->assertSee(__('pos.proof_online_awaited'));
        }

        $this->postJson($url.'/online-payment', [
            'awaited' => false, 'expected_awaited_at' => '2020-01-01T00:00:00.000000Z',
        ])->assertConflict()->assertJson(['code' => 'online_mark_changed']);
        $this->assertNotNull($this->awaitedAt($orderId));
        $this->postJson($url.'/online-payment', ['awaited' => false, 'expected_awaited_at' => $stamp,
            'expected_mark_revision' => $first->json('online_payment_mark_revision')])
            ->assertOk()->assertJson(['awaited' => false]);
        $before = (array) DB::table('restaurant_orders')->find($orderId);

        foreach ([['cash', 'CASH', '371'], ['card', 'CARD', '346'], ['cash', 'CASH', '371']] as [$method, $label, $total]) {
            $this->get($url."/proof-bill?payment_method={$method}")
                ->assertOk()->assertSee($label)->assertSee('Rs '.$total)->assertDontSee(__('pos.proof_online_awaited'));
        }
        $this->assertSame($before, (array) DB::table('restaurant_orders')->find($orderId));
        $this->assertSame('held', $before['status']);
        $this->assertSame(0, DB::table('pos_transactions')->count());
    }

    protected function setUp(): void
    {
        parent::setUp();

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
            $t->boolean('restaurant_mode')->default(true);
            $t->boolean('kot_on_final_if_unsent')->default(false);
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
            // The feature under test — same shape as the live migration.
            $t->timestamp('online_payment_awaited_at')->nullable();
            $t->uuid('online_payment_mark_revision')->nullable();
            $t->unsignedBigInteger('online_payment_marked_by')->nullable();
            $t->text('kitchen_notes')->nullable();
            $t->string('kitchen_status')->nullable();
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

    private function makeShop(array $attrs = []): int
    {
        $companyId = (int) DB::table('companies')->insertGetId(array_merge([
            'name' => 'Online Adaigi Co',
            'product_type' => 'pos',
            'status' => 'active',
            'company_status' => 'active',
            'is_internal_account' => true,
            'pra_reporting_enabled' => false,
            'agent_enabled' => false,
            'pra_connection_mode' => 'cloud',
            'pra_environment' => 'sandbox',
            'inventory_enabled' => false,
            'restaurant_mode' => true,
            'feature_flags' => json_encode(['tables' => true, 'kot' => true, 'kitchen' => true]),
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
            'invoice_limit' => -1,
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
            'name' => 'Counter Wala',
            'email' => 'owner' . $companyId . '-' . (++$seq) . '@taxnest.test',
            'password' => bcrypt('Secret@12345'),
            'company_id' => $companyId,
            'role' => 'company_admin',
            'is_active' => true,
            'language' => 'en',
            'pra_reporting_enabled' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return \App\Models\User::find($id);
    }

    /** A held dine-in order on a table, one 100-rupee line. */
    private function makeOrder(int $companyId, array $attrs = []): int
    {
        $tableId = (int) DB::table('restaurant_tables')->insertGetId([
            'company_id' => $companyId,
            'table_number' => '02',
            'status' => 'occupied',
            'is_active' => true,
            'occupied_since' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderId = (int) DB::table('restaurant_orders')->insertGetId(array_merge([
            'company_id' => $companyId,
            'order_number' => 'ORD-' . uniqid(),
            'table_id' => $tableId,
            'order_type' => 'dine_in',
            'status' => 'held',
            'source' => 'pos',
            'customer_name' => 'Bilal',
            'customer_phone' => '03001234567',
            'subtotal' => 100,
            'discount_type' => 'amount',
            'discount_value' => 0,
            'discount_amount' => 0,
            'total_amount' => 100,
            'kot_sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));

        DB::table('restaurant_order_items')->insert([
            'order_id' => $orderId,
            'item_type' => 'product',
            'item_id' => 9001,
            'item_name' => 'Chicken Karahi',
            'quantity' => 1,
            'unit_price' => 100,
            'subtotal' => 100,
            'is_tax_exempt' => false,
            'item_discount_type' => 'percentage',
            'item_discount_value' => 0,
            'item_discount_amount' => 0,
            'kot_printed_at' => now(),
            'kot_batch_no' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function mark(int $orderId, \App\Models\User $user, bool $awaited)
    {
        return $this->actingAs($user, 'pos')
            ->postJson("/pos/restaurant/orders/{$orderId}/online-payment", $awaited ? ['awaited' => true] : [
                'awaited' => false,
                'expected_awaited_at' => \Illuminate\Support\Carbon::parse($this->awaitedAt($orderId))->toJSON(),
                'expected_mark_revision' => DB::table('restaurant_orders')->where('id', $orderId)->value('online_payment_mark_revision'),
            ]);
    }

    private function pay(int $orderId, \App\Models\User $user, array $body = [])
    {
        return $this->actingAs($user, 'pos')
            ->postJson("/pos/restaurant/orders/{$orderId}/pay", array_merge([
                'payment_method' => 'cash',
            ], $body));
    }

    private function awaitedAt(int $orderId): ?string
    {
        return DB::table('restaurant_orders')->where('id', $orderId)->value('online_payment_awaited_at');
    }

    // ── 1. the mark itself ──────────────────────────────────────────────────

    public function test_counter_can_mark_and_unmark_an_order_as_waiting_on_an_online_transfer(): void
    {
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);

        $on = $this->mark($orderId, $user, true);
        $on->assertOk()->assertJson(['success' => true, 'awaited' => true]);
        $this->assertNotNull($this->awaitedAt($orderId), 'the mark must survive in the database, not just the response');
        $this->assertSame(
            $user->id,
            (int) DB::table('restaurant_orders')->where('id', $orderId)->value('online_payment_marked_by'),
            'the shop must be able to see WHO promised the transfer'
        );

        $off = $this->mark($orderId, $user, false);
        $off->assertOk()->assertJson(['success' => true, 'awaited' => false]);
        $this->assertNull($this->awaitedAt($orderId));
    }

    public function test_same_second_replacement_cannot_be_cleared_by_a_stale_counter(): void
    {
        $this->freezeSecond();
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);
        $first = $this->mark($orderId, $user, true)->assertOk();
        $second = $this->mark($orderId, $user, true)->assertOk();
        $stamp = $first->json('online_payment_awaited_at');
        $this->assertSame($stamp, $second->json('online_payment_awaited_at'));
        $this->assertNotSame($first->json('online_payment_mark_revision'), $second->json('online_payment_mark_revision'));
        $this->postJson("/pos/restaurant/orders/{$orderId}/online-payment", [
            'awaited' => false, 'expected_awaited_at' => $stamp,
            'expected_mark_revision' => $first->json('online_payment_mark_revision'),
        ])->assertConflict()->assertJson(['online_payment_mark_revision' => $second->json('online_payment_mark_revision')]);
        $this->assertNotNull($this->awaitedAt($orderId));
        $this->mark($orderId, $user, false)->assertOk();
        $this->assertNull($this->awaitedAt($orderId));
    }

    public function test_marking_an_order_from_another_shop_is_refused(): void
    {
        $mineId = $this->makeShop();
        $user = $this->makeCashier($mineId);
        $theirsId = $this->makeShop(['name' => 'Doosri Dukan']);
        $foreignOrder = $this->makeOrder($theirsId);

        $this->mark($foreignOrder, $user, true)->assertStatus(404);
        $this->assertNull($this->awaitedAt($foreignOrder));
    }

    // ── 2. the gate: no confirmation, no final bill ─────────────────────────

    public function test_a_marked_order_refuses_to_go_final_until_the_counter_confirms(): void
    {
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);
        $this->mark($orderId, $user, true)->assertOk();

        $res = $this->pay($orderId, $user);

        $res->assertStatus(422)->assertJson(['success' => false, 'code' => 'online_payment_awaited']);
        $this->assertSame(
            'held',
            DB::table('restaurant_orders')->where('id', $orderId)->value('status'),
            'a refused pay must leave the order open — the table is still occupied'
        );
        $this->assertSame(
            0,
            (int) DB::table('pos_transactions')->where('company_id', $companyId)->count(),
            'no bill may exist for money nobody has seen'
        );
    }

    public function test_confirming_the_transfer_settles_the_bill_and_clears_the_mark(): void
    {
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);
        $this->mark($orderId, $user, true)->assertOk();

        $res = $this->pay($orderId, $user, ['payment_method' => 'online', 'online_payment_confirmed' => true]);

        $res->assertOk()->assertJson(['success' => true]);
        $this->assertSame('completed', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));
        $this->assertNull(
            $this->awaitedAt($orderId),
            'once the bill is final the wait is over — a leftover mark would haunt reports and reprints'
        );
        $this->assertSame(
            1,
            (int) DB::table('pos_transactions')->where('company_id', $companyId)->count()
        );
        $this->assertSame(
            'qr_payment',
            DB::table('pos_transactions')->where('company_id', $companyId)->value('payment_method'),
            'a confirmed online transfer must stay online instead of being recollected as Cash/Card'
        );
    }

    public function test_an_unmarked_order_still_pays_in_one_step(): void
    {
        // The gate must be invisible to every ordinary cash bill.
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);

        $this->pay($orderId, $user)->assertOk()->assertJson(['success' => true]);
        $this->assertSame('completed', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));
    }

    public function test_the_mark_cannot_be_set_on_an_order_that_is_already_paid(): void
    {
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);
        $this->pay($orderId, $user)->assertOk();

        $this->mark($orderId, $user, true)->assertStatus(404);
        $this->assertNull($this->awaitedAt($orderId));
    }

    // ── 3. the OTHER door: a waiter's order settled at the counter ──────────
    //
    // payOrder is NOT the only way a restaurant order goes final. A waiter's
    // order is loaded into the cashier's cart and rung up through
    // /pos/invoice/store, and the sale screen has a client fallback that calls
    // the incoming-orders complete endpoint. A gate on payOrder alone would let
    // a marked bill walk straight out through either of those.

    private function settleAtCounter(int $orderId, \App\Models\User $user, array $body = [])
    {
        return $this->actingAs($user, 'pos')->postJson('/pos/invoice/store', array_merge([
            'items' => [[
                'type' => 'product',
                'item_id' => null,
                '_manual' => true,
                'name' => 'Chicken Karahi',
                'quantity' => 1,
                'unit_price' => 100,
                'is_tax_exempt' => false,
            ]],
            'payment_method' => 'cash',
            'discount_type' => 'amount',
            'discount_value' => 0,
            'incoming_order_id' => $orderId,
        ], $body));
    }

    public function test_a_marked_waiter_order_cannot_be_rung_up_at_the_counter_without_confirmation(): void
    {
        $companyId = $this->makeShop(['pos_tax_rate_card' => 8.00]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [
            'source' => 'waiter',
            'subtotal' => 320,
            'total_amount' => 371,
        ]);
        DB::table('restaurant_order_items')->where('order_id', $orderId)->update([
            'unit_price' => 320,
            'subtotal' => 320,
        ]);
        $this->mark($orderId, $user, true)->assertOk();

        $res = $this->settleAtCounter($orderId, $user);

        $res->assertStatus(422)->assertJson([
            'success' => false,
            'code' => 'online_payment_awaited',
            'online_total_amount' => 346,
        ]);
        $this->assertSame('held', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));
        $this->assertSame(
            0,
            (int) DB::table('pos_transactions')->where('company_id', $companyId)->count(),
            'the gate must refuse BEFORE a bill exists — no orphan transaction'
        );
    }

    public function test_confirming_the_transfer_lets_the_counter_ring_up_the_waiter_order(): void
    {
        $companyId = $this->makeShop();
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, ['source' => 'waiter']);
        $this->mark($orderId, $user, true)->assertOk();

        $res = $this->settleAtCounter($orderId, $user, ['online_payment_confirmed' => true]);

        $res->assertOk()->assertJson(['success' => true, 'waiter_order_settled' => true]);
        $this->assertSame('completed', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));
        $this->assertNull($this->awaitedAt($orderId), 'settling a marked waiter order must end the wait too');
        $this->assertSame(
            'qr_payment',
            DB::table('pos_transactions')->where('company_id', $companyId)->value('payment_method'),
            'even an old counter tab posting cash must preserve the confirmed online payment state'
        );
    }

    public function test_the_client_fallback_complete_endpoint_is_gated_as_well(): void
    {
        $companyId = $this->makeShop(['pos_tax_rate_card' => 8.00]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [
            'source' => 'waiter',
            'subtotal' => 320,
            'total_amount' => 371,
        ]);
        DB::table('restaurant_order_items')->where('order_id', $orderId)->update([
            'unit_price' => 320,
            'subtotal' => 320,
        ]);
        $this->mark($orderId, $user, true)->assertOk();

        // A bill that exists but has NOT been linked to the order yet — exactly
        // what the fallback carries when the store response missed the link.
        $txnId = (int) DB::table('pos_transactions')->insertGetId([
            'company_id' => $companyId,
            'invoice_number' => 'L001',
            'status' => 'completed',
            'invoice_mode' => 'local',
            'total_amount' => 100,
            'payment_method' => 'cash',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $blocked = $this->actingAs($user, 'pos')
            ->postJson("/pos/api/incoming-orders/{$orderId}/complete", ['transaction_id' => $txnId]);

        $blocked->assertStatus(422)->assertJson([
            'success' => false,
            'code' => 'online_payment_awaited',
            'online_total_amount' => 346,
        ]);
        $this->assertSame('held', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));

        $allowed = $this->actingAs($user, 'pos')
            ->postJson("/pos/api/incoming-orders/{$orderId}/complete", [
                'transaction_id' => $txnId,
                'online_payment_confirmed' => true,
            ]);

        $allowed->assertOk()->assertJson(['success' => true]);
        $this->assertSame('completed', DB::table('restaurant_orders')->where('id', $orderId)->value('status'));
        $this->assertNull($this->awaitedAt($orderId));
    }

    public function test_online_quote_matches_the_total_stored_by_final_payment(): void
    {
        $companyId = $this->makeShop([
            'pos_tax_rate_cash' => 16.00,
            'pos_tax_rate_card' => 8.00,
        ]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId, [
            'subtotal' => 320,
            'total_amount' => 371,
        ]);
        DB::table('restaurant_order_items')->where('order_id', $orderId)->update([
            'unit_price' => 320,
            'subtotal' => 320,
        ]);

        $quote = $this->actingAs($user, 'pos')
            ->getJson("/pos/restaurant/orders/{$orderId}/payment-quote?payment_method=qr_payment")
            ->assertOk()
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
            ->assertJson([
                'success' => true,
                'order_id' => $orderId,
                'payment_method' => 'qr_payment',
                'tax_rate' => 8,
                'subtotal' => 320,
                'tax_amount' => 26,
                'total_amount' => 346,
            ]);

        $this->mark($orderId, $user, true)->assertOk();
        $this->pay($orderId, $user)
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'code' => 'online_payment_awaited',
                'online_total_amount' => 346,
            ]);

        $this->pay($orderId, $user, [
            'payment_method' => 'cash',
            'online_payment_confirmed' => true,
        ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $transactionId = DB::table('restaurant_orders')->where('id', $orderId)->value('pos_transaction_id');
        $this->assertNotNull($transactionId);
        $transaction = DB::table('pos_transactions')->where('id', $transactionId)->first();
        $this->assertSame('qr_payment', $transaction->payment_method);
        $this->assertSame(346.0, (float) $transaction->total_amount);
    }

    public function test_cash_quote_and_retry_return_the_original_table_tender_and_change(): void
    {
        $companyId = $this->makeShop(['pos_tax_rate_cash' => 16, 'pos_tax_rate_card' => 8]);
        $user = $this->makeCashier($companyId);
        $orderId = $this->makeOrder($companyId);

        $this->actingAs($user, 'pos')
            ->getJson("/pos/restaurant/orders/{$orderId}/payment-quote?payment_method=cash")
            ->assertOk()
            ->assertJson([
                'payment_method' => 'cash',
                'total_amount' => 116,
                'counter_cash_due' => 116,
                'delivery_collection_mode' => 'counter',
            ]);

        $original = $this->pay($orderId, $user, ['pay_uuid' => 'table-cash-1', 'cash_received' => 200])
            ->assertOk()
            ->assertJson(['payment_method' => 'cash', 'total_amount' => 116, 'cash_received' => 200, 'change_due' => 84]);

        $this->pay($orderId, $user, ['pay_uuid' => 'table-cash-1', 'cash_received' => 230])
            ->assertOk()
            ->assertJson([
                'transaction_id' => $original->json('transaction_id'),
                'cash_received' => 200,
                'change_due' => 84,
            ]);
        $this->assertSame(1, DB::table('pos_transactions')->count());
    }

    public function test_optional_table_tender_preserves_the_cash_shortfall_policy(): void
    {
        $companyId = $this->makeShop(['pos_tax_rate_cash' => 16]);
        $user = $this->makeCashier($companyId);
        $shortOrder = $this->makeOrder($companyId);
        $blankOrder = $this->makeOrder($companyId);
        $cardOrder = $this->makeOrder($companyId);

        $this->pay($shortOrder, $user, ['cash_received' => 100])
            ->assertOk()
            ->assertJson(['total_amount' => 116, 'cash_received' => 100, 'change_due' => 0]);
        $this->pay($blankOrder, $user)
            ->assertOk()
            ->assertJson(['cash_received' => 116, 'change_due' => 0]);
        $this->pay($cardOrder, $user, ['payment_method' => 'card', 'cash_received' => 200])
            ->assertOk()
            ->assertJson(['payment_method' => 'debit_card'])
            ->assertJsonMissingPath('cash_received');
    }

    public function test_quote_and_final_payment_stay_equal_across_tax_modes_with_discount_and_exempt_items(): void
    {
        foreach (['exclusive', 'inclusive', 'inclusive_card_save'] as $index => $pricingMode) {
            $companyId = $this->makeShop([
                'name' => 'Tax Mode Shop ' . $index,
                'pos_tax_inclusive' => $pricingMode !== 'exclusive',
                'pos_tax_pricing_mode' => $pricingMode,
                'pos_tax_rate_cash' => 16.00,
                'pos_tax_rate_card' => 8.00,
            ]);
            $user = $this->makeCashier($companyId);
            $orderId = $this->makeOrder($companyId, [
                'subtotal' => 370,
                'discount_type' => 'amount',
                'discount_value' => 37,
                'discount_amount' => 37,
                'total_amount' => 333,
            ]);
            DB::table('restaurant_order_items')->where('order_id', $orderId)->update([
                'unit_price' => 300,
                'subtotal' => 300,
            ]);
            DB::table('restaurant_order_items')->insert([
                'order_id' => $orderId,
                'item_type' => 'product',
                'item_id' => 9002 + $index,
                'item_name' => 'Tax Exempt Item',
                'quantity' => 1,
                'unit_price' => 70,
                'subtotal' => 70,
                'is_tax_exempt' => true,
                'item_discount_type' => 'percentage',
                'item_discount_value' => 0,
                'item_discount_amount' => 0,
                'kot_printed_at' => now(),
                'kot_batch_no' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $quoteResponse = $this->actingAs($user, 'pos')
                ->getJson("/pos/restaurant/orders/{$orderId}/payment-quote?payment_method=qr_payment")
                ->assertOk()
                ->assertJson([
                    'success' => true,
                    'payment_method' => 'qr_payment',
                ]);
            $quote = $quoteResponse->json();

            $this->pay($orderId, $user, ['payment_method' => 'qr_payment'])
                ->assertOk()
                ->assertJson(['success' => true]);

            $transactionId = DB::table('restaurant_orders')->where('id', $orderId)->value('pos_transaction_id');
            $transaction = DB::table('pos_transactions')->where('id', $transactionId)->first();
            $this->assertSame(
                (float) $quote['total_amount'],
                (float) $transaction->total_amount,
                "final total drifted from {$pricingMode} quote"
            );
            $this->assertSame(
                (float) $quote['tax_amount'],
                (float) $transaction->tax_amount,
                "final tax drifted from {$pricingMode} quote"
            );
        }
    }

    public function test_payment_quote_cannot_read_another_shops_order(): void
    {
        $mineId = $this->makeShop();
        $user = $this->makeCashier($mineId);
        $theirsId = $this->makeShop(['name' => 'Doosri Dukan']);
        $foreignOrder = $this->makeOrder($theirsId);

        $this->actingAs($user, 'pos')
            ->getJson("/pos/restaurant/orders/{$foreignOrder}/payment-quote?payment_method=qr_payment")
            ->assertNotFound();

        $completedOrder = $this->makeOrder($mineId, ['status' => 'completed']);
        $this->actingAs($user, 'pos')
            ->getJson("/pos/restaurant/orders/{$completedOrder}/payment-quote?payment_method=qr_payment")
            ->assertNotFound();
    }

    /**
     * The occupied-table popup must offer the marked order's direct route without
     * turning the UI into a client-side approval.  Keep this small rendering
     * contract beside the endpoint invariants above: boardOnlinePayment starts
     * boardFinalPay, which reaches the server's existing 422 confirmation gate.
     */
    public function test_marked_table_popup_offers_direct_online_payment_through_the_server_gated_flow(): void
    {
        $saleScreen = file_get_contents(base_path('resources/views/pos/universal.blade.php'));

        $this->assertStringContainsString("'/payment-quote?payment_method=qr_payment'", $saleScreen);
        $this->assertStringContainsString("cache: 'no-store'", $saleScreen);
        $this->assertStringContainsString('x-text="window.TXT.online_payment_prefix + boardOnlineQuoteText()"', $saleScreen);
        $this->assertStringContainsString('x-text="boardOnlineQuoteText()"', $saleScreen);
        $this->assertStringContainsString(':disabled="boardBusy || !boardOnlineQuoteReady()"', $saleScreen);
        $this->assertStringContainsString('{{ __(\'pos.online_quote_retry\') }}', $saleScreen);
        $this->assertStringContainsString('boardOnlineQuoteSeq', $saleScreen);
        $this->assertStringContainsString('Number(this.boardMenuTable.order.id) !== quoteOrderId', $saleScreen);
        $this->assertStringContainsString('Number(errData.online_total_amount ?? savedTotal', $saleScreen);
        $this->assertStringContainsString('x-text="boardConfirmAmountText()"', $saleScreen);
        $this->assertStringNotContainsString(
            "x-text=\"'Online Payment — Rs ' + Math.round(boardMenuTable.order.total_amount || 0).toLocaleString()\"",
            $saleScreen
        );
        $this->assertStringContainsString('async boardOnlinePayment()', $saleScreen);
        $this->assertStringContainsString("await this.boardFinalPay('qr_payment');", $saleScreen);
        $this->assertStringContainsString('online_payment_confirmed', $saleScreen);
    }
}
