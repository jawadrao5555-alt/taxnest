<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\Franchise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConnectPartnerPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_franchise_login_and_explicit_enablement_are_required(): void
    {
        $url = route('franchise.connect.customers');
        config(['taxnest-connect-partner.enabled' => true]);
        $this->get($url)->assertRedirect('/franchise/login');

        config(['taxnest-connect-partner.enabled' => false]);
        $this->actingAs($this->franchise('first'), 'franchise')->getJson($url)->assertNotFound();
    }

    public function test_assigned_companies_can_be_filtered_and_registration_metadata_is_private(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $mine = $this->franchise('own');
        $other = $this->franchise('other');
        $pending = $this->company($mine, 'Fictional pending customer', 'pending');
        $approved = $this->company($mine, 'Fictional approved customer', 'approved');
        $unrelated = $this->company($other, 'Unrelated customer', 'pending');
        $archived = $this->company($mine, 'Archived customer', 'pending');
        Company::query()->whereKey($archived->id)->update(['deleted_at' => now()]);

        $listing = $this->actingAs($mine, 'franchise')
            ->get(route('franchise.connect.customers', ['review' => 'pending', 'franchise_id' => $other->id]))
            ->assertOk()
            ->assertSee($pending->name)
            ->assertDontSee($approved->name)
            ->assertDontSee($unrelated->name)
            ->assertDontSee($archived->name)
            ->assertDontSee($pending->email);
        $this->assertPrivateNoStore($listing);

        $this->get(route('franchise.connect.customers.show', $pending->id))
            ->assertOk()->assertSee($pending->name)->assertDontSee($pending->email);
        $this->getJson(route('franchise.connect.customers.show', $unrelated->id))->assertNotFound();
        $this->getJson(route('franchise.connect.customers.show', $archived->id))->assertNotFound();
        $this->postJson(route('franchise.connect.customers.show', $pending->id))->assertMethodNotAllowed();

        Company::query()->whereKey($pending->id)->update(['franchise_id' => $other->id]);
        $this->getJson(route('franchise.connect.customers.show', $pending->id))->assertNotFound();
    }

    public function test_suspended_franchise_cannot_access_connect_portal(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $franchise = $this->franchise('suspended');
        $franchise->update(['status' => 'inactive']);

        $this->actingAs($franchise, 'franchise')
            ->get(route('franchise.connect.customers'))
            ->assertRedirect('/franchise/login');
    }

    public function test_owner_shares_one_branch_and_revokes_without_duplicate_audit_events(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $partner = $this->franchise('the-partner');
        $company = $this->company($partner, 'Synthetic approved owner company', 'approved');
        $branch = $this->branch($company, 'Opted-in branch', 'CN-A');
        $unshared = $this->branch($company, 'Unshared branch', 'CN-B');
        $owner = $this->user($company, 'company_admin', 'consenting-owner');
        $share = route('fbrpos.connect-partner.share', $branch->id);
        $revoke = route('fbrpos.connect-partner.revoke', $branch->id);
        $partnerView = route('franchise.connect.customers.show', $company->id);
        $consentScreen = route('fbrpos.connect-partner.consent');

        $this->actingAs($partner, 'franchise')->get($partnerView)->assertOk()->assertDontSee($branch->name);
        $this->actingAs($owner, 'fbrpos')->get($consentScreen)
            ->assertOk()->assertSee($branch->name)->assertSee($partner->name)->assertSee('Record consent');
        $this->post($share, ['partner_id' => $partner->id])->assertRedirect($consentScreen);
        $this->post($share, ['partner_id' => $partner->id])->assertRedirect($consentScreen);
        $this->assertDatabaseCount('connect_partner_branch_grants', 1);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $company->id, 'user_id' => $owner->id, 'action' => 'connect_partner_branch_consent_recorded',
        ]);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('audit_logs')
            ->where('action', 'connect_partner_branch_consent_recorded')->count());

        $this->actingAs($partner, 'franchise')->get($partnerView)
            ->assertOk()->assertDontSee($branch->name)->assertDontSee($unshared->name)
            ->assertDontSee($branch->address)->assertDontSee($branch->code);
        $this->actingAs($owner, 'fbrpos')->post($revoke)->assertRedirect($consentScreen);
        $this->post($revoke)->assertRedirect($consentScreen);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $company->id, 'user_id' => $owner->id, 'action' => 'connect_partner_branch_consent_revoked',
        ]);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('audit_logs')
            ->where('action', 'connect_partner_branch_consent_revoked')->count());
        $this->actingAs($partner, 'franchise')->get($partnerView)->assertOk()->assertDontSee($branch->name);
    }

    public function test_employee_cross_company_and_stale_partner_actions_do_not_grant_access(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $partner = $this->franchise('old-assignment');
        $replacement = $this->franchise('new-assignment');
        $company = $this->company($partner, 'Synthetic owner company', 'approved');
        $other = $this->company($replacement, 'Synthetic other owner company', 'approved');
        $branch = $this->branch($company, 'Owned branch', 'CN-C');
        $foreignBranch = $this->branch($other, 'Foreign branch', 'CN-D');
        $owner = $this->user($company, 'company_admin', 'authorized-owner');
        $employee = $this->user($company, 'employee', 'ordinary-employee');
        $url = route('fbrpos.connect-partner.share', $branch->id);

        $this->actingAs($employee, 'fbrpos')->postJson($url, ['partner_id' => $partner->id])->assertForbidden();
        $this->actingAs($owner, 'fbrpos')->postJson(
            route('fbrpos.connect-partner.share', $foreignBranch->id), ['partner_id' => $partner->id],
        )->assertNotFound();

        Company::query()->whereKey($company->id)->update(['franchise_id' => $replacement->id]);
        $this->postJson($url, ['partner_id' => $partner->id])->assertConflict()->assertJsonFragment(['message' => 'The assigned partner changed. Reopen consent settings and review the current assignment.']);
        $this->assertDatabaseCount('connect_partner_branch_grants', 0);
    }

    public function test_owner_consent_history_is_scoped_and_does_not_expose_raw_audit_data(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $partner = $this->franchise('history-partner');
        $company = $this->company($partner, 'Synthetic history company', 'approved');
        $other = $this->company($partner, 'Unrelated history company', 'approved');
        $branch = $this->branch($company, 'History branch', 'CN-E');
        $foreign = $this->branch($other, 'Private other history branch', 'CN-F');
        $owner = $this->user($company, 'company_admin', 'history-owner');
        $otherOwner = $this->user($other, 'company_admin', 'other-history-owner');
        $screen = route('fbrpos.connect-partner.consent');

        $this->actingAs($owner, 'fbrpos')->get($screen)->assertOk()
            ->assertSee('No consent activity has been recorded.');
        $this->post(route('fbrpos.connect-partner.share', $branch->id), ['partner_id' => $partner->id])
            ->assertRedirect($screen);
        $this->post(route('fbrpos.connect-partner.revoke', $branch->id))->assertRedirect($screen);
        $this->actingAs($otherOwner, 'fbrpos')
            ->post(route('fbrpos.connect-partner.share', $foreign->id), ['partner_id' => $partner->id])
            ->assertRedirect($screen);

        \App\Services\AuditLogService::log('unrelated_event', 'ConnectPartnerBranchGrant', 1, null,
            ['private_fixture' => 'private-audit-payload'], $company->id, $owner->id);

        $history = $this->actingAs($owner, 'fbrpos')->get($screen)->assertOk()
            ->assertSeeInOrder(['Recent consent activity', 'Consent revoked', 'Consent recorded'])
            ->assertSee('Partner #'.$partner->id)
            ->assertDontSee('Branch #'.$foreign->id)->assertDontSee($foreign->name)
            ->assertDontSee('unrelated_event')->assertDontSee('private-audit-payload');
        $this->assertPrivateNoStore($history);
        $this->actingAs($partner, 'franchise')->get(route('franchise.connect.customers.show', $company->id))
            ->assertOk()->assertDontSee('Recent consent activity')->assertDontSee($branch->name);
    }

    public function test_transfer_and_return_do_not_revive_the_previous_consent_even_if_portal_is_disabled(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $old = $this->franchise('transfer-old');
        $new = $this->franchise('transfer-new');
        $company = $this->company($old, 'Transferred company', 'approved');
        $branch = $this->branch($company, 'Consent branch', 'TR-C');
        $owner = $this->user($company, 'company_admin', 'transfer-owner');
        $share = route('fbrpos.connect-partner.share', $branch->id);
        $this->actingAs($owner, 'fbrpos')->post($share, ['partner_id' => $old->id])->assertRedirect();
        $actor = \App\Models\AdminUser::create(['name'=>'QA', 'email'=>'transfer@example.test', 'password'=>'fixture', 'role'=>'admin']);
        $url = route('saas.admin.companies.update', $company->id);
        config(['taxnest-connect-partner.enabled' => false]);
        foreach ([$new, $old] as $partner) {
            $this->actingAs($actor, 'admin')->put($url, ['name'=>$company->name, 'franchise_id'=>$partner->id])->assertRedirect();
            $this->assertDatabaseHas('companies', ['id'=>$company->id, 'franchise_id'=>$partner->id]);
            self::assertFalse(DB::table('connect_partner_branch_grants')->where('company_id', $company->id)->whereNull('revoked_at')->exists());
        }
        config(['taxnest-connect-partner.enabled'=>true]);
        $this->actingAs($owner, 'fbrpos')->post($share, ['partner_id'=>$old->id])->assertRedirect();
        $this->assertDatabaseHas('connect_partner_branch_grants', ['company_id'=>$company->id, 'franchise_id'=>$old->id, 'revoked_at'=>null]);
    }

    private function assertPrivateNoStore(TestResponse $response): void
    {
        $value = $response->headers->get('Cache-Control');
        $this->assertNotNull($value);
        $directives = array_map('trim', explode(',', strtolower($value)));
        sort($directives);

        $this->assertSame(['must-revalidate', 'no-cache', 'no-store', 'private'], $directives);
    }

    private function user(Company $company, string $role, string $label): User
    {
        return User::query()->create([
            'company_id' => $company->id,
            'name' => 'Fictional '.$label,
            'email' => $label.'@example.test',
            'password' => 'fictional-test-password',
            'role' => $role,
            'product_type' => 'fbrpos',
            'is_active' => true,
        ]);
    }

    private function branch(Company $company, string $name, string $code): Branch
    {
        return Branch::query()->create([
            'company_id' => $company->id, 'name' => $name, 'code' => $code,
            'is_active' => true, 'address' => 'Private synthetic address',
        ]);
    }

    public function test_a_copied_partner_switch_does_not_enable_the_directory_in_production(): void
    {
        $franchise = $this->franchise('enabled');
        config(['taxnest-connect-partner.enabled' => true]);
        $this->actingAs($franchise, 'franchise');
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->getJson(route('franchise.connect.customers'))->assertNotFound();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    private function franchise(string $label): Franchise
    {
        return Franchise::query()->create([
            'name' => 'Synthetic '.$label,
            'email' => $label.'@example.test',
            'password' => 'fictional-test-password',
            'status' => 'active',
            'commission_rate' => 0,
        ]);
    }

    private function company(Franchise $franchise, string $name, string $status): Company
    {
        $company = new Company();
        $company->forceFill([
            'name' => $name,
            'email' => fake()->unique()->safeEmail(),
            'ntn' => (string) (9000000 + Company::withTrashed()->count()),
            'franchise_id' => $franchise->id,
            'product_type' => 'fbrpos',
            'status' => $status,
            'company_status' => $status === 'approved' ? 'active' : 'pending',
            'fbr_pos_enabled' => true,
        ])->save();

        return $company;
    }
}
