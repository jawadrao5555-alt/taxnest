<?php

namespace Tests\Feature;

use App\Models\AppUpdate;
use App\Models\AppUpdateSeen;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ControlsSharedServiceNotice;
use Tests\TestCase;

/**
 * Featured "bara elaan" What's New popup (Task 722).
 *
 * An app_update flagged is_featured renders the popup in celebratory HERO
 * style (marker: data-wn-featured="1" — language-independent) on both the
 * PRA POS (pos-app) and FBR POS (fbr-pos-app) layouts. Invariants:
 *
 *   1. Unseen featured update → hero popup marker present (both panels).
 *   2. New routine announcements use the bell detail as their popup. Historical rows stay manual.
 *   3. Featured update already seen → no popup at all (dismiss sticks).
 *   4. Cashier never sees the hero popup (same isPosAdmin gate).
 *   5. While a shared domain/Agent announcement window is live, NO What's New
 *      popup opens on either panel — the announcement is the only interruption.
 *
 * Because of (5) these tests must own the clock: they travel outside the
 * announcement window for the cases that expect a popup and inside it for the
 * suppression cases. Both instants come from App\Support\SharedServiceNotice,
 * so scheduling the next announcement can never turn this file red.
 *
 * Pattern: APP_ENV=testing + sqlite :memory: + minimal Schema::create in
 * setUp (see WhatsNewAudienceTargetingTest).
 *
 * Run:
 *   env -u DATABASE_URL -u DB_CONNECTION -u PGHOST -u PGPORT -u PGUSER \
 *     -u PGPASSWORD -u PGDATABASE APP_ENV=testing DB_CONNECTION=sqlite \
 *     DB_DATABASE=':memory:' php vendor/bin/phpunit tests/Feature/FeaturedWhatsNewTest.php
 */
class FeaturedWhatsNewTest extends TestCase
{
    use ControlsSharedServiceNotice;

    private const HERO_MARKER = 'data-wn-featured="1"';
    /** Present in BOTH popup styles, and only when a popup is actually due. */
    private const WN_POPUP_MARKER = 'wnOpen: true';
    private const T_FEATURED_POS = 'WNFEAT-PRA-HERO-91xa1';
    private const T_FEATURED_FBR = 'WNFEAT-FBR-HERO-91xa2';
    private const T_PLAIN = 'WNFEAT-PLAIN-91xa3';

    private int $posCompanyId;
    private int $fbrCompanyId;
    private int $posAdminId;
    private int $fbrAdminId;
    private int $cashierId;

