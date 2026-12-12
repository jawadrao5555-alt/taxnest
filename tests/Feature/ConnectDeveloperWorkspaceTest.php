<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ConnectDeveloperWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/connect/developer/workspace/';

    private const QUEUE = '/admin/connect/developer-requests';

    private const REQUESTS = 'connect_developer_requests';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['connect-developer.sandbox_management' => true, 'taxnest-connect.enabled' => true,
            'taxnest-connect.di_sandbox_intake' => true, 'taxnest-connect.pra_cloud_sandbox' => true]);
    }

    private function tenant(string $panel): array
    {
        $company = Company::forceCreate(['name' => 'Synthetic workspace', 'ntn' => (string) random_int(10000000, 99999999),
            'status' => 'approved', 'company_status' => 'active'] + match ($panel) {
                'health' => ['product_type' => 'erps', 'erps_vertical' => 'health', 'health_org_type' => 'lab'],
                'web' => ['product_type' => 'di', 'fbr_environment' => 'sandbox', 'onboarding_completed' => true],
                'pos' => ['product_type' => 'pos', 'pra_environment' => 'sandbox'],
                'fbrpos' => ['product_type' => 'fbrpos', 'fbr_pos_enabled' => true],
            });
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Synthetic branch',
            'code' => 'QA', 'is_active' => true]);
        $owner = $this->account($company, $branch, $panel, true);

        return [$company, $branch, $owner];
    }

    private function account(Company $company, int $branch, string $panel, bool $owner): User
    {
        return User::forceCreate(['name' => 'Synthetic user', 'company_id' => $company->id,
            'default_branch_id' => $branch, 'is_active' => true, 'email' => Str::uuid().'@example.test',
            'password' => 'test-only', 'role' => $owner ? 'company_admin' : 'employee',
            'health_role' => $panel === 'health' ? ($owner ? 'health_owner' : 'health_lab_tech') : null,
            'pos_role' => in_array($panel, ['pos', 'fbrpos']) ? ($owner ? 'pos_admin' : 'pos_manager') : null]);
    }

    private function login(User $actor, int $branch, string $panel = 'health'): void
    {
        $this->actingAs($actor, $panel)->withSession([BranchContextService::SESSION_KEY => $branch]);
    }

    #[DataProvider('restrictedPosOwners')]
    public function test_connect_owner_actions_follow_the_persisted_native_pos_role(string $panel, string $role): void
    {
        [$company, $branch, $owner] = $this->tenant($panel);
        $owner->forceFill(['pos_role' => $role])->save();
        $this->login($owner->fresh(), $branch, $panel);
        config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.purchase_enabled' => true,
            'taxnest-connect-billing.activation_enabled' => true, 'taxnest-connect-domains.enabled' => true,
            'taxnest-connect-partner.enabled' => true, 'taxnest-connect-branding.receipts_enabled' => true]);
        $this->getJson(route($panel.'.connect.purchase.index'))->assertForbidden();
        $this->getJson(route($panel.'.connect.purchase.document', ['invoice', 1]))->assertForbidden();
        $this->getJson(route($panel.'.connect.domains.index', $branch))->assertForbidden();
        $this->getJson(route('connect.receipt-brand.'.$panel.'.owner'))->assertForbidden();
        $this->getJson(self::URL.$panel)->assertForbidden();
        $this->postJson(self::URL.$panel.'/requests', $this->scope($company, $branch) + ['action' => 'issue', 'generation' => '0'])->assertForbidden();
        if ($panel === 'fbrpos') {
            $this->getJson(route('fbrpos.connect-partner.consent'))->assertForbidden();
        }
        $this->assertDatabaseCount('connect_developer_requests', 0);
        $this->assertDatabaseCount('connect_api_grants', 0);
        $this->assertDatabaseCount('connect_partner_branch_grants', 0);
    }

    public function test_valid_consultant_switch_does_not_confer_connect_purchase_document_or_domain_owner_rights(): void
    {
        [$company, $branch, $owner] = $this->tenant('web');
        $consultant = User::factory()->create(['is_active' => true]);
        DB::table('consultant_profiles')->insert(['user_id' => $consultant->id, 'referral_code' => 'QA-COMM', 'status' => 'active']);
        DB::table('consultant_client_links')->insert(['consultant_user_id' => $consultant->id, 'company_id' => $company->id, 'status' => 'active']);
        $this->login($owner, $branch, 'web');
        $this->withSession([ConsultantService::SESSION_KEY => [
            'consultant_user_id' => $consultant->id, 'client_user_id' => $owner->id, 'client_company_id' => $company->id,
        ]]);
        config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.purchase_enabled' => true,
            'taxnest-connect-billing.activation_enabled' => true, 'taxnest-connect-domains.enabled' => true]);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'qa-consultant-owner',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);

        $index = route('web.connect.purchase.index');
        $this->getJson($index)->assertForbidden()->assertSessionHas(ConsultantService::SESSION_KEY);
        $this->getJson(route('web.connect.purchase.document', ['invoice', 1]))->assertForbidden();
        $this->getJson(route('web.connect.domains.index', $branch))->assertForbidden();
        $this->postJson(route('web.connect.domains.issue', $branch), ['hostname' => 'private.tn-client-qa.pk'])->assertForbidden();
        $this->assertDatabaseCount('connect_custom_domains', 0);
        $this->assertDatabaseCount('payment_proofs', 0);
        $this->assertDatabaseCount('connect_api_grants', 0);
        $this->assertDatabaseHas('consultant_client_links', ['consultant_user_id' => $consultant->id, 'status' => 'active']);
        session()->forget(ConsultantService::SESSION_KEY);
        $this->getJson($index)->assertOk();
        $this->get(route('web.connect.domains.index', $branch))->assertOk();
    }

    public function test_superadmin_rechecks_native_owner_role_before_fulfilling_a_previously_authorized_key_request(): void
    {
        [$company, $branch, $owner] = $this->tenant('fbrpos');
        $this->login($owner, $branch, 'fbrpos');
        $this->post(self::URL.'fbrpos/requests', $this->scope($company, $branch) + ['action' => 'issue', 'generation' => '0'])
            ->assertOk();
        $row = DB::table(self::REQUESTS)->sole();
        $owner->forceFill(['pos_role' => 'pos_cashier'])->save();
        $this->admin();
        $this->postJson(self::QUEUE.'/'.$row->id.'/approve', $this->form($row))->assertForbidden();
        $this->assertDatabaseCount('connect_api_grants', 0);
        $this->assertDatabaseHas(self::REQUESTS, ['id' => $row->id, 'status' => 'awaiting_admin']);
    }

    public static function restrictedPosOwners(): array
    {
        return [['pos', 'pos_cashier'], ['fbrpos', 'pos_manager']];
    }

    private function admin(string $role = 'super_admin'): AdminUser
    {
        $actor = AdminUser::create(['role' => $role, 'name' => 'Synthetic reviewer',
            'email' => Str::uuid().'@example.test', 'password' => 'test-only']);
        $this->actingAs($actor, 'admin');

        return $actor;
    }

    private function scope(Company $company, int $branch): array
    {
        return ['company' => (string) $company->id, 'branch' => (string) $branch];
    }

    private function form(object $row): array
    {
        $data = [];
        foreach (['company_id', 'branch_id', 'service', 'action', 'grant_generation'] as $key) {
            $data[$key] = (string) $row->$key;
        }

        return $data;
    }

    public static function services(): array
    {
        return [['web', 'fbr_di'], ['pos', 'pra_eims'], ['fbrpos', 'fbr_pos'], ['health', 'fbr_pos']];
    }

    #[DataProvider('services')]
    public function test_owner_request_requires_admin_and_is_bound_to_original_service_and_generation(string $panel, string $service): void
    {
        [$company,$branch,$owner] = $this->tenant($panel);
        $this->login($owner, $branch, $panel);
        $base = self::URL.$panel;
        $this->get($base)->assertOk()->assertSee('Sandbox API guide')->assertSee($service)->assertSee('Generation 0')->assertSee('EXAMPLE-ONLY-1');
        $sample = \App\Services\TaxNestConnect\DeveloperSandboxExample::invoice($service);
        $canonical = $service === 'fbr_di' ? \App\Services\TaxNestConnect\DiSandboxInvoice::normalize($sample) : \App\Services\TaxNestConnect\UniversalImsPlan::normalize($sample);
        self::assertSame($sample['invoice_total'], $canonical['invoice_total']);
        $this->post($base.'/requests', $this->scope($company, $branch) + ['action' => 'issue', 'generation' => '0'])
            ->assertOk()->assertSee('awaiting admin')->assertDontSee('tn_sandbox_');
        $this->assertDatabaseCount('connect_api_grants', 0);
        $row = DB::table(self::REQUESTS)->sole();
        self::assertSame($service, $row->service);
        $url = self::QUEUE.'/'.$row->id.'/approve';
        $this->admin('admin');
        $this->post($url, $this->form($row))->assertForbidden();
        $this->admin();
        $this->get(self::QUEUE)->assertOk()->assertSee($service)->assertDontSee('tn_sandbox_');
        $this->post($url, array_replace($this->form($row), ['action' => 'rotate']))->assertConflict();
        $response = $this->post($url, $this->form($row))->assertOk()->assertSee('shown once');
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(1, preg_match('/tn_sandbox_[0-9a-f]{64}/', $response->getContent(), $found));
        $grant = DB::table('connect_api_grants')->sole();
        self::assertSame(hash('sha256', $found[0]), $grant->token_hash);
        $this->assertDatabaseHas('connect_api_grants', ['company_id' => $company->id, 'branch_id' => $branch, 'environment' => 'sandbox', 'service' => $service, 'generation' => 1]);
        self::assertStringNotContainsString($found[0], DB::table(self::REQUESTS)->get()->toJson());
        $this->post($url, $this->form($row))->assertConflict()->assertDontSee($found[0]);
        $this->get(self::QUEUE)->assertOk()->assertDontSee($found[0]);
        $this->login($owner, $branch, $panel);
        $this->get($base)->assertOk()->assertSee('Generation 1')->assertDontSee($found[0])->assertDontSee($grant->token_hash);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
    }

    public function test_assigned_developer_requests_rotation_owner_confirms_admin_applies_and_revoke_works_when_dispatch_off(): void
    {
        [$company,$branch,$owner] = $this->tenant('health');
        $dev = $this->account($company, $branch, 'health', false);
        $f = $this->scope($company, $branch);
        $base = self::URL.'health';
        $old = hash('sha256', 'synthetic-old');
        DB::table('connect_api_grants')->insert(['company_id' => $company->id, 'branch_id' => $branch, 'service' => 'fbr_pos', 'environment' => 'sandbox', 'generation' => 3, 'token_hash' => $old]);
        $this->login($dev, $branch);
        $this->get($base)->assertForbidden();
        $this->login($owner, $branch);
        $this->post($base.'/member', $f + ['decision' => 'assign', 'developer_email' => $dev->email, 'version' => '0'])->assertOk();
        $this->login($dev, $branch);
        $this->get($base)->assertOk()->assertDontSee('Assign developer')->assertDontSee($old);
        $this->post($base.'/member', $f + ['decision' => 'revoke', 'version' => '1'])->assertForbidden();
        $this->post($base.'/requests', $f + ['action' => 'rotate', 'generation' => '3'])->assertOk()->assertSee('awaiting owner');
        $row = DB::table(self::REQUESTS)->sole();
        $this->post($base.'/requests/'.$row->id.'/confirm', $f)->assertForbidden();
        $admin = $this->admin();
        $url = self::QUEUE.'/'.$row->id.'/approve';
        $this->post($url, $this->form($row))->assertConflict();
        $this->login($owner, $branch);
        $this->post($base.'/requests/'.$row->id.'/confirm', $f)->assertOk()->assertSee('awaiting admin');
        self::assertSame($old, DB::table('connect_api_grants')->value('token_hash'));
        $this->actingAs($admin, 'admin');
        $this->post($url, $this->form($row))->assertOk()->assertSee('tn_sandbox_');
        self::assertNotSame($old, DB::table('connect_api_grants')->value('token_hash'));
        config(['taxnest-connect.enabled' => false]);
        $this->login($owner, $branch);
        $this->post($base.'/requests', $f + ['action' => 'rotate', 'generation' => '4'])->assertForbidden();
        $this->post($base.'/requests', $f + ['action' => 'revoke', 'generation' => '4'])->assertOk();
        $revoke = DB::table(self::REQUESTS)->where('action', 'revoke')->sole();
        $this->actingAs($admin, 'admin');
        $this->post(self::QUEUE.'/'.$revoke->id.'/approve', $this->form($revoke))->assertOk()->assertDontSee('tn_sandbox_');
        $this->assertDatabaseHas('connect_api_grants', ['generation' => 5, 'token_hash' => null]);
    }

    public function test_member_transfer_revokes_old_access_and_consent_and_rechecks_posting_company_and_owner(): void
    {
        [$company,$branch,$owner] = $this->tenant('health');
        [$other,$otherBranch,$otherOwner] = $this->tenant('health');
        $dev = $this->account($company, $branch, 'health', false);
        $next = $this->account($company, $branch, 'health', false);
        $alien = $this->account($other, $otherBranch, 'health', false);
        $bad = $this->account($company, $otherBranch, 'health', false);
        $f = $this->scope($company, $branch);
        $base = self::URL.'health';
        $this->login($owner, $branch);
        foreach ([$alien, $bad, $owner] as $invalid) {
            $this->post($base.'/member', $f + ['decision' => 'assign', 'version' => '0', 'developer_email' => $invalid->email])->assertUnprocessable();
        }
        $this->post($base.'/member', $f + ['decision' => 'assign', 'version' => '0', 'developer_email' => $dev->email])->assertOk();
        $this->login($dev, $branch);
        $this->post($base.'/requests', $f + ['action' => 'issue', 'generation' => '0'])->assertOk();
        $row = DB::table(self::REQUESTS)->sole();
        $this->login($owner, $branch);
        $this->post($base.'/requests/'.$row->id.'/confirm', $f)->assertOk();
        $this->post($base.'/member', $f + ['decision' => 'assign', 'version' => '0', 'developer_email' => $next->email])->assertConflict();
        $this->post($base.'/member', $f + ['decision' => 'assign', 'version' => '1', 'developer_email' => $next->email])->assertOk();
        $this->assertDatabaseHas(self::REQUESTS, ['id' => $row->id, 'status' => 'withdrawn']);
        $this->admin();
        $this->post(self::QUEUE.'/'.$row->id.'/approve', $this->form($row))->assertConflict();
        $this->login($dev, $branch);
        $this->get($base)->assertForbidden();
        $this->login($next, $branch);
        $this->get($base)->assertOk();
        $this->login($owner, $branch);
        $this->post($base.'/member', $f + ['decision' => 'revoke', 'version' => '2'])->assertOk();
        $this->login($next, $branch);
        $this->get($base)->assertForbidden();
        $this->assertDatabaseCount('connect_api_grants', 0);
        self::assertSame(3, DB::table('audit_logs')->where('company_id', $company->id)->where('action', 'connect_developer_access_changed')->count());
    }

    public function test_request_expires_or_fails_closed_after_grant_change_demotion_or_context_switch(): void
    {
        [$c,$b,$owner] = $this->tenant('health');
        [$other,$ob,$oo] = $this->tenant('health');
        $f = $this->scope($c, $b);
        $base = self::URL.'health';
        $req = ['action' => 'issue', 'generation' => '0'];
        $this->login($owner, $b);
        $this->post($base.'/requests', $this->scope($other, $ob) + $req)->assertConflict();
        $this->post($base.'/requests', $f + ['action' => 'production', 'generation' => '0'])->assertUnprocessable();
        $this->post($base.'/requests', $f + $req)->assertOk();
        $this->post($base.'/requests', $f + $req)->assertConflict();
        $row = DB::table(self::REQUESTS)->sole();
        $this->login($oo, $ob);
        $this->postJson($base.'/requests/'.$row->id.'/withdraw', $this->scope($other, $ob))->assertNotFound();
        $admin = $this->admin();
        $url = self::QUEUE.'/'.$row->id.'/approve';
        // A real delegated session sets this flag; test the service denial directly so
        // global housekeeping cannot clear an intentionally incomplete synthetic linkage.
        $this->withoutMiddleware(\App\Http\Middleware\ConsultantSwitchGuard::class);
        $this->withSession([ConsultantService::SESSION_KEY => ['synthetic' => true]])->post($url, $this->form($row))->assertForbidden();
        session()->forget(ConsultantService::SESSION_KEY);
        $owner->forceFill(['role' => 'employee', 'health_role' => 'health_lab_tech'])->save();
        $this->post($url, $this->form($row))->assertForbidden();
        $owner->forceFill(['role' => 'company_admin', 'health_role' => 'health_owner'])->save();
        DB::table('connect_api_grants')->insert(['company_id' => $c->id, 'branch_id' => $b, 'service' => 'fbr_pos', 'environment' => 'sandbox', 'generation' => 2, 'token_hash' => null]);
        $this->post($url, $this->form($row))->assertConflict();
        DB::table(self::REQUESTS)->where('id', $row->id)->update(['expires_at' => now()->subSecond()]);
        $this->post($url, $this->form($row))->assertConflict();
        $this->assertDatabaseHas('connect_api_grants', ['generation' => 2, 'token_hash' => null]);
    }

    public function test_expired_developer_request_has_no_confirmation_control_and_owner_can_request_a_new_credential(): void
    {
        [$company, $branch, $owner] = $this->tenant('health');
        $developer = $this->account($company, $branch, 'health', false);
        $base = self::URL.'health';
        $scope = $this->scope($company, $branch);
        $issue = ['action' => 'issue', 'generation' => '0'];
        $this->login($owner, $branch);
        $this->post($base.'/member', $scope + ['decision' => 'assign', 'version' => '0', 'developer_email' => $developer->email])->assertOk();
        $this->login($developer, $branch);
        $this->post($base.'/requests', $scope + $issue)->assertOk();
        $request = DB::table(self::REQUESTS)->sole();
        $confirm = $base.'/requests/'.$request->id.'/confirm';

        $this->login($owner, $branch);
        $this->get($base)->assertOk()->assertSee($confirm)->assertSee('Confirm issue request');
        DB::table(self::REQUESTS)->where('id', $request->id)->update(['expires_at' => now()->subSecond()]);
        $this->get($base)->assertOk()->assertSeeText('Issue · expired')->assertDontSee($confirm)->assertDontSee('Confirm issue request');
        $this->post($confirm, $scope)->assertConflict();
        $this->post($base.'/requests', $scope + $issue)->assertOk()->assertSee('awaiting admin');
        $this->assertDatabaseHas(self::REQUESTS, ['id' => $request->id, 'status' => 'expired']);
        $this->assertDatabaseCount('connect_api_grants', 0);
    }

    public function test_disabled_and_production_gates_and_migration_refuses_to_destroy_consent(): void
    {
        [$c,$b,$owner] = $this->tenant('health');
        $dev = $this->account($c, $b, 'health', false);
        $this->login($owner, $b);
        $base = self::URL.'health';
        $f = $this->scope($c, $b);
        config(['connect-developer.sandbox_management' => false]);
        $this->getJson($base)->assertNotFound();
        config(['connect-developer.sandbox_management' => true]);
        $this->post($base.'/member', $f + ['decision' => 'assign', 'version' => '0', 'developer_email' => $dev->email])->assertOk();
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->getJson($base)->assertNotFound();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $migration = require database_path('migrations/2027_01_01_000148_create_connect_developer_access.php');
        try {
            $migration->down();
            self::fail('Should preserve existing consent');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('consent',$e->getMessage());
        }
        $this->assertDatabaseCount('connect_developer_access',1);
        $this->assertDatabaseCount(self::REQUESTS,0);
    }
}
