<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Franchise;
use App\Models\User;
use App\Services\TaxNestConnect\ResellerAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ConnectResellerAccessTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    private Franchise $a;

    private Franchise $b;

    private Company $company;

    private User $owner;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-partner.enabled' => true, 'taxnest-connect-partner.reseller_sandbox' => true]);
        $this->admin = AdminUser::create(['name' => 'Sandbox admin', 'email' => 'reseller-admin@example.test', 'password' => 'fixture', 'role' => 'super_admin']);
        foreach (['a', 'b'] as $k) {
            $this->$k = Franchise::create(['name' => 'Partner '.$k, 'email' => "partner-{$k}@example.test", 'password' => 'fixture', 'status' => 'active', 'commission_rate' => 0]);
        }
        $this->company = new Company;
        $this->company->forceFill(['name' => 'Sandbox shop', 'ntn' => '9876543', 'franchise_id' => $this->a->id, 'product_type' => 'fbrpos',
            'status' => 'approved', 'company_status' => 'active', 'fbr_pos_enabled' => true, 'email' => 'private-customer@example.test'])->save();
        $this->branch = $this->branch('Shared branch', 'SHD');
        $this->owner = User::create(['company_id' => $this->company->id, 'product_type' => 'fbrpos', 'role' => 'company_admin', 'is_active' => true,
            'name' => 'Owner', 'email' => 'owner-private@example.test', 'password' => 'fixture']);
    }

    private function branch(string $name, string $code): Branch
    {
        return Branch::create(['company_id' => $this->company->id, 'name' => $name, 'code' => $code, 'address' => 'Private street', 'is_active' => true]);
    }

    private function adminMove(string $action, int $generation = 1)
    {
        return $this->actingAs($this->admin, 'admin')->postJson(route('connect.reseller.transition', [$this->a->id, $action]), ['generation' => $generation]);
    }

    private function onboard(): void
    {
        $this->adminMove('invite', 0)->assertRedirect();
        $this->actingAs($this->a, 'franchise')->postJson(route('connect.reseller.accept'), ['generation' => 1])->assertRedirect();
        $this->adminMove('approve')->assertRedirect();
    }

    private function assignment(int $gen = 1): string
    {
        $this->actingAs($this->admin, 'admin')->postJson(route('connect.reseller.permission', [$this->a->id, $this->company->id, 'grant']), ['generation' => $gen])->assertRedirect();

        return DB::table('connect_reseller_assignments')->where('company_id', $this->company->id)->value('assignment_key');
    }

    private function share(?string $key = null)
    {
        return $this->actingAs($this->owner, 'fbrpos')->postJson(route('fbrpos.connect-partner.share', $this->branch->id),
            ['partner_id' => $this->a->id] + ($key ? ['assignment_key' => $key] : []));
    }

    private function names(Franchise $actor)
    {
        return $this->actingAs($actor, 'franchise')->getJson(route('connect.reseller.customer', $this->company->id));
    }

    public function test_invited_accepted_approved_and_capability_are_independent_and_owner_can_revoke(): void
    {
        $other = $this->branch('Unshared branch', 'PRIVATE-CODE');
        $this->actingAs($this->admin, 'admin')->get(route('connect.reseller.admin'))->assertOk()->assertSee('Partner a');
        $this->adminMove('invite', 0)->assertRedirect();
        $this->adminMove('approve')->assertConflict();
        $this->actingAs($this->b, 'franchise')->postJson(route('connect.reseller.accept'), ['generation' => 1, 'franchise_id' => $this->a->id])->assertConflict();
        $this->actingAs($this->a, 'franchise')->get(route('connect.reseller.portal'))->assertSee('Accept sandbox invitation');
        $this->actingAs($this->a, 'franchise')->postJson(route('connect.reseller.accept'), ['generation' => 1])->assertRedirect();
        $this->names($this->a)->assertNotFound();
        $this->adminMove('approve')->assertRedirect();
        $this->names($this->a)->assertNotFound();
        $this->share()->assertRedirect(); // preview-only approval before a scoped company assignment.
        $key = $this->assignment();
        $this->names($this->a)->assertOk()->assertDontSee($this->branch->name);
        $this->actingAs($this->owner, 'fbrpos')->get(route('fbrpos.connect-partner.consent'))->assertSee($key)->assertSee('Record consent');
        $this->share()->assertConflict();
        $this->share($key)->assertRedirect();
        $page = $this->names($this->a)->assertOk()->assertSee($this->branch->name)->assertDontSee($other->name)
            ->assertDontSee('Private street')->assertDontSee('PRIVATE-CODE')->assertDontSee($key)->assertDontSee($this->company->email)
            ->assertDontSee($this->owner->email);
        self::assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->names($this->b)->assertNotFound();
        $this->actingAs($this->owner, 'fbrpos')->postJson(route('fbrpos.connect-partner.revoke', $this->branch->id))->assertRedirect();
        $this->names($this->a)->assertDontSee($this->branch->name);
        $this->actingAs($this->admin, 'admin')->get(route('connect.reseller.manage', $this->a->id))->assertOk()
            ->assertSee('Permission granted')->assertSee('Profile approved');
        Http::assertNothingSent();
    }

    public function test_raw_sql_transfer_and_return_while_off_never_restores_previous_assignment_or_consent(): void
    {
        $this->onboard();
        $old = $this->assignment();
        $this->share($old)->assertRedirect();
        config(['taxnest-connect.enabled' => false, 'taxnest-connect-partner.reseller_sandbox' => false]);
        DB::table('companies')->where('id', $this->company->id)->update(['franchise_id' => $this->b->id]);
        DB::table('companies')->where('id', $this->company->id)->update(['franchise_id' => $this->a->id]);
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-partner.reseller_sandbox' => true]);
        $this->names($this->a)->assertNotFound();
        $next = $this->assignment();
        self::assertNotSame($old, $next);
        $this->names($this->a)->assertOk()->assertDontSee($this->branch->name);
        $this->share($old)->assertConflict();
        $this->share($next)->assertRedirect();
        $this->names($this->a)->assertSee($this->branch->name);
        $this->assertDatabaseHas('connect_reseller_events', ['company_id' => $this->company->id, 'actor_type' => 'system', 'event' => 'company_reassigned']);
    }

    public function test_off_switch_allows_only_prior_revocation_and_history_and_production_cannot_activate(): void
    {
        $this->onboard();
        $key = $this->assignment();
        $this->share($key)->assertRedirect();
        config(['taxnest-connect.enabled' => false, 'taxnest-connect-partner.enabled' => false, 'taxnest-connect-partner.reseller_sandbox' => false]);
        $this->names($this->a)->assertNotFound();
        $this->share($key)->assertNotFound();
        $this->actingAs($this->owner, 'fbrpos')->get(route('fbrpos.connect-partner.consent'))->assertOk()->assertSee('Revoke branch consent');
        $this->postJson(route('fbrpos.connect-partner.revoke', $this->branch->id))->assertRedirect();
        $this->adminMove('revoke')->assertRedirect();
        $this->actingAs($this->admin, 'admin')->get(route('connect.reseller.manage', $this->a->id))->assertOk()->assertSee('Profile revoked');
        $this->adminMove('invite')->assertNotFound();
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-partner.enabled' => true, 'taxnest-connect-partner.reseller_sandbox' => true]);
        $this->adminMove('invite')->assertRedirect();
        $this->actingAs($this->a, 'franchise')->postJson(route('connect.reseller.accept'), ['generation' => 1])->assertConflict();
        $this->app->instance('env', 'production');
        try {
            $this->names($this->a)->assertNotFound();
            $this->withSession(['_token' => 'sandbox-csrf-token'])->withHeader('X-CSRF-TOKEN', 'sandbox-csrf-token');
            $this->adminMove('revoke', 2)->assertNotFound();
            self::assertFalse(ResellerAccess::enabled());
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_grant_requires_matching_company_and_active_subjects_and_readonly_cannot_operate(): void
    {
        $this->onboard();
        $key = $this->assignment();
        $this->share($key)->assertRedirect();
        $wrong = route('connect.reseller.permission', [$this->b->id, $this->company->id, 'grant']);
        $this->actingAs($this->admin, 'admin')->postJson($wrong, ['generation' => 1])->assertConflict();
        $this->withSession(['impersonation' => ['readonly' => true, 'guard' => 'fbrpos', 'admin_id' => $this->admin->id, 'company_id' => $this->company->id]])->getJson(route('connect.reseller.manage', $this->a->id))->assertForbidden();
        session()->forget('impersonation');
        $this->admin->update(['role' => 'support']);
        $this->actingAs($this->admin, 'admin')->getJson(route('connect.reseller.admin'))->assertForbidden();
        $this->branch->update(['is_active' => false]);
        $this->names($this->a)->assertOk()->assertDontSee($this->branch->name);
        $this->company->forceFill(['company_status' => 'suspended'])->save();
        $this->names($this->a)->assertNotFound();
        $this->a->update(['status' => 'inactive']);
        $this->names($this->a)->assertRedirect('/franchise/login');
    }

    public function test_assignment_revoke_and_profile_revocation_require_a_fresh_scoped_grant(): void
    {
        $this->onboard();
        $key = $this->assignment();
        $this->share($key)->assertRedirect();
        $revoke = route('connect.reseller.permission', [$this->a->id, $this->company->id, 'revoke']);
        $this->actingAs($this->admin, 'admin')->postJson($revoke, ['generation' => 1, 'assignment_key' => $key])->assertRedirect();
        $new = $this->assignment();
        $this->postJson($revoke, ['generation' => 1, 'assignment_key' => $key])->assertConflict();
        $this->names($this->a)->assertOk()->assertDontSee($this->branch->name);
        $this->share($new)->assertRedirect();
        $this->adminMove('revoke')->assertRedirect();
        $this->names($this->a)->assertNotFound();
        $this->adminMove('invite')->assertRedirect();
        $this->actingAs($this->a, 'franchise')->postJson(route('connect.reseller.accept'), ['generation' => 2])->assertRedirect();
        $this->adminMove('approve', 2)->assertRedirect();
        $this->names($this->a)->assertNotFound();
        $next = $this->assignment(2);
        self::assertNotSame($new, $next);
        $this->names($this->a)->assertOk()->assertDontSee($this->branch->name);
    }

    public function test_admin_can_revoke_a_dormant_assignment_before_a_company_is_restored(): void
    {
        $this->onboard();
        $key = $this->assignment();
        $this->share($key)->assertRedirect();
        $this->names($this->a)->assertOk()->assertSee($this->branch->name);

        $manage = route('connect.reseller.manage', $this->a->id);
        $revoke = route('connect.reseller.permission', [$this->a->id, $this->company->id, 'revoke']);
        $this->actingAs($this->admin, 'admin')->get($manage)->assertOk()->assertSee($revoke, false);

        $this->company->forceFill(['company_status' => 'suspended'])->save();
        $this->names($this->a)->assertNotFound();
        $this->actingAs($this->admin, 'admin')->get($manage)->assertOk()->assertSee($revoke, false);

        DB::table('companies')->where('id', $this->company->id)->update(['deleted_at' => now()]);
        config(['taxnest-connect-partner.reseller_sandbox' => false]);
        $this->get($manage)->assertOk()->assertSee('Revoke branch-name access')->assertSee($revoke, false);
        $this->postJson($revoke, ['generation' => 1, 'assignment_key' => $key])->assertRedirect($manage);
        $this->get($manage)->assertOk()->assertDontSee($revoke, false);
        $this->assertDatabaseMissing('connect_reseller_assignments', ['assignment_key' => $key, 'revoked_at' => null]);
        $this->assertDatabaseMissing('connect_partner_branch_grants', ['reseller_assignment_key' => $key, 'revoked_at' => null]);

        DB::table('companies')->where('id', $this->company->id)->update(['deleted_at' => null, 'company_status' => 'active']);
        config(['taxnest-connect-partner.reseller_sandbox' => true]);
        $this->names($this->a)->assertNotFound();
        $this->actingAs($this->admin, 'admin')->get($manage)->assertOk()->assertSee('Grant branch-name access');
        self::assertNotSame($key, $this->assignment());
        $this->names($this->a)->assertOk()->assertDontSee($this->branch->name);
        Http::assertNothingSent();
    }

    public function test_external_franchise_uses_existing_native_provisioning_then_a_separate_invitation(): void
    {
        $directory = $this->actingAs($this->admin, 'admin')->get(route('connect.reseller.admin'));
        $directory->assertOk()->assertSee(route('saas.admin.franchises').'#create-franchise', false);
        $this->get(route('saas.admin.franchises'))->assertOk()->assertSee('Create Franchise')->assertSee(route('connect.reseller.admin'), false);
        $this->post(route('saas.admin.franchises.store'), ['name' => 'New native partner', 'email' => 'new-partner@example.test',
            'commission_rate' => 7, 'password' => 'ValidFixtureOnly!176'])->assertRedirect();
        $p = Franchise::where('email', 'new-partner@example.test')->sole();
        $this->assertDatabaseCount('connect_reseller_profiles', 0);
        $this->actingAs($p, 'franchise')->getJson(route('connect.reseller.portal'))->assertNotFound();
        $this->actingAs($this->admin, 'admin')->postJson(route('connect.reseller.transition', [$p->id, 'invite']), ['generation' => 0])->assertRedirect();
        $this->actingAs($p, 'franchise')->get('/franchise/dashboard')->assertSee(route('franchise.connect.customers'), false);
        $this->get(route('franchise.connect.customers'))->assertSee(route('connect.reseller.portal'), false);
        $this->get(route('connect.reseller.portal'))->assertSee('Accept sandbox invitation');
        $this->assertDatabaseCount('connect_reseller_assignments', 0);
        self::assertSame(7.0, $p->fresh()->commission_rate);
        self::assertSame(3, Franchise::count());
    }

    public function test_production_requires_a_fresh_invitation_assignment_and_owner_consent(): void
    {
        $this->onboard();
        $sandboxKey = $this->assignment();
        $this->share($sandboxKey)->assertRedirect();
        $this->names($this->a)->assertOk()->assertSee($this->branch->name);

        $this->withSession(['_token' => 'production-reseller-fixture-token'])
            ->withHeader('X-CSRF-TOKEN', 'production-reseller-fixture-token')
            ->withHeader('X-Forwarded-Proto', 'https');
        $this->app->instance('env', 'production');
        try {
            $directory = route('connect.reseller.admin');
            $portal = route('connect.reseller.portal');
            $consent = route('fbrpos.connect-partner.consent');
            $this->actingAs($this->admin, 'admin')->getJson($directory)->assertNotFound();
            $this->actingAs($this->owner, 'fbrpos')->getJson($consent)->assertNotFound();

            config(['taxnest-connect-partner.reseller_production' => true]);
            $this->names($this->a)->assertNotFound();
            $this->getJson($portal)->assertNotFound();
            $this->getJson(route('franchise.connect.customers'))->assertNotFound();
            $this->share($sandboxKey)->assertConflict();
            $this->share()->assertConflict();

            $this->actingAs($this->admin, 'admin')->get($directory)->assertOk()->assertSee('Connect resellers');
            $this->adminMove('invite', 0)->assertRedirect();
            $this->actingAs($this->a, 'franchise')->get('/franchise/dashboard')
                ->assertSee(route('connect.reseller.portal', [], false), false);
            $this->get($portal)->assertOk()->assertSee('Accept reseller invitation')->assertDontSee('Profile approved');
            $this->postJson(route('connect.reseller.accept'), ['generation' => 1])->assertConflict();
            $this->postJson(route('connect.reseller.accept'), ['generation' => 2])->assertRedirect();
            $this->adminMove('approve', 2)->assertRedirect();
            $productionKey = $this->assignment(2);
            self::assertNotSame($sandboxKey, $productionKey);
            $this->names($this->a)->assertOk()->assertDontSee($this->branch->name);
            $this->share($sandboxKey)->assertConflict();
            $this->share($productionKey)->assertRedirect();
            $this->names($this->a)->assertOk()->assertSee($this->branch->name)
                ->assertDontSee($this->owner->email)->assertDontSee('Private street');
            $this->names($this->b)->assertNotFound();

            config(['taxnest-connect-partner.reseller_production' => false]);
            $this->names($this->a)->assertNotFound();
            $this->share($productionKey)->assertNotFound();
            $this->actingAs($this->owner, 'fbrpos')->get($consent)->assertOk()->assertSee('Revoke branch consent');
            $this->postJson(route('fbrpos.connect-partner.revoke', $this->branch->id))->assertRedirect();
            $this->adminMove('revoke', 2)->assertRedirect();
            $this->get($directory)->assertOk()->assertSee('Revoked');
            config(['taxnest-connect-partner.reseller_production' => true]);
            $this->names($this->a)->assertNotFound();
            $this->assertDatabaseMissing('connect_partner_branch_grants', ['reseller_assignment_key' => $productionKey, 'revoked_at' => null]);
            Http::assertNothingSent();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_empty_rollback_and_reinstall_leave_historical_preview_consents_unchanged(): void
    {
        $this->share()->assertRedirect();
        $migration = require database_path('migrations/2027_01_01_000149_create_connect_reseller_profiles.php');
        $migration->down();
        self::assertFalse(Schema::hasTable('connect_reseller_profiles'));
        self::assertFalse(Schema::hasColumn('connect_partner_branch_grants', 'reseller_assignment_key'));
        $migration->up();
        $this->assertDatabaseHas('connect_partner_branch_grants', ['company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'reseller_assignment_key' => null, 'revoked_at' => null]);
        Http::assertNothingSent();
    }

    public function test_rollback_rejects_populated_reseller_history(): void
    {
        $this->onboard();
        $migration = require database_path('migrations/2027_01_01_000149_create_connect_reseller_profiles.php');
        try {
            $migration->down();
            $this->fail('Populated evidence must survive rollback');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Retain reseller', $e->getMessage());
        }
        self::assertTrue(Schema::hasTable('connect_reseller_profiles'));
        $this->assertDatabaseCount('connect_reseller_events', 3);
    }
}