    protected function setUp(): void
    {
        parent::setUp();

        // Default for this file: no shared announcement is live, so the What's
        // New popup behaves the way every case below describes.
        $this->travelOutsideAnnouncementWindow();

        Schema::dropAllTables();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('ntn')->nullable();
            $table->string('product_type')->nullable();
            $table->string('status')->default('approved');
            $table->string('company_status')->default('approved');
            $table->boolean('restaurant_mode')->default(false);
            $table->boolean('pos_setup_completed')->default(true);
            $table->boolean('fbr_pos_enabled')->default(false);
            $table->boolean('fbr_reporting_enabled')->default(false);
            $table->boolean('inventory_enabled')->default(false);
            $table->string('pos_theme')->nullable();
            $table->string('pos_dashboard_style')->nullable();
            $table->string('confidential_pin')->nullable();
            $table->string('default_language')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('username')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('role')->nullable();
            $table->string('pos_role')->nullable();
            $table->text('pos_custom_access')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('dark_mode')->default(false);
            $table->string('language')->nullable();
            $table->unsignedBigInteger('default_branch_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->boolean('is_head_office')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('branch_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('pos_user_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->timestamp('login_at')->nullable();
            $table->timestamp('logout_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pricing_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('product_type')->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->text('features')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('pricing_plan_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_active')->default(true);
            $table->boolean('active')->default(true);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamps();
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('app_updates', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('points');
            $table->string('image_path')->nullable();
            $table->string('audience')->default('pos');
            $table->string('type', 20)->nullable(); // Task 1286: feature|improvement (null = legacy)
            $table->boolean('is_published')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->string('notification_key')->nullable()->index();
            $table->string('deployment_key')->nullable();
            $table->string('announcement_revision')->nullable();
            $table->unsignedBigInteger('announcement_parent_id')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('app_update_seens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('app_update_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->unique(['app_update_id', 'user_id']);
        });

        $this->popupMigration()->up();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        // Static override + frozen clock would otherwise leak into later files.
        $this->releaseAnnouncementWindow();

        parent::tearDown();
    }

    private function popupMigration(): \Illuminate\Database\Migrations\Migration
    {
        return require database_path('migrations/2027_01_01_000095_add_popup_on_publish_to_app_updates.php');
    }

    private function seedFixtures(): void
    {
        $now = now();

        $this->posCompanyId = DB::table('companies')->insertGetId([
            'name' => 'PRA Shop', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'approved',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->fbrCompanyId = DB::table('companies')->insertGetId([
            'name' => 'FBR Shop', 'product_type' => 'fbrpos', 'fbr_pos_enabled' => true,
            'status' => 'approved', 'company_status' => 'approved',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->posAdminId = DB::table('users')->insertGetId([
            'name' => 'PRA Admin', 'email' => 'praadmin@wnf.test',
            'password' => Hash::make('Secret@12345'), 'company_id' => $this->posCompanyId,
            'role' => 'company_admin', 'pos_role' => 'pos_admin',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->cashierId = DB::table('users')->insertGetId([
            'name' => 'PRA Cashier', 'email' => 'pracashier@wnf.test',
            'password' => Hash::make('Secret@12345'), 'company_id' => $this->posCompanyId,
            'role' => 'user', 'pos_role' => 'pos_cashier',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->fbrAdminId = DB::table('users')->insertGetId([
            'name' => 'FBR Admin', 'email' => 'fbradmin@wnf.test',
            'password' => Hash::make('Secret@12345'), 'company_id' => $this->fbrCompanyId,
            'role' => 'company_admin', 'pos_role' => 'pos_admin',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function test_open_company_admin_bell_refreshes_four_notices_and_only_reads_the_selected_id(): void
    {
        $admin = User::findOrFail($this->posAdminId);
        $other = $admin->replicate();
        $other->email = 'second-admin@wnf.test';
        $other->save();
        $this->actingAs($admin, 'pos')->get('/pos/my-profile')->assertOk()
            ->assertSee('data-notice-refresh="/pos/whats-new/history?bell=live"', false);
        $url = '/pos/whats-new/history?bell=live';
        $headers = ['X-Notice-Context' => "pra:{$admin->id}:{$this->posCompanyId}:1"];
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('unread', []);
        $ids = [];
        foreach (range(1, 4) as $i) {
            $ids[] = $this->makeUpdate('Shop notice '.$i, 'pos', false)->id;
        }
        $this->makeUpdate('Other panel only', 'fbr_pos', false);
        $snapshot = $this->getJson($url, $headers)->assertOk()
            ->assertJsonPath('popup', $ids[3])->assertJsonPath('unread', array_reverse($ids));
        $this->assertStringNotContainsString('Other panel only', $snapshot->json('rows'));
        $this->getJson($url, $headers + ['X-Notice-Revision' => $snapshot->json('revision')])
            ->assertOk()->assertJsonMissingPath('details')->assertJsonMissingPath('rows');
        $this->assertSame(0, AppUpdateSeen::count());

        $remaining = array_reverse($ids);
        foreach ([1, 1, 3, 0, 2] as $index) {
            $this->postJson('/pos/whats-new/seen', ['update_id' => $ids[$index]])->assertOk();
            $remaining = array_values(array_diff($remaining, [$ids[$index]]));
            $this->getJson($url, $headers)->assertOk()->assertJsonPath('unread', $remaining);
        }
        $this->assertSame(4, AppUpdateSeen::count());
        $this->actingAs($other, 'pos')->getJson($url, $headers)->assertStatus(409);
        $this->getJson($url, ['X-Notice-Context' => "pra:{$other->id}:{$this->posCompanyId}:1"])
            ->assertOk()->assertJsonPath('unread', array_reverse($ids));
        $this->actingAs(User::find($this->cashierId), 'pos')->getJson($url, $headers)->assertForbidden();
    }

    public function test_fbr_snapshot_respects_shared_priority_and_expiry(): void
    {
        $this->actingAs(User::find($this->fbrAdminId), 'fbrpos');
        $url = '/fbr-pos/whats-new/history?bell=live';
        $context = "fbr:{$this->fbrAdminId}:{$this->fbrCompanyId}:";
        $headers = ['X-Notice-Context' => $context.'1'];
        $this->travelInsideAnnouncementWindow();
        $new = $this->makeUpdate('Shared shop notice', 'all', false);
        $old = $this->makeUpdate('Expired notice', 'fbr_pos', false);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('popup', null)
            ->assertJsonPath('unread', [$new->id]);
        $this->assertSame(0, AppUpdateSeen::count());
    }

    public function test_empty_history_keeps_acknowledgement_component_on_both_panels(): void
    {
        $this->assertSame(0, AppUpdate::count());
        foreach (['pos' => $this->posAdminId, 'fbrpos' => $this->fbrAdminId] as $guard => $id) {
            $prefix = $guard === 'pos' ? '/pos' : '/fbr-pos';
            $response = $this->actingAs(User::find($id), $guard)->get($prefix.'/my-profile');
            $response->assertOk()
                ->assertSee('data-tn-whats-new-history="1"', false)
                ->assertSee('data-tn-seen-endpoint="'.$prefix.'/whats-new/seen"', false)
                ->assertDontSee('data-whats-new-detail-id=', false)
                ->assertDontSee(self::WN_POPUP_MARKER, false);
        }
        $this->assertSame(0, AppUpdateSeen::count());
    }

    public function test_read_only_empty_history_has_no_writable_endpoint(): void
    {
        $html = view('partials.whats-new-detail-modals', [
            'updates' => collect(), 'seenIds' => [], 'seenEndpoint' => null,
        ])->render();
        $this->assertStringContainsString('data-tn-whats-new-history="1"', $html);
        $this->assertStringContainsString('data-tn-seen-endpoint=""', $html);
        $this->assertStringNotContainsString('data-whats-new-detail-id=', $html);
    }

    private function makeUpdate(string $title, string $audience, bool $featured): AppUpdate
    {
        return AppUpdate::create([
            'title' => $title,
            'points' => ['Point one', 'Point two'],
            'audience' => $audience,
            'is_published' => true,
            'is_featured' => $featured,
        ]);
    }

    // ════════════════════════════════════════════════════════════════════
    // 1. Unseen featured update → HERO popup on both panels
    // ════════════════════════════════════════════════════════════════════

    public function test_featured_update_renders_hero_popup_on_pra_layout(): void
    {
        $this->makeUpdate(self::T_FEATURED_POS, 'pos', true);

        $resp = $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile');

        $resp->assertStatus(200);
        $resp->assertSee(self::T_FEATURED_POS);
        $resp->assertSee(self::HERO_MARKER, false);
    }

    public function test_featured_update_renders_hero_popup_on_fbr_layout(): void
    {
        $this->makeUpdate(self::T_FEATURED_FBR, 'fbr_pos', true);

        $resp = $this->actingAs(User::find($this->fbrAdminId), 'fbrpos')->get('/fbr-pos/my-profile');

        $resp->assertStatus(200);
        $resp->assertSee(self::T_FEATURED_FBR);
        $resp->assertSee(self::HERO_MARKER, false);
    }

    // ════════════════════════════════════════════════════════════════════
    // 2. Non-featured updates keep the NORMAL popup (no hero marker)
    // ════════════════════════════════════════════════════════════════════

    public function test_new_plain_update_opens_its_bell_detail_without_the_featured_style(): void
    {
        $plain = $this->makeUpdate(self::T_PLAIN, 'pos', false);

        $resp = $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile');

        $resp->assertStatus(200);
        $resp->assertSee(self::T_PLAIN);
        $resp->assertDontSee(self::HERO_MARKER, false);
        $resp->assertSee('data-tn-auto-popup="'.$plain->id.'"', false);
    }

    // ════════════════════════════════════════════════════════════════════
    // 3. Seen featured update → no popup (second dismiss sticks)
    // ════════════════════════════════════════════════════════════════════

    public function test_seen_featured_update_shows_no_popup(): void
    {
        $upd = $this->makeUpdate(self::T_FEATURED_POS, 'pos', true);
        AppUpdateSeen::create(['app_update_id' => $upd->id, 'user_id' => $this->posAdminId]);

        $resp = $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile');

        $resp->assertStatus(200);
        // Popup gone (hero marker absent). The title may still appear in the
        // BELL dropdown — that's by design (bell lists seen updates too).
        $resp->assertDontSee(self::HERO_MARKER, false);
    }

    // ════════════════════════════════════════════════════════════════════
    // 4. Cashier never sees the hero popup (isPosAdmin gate unchanged)
    // ════════════════════════════════════════════════════════════════════

    public function test_cashier_never_sees_featured_hero_popup(): void
    {
        $this->makeUpdate(self::T_FEATURED_POS, 'pos', true);

        $resp = $this->actingAs(User::find($this->cashierId), 'pos')->get('/pos/my-profile');

        $resp->assertStatus(200);
        $resp->assertDontSee(self::HERO_MARKER, false);
        $resp->assertDontSee(self::T_FEATURED_POS);
    }

    // ════════════════════════════════════════════════════════════════════
    // 5. Shared announcement window → every What's New popup stays closed
    //    (deliberate: the announcement must be the only interruption)
    // ════════════════════════════════════════════════════════════════════

    public function test_announcement_window_suppresses_hero_popup_on_pra_layout(): void
    {
        $this->travelInsideAnnouncementWindow();
        $this->makeUpdate(self::T_FEATURED_POS, 'pos', true);

        $resp = $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile');

        $resp->assertStatus(200);
        $resp->assertDontSee(self::HERO_MARKER, false);
    }

    public function test_announcement_window_suppresses_hero_popup_on_fbr_layout(): void
    {
        $this->travelInsideAnnouncementWindow();
        $this->makeUpdate(self::T_FEATURED_FBR, 'fbr_pos', true);

        $resp = $this->actingAs(User::find($this->fbrAdminId), 'fbrpos')->get('/fbr-pos/my-profile');

        $resp->assertStatus(200);
        $resp->assertDontSee(self::HERO_MARKER, false);
    }

    public function test_announcement_window_suppresses_plain_popup_on_both_panels(): void
    {
        $this->travelInsideAnnouncementWindow();
        $this->makeUpdate(self::T_PLAIN, 'all', false);

        $pra = $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile');
        $pra->assertOk()->assertSee('id="tn-domain-move-notice"', false)->assertSee(self::T_PLAIN);
        $pra->assertDontSee(self::WN_POPUP_MARKER, false)->assertDontSee('data-tn-auto-popup=', false);

        $fbr = $this->actingAs(User::find($this->fbrAdminId), 'fbrpos')->get('/fbr-pos/my-profile');
        $fbr->assertOk()->assertSee('id="tn-domain-move-notice"', false)->assertSee(self::T_PLAIN);
        $fbr->assertDontSee(self::WN_POPUP_MARKER, false)->assertDontSee('data-tn-auto-popup=', false);
    }

    /**
     * The suppression is a pause, not a dismissal: the same unseen update
     * opens its popup again as soon as the announcement window has passed.
     */
    public function test_popup_returns_once_the_announcement_window_has_passed(): void
    {
        $this->travelInsideAnnouncementWindow();
        $this->makeUpdate(self::T_FEATURED_POS, 'pos', true);

        $during = $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile');
        $during->assertDontSee(self::HERO_MARKER, false);

        $this->travelOutsideAnnouncementWindow();

        $after = $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile');
        $after->assertStatus(200);
        $after->assertSee(self::HERO_MARKER, false);
    }

    public function test_historical_routine_updates_do_not_form_a_refresh_popup_queue(): void
    {
        $this->popupMigration()->down();
        for ($i = 1; $i <= 7; $i++) {
            $this->makeUpdate('Routine update '.$i, 'all', false);
        }
        $this->popupMigration()->up();
        foreach (['pos' => $this->posAdminId, 'fbrpos' => $this->fbrAdminId] as $guard => $id) {
            $path = $guard === 'pos' ? '/pos/my-profile' : '/fbr-pos/my-profile';
            for ($refresh = 0; $refresh < 2; $refresh++) {
                $response = $this->actingAs(User::find($id), $guard)->get($path);
                $response->assertOk()->assertSee('Routine update 7')
                    ->assertDontSee(self::WN_POPUP_MARKER, false)->assertDontSee('data-tn-auto-popup=', false);
            }
        }
        $this->assertSame(0, AppUpdateSeen::count(), 'visibility is not proof of reading');
    }

    public function test_shared_pos_notice_reaches_both_pos_products_only_and_acknowledges_one_item(): void
    {
        $other = $this->makeUpdate(self::T_PLAIN, 'all', false);
        $featured = $this->makeUpdate(self::T_FEATURED_POS, 'all', true);
        foreach (['pos' => $this->posAdminId, 'fbrpos' => $this->fbrAdminId] as $guard => $id) {
            $path = $guard === 'pos' ? '/pos' : '/fbr-pos';
            $this->actingAs(User::find($id), $guard);
            $page = $this->get($path.'/my-profile')->assertOk();
            $page->assertSee("new CustomEvent('whats-new-seen', { detail: { id: ".$featured->id." } })", false);
            $this->postJson($path.'/whats-new/seen', ['update_id' => $featured->id])->assertOk();
            $this->assertDatabaseMissing('app_update_seens', ['user_id' => $id, 'app_update_id' => $other->id]);
        }
        foreach (['di', 'hr', 'unknown'] as $product) {
            $company = new \App\Models\Company();
            $company->product_type = $product;
            foreach (['pra', 'fbr', 'di'] as $panel) {
                $this->assertFalse(AppUpdate::forCompany($company, $panel)->whereKey($featured->id)->exists());
            }
        }
    }

    public function test_dismissing_one_featured_update_keeps_the_other_new_notice_due(): void
    {
        $featured = $this->makeUpdate(self::T_FEATURED_POS, 'pos', true);
        $plain = $this->makeUpdate(self::T_PLAIN, 'pos', false);
        $this->actingAs(User::find($this->posAdminId), 'pos')
            ->postJson('/pos/whats-new/seen', ['update_id' => $featured->id])
            ->assertOk()->assertJson(['ok' => true]);
        $response = $this->get('/pos/my-profile');
        $response->assertOk()->assertSee(self::T_PLAIN)
            ->assertSee('data-tn-auto-popup="'.$plain->id.'"', false);
        $this->assertSame(1, AppUpdateSeen::count());
    }

    public function test_fbr_seen_endpoint_uses_fbr_identity_when_pos_is_also_signed_in(): void
    {
        $update = $this->makeUpdate(self::T_FEATURED_FBR, 'fbr_pos', true);
        \Illuminate\Support\Facades\Auth::guard('pos')->setUser(User::find($this->posAdminId));
        $this->actingAs(User::find($this->fbrAdminId), 'fbrpos')
            ->postJson('/fbr-pos/whats-new/seen', ['update_id' => $update->id])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('app_update_seens', [
            'app_update_id' => $update->id, 'user_id' => $this->fbrAdminId,
        ]);
        $this->assertDatabaseMissing('app_update_seens', [
            'app_update_id' => $update->id, 'user_id' => $this->posAdminId,
        ]);
    }
    public function test_unread_count_is_not_capped_and_reading_one_notice_is_idempotent_and_isolated(): void
    {
        $updates = [];
        for ($i = 1; $i <= 13; $i++) {
            $updates[] = $this->makeUpdate('Unread notice '.$i, 'pos', false);
        }
        $this->makeUpdate('Other panel notice', 'fbr_pos', false);
        $company = \App\Models\Company::find($this->posCompanyId);
        $state = AppUpdate::bellForCompany($company, 'pra', $this->posAdminId);
        $this->assertCount(13, $state['unseenIds']);
        $this->assertCount(13, $state['updates']);
        $read = $state['updates']->first();
        for ($repeat = 0; $repeat < 2; $repeat++) {
            $this->actingAs(User::find($this->posAdminId), 'pos')
                ->postJson('/pos/whats-new/seen', ['update_id' => $read->id])
                ->assertOk()->assertJson(['ok' => true]);
        }
        $state = AppUpdate::bellForCompany($company, 'pra', $this->posAdminId);
        $this->assertCount(12, $state['unseenIds']);
        $this->assertCount(13, $state['updates']);
        $this->assertTrue($state['updates']->contains('id', $read->id), 'Read history stays re-openable while every unread notice remains reachable.');
        $this->assertSame(1, AppUpdateSeen::count());
        $this->assertCount(13, AppUpdate::bellForCompany($company, 'pra', $this->cashierId)['unseenIds']);
        $this->assertCount(1, AppUpdate::bellForCompany(\App\Models\Company::find($this->fbrCompanyId), 'fbr', $this->fbrAdminId)['unseenIds']);
    }

    public function test_di_sector_targeting_is_separate_from_both_pos_panels_and_other_sectors(): void
    {
        Schema::table('companies', function (Blueprint $table) { $table->string('sector_type')->nullable(); });
        Schema::table('app_updates', function (Blueprint $table) { $table->text('target_categories')->nullable(); });
        $diId = DB::table('companies')->insertGetId(['name' => 'Synthetic DI retail', 'product_type' => 'di', 'sector_type' => 'Retail']);
        $otherId = DB::table('companies')->insertGetId(['name' => 'Synthetic DI services', 'product_type' => 'di', 'sector_type' => 'Services']);
        $di = \App\Models\Company::find($diId);
        $other = \App\Models\Company::find($otherId);
        $target = $this->makeUpdate('DI retail notice', 'di', false);
        $target->update(['target_categories' => ['di_retail']]);
        $legacyBoth = $this->makeUpdate('Both POS panels notice', 'all', false);
        $this->assertSame([$target->id], AppUpdate::forCompany($di, 'di')->pluck('id')->all());
        $this->assertSame([], AppUpdate::forCompany($other, 'di')->pluck('id')->all());
        foreach (['pra' => $this->posCompanyId, 'fbr' => $this->fbrCompanyId] as $panel => $companyId) {
            $company = \App\Models\Company::find($companyId);
            $this->assertSame([$legacyBoth->id], AppUpdate::forCompany($company, $panel)->pluck('id')->all());
            $this->assertSame([], AppUpdate::forCompany($company, 'di')->pluck('id')->all());
        }
        $this->assertSame([], AppUpdate::forCompany($di, 'pra')->pluck('id')->all());
        $this->assertSame(0, AppUpdateSeen::count());
    }

    public function test_internal_release_tracker_stays_in_history_and_out_of_customer_delivery(): void
    {
        $tracker = $this->makeUpdate('TaxNest updates ka poora record', 'all', true);
        $customerUpdate = $this->makeUpdate('Receipt and billing improvements', 'all', false);

        foreach (['pra' => $this->posCompanyId, 'fbr' => $this->fbrCompanyId] as $panel => $companyId) {
            $company = \App\Models\Company::find($companyId);
            $updates = AppUpdate::forCompany($company, $panel)->published()->liveWindow()->pluck('id');
            $this->assertSame([$customerUpdate->id], $updates->all());
        }

        $this->assertTrue(AppUpdate::findOrFail($tracker->id)->isInternalTrackerNotice());
    }

    public function test_view_all_includes_old_product_updates_without_replaying_them(): void
    {
        $old = $this->makeUpdate('Older PRA notice', 'pos', true);
        $old->forceFill(['created_at' => now()->subDays(30)])->save();
        $other = $this->makeUpdate('Older FBR notice', 'fbr_pos', false);
        $other->forceFill(['created_at' => now()->subDays(30)])->save();

        $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile')
            ->assertOk()->assertSee('/pos/whats-new/history')->assertDontSee('Older PRA notice');

        $this->get('/pos/whats-new/history')
            ->assertOk()->assertSee('Older PRA notice')->assertDontSee('Older FBR notice');
        $this->assertSame(0, AppUpdateSeen::count());
    }

    public function test_normal_popup_requires_matching_category_role_enabled_delivery_and_a_specific_acknowledgement(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->string('business_category')->nullable());
        Schema::table('app_updates', fn (Blueprint $table) => $table->text('target_categories')->nullable());
        DB::table('companies')->where('id', $this->posCompanyId)->update(['business_category' => 'salon']);
        $target = $this->makeUpdate('Salon notice', 'pos', false);
        $target->update(['target_categories' => ['salon']]);
        $other = $this->makeUpdate('Restaurant notice', 'pos', false);
        $other->update(['target_categories' => ['restaurant']]);
        $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile')
            ->assertOk()->assertSee('data-tn-auto-popup="'.$target->id.'"', false)->assertDontSee($other->title);
        $this->postJson('/pos/whats-new/seen')->assertOk();
        $this->postJson('/pos/whats-new/seen', ['update_id' => $other->id])->assertNotFound();
        $this->assertSame(0, AppUpdateSeen::count());
        $this->actingAs(User::find($this->cashierId), 'pos')->get('/pos/my-profile')
            ->assertOk()->assertDontSee('data-tn-auto-popup=', false);
        $this->actingAs(User::find($this->fbrAdminId), 'fbrpos')->get('/fbr-pos/my-profile')
            ->assertOk()->assertDontSee('data-tn-auto-popup=', false);
        \App\Models\SystemSetting::set('pos_whats_new_enabled', '0');
        $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile')
            ->assertOk()->assertDontSee('data-tn-auto-popup=', false);
        $this->postJson('/pos/whats-new/seen', ['update_id' => $target->id])->assertNotFound();
        $this->assertSame(0, AppUpdateSeen::count());
    }

    public function test_new_unread_notices_beyond_ten_can_open_on_each_product_after_dismissal(): void
    {
        $first = $this->makeUpdate('Earlier new notice', 'all', false);
        $later = [];
        for ($i = 1; $i <= 13; $i++) {
            $later[] = $this->makeUpdate('Recent routine '.$i, 'all', false)->id;
        }
        foreach (['pos' => $this->posAdminId, 'fbrpos' => $this->fbrAdminId] as $guard => $userId) {
            $path = $guard === 'pos' ? '/pos' : '/fbr-pos';
            $this->actingAs(User::find($userId), $guard);
            foreach (array_reverse($later) as $id) {
                $this->get($path.'/my-profile')->assertOk()->assertSee('data-tn-auto-popup="'.$id.'"', false);
                $this->postJson($path.'/whats-new/seen', ['update_id' => $id])->assertOk();
            }
            $this->get($path.'/my-profile')->assertOk()->assertSee('data-tn-auto-popup="'.$first->id.'"', false);
            $this->postJson($path.'/whats-new/seen', ['update_id' => $first->id])->assertOk();
            $this->get($path.'/my-profile')->assertOk()->assertDontSee('data-tn-auto-popup=', false);
        }
    }

    public function test_cutover_keeps_edits_unhide_revisions_backfills_and_retried_release_receipts_manual(): void
    {
        $this->popupMigration()->down();
        $old = $this->makeUpdate('Historical release', 'all', true);
        $this->actingAs(User::find($this->posAdminId), 'pos')->get('/pos/my-profile')
            ->assertOk()->assertDontSee(self::HERO_MARKER, false);
        $this->popupMigration()->up();
        $old->refresh()->update(['is_published' => false, 'points' => ['Updated instructions']]);
        $retry = $old->replicate();
        $retry->deployment_key = str_repeat('b', 40);
        $retry->is_published = true;
        $retry->save();
        $this->assertNull(AppUpdate::nextCustomerPopup(collect([$retry->fresh()]), []));
        $old->update(['is_published' => true]);
        $this->assertFalse($old->fresh()->popup_on_publish);

        $revision = $old->replicate();
        $revision->announcement_parent_id = $old->id;
        $revision->announcement_revision = (string) \Illuminate\Support\Str::uuid();
        $revision->save();
        $this->assertFalse($revision->fresh()->popup_on_publish);
        $this->get('/pos/my-profile')->assertOk()->assertSee('Historical release')
            ->assertDontSee(self::HERO_MARKER, false)->assertDontSee('data-tn-auto-popup=', false);

        $old->update(['archived_at' => now()]);
        DB::table('app_updates')->whereIn('id', [$old->id, $retry->id])->update(['notification_key' => null]);
        $legacyRetry = $old->replicate(['archived_at']);
        $legacyRetry->save();
        $this->assertNull(AppUpdate::nextCustomerPopup(collect([$legacyRetry->fresh()]), []));
        $restyled = $old->replicate(['archived_at']);
        $restyled->is_featured = false;
        $restyled->type = 'feature';
        $restyled->image_path = 'changed-style.png';
        $restyled->save();
        $this->assertNull(AppUpdate::nextCustomerPopup(collect([$restyled]), []));

        $draft = AppUpdate::create(['title' => 'Prospective draft', 'points' => ['Draft copy'],
            'audience' => 'all', 'is_published' => false]);
        $draft->update(['title' => $old->title, 'points' => $old->points, 'is_published' => true]);
        $this->assertNull(AppUpdate::nextCustomerPopup(collect([$draft]), []));

        DB::table('app_updates')->insert(['title' => 'Raw legacy copy', 'points' => '["Original point"]',
            'audience' => 'pos', 'is_published' => false, 'created_at' => now(), 'updated_at' => now()]);
        $rawRetry = AppUpdate::create(['title' => 'Raw legacy copy', 'points' => ['Original point'],
            'audience' => 'pos', 'is_published' => true, 'is_featured' => true]);
        $this->assertNull(AppUpdate::nextCustomerPopup(collect([$rawRetry]), []));

        $differentAudience = $restyled->replicate();
        $differentAudience->audience = 'fbr_pos';
        $differentAudience->save();
        $this->assertSame($differentAudience->id, AppUpdate::nextCustomerPopup(collect([$differentAudience]), [])?->id);
        $fresh = $this->makeUpdate('Genuinely new notice', 'all', false);
        $this->get('/pos/my-profile')->assertOk()->assertSee('data-tn-auto-popup="'.$fresh->id.'"', false);
        $this->assertSame(0, AppUpdateSeen::count());
    }

    private function noticeFilters(bool $seedLeases = true): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('agent_enabled')->default(true);
            $t->boolean('agent_core_enabled')->default(true);
            $t->boolean('is_internal_account')->default(true);
        });
        DB::table('companies')->where('id', $this->posCompanyId)->update(['company_status' => 'active']);
        \App\Services\PosFeatureService::flushGateCaches();
        Schema::create('admin_users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password');
            $t->string('role'); $t->rememberToken(); $t->timestamps();
        });
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary(); $t->foreignId('user_id')->nullable();
            $t->string('ip_address', 45)->nullable(); $t->text('user_agent')->nullable();
            $t->longText('payload'); $t->integer('last_activity');
        });
        Schema::create('pos_agent_devices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('device_uid'); $t->string('agent_version');
            $t->timestamp('last_seen_at')->nullable(); $t->timestamps();
        });
        Schema::create('agent_core_scope_leases', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('device_uid');
            $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('branch_id');
            $t->timestamp('revoked_at')->nullable(); $t->timestamp('expires_at');
            $t->string('token_hash')->nullable(); $t->string('nonce')->nullable();
            $t->json('allowed_actions')->nullable(); $t->string('permission_version')->nullable();
            $t->text('signing_secret')->nullable(); $t->unsignedBigInteger('last_sequence')->default(0);
            $t->string('last_chain_hash')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2027_01_01_220128_add_notice_recipient_filters.php'))->up();
        if (!$seedLeases) return;
        foreach (['new' => '1.13.74', 'old' => '7.1.2', 'fallback' => '1.0.0', 'late' => '1.13.74'] as $uid => $version) {
            $key = ['company_id' => $this->posCompanyId, 'device_uid' => $uid];
            DB::table('pos_agent_devices')->insert($key + [
                'agent_version' => $version, 'notice_version_at' => $uid === 'late' ? now()->subMinutes(2) : now(),
            ]);
            DB::table('agent_core_scope_leases')->insert($key + [
                'user_id' => $this->posAdminId, 'branch_id' => 0, 'expires_at' => now()->addHour(),
            ]);
        }
    }

    public function test_preview_and_publish_recheck_fresh_scoped_counters_and_reminders(): void
    {
        $this->noticeFilters();
        $this->actingAs(\App\Models\AdminUser::create([
            'name' => 'Release', 'email' => 'release@example.test', 'password' => bcrypt('fiction'), 'role' => 'super_admin',
        ]), 'admin');
        $url = '/admin/app-updates';
        $data = ['audience' => 'pos', 'audience_family' => 'all', 'audience_scope' => 'all',
            'windows_channel' => 'modern', 'recipient_role' => 'company_admin',
            'title' => 'Counter help', 'points_text' => 'Open help for guidance.'];
        foreach (['modern','legacy'] as $channel) {
            $this->postJson("$url/audience-preview", ['windows_channel' => $channel] + $data)
                ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('products.pra', 1)
                ->assertJsonPath('counters.mixed', 1)->assertJsonPath('counters.unknown', 1)->assertJsonPath('counters.stale', 1);
        }
        $this->postJson("$url/audience-preview", ['audience' => 'all', 'windows_channel' => 'any'] + $data)
            ->assertOk()->assertJsonPath('count', 2)->assertJsonPath('products.di', 0);
        $this->postJson("$url/audience-preview", ['audience' => 'fbr_pos'] + $data)->assertUnprocessable();
        $this->postJson("$url/audience-preview", ['audience' => 'di', 'windows_channel' => 'any'] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertRedirect();
        $notice = AppUpdate::sole();
        $this->postJson("$url/$notice->id/reannounce")->assertRedirect();
        $copy = AppUpdate::where('announcement_parent_id', $notice->id)->sole();
        $this->assertSame('modern', $copy->windows_channel);
        $this->assertSame('company_admin', $copy->recipient_role);
        $this->assertFalse((bool) $copy->popup_on_publish);
        $this->postJson("$url/$notice->id/toggle")->assertRedirect();
        DB::table('agent_core_scope_leases')->where('device_uid', 'new')->update(['revoked_at' => now()]);
        $this->postJson("$url/audience-preview", $data)->assertOk()->assertJsonPath('count', 0)->assertJsonPath('counters.unbound', 1);
        foreach ([$url, "$url/$notice->id/update", "$url/$notice->id/toggle", "$url/$notice->id/reannounce"] as $target) {
            $this->postJson($target, $data)->assertUnprocessable();
        }
        $this->assertFalse((bool) $notice->fresh()->is_published);
        $this->assertSame(2, AppUpdate::count());
    }

    public function test_same_company_role_and_counter_filters_apply_to_history_popup_details_and_reads(): void
    {
        $existing = $this->makeUpdate('Original shared', 'all', false);
        $oldKey = $existing->contentKey();
        $this->noticeFilters();
        $this->assertSame($oldKey, $existing->fresh()->contentKey());
        $create = fn ($title, $channel) => AppUpdate::create([
            'title' => $title, 'points' => ['Fictional point'], 'audience' => 'pos', 'is_published' => true,
            'recipient_role' => 'company_admin', 'windows_channel' => $channel,
        ]);
        $general = $create('Admin only', 'any');
        $modern = $create('Modern only', 'modern');
        $legacy = $create('Legacy only', 'legacy');
        $this->makeUpdate('Separate DI', 'di', false);
        $url = 'https://localhost/pos/whats-new';
        $this->actingAs(User::findOrFail($this->cashierId), 'pos')->getJson("$url/history")->assertForbidden();
        $manager = User::findOrFail($this->cashierId);
        $manager->pos_role = 'pos_manager';
        $this->actingAs($manager, 'pos')->get("$url/history")->assertOk()->assertSee('Original shared')->assertDontSee('Admin only');
        $this->postJson("$url/seen", ['update_id' => $general->id])->assertNotFound();
        $this->actingAs(User::findOrFail($this->posAdminId), 'pos');
        $headers = ['X-Notice-Context' => "pra:{$this->posAdminId}:{$this->posCompanyId}:1"];
        $this->getJson("$url/history?bell=live", $headers)->assertOk()->assertJsonPath('unread', [$general->id, $existing->id]);
        foreach (['new' => $modern, 'old' => $legacy, 'late' => null, 'fallback' => null, 'missing' => null] as $uid => $match) {
            $this->withSession([auth('pos')->getName() => $this->posAdminId, 'desktop_counter_resume_scope' => [
                'company_id' => (string) $this->posCompanyId, 'user_id' => (string) $this->posAdminId,
                'branch_id' => '0', 'selection' => session('active_branch_id'), 'device_id' => $uid,
            ]]);
            $ids = [$general->id, $existing->id];
            if ($match) array_unshift($ids, $match->id);
            $response = $this->getJson("$url/history?bell=live", $headers)->assertOk()
                ->assertJsonPath('unread', $ids)->assertJsonPath('popup', $ids[0]);
            $history = $this->get("$url/history")->assertOk()->assertDontSee('Separate DI');
            foreach ([$modern, $legacy] as $item) {
                if ($item === $match) {
                    $history->assertSee($item->title);
                    $this->assertStringContainsString($item->title, $response->json('details'));
                } else {
                    $history->assertDontSee($item->title);
                    $this->assertStringNotContainsString($item->title, $response->json('details'));
                    $this->postJson("$url/seen", ['update_id' => $item->id])->assertNotFound();
                }
            }
        }
        $this->assertSame(0, AppUpdateSeen::count());
        $this->postJson("$url/seen", ['update_id' => $general->id])->assertOk();
        $this->getJson("$url/history?bell=live", $headers)->assertJsonPath('unread', [$existing->id]);
    }

    public function test_online_only_head_office_and_real_local_core_enrollment_have_distinct_reach(): void
    {
        $this->noticeFilters(false);
        Schema::create('pos_print_jobs', fn (Blueprint $t) => $t->string('device_uid')->nullable());
        $id = $this->posCompanyId;
        $this->assertFalse(DB::table('branches')->where('company_id', $id)->exists());
        $this->assertSame(0, DB::table('agent_core_scope_leases')->count());
        DB::table('companies')->where('id', $id)->update(['is_internal_account' => false, 'agent_core_enabled' => false]);
        $company = \App\Models\Company::findOrFail($id);
        $admin = User::findOrFail($this->posAdminId);
        $release = \App\Models\AdminUser::create([
            'name' => 'Release', 'email' => 'preview@example.test', 'password' => bcrypt('fiction'), 'role' => 'super_admin',
        ]);
        $any = $this->makeUpdate('Any platform', 'pos', false);
        $targets = [];
        $sync = new \ReflectionMethod(\App\Http\Controllers\AgentController::class, 'syncAgentDevice');
        foreach (['modern' => '1.13.74', 'legacy' => '7.1.1'] as $channel => $version) {
            $device = 'device-'.$channel;
            DB::table('pos_agent_devices')->insert(['company_id' => $id, 'device_uid' => $device, 'agent_version' => $version]);
            $beat = \Illuminate\Http\Request::create('/', 'POST', ['device_uid' => $device, 'version' => $version]);
            $sync->invoke(app(\App\Http\Controllers\AgentController::class), $company, $beat, [], true);
            $this->assertNotNull(DB::table('pos_agent_devices')->where('device_uid', $device)->value('notice_version_at'));
            $targets[$channel] = AppUpdate::create([
                'title' => 'Channel '.$channel, 'points' => ['Example'], 'audience' => 'pos',
                'is_published' => true, 'recipient_role' => 'company_admin', 'windows_channel' => $channel,
            ]);
        }
        $preview = function ($channel, $count) use ($release) {
            $this->actingAs($release, 'admin')->postJson('/admin/app-updates/audience-preview', [
                'audience' => 'pos', 'audience_family' => 'all', 'audience_scope' => 'all',
                'recipient_role' => 'company_admin', 'windows_channel' => $channel,
            ])->assertOk()->assertJsonPath('count', $count);
        };
        $bell = function ($ids) use ($admin, $id) {
            $this->actingAs($admin, 'pos')->getJson('https://localhost/pos/whats-new/history?bell=live',
                ['X-Notice-Context' => "pra:{$admin->id}:{$id}:1"])->assertOk()->assertJsonPath('unread', $ids);
        };
        $enroll = function ($channel) use ($admin, $id) {
            app()->instance('currentCompanyId', $id);
            return $this->actingAs($admin, 'pos')->withSession([auth('pos')->getName() => $admin->id])
                ->getJson('https://localhost/pos/desktop/local-core-scope', [
                    'X-NestPOS-Counter-Resume' => '1', 'X-NestPOS-Head-Office' => '1',
                    'X-NestPOS-Device-Uid' => 'device-'.$channel,
                ]);
        };
        $preview('any', 1);
        foreach ($targets as $channel => $target) {
            $preview($channel, 0);
            $denied = $enroll($channel);
            $this->assertLessThan(500, $denied->status());
            $this->assertNull($denied->json('lease.lease_id'));
            $bell([$any->id]);
        }
        $this->assertSame(0, DB::table('agent_core_scope_leases')->count());

        // Fixture-only entitlement control. Obtain leases through the actual desktop route.
        DB::table('companies')->where('id', $id)->update(['is_internal_account' => true, 'agent_core_enabled' => true]);
        \App\Services\PosFeatureService::flushGateCaches();
        foreach ($targets as $channel => $target) {
            $preview($channel, 0);
            $enroll($channel)->assertOk()->assertJsonPath('lease.head_office', true);
            $preview($channel, 1);
            $bell([$target->id, $any->id]);
            session()->forget('desktop_counter_resume_scope');
            $bell([$any->id]);
        }
        DB::table('companies')->where('id', $id)->update(['agent_core_enabled' => false]);
        foreach ($targets as $channel => $target) $preview($channel, 0);
        $this->assertSame(0, AppUpdateSeen::count());
    }

    public function test_print_traffic_neither_renews_nor_erases_enrolled_notice_evidence(): void
    {
        $this->noticeFilters(false);
        Schema::table('companies', function (Blueprint $t) {
            $t->string('agent_api_key')->nullable();
            $t->string('agent_version')->nullable();
            $t->timestamp('agent_last_seen')->nullable();
            $t->text('pos_printer_settings')->nullable();
        });
        Schema::table('pos_agent_devices', function (Blueprint $t) {
            $t->text('printers')->nullable();
            $t->timestamp('printers_reported_at')->nullable();
        });
        Schema::create('pos_transactions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id');
            $t->string('pra_invoice_number')->nullable(); $t->string('pra_status')->nullable(); $t->timestamps();
        });
        Schema::create('pos_print_jobs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('device_uid');
            $t->string('target_printer')->nullable(); $t->string('status');
        });
        $id = $this->posCompanyId;
        $uid = 'fixture-notice-counter';
        $modern = '1.13.74';
        $legacy = '7.1.1';
        $key = 'agent_device_beat_'.$id.'_'.md5($uid);
        $start = now()->startOfSecond();
        $this->travelTo($start->copy());
        $agentKey = 'fictional-notice-agent';
        DB::table('companies')->where('id', $id)->update(['agent_api_key' => $agentKey]);
        $headers = ['Authorization' => 'Bearer '.$agentKey];
        Cache::put('taxnest_agent_latest_release', ['tag' => null, 'assets' => [], 'available' => false], 600);
        Cache::put('print_jobs_housekeeping_'.$id, 1, 600);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $beat = fn ($v) => $this->postJson('/api/agent/heartbeat', ['device_uid' => $uid, 'version' => $v], $headers)
            ->assertOk()->assertJsonPath('ok', true);
        $poll = fn ($v) => $this->getJson("/api/agent/print-jobs?device_uid=$uid&version=$v&wait=0", $headers)
            ->assertOk()->assertJsonPath('jobs', []);
        // A finished fictional job can only take the ignored callback path. No spool or claim.
        DB::table('pos_print_jobs')->insert(['id' => 77, 'company_id' => $id, 'device_uid' => $uid, 'status' => 'printed']);
        $result = fn ($v) => $this->postJson('/api/agent/print-jobs/77/result',
            ['device_uid' => $uid, 'version' => $v, 'success' => true], $headers)
            ->assertOk()->assertJsonPath('ignored_stale_result', true);
        $device = fn () => DB::table('pos_agent_devices')->where('company_id', $id)->where('device_uid', $uid)->first();
        $release = \App\Models\AdminUser::create([
            'name' => 'Release', 'email' => 'preview@example.test', 'password' => bcrypt('fiction'), 'role' => 'super_admin',
        ]);
        $admin = User::findOrFail($this->posAdminId);
        $any = $this->makeUpdate('Ordinary notice', 'pos', false);
        $targets = [];
        foreach (['modern', 'legacy'] as $channel) {
            $targets[$channel] = AppUpdate::create([
                'title' => 'Only '.$channel, 'points' => ['Example'], 'audience' => 'pos',
                'is_published' => true, 'recipient_role' => 'company_admin', 'windows_channel' => $channel,
            ]);
        }
        $reach = function (?string $expected) use ($targets, $release, $admin, $id, $any) {
            foreach ($targets as $channel => $target) {
                $this->actingAs($release, 'admin')->postJson('/admin/app-updates/audience-preview', [
                    'audience' => 'pos', 'audience_family' => 'all', 'audience_scope' => 'all',
                    'recipient_role' => 'company_admin', 'windows_channel' => $channel,
                ])->assertOk()->assertJsonPath('count', (int) ($expected === $channel));
            }
            $url = 'https://localhost/pos/whats-new/history';
            $ids = $expected ? [$targets[$expected]->id, $any->id] : [$any->id];
            $this->actingAs($admin, 'pos')->getJson($url.'?bell=live',
                ['X-Notice-Context' => "pra:{$admin->id}:{$id}:1"])->assertOk()->assertJsonPath('unread', $ids);
            $history = $this->get($url)->assertOk()->assertSee($any->title);
            foreach ($targets as $channel => $target) {
                if ($channel === $expected) $history->assertSee($target->title);
                else $history->assertDontSee($target->title);
            }
        };

        $beat($modern);
        $stamp = $device()->notice_version_at;
        $this->assertSame($start->toDateTimeString(), $stamp);
        app()->instance('currentCompanyId', $id);
        $this->actingAs($admin, 'pos')->withSession([auth('pos')->getName() => $admin->id])
            ->getJson('https://localhost/pos/desktop/local-core-scope', [
                'X-NestPOS-Counter-Resume' => '1', 'X-NestPOS-Head-Office' => '1', 'X-NestPOS-Device-Uid' => $uid,
            ])->assertOk()->assertJsonPath('lease.head_office', true);
        $reach('modern');
        foreach ([5 => $poll, 70 => $result] as $second => $traffic) {
            $this->travelTo($start->copy()->addSeconds($second));
            Cache::forget($key);
            $traffic($modern);
            $this->assertSame(now()->toDateTimeString(), $device()->last_seen_at);
            $this->assertSame($stamp, $device()->notice_version_at, 'Ordinary Agent traffic must preserve the original heartbeat');
            $reach('modern');
        }
        $this->travelTo($start->copy()->addSeconds(119));
        $reach('modern');
        $this->travelTo($start->copy()->addSeconds(120));
        $poll($modern);
        $reach(null);
        $beat($modern);
        $reach('modern');
        Cache::put($key, 1, 60);
        $poll($legacy);
        $this->assertNull($device()->notice_version_at);
        Cache::forget($key);
        $result($modern);
        $reach(null);
        $beat($legacy);
        $poll($legacy);
        $reach('legacy');
        Cache::forget($key);
        $poll($modern);
        $result($legacy);
        $reach(null);
        $beat($modern);
        $reach('modern');

        // Deterministically interleave a different valid observation between
        // the first registry read and the write, on both throttle paths.
        $replacement = null;
        DB::listen(function ($query) use (&$replacement, $id, $uid) {
            if (!$replacement || !str_starts_with(strtolower($query->sql), 'select')
                || !str_contains($query->sql, 'pos_agent_devices') || !in_array($uid, $query->bindings, true)) return;
            $version = $replacement;
            $replacement = null;
            DB::table('pos_agent_devices')->where('company_id', $id)->where('device_uid', $uid)->update([
                'agent_version' => $version, 'notice_version_at' => now(), 'last_seen_at' => now(),
            ]);
        });
        $this->travelTo($start->copy()->addSeconds(125));
        Cache::forget($key);
        $replacement = $legacy;
        $poll($modern);
        $this->assertNull($replacement);
        $this->assertSame($legacy, $device()->agent_version);
        $reach('legacy');
        $this->travelTo($start->copy()->addSeconds(130));
        Cache::put($key, 1, 60);
        $replacement = $modern;
        $result($modern);
        $this->assertNull($replacement);
        $this->assertSame(now()->toDateTimeString(), $device()->notice_version_at);
        $reach('modern');

        // A sibling counter and the same UID in a different company cannot lose evidence.
        foreach ([[$id, 'sibling'], [$this->fbrCompanyId, $uid]] as [$tenant, $other]) {
            DB::table('pos_agent_devices')->insert(['company_id' => $tenant, 'device_uid' => $other,
                'agent_version' => $modern, 'notice_version_at' => now()]);
        }
        $result($legacy);
        $this->assertNull($device()->notice_version_at);
        $this->assertSame(2, DB::table('pos_agent_devices')->whereNotNull('notice_version_at')->count());
        $reach(null);
        $this->assertSame(0, AppUpdateSeen::count());
        $this->assertSame('printed', DB::table('pos_print_jobs')->where('id', 77)->value('status'));
    }
}
