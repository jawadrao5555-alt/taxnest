<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\AdminUser;
use App\Models\Company;
use App\Services\SubscriptionAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * SMOKE-LOCK — Admin company create/edit and subscription-assign forms
 * must never silently fail.
 *
 * Companion to AdminActionPostsSmokeTest (action buttons) and
 * AdminPlanStorePostTest (plan forms). This locks:
 *   - POST /admin/companies            (store: company + admin user + trial)
 *   - PUT  /admin/companies/{id}       (update incl. admin credentials)
 *   - POST /admin/companies/{id}/limits (limits override)
 *   - POST /admin/companies/{id}/override/lifetime
 *   - POST /admin/companies/{id}/override/temporary
 *   - DELETE /admin/companies/{id}/override
 * asserting BOTH the redirect (never a 500 / silent validation bounce)
 * and the resulting database state, including the dual
 * companies.status + companies.company_status column rule.
 */
class AdminCompanyFormPostsSmokeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('super_admin');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('action');
            $table->string('target_type')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->text('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('owner_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('mobile')->nullable();
            $table->string('ntn')->nullable();
            $table->string('cnic')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('province')->nullable();
            $table->string('business_activity')->nullable();
            $table->string('website')->nullable();
            $table->string('product_type')->nullable();
            $table->string('status')->default('approved');
            $table->string('company_status')->default('active');
            $table->unsignedBigInteger('franchise_id')->nullable();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('requested_plan_id')->nullable();
            $table->decimal('standard_tax_rate', 5, 2)->nullable();
            $table->string('invoice_number_prefix')->nullable();
            $table->string('fbr_environment')->nullable();
            $table->string('fbr_registration_no')->nullable();
            $table->string('fbr_business_name')->nullable();
            $table->boolean('fbr_pos_enabled')->default(false);
            $table->string('fbr_pos_environment')->nullable();
            $table->string('fbr_pos_id')->nullable();
            $table->boolean('fbr_reporting_enabled')->default(false);
            $table->boolean('pra_reporting_enabled')->default(false);
            $table->string('pra_environment')->nullable();
            $table->string('pra_pos_id')->nullable();
            $table->integer('invoice_limit_override')->nullable();
            $table->integer('user_limit_override')->nullable();
            $table->integer('branch_limit_override')->nullable();
            $table->boolean('restaurant_mode')->default(false);
            $table->timestamp('suspended_at')->nullable();
            $table->string('deleted_reason')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('role')->nullable();
            $table->string('pos_role')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('franchises', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->decimal('commission_rate', 5, 2)->default(0);
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('pricing_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->default('di');
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('price_monthly', 12, 2)->nullable();
            $table->integer('invoice_limit')->default(0);
            $table->boolean('is_trial')->default(false);
            $table->text('features')->nullable();
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('pricing_plan_id')->nullable();
            $table->string('billing_cycle')->nullable();
            $table->decimal('discount_percent', 5, 2)->nullable();
            $table->decimal('final_price', 12, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->boolean('active')->default(true);
            $table->string('override_type')->nullable();
            $table->timestamp('override_until')->nullable();
            $table->string('temporary_grant_basis', 10)->nullable();
            $table->timestamp('override_granted_at')->nullable();
            $table->integer('free_invoice_limit')->nullable();
            $table->text('override_reason')->nullable();
            $table->unsignedBigInteger('override_by')->nullable();
            $table->timestamps();
        });

        // Anti-reuse credential ledger written by the store() path.
        Schema::create('registered_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('credential_type', 20);
            $table->string('credential_value', 191);
            $table->string('product_type', 20)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['credential_type', 'credential_value']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type')->nullable();
            $table->string('title')->nullable();
            $table->text('message')->nullable();
            $table->string('action_url')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        DB::table('admin_users')->insert([
            'name' => 'Smoke Admin',
            'email' => 'smoke-admin@taxnest.test',
            'password' => Hash::make('Smoke@12345'),
            'role' => 'super_admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function actingAsAdmin(): self
    {
        return $this->actingAs(AdminUser::first(), 'admin');
    }

    private function makeCompany(array $overrides = []): int
    {
        return DB::table('companies')->insertGetId(array_merge([
            'name' => 'Form Co',
            'owner_name' => 'Owner',
            'product_type' => 'di',
            'status' => 'approved',
            'company_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function assertCompanyStatus(int $id, string $status, string $companyStatus): void
    {
        $row = DB::table('companies')->where('id', $id)->first();
        $this->assertNotNull($row, "Company {$id} vanished");
        $this->assertSame($status, $row->status, 'companies.status wrong');
        $this->assertSame($companyStatus, $row->company_status, 'companies.company_status wrong');
    }

    private function validStorePayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Stored Co',
            'owner_name' => 'Store Owner',
            'product_type' => 'di',
            'email' => 'stored-co@taxnest.test',
            'phone' => '0300-1112223',
            'status' => 'approved',
            'admin_name' => 'Co Admin',
            'admin_email' => 'stored-admin@taxnest.test',
            'admin_password' => 'Secret@123',
        ], $overrides);
    }

    // ── Company store ────────────────────────────────────────────────────

    public function test_company_store_creates_company_admin_user_trial_and_ledger(): void
    {
        $response = $this->actingAsAdmin()
            ->from('/admin/companies/create')
            ->post('/admin/companies', $this->validStorePayload());

        $company = DB::table('companies')->where('name', 'Stored Co')->first();
        $this->assertNotNull($company, 'Company row must be created');

        $response->assertRedirect(route('saas.admin.companies.show', $company->id));
        $response->assertSessionHas('success');
        $response->assertSessionMissing('errors');

        // Dual status columns: chosen status + always-active company_status.
        $this->assertCompanyStatus((int) $company->id, 'approved', 'active');

        // Company admin user attached to the new company.
        $user = DB::table('users')->where('email', 'stored-admin@taxnest.test')->first();
        $this->assertNotNull($user, 'Admin user must be created');
        $this->assertEquals($company->id, $user->company_id);
        $this->assertSame('company_admin', $user->role);
        $this->assertTrue(Hash::check('Secret@123', $user->password));

        // Every company starts with a subscription row (trial).
        $sub = DB::table('subscriptions')->where('company_id', $company->id)->where('active', true)->first();
        $this->assertNotNull($sub, 'Admin-created company must get a trial subscription');
        $this->assertNotNull($sub->trial_ends_at);

        // Credential ledger recorded (anti-reuse).
        $this->assertDatabaseHas('registered_credentials', [
            'credential_type' => 'email',
            'credential_value' => 'stored-admin@taxnest.test',
            'company_id' => $company->id,
        ]);
    }

    public function test_company_store_fbrpos_flags_and_pos_role(): void
    {
        $this->actingAsAdmin()
            ->post('/admin/companies', $this->validStorePayload([
                'name' => 'FBR Shop',
                'product_type' => 'fbrpos',
                'email' => 'fbr-shop@taxnest.test',
                'admin_email' => 'fbr-shop-admin@taxnest.test',
            ]))
            ->assertSessionMissing('errors')
            ->assertSessionHas('success');

        $company = DB::table('companies')->where('name', 'FBR Shop')->first();
        $this->assertNotNull($company);
        $this->assertEquals(1, (int) $company->fbr_pos_enabled);
        $this->assertEquals(1, (int) $company->fbr_reporting_enabled);
        $this->assertSame('sandbox', $company->fbr_pos_environment);
        $this->assertSame('pos_admin', DB::table('users')->where('email', 'fbr-shop-admin@taxnest.test')->value('pos_role'));
    }

    public function test_company_store_invalid_data_bounces_with_errors_not_silently(): void
    {
        $response = $this->actingAsAdmin()
            ->from('/admin/companies/create')
            ->post('/admin/companies', [
                'name' => 'Bad Co',
                // owner_name missing
                'product_type' => 'shop',        // not in di,pos,fbrpos
                'email' => 'not-an-email',
                'status' => 'live',              // not in approved,pending
                'admin_name' => 'X',
                'admin_email' => 'also-bad',
                'admin_password' => '123',       // < 6 chars
            ]);

        $response->assertRedirect('/admin/companies/create');
        $response->assertSessionHasErrors([
            'owner_name', 'product_type', 'email', 'status', 'admin_email', 'admin_password',
        ]);
        $this->assertSame(0, DB::table('companies')->count());
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_company_store_rejects_duplicate_admin_email(): void
    {
        DB::table('users')->insert([
            'name' => 'Existing', 'email' => 'taken@taxnest.test',
            'password' => Hash::make('x'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAsAdmin()
            ->from('/admin/companies/create')
            ->post('/admin/companies', $this->validStorePayload([
                'admin_email' => 'taken@taxnest.test',
            ]));

        $response->assertRedirect('/admin/companies/create');
        $response->assertSessionHasErrors(['admin_email']);
        $this->assertSame(0, DB::table('companies')->count());
    }

    // ── Company update ───────────────────────────────────────────────────

    public function test_company_update_saves_profile_fields(): void
    {
        $id = $this->makeCompany();

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}/edit")
            ->put("/admin/companies/{$id}", [
                'name' => 'Renamed Co',
                'owner_name' => 'New Owner',
                'email' => 'renamed@taxnest.test',
                'city' => 'Lahore',
                'standard_tax_rate' => 17.5,
            ]);

        $response->assertRedirect(route('saas.admin.companies.show', $id));
        $response->assertSessionHas('success');
        $response->assertSessionMissing('errors');

        $row = DB::table('companies')->where('id', $id)->first();
        $this->assertSame('Renamed Co', $row->name);
        $this->assertSame('New Owner', $row->owner_name);
        $this->assertSame('Lahore', $row->city);
        $this->assertEquals(17.5, (float) $row->standard_tax_rate);
        // Update never touches the status columns.
        $this->assertCompanyStatus($id, 'approved', 'active');
    }

    public function test_company_update_invalid_data_bounces_and_leaves_row_unchanged(): void
    {
        $id = $this->makeCompany(['name' => 'Keep Me']);

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}/edit")
            ->put("/admin/companies/{$id}", [
                'name' => '',                     // required
                'email' => 'not-an-email',
                'standard_tax_rate' => 250,       // > 100
                'admin_password' => '123',        // < 6
            ]);

        $response->assertRedirect("/admin/companies/{$id}/edit");
        $response->assertSessionHasErrors(['name', 'email', 'standard_tax_rate', 'admin_password']);
        $this->assertSame('Keep Me', DB::table('companies')->where('id', $id)->value('name'));
    }

    public function test_company_update_rotates_admin_credentials(): void
    {
        $id = $this->makeCompany();
        $adminId = DB::table('users')->insertGetId([
            'name' => 'Co Admin', 'email' => 'old-admin@taxnest.test',
            'password' => Hash::make('OldPass@1'), 'company_id' => $id,
            'role' => 'company_admin', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin()
            ->put("/admin/companies/{$id}", [
                'name' => 'Form Co',
                'admin_email' => 'new-admin@taxnest.test',
                'admin_password' => 'NewPass@1',
            ])
            ->assertRedirect(route('saas.admin.companies.show', $id))
            ->assertSessionHas('success');

        $user = DB::table('users')->where('id', $adminId)->first();
        $this->assertSame('new-admin@taxnest.test', $user->email);
        $this->assertTrue(Hash::check('NewPass@1', $user->password));
    }

    public function test_company_update_rejects_admin_email_taken_by_another_user(): void
    {
        $id = $this->makeCompany();
        DB::table('users')->insert([
            ['name' => 'Co Admin', 'email' => 'co-admin@taxnest.test', 'password' => Hash::make('x'),
             'company_id' => $id, 'role' => 'company_admin', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Other', 'email' => 'other-user@taxnest.test', 'password' => Hash::make('x'),
             'company_id' => null, 'role' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}/edit")
            ->put("/admin/companies/{$id}", [
                'name' => 'Form Co',
                'admin_email' => 'other-user@taxnest.test',
            ]);

        $response->assertRedirect("/admin/companies/{$id}/edit");
        $response->assertSessionHasErrors(['admin_email']);
        $this->assertSame('co-admin@taxnest.test', DB::table('users')->where('company_id', $id)->value('email'));
    }

    // ── Limits override ──────────────────────────────────────────────────

    public function test_limits_update_saves_all_three_overrides(): void
    {
        $id = $this->makeCompany();

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/limits", [
                'invoice_limit_override' => 5000,
                'user_limit_override' => 25,
                'branch_limit_override' => 3,
            ]);

        $response->assertRedirect("/admin/companies/{$id}");
        $response->assertSessionHas('success');
        $response->assertSessionMissing('errors');

        $row = DB::table('companies')->where('id', $id)->first();
        $this->assertEquals(5000, (int) $row->invoice_limit_override);
        $this->assertEquals(25, (int) $row->user_limit_override);
        $this->assertEquals(3, (int) $row->branch_limit_override);
    }

    public function test_limits_update_invalid_data_bounces_with_errors(): void
    {
        $id = $this->makeCompany(['invoice_limit_override' => 100]);

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/limits", [
                'invoice_limit_override' => -5,
                'user_limit_override' => 'lots',
            ]);

        $response->assertRedirect("/admin/companies/{$id}");
        $response->assertSessionHasErrors(['invoice_limit_override', 'user_limit_override']);
        $this->assertEquals(100, (int) DB::table('companies')->where('id', $id)->value('invoice_limit_override'));
    }

    // ── Subscription overrides: lifetime / temporary / remove ───────────

    private function makePlan(string $name, string $productType = 'di', array $overrides = []): int
    {
        return DB::table('pricing_plans')->insertGetId(array_merge([
            'name' => $name,
            'product_type' => $productType,
            'price' => 9999,
            'invoice_limit' => -1,
            'is_trial' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function makeSubscription(int $companyId, array $overrides = []): int
    {
        return DB::table('subscriptions')->insertGetId(array_merge([
            'company_id' => $companyId,
            'pricing_plan_id' => null,
            'billing_cycle' => 'monthly',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    public function test_grant_lifetime_sets_override_on_existing_subscription_and_unlocks_pending_company(): void
    {
        $id = $this->makeCompany(['status' => 'pending', 'company_status' => 'pending']);
        $subId = $this->makeSubscription($id, ['active' => false]);

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/lifetime", ['reason' => 'VIP client']);

        $response->assertRedirect("/admin/companies/{$id}");
        $response->assertSessionHas('success');
        $response->assertSessionMissing('errors');

        // Override lands on the SAME row hasAccess() reads, re-activated.
        $this->assertSame(1, DB::table('subscriptions')->where('company_id', $id)->count(), 'Must reuse the existing subscription row');
        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertSame('lifetime', $sub->override_type);
        $this->assertNull($sub->override_until);
        $this->assertSame('VIP client', $sub->override_reason);
        $this->assertNotNull($sub->override_granted_at);
        $this->assertNotNull($sub->override_by);
        $this->assertEquals(1, (int) $sub->active);

        // Grant unlocks a pending company — BOTH status columns.
        $this->assertCompanyStatus($id, 'approved', 'active');
    }

    public function test_grant_lifetime_creates_subscription_when_none_exists_and_never_reverses_suspension(): void
    {
        $id = $this->makeCompany([
            'status' => 'suspended', 'company_status' => 'suspended', 'suspended_at' => now(),
        ]);

        $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/lifetime")
            ->assertRedirect("/admin/companies/{$id}")
            ->assertSessionHas('success');

        $sub = DB::table('subscriptions')->where('company_id', $id)->first();
        $this->assertNotNull($sub, 'Grant must create a subscription row when none exists');
        $this->assertSame('lifetime', $sub->override_type);
        $this->assertEquals(1, (int) $sub->active);

        // Deliberate suspension stands.
        $this->assertCompanyStatus($id, 'suspended', 'suspended');
    }

    public function test_calendar_grants_keep_last_day_labels_and_exclusive_pkt_cutoff(): void
    {
        $this->travelTo(now()->parse('2027-01-01 12:00:00'));
        foreach (['2027-01-31' => '2027-02-01', '2027-12-31' => '2028-01-01', '2028-02-29' => '2028-03-01'] as $day => $next) {
            $id = $this->makeCompany();
            $key = $this->makeSubscription($id);
            $this->actingAsAdmin()->post("/admin/companies/{$id}/override/temporary", ['until' => $day])
                ->assertSessionHas('success', fn ($message) => str_contains($message, $day));
            $sub = \App\Models\Subscription::findOrFail($key);
            $this->assertSame($next.' 00:00:00', $sub->override_until->toDateTimeString());
            $this->assertStringContainsString($day, $sub->overrideLabel());
            $this->assertFalse($sub->needsTemporaryDateReview());
            $this->assertSame($day, \App\Models\AdminAuditLog::where('target_id', $key)
                ->where('action', 'Override granted: TEMPORARY')->firstOrFail()->metadata['until']);
            $this->travelTo($sub->override_until->copy()->subSecond());
            $this->assertTrue($sub->hasActiveOverride());
            $this->travelTo($sub->override_until);
            $this->assertFalse($sub->hasActiveOverride());
        }
    }

    public function test_explicit_confirmation_only_changes_the_current_unexpired_admin_cutoff_once(): void
    {
        $this->travelTo(now()->parse('2027-01-30 12:00:00'));
        $id = $this->makeCompany();
        $key = $this->makeSubscription($id, [
            'override_type' => 'temporary', 'override_until' => '2027-01-31 00:00:00',
            'override_granted_at' => '2027-01-10 10:00:00', 'override_by' => AdminUser::first()->id,
            'free_invoice_limit' => 50, 'end_date' => '2027-03-31',
        ]);
        $sub = \App\Models\Subscription::findOrFail($key);
        $this->assertTrue($sub->needsTemporaryDateReview());
        $url = "/admin/companies/{$id}/override/temporary";
        $data = [
            'review_token' => $sub->temporaryReviewToken(AdminUser::first()->id),
            'confirmed_last_day' => '2027-01-31', 'verified_date_only' => '1',
        ];
        $this->actingAsAdmin()->post($url, ['verified_date_only' => '0'] + $data)->assertSessionHasErrors('verified_date_only');
        $this->post($url, ['confirmed_last_day' => '2027-02-28'] + $data)->assertSessionHas('error');
        $this->assertSame('2027-01-31 00:00:00', $sub->refresh()->override_until->toDateTimeString());
        $this->post($url, $data)->assertSessionHas('success');
        $this->post($url, $data)->assertSessionHas('error');
        $this->assertSame('2027-02-01 00:00:00', $sub->refresh()->override_until->toDateTimeString());
        $this->assertSame('2027-01-31', $sub->overrideDisplayDate()->toDateString());
        $this->assertSame('2027-01-10 10:00:00', $sub->override_granted_at->toDateTimeString());
        $this->assertSame(50, $sub->free_invoice_limit);
        $this->assertSame('2027-03-31', $sub->end_date->toDateString());
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'Temporary last date confirmed')->count());
    }

    public function test_time_specific_grants_and_non_reviewable_rows_keep_original_cutoff(): void
    {
        $this->travelTo(now()->parse('2027-01-21 00:00:00'));
        $id = $this->makeCompany();
        $key = $this->makeSubscription($id);
        $url = "/admin/companies/{$id}/override/temporary";
        foreach (['2027-01-31 00:00:00', '2027-01-31 15:30:00'] as $instant) {
            $this->actingAsAdmin()->post($url, ['until' => $instant])->assertSessionHas('success');
            $sub = \App\Models\Subscription::findOrFail($key);
            $this->assertSame($instant, $sub->override_until->toDateTimeString());
            $this->assertFalse($sub->needsTemporaryDateReview());
        }
        foreach ([['override_by' => null], ['override_type' => 'grace'], ['override_type' => 'none'],
            ['active' => false], ['override_until' => now()], ['override_until' => now()->subDay()]] as $case) {
            $sub->update($case + [
                'active' => true, 'override_type' => 'temporary', 'override_by' => AdminUser::first()->id,
                'temporary_grant_basis' => null, 'override_until' => now()->addDays(10),
            ]);
            $sub->refresh();
            $this->assertFalse($sub->needsTemporaryDateReview());
            $this->post($url, [
                'review_token' => $sub->temporaryReviewToken(AdminUser::first()->id),
                'confirmed_last_day' => $sub->override_until->toDateString(), 'verified_date_only' => '1',
            ])->assertSessionHas('error');
            $this->assertSame($sub->getRawOriginal('override_until'), $sub->fresh()->getRawOriginal('override_until'));
        }
    }

    public function test_grant_temporary_sets_until_and_invoice_limit(): void
    {
        $id = $this->makeCompany(['status' => 'pending', 'company_status' => 'pending']);
        $subId = $this->makeSubscription($id);
        $until = now()->addDays(30)->toDateString();

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/temporary", [
                'until' => $until,
                'free_invoice_limit' => 500,
                'reason' => 'Payment on the way',
            ]);

        $response->assertRedirect("/admin/companies/{$id}");
        $response->assertSessionHas('success');
        $response->assertSessionMissing('errors');

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertSame('temporary', $sub->override_type);
        $this->assertSame($until, $sub->temporary_grant_basis);
        $this->assertSame($until, \App\Models\Subscription::findOrFail($subId)->overrideDisplayDate()->toDateString());
        $this->assertSame(now()->addDays(31)->startOfDay()->toDateTimeString(), (string) $sub->override_until);
        $this->assertEquals(500, (int) $sub->free_invoice_limit);
        $this->assertSame('Payment on the way', $sub->override_reason);
        $this->assertCompanyStatus($id, 'approved', 'active');
    }

    /**
     * Temporary access is granted ON a package (Aug 2026): the admin picks
     * which one, and that is what the shop runs on while the grant lasts.
     */
    public function test_grant_temporary_puts_the_company_on_the_chosen_package(): void
    {
        $id = $this->makeCompany(['product_type' => 'di']);
        $subId = $this->makeSubscription($id, ['pricing_plan_id' => $this->makePlan('Retail', 'di')]);
        $wanted = $this->makePlan('Enterprise', 'di');

        $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/temporary", [
                'until' => now()->addDays(10)->toDateString(),
                'pricing_plan_id' => $wanted,
            ])
            ->assertRedirect("/admin/companies/{$id}")
            ->assertSessionHas('success');

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertSame('temporary', $sub->override_type);
        $this->assertEquals($wanted, (int) $sub->pricing_plan_id, 'The picked package must be written to the subscription');
    }

    /**
     * A picked package must expire WITH the grant. Grant rows are often
     * plan-less carriers with no end date; without one, the free package would
     * keep the shop running for ever the day the override lapses.
     */
    public function test_grant_temporary_ends_the_picked_package_with_the_grant(): void
    {
        $id = $this->makeCompany(['product_type' => 'di']);
        $subId = $this->makeSubscription($id, ['pricing_plan_id' => null, 'end_date' => null]);
        $until = now()->addDays(10)->toDateString();

        $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/temporary", [
                'until' => $until,
                'pricing_plan_id' => $this->makePlan('Retail', 'di'),
            ])
            ->assertSessionHas('success');

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertSame($until, substr((string) $sub->end_date, 0, 10), 'Free package must end on the grant date');
    }

    /** ...but a grant must never SHORTEN access the company already paid for. */
    public function test_grant_temporary_never_shortens_a_longer_paid_period(): void
    {
        $id = $this->makeCompany(['product_type' => 'di']);
        $paidEnd = now()->addMonths(6)->toDateString();
        $subId = $this->makeSubscription($id, [
            'pricing_plan_id' => $this->makePlan('Retail', 'di'),
            'end_date' => $paidEnd,
        ]);

        $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/temporary", [
                'until' => now()->addDays(10)->toDateString(),
                'pricing_plan_id' => $this->makePlan('Enterprise', 'di'),
            ])
            ->assertSessionHas('success');

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertSame($paidEnd, substr((string) $sub->end_date, 0, 10), 'Paid period must stand');
    }

    /**
     * The grant must actually DIE on its date. Writing the end date is only
     * half the promise — this drives the clock past the grant and proves the
     * shop is really locked out, on all three shapes of row an admin meets:
     *   1. plan-less carrier (no plan, no end date, no trial)
     *   2. trial row
     *   3. paying row with a longer period — must NOT be locked out early
     * ...and that the reconciler demotes exactly the first two back to
     * pending (view-only) while the paying shop keeps working.
     */
    public function test_temporary_grant_expires_and_locks_out_every_granted_shape_but_not_a_paying_one(): void
    {
        $freePackage = $this->makePlan('Retail', 'di');
        $until = now()->addDays(10)->toDateString();

        // 1. Plan-less carrier row: nothing but the grant keeps it alive.
        $carrierId = $this->makeCompany([
            'name' => 'Carrier Co', 'status' => 'pending', 'company_status' => 'pending',
        ]);
        $carrierSub = $this->makeSubscription($carrierId, [
            'pricing_plan_id' => null, 'end_date' => null, 'trial_ends_at' => null,
        ]);

        // 2. Trial row: trial itself runs out before the grant does.
        $trialId = $this->makeCompany(['name' => 'Trial Co']);
        $trialSub = $this->makeSubscription($trialId, [
            'pricing_plan_id' => $this->makePlan('Free Trial', 'di', ['is_trial' => true, 'price' => 0]),
            'trial_ends_at' => now()->addDays(3),
            'end_date' => null,
        ]);

        // 3. Paying row: six months already paid for.
        $paidId = $this->makeCompany(['name' => 'Paid Co']);
        $paidEnd = now()->addMonths(6)->toDateString();
        $paidSub = $this->makeSubscription($paidId, [
            'pricing_plan_id' => $this->makePlan('Paid Retail', 'di'),
            'end_date' => $paidEnd,
        ]);

        // Same admin grant, on the free package, for all three.
        foreach ([$carrierId, $trialId, $paidId] as $companyId) {
            $this->actingAsAdmin()
                ->from("/admin/companies/{$companyId}")
                ->post("/admin/companies/{$companyId}/override/temporary", [
                    'until' => $until,
                    'pricing_plan_id' => $freePackage,
                    'reason' => 'Payment on the way',
                ])
                ->assertRedirect("/admin/companies/{$companyId}")
                ->assertSessionMissing('errors')
                ->assertSessionHas('success');

            $this->assertTrue(
                SubscriptionAccessService::hasAccess(Company::findOrFail($companyId))['allowed'],
                "Company {$companyId} must be running while the grant is live"
            );
            $this->assertCompanyStatus($companyId, 'approved', 'active');
        }

        $cutoff = \Illuminate\Support\Carbon::parse($until, 'Asia/Karachi')->addDay();
        $this->travelTo($cutoff->copy()->subSecond());
        foreach ([$carrierId, $trialId, $paidId] as $id) {
            $this->assertTrue(SubscriptionAccessService::hasAccess(Company::findOrFail($id))['allowed']);
        }
        $this->assertSame(0, SubscriptionAccessService::reconcileExpiredGrants());
        $this->travelTo($cutoff);
        $this->assertFalse(SubscriptionAccessService::hasAccess(Company::findOrFail($carrierId))['allowed']);
        $this->assertFalse(SubscriptionAccessService::hasAccess(Company::findOrFail($trialId))['allowed']);
        $this->assertTrue(SubscriptionAccessService::hasAccess(Company::findOrFail($paidId))['allowed']);
        $this->travelBack();

        // ── The day AFTER the grant runs out ─────────────────────────────
        $this->travelTo(now()->addDays(11)->startOfDay()->addHours(9));

        $carrierAccess = SubscriptionAccessService::hasAccess(Company::findOrFail($carrierId));
        $this->assertFalse(
            $carrierAccess['allowed'],
            'A plan-less carrier row must not keep the shop running free once the grant lapses'
        );

        $trialAccess = SubscriptionAccessService::hasAccess(Company::findOrFail($trialId));
        $this->assertFalse(
            $trialAccess['allowed'],
            'A grant written onto a trial row must not outlive its own date'
        );

        $paidAccess = SubscriptionAccessService::hasAccess(Company::findOrFail($paidId));
        $this->assertTrue(
            $paidAccess['allowed'],
            'A paying shop with a longer period must never be locked out by a shorter grant'
        );
        $this->assertSame(
            $paidEnd,
            substr((string) DB::table('subscriptions')->where('id', $paidSub)->value('end_date'), 0, 10),
            'The paid period must still stand after the grant lapses'
        );

        // ── The reconciler demotes exactly the shops the grant carried ────
        $flipped = SubscriptionAccessService::reconcileExpiredGrants();

        $this->assertSame(2, $flipped, 'Only the two grant-carried shops may be demoted');
        $this->assertCompanyStatus($carrierId, 'pending', 'pending');
        $this->assertCompanyStatus($trialId, 'pending', 'pending');
        $this->assertCompanyStatus($paidId, 'approved', 'active');

        // Spent grants are cleared everywhere so they can never re-trigger.
        foreach ([$carrierSub, $trialSub, $paidSub] as $subId) {
            $row = DB::table('subscriptions')->where('id', $subId)->first();
            $this->assertSame('none', $row->override_type, "Spent grant on subscription {$subId} must be cleared");
            $this->assertNull($row->override_until);
            $this->assertNull($row->override_granted_at);
            $this->assertNull($row->temporary_grant_basis);
        }

        // Still locked after the reconcile pass (and still open for the payer).
        $this->assertFalse(SubscriptionAccessService::hasAccess(Company::findOrFail($carrierId))['allowed']);
        $this->assertFalse(SubscriptionAccessService::hasAccess(Company::findOrFail($trialId))['allowed']);
        $this->assertTrue(SubscriptionAccessService::hasAccess(Company::findOrFail($paidId))['allowed']);
    }

    /** No package picked = the one the company already had stays untouched. */
    public function test_grant_temporary_without_a_package_keeps_the_existing_one(): void
    {
        $id = $this->makeCompany(['product_type' => 'di']);
        $existing = $this->makePlan('Retail', 'di');
        $subId = $this->makeSubscription($id, ['pricing_plan_id' => $existing]);

        $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/temporary", [
                'until' => now()->addDays(10)->toDateString(),
                'pricing_plan_id' => '',
            ])
            ->assertRedirect("/admin/companies/{$id}")
            ->assertSessionHas('success');

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertSame('temporary', $sub->override_type);
        $this->assertEquals($existing, (int) $sub->pricing_plan_id, 'An empty picker must never wipe the real package');
    }

    /** A package from another product must never be pinned on this company. */
    public function test_grant_temporary_rejects_a_package_from_another_product(): void
    {
        $id = $this->makeCompany(['product_type' => 'di']);
        $existing = $this->makePlan('Retail', 'di');
        $subId = $this->makeSubscription($id, ['pricing_plan_id' => $existing]);
        $foreign = $this->makePlan('Pro', 'pos');

        $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/temporary", [
                'until' => now()->addDays(10)->toDateString(),
                'pricing_plan_id' => $foreign,
            ])
            ->assertRedirect("/admin/companies/{$id}")
            ->assertSessionHas('error');

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertEquals($existing, (int) $sub->pricing_plan_id, 'Cross-product package must be refused');
        $this->assertNull($sub->override_type, 'A refused grant must not half-apply');
    }

    public function test_grant_temporary_invalid_data_bounces_and_leaves_subscription_unchanged(): void
    {
        $id = $this->makeCompany();
        $subId = $this->makeSubscription($id);

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->post("/admin/companies/{$id}/override/temporary", [
                'until' => now()->subDay()->toDateString(), // must be after today
                'free_invoice_limit' => 0,                   // min:1
            ]);

        $response->assertRedirect("/admin/companies/{$id}");
        $response->assertSessionHasErrors(['until', 'free_invoice_limit']);

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertNull($sub->override_type);
        $this->assertNull($sub->override_until);
    }

    public function test_remove_override_resets_all_override_fields(): void
    {
        $id = $this->makeCompany();
        $subId = $this->makeSubscription($id, [
            'override_type' => 'temporary',
            'override_until' => now()->addDays(10),
            'override_granted_at' => now(),
            'free_invoice_limit' => 100,
            'override_reason' => 'Old grant',
            'override_by' => 1,
        ]);

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->delete("/admin/companies/{$id}/override");

        $response->assertRedirect("/admin/companies/{$id}");
        $response->assertSessionHas('success');

        $sub = DB::table('subscriptions')->where('id', $subId)->first();
        $this->assertSame('none', $sub->override_type);
        $this->assertNull($sub->override_until);
        $this->assertNull($sub->override_granted_at);
        $this->assertNull($sub->free_invoice_limit);
        $this->assertNull($sub->override_reason);
        $this->assertNull($sub->override_by);
    }

    public function test_remove_override_without_subscription_flashes_error_not_500(): void
    {
        $id = $this->makeCompany();

        $response = $this->actingAsAdmin()
            ->from("/admin/companies/{$id}")
            ->delete("/admin/companies/{$id}/override");

        $response->assertRedirect("/admin/companies/{$id}");
        $response->assertSessionHas('error');
    }

    // ── Guests never reach these POSTs ───────────────────────────────────

    public function test_guests_are_redirected_from_company_form_posts(): void
    {
        $id = $this->makeCompany(['status' => 'pending', 'company_status' => 'pending']);

        $this->post('/admin/companies', $this->validStorePayload())->assertRedirect('/admin/login');
        $this->put("/admin/companies/{$id}", ['name' => 'Hacked'])->assertRedirect('/admin/login');
        $this->post("/admin/companies/{$id}/limits", ['invoice_limit_override' => 9])->assertRedirect('/admin/login');
        $this->post("/admin/companies/{$id}/override/lifetime")->assertRedirect('/admin/login');
        $this->delete("/admin/companies/{$id}/override")->assertRedirect('/admin/login');

        $this->assertSame('Form Co', DB::table('companies')->where('id', $id)->value('name'));
        $this->assertSame(0, DB::table('subscriptions')->count());
        $this->assertCompanyStatus($id, 'pending', 'pending');
    }
}
