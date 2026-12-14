<?php

namespace Tests\Feature;

use App\Mail\ConnectDeveloperSignInCode;
use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\TaxNestConnect\ExternalDeveloper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\MailFake;
use Tests\TestCase;

final class ConnectExternalDeveloperTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = '/connect/developer/workspace/health';

    private const EXT = '/connect/developer/external';

    private const ADMIN = '/admin/connect/developer-requests';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config(['connect-developer.sandbox_management' => true, 'taxnest-connect.enabled' => true]);
    }

    private function owner(): array
    {
        $c = Company::forceCreate(['name' => 'Synthetic vendor lab', 'ntn' => (string) random_int(10000000, 99999999), 'status' => 'approved', 'company_status' => 'active',
            'product_type' => 'erps', 'erps_vertical' => 'health', 'health_org_type' => 'lab']);
        $b = DB::table('branches')->insertGetId(['company_id' => $c->id, 'name' => 'Synthetic', 'code' => 'QAX', 'is_active' => true]);
        $o = User::forceCreate(['company_id' => $c->id, 'default_branch_id' => $b, 'role' => 'company_admin', 'health_role' => 'health_owner', 'name' => 'Owner', 'email' => Str::uuid().'@example.test', 'password' => 'fictional', 'is_active' => true]);

        return [$o, $b, ['company' => (string) $c->id, 'branch' => (string) $b]];
    }

    private function act(User $o, int $b): void
    {
        $this->actingAs($o, 'health')->withSession([BranchContextService::SESSION_KEY => $b]);
    }

    private function invite(User $o, int $b, array $scope, string $email, int $version = 0): object
    {
        $this->act($o, $b);
        $this->post(self::OWNER.'/member', $scope + ['version' => (string) $version, 'decision' => 'invite', 'developer_email' => $email])
            ->assertOk()->assertSee('awaiting_admin')->assertDontSee($email);

        return DB::table('connect_developer_vendors as v')->join('connect_developer_access as a', 'v.access_id', '=', 'a.id')
            ->where('a.company_id', $o->company_id)->where('v.access_version', $version + 1)->first(['v.*', 'a.service', 'a.branch_id', 'a.company_id']);
    }

    private function admin(): AdminUser
    {
        $admin = AdminUser::create(['role' => 'super_admin', 'email' => Str::uuid().'@example.test', 'name' => 'Admin', 'password' => 'fictional']);
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function approve(object $v): void
    {
        $this->post(self::ADMIN.'/invitations/'.$v->id.'/approve', ['company_id' => (string) $v->company_id, 'branch_id' => (string) $v->branch_id,
            'service' => $v->service, 'version' => (string) $v->access_version])->assertOk()->assertDontSee('tn_sandbox_');
    }

    private function guest(): void
    {
        session()->flush();
        Auth::forgetGuards();
        Auth::shouldUse('web');
    }

    private function code(string $id, string $email): string
    {
        $mail = Mail::sent(ConnectDeveloperSignInCode::class, fn ($m) => $m->workspaceId === $id && $m->hasTo($email))->last();
        self::assertInstanceOf(ConnectDeveloperSignInCode::class, $mail);
        self::assertStringContainsString($mail->oneTimeCode, $mail->render());
        self::assertStringNotContainsString('?', $mail->render());

        return $mail->oneTimeCode;
    }

    private function verify(string $id, string $code): string
    {
        $r = $this->post(self::EXT.'/verify', ['workspace_id' => $id, 'developer_code' => $code])->assertOk()->assertSee('Email verified')->assertDontSee($code);
        $cookie = $r->getCookie(ExternalDeveloper::COOKIE);
        self::assertSame(self::EXT, $cookie->getPath());
        self::assertNull($cookie->getDomain());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('strict', $cookie->getSameSite());
        self::assertTrue($r->headers->hasCacheControlDirective('no-store'));
        $this->withCookie(ExternalDeveloper::COOKIE, $cookie->getValue());

        return $cookie->getValue();
    }

    public function test_owner_invites_external_party_admin_reviews_email_proof_creates_only_exact_vendor_session(): void
    {
        [$o,$b,$s] = $this->owner();
        [$other,$ob,$otherScope] = $this->owner();
        $nativeCount = DB::table('users')->count();
        $email = 'outside-developer@example.test';
        $v = $this->invite($o, $b, $s, $email);
        $otherV = $this->invite($other, $ob, $otherScope, 'other@example.test');
        Mail::assertNothingSent();
        $this->assertDatabaseCount('users', $nativeCount);
        self::assertNotSame($email, $v->email_cipher);
        $admin = $this->admin();
        $this->get(self::ADMIN)->assertOk()->assertSee($email);
        $this->post(self::ADMIN.'/invitations/'.$v->id.'/approve', ['company_id' => $s['company'], 'branch_id' => $otherScope['branch'], 'service' => 'fbr_pos', 'version' => '1'])->assertConflict();
        $this->approve($v);
        $code = $this->code($v->id, $email);
        Mail::assertSentCount(1);
        self::assertSame(hash('sha256', $code), DB::table('connect_developer_vendors')->where('id', $v->id)->value('code_hash'));
        $this->guest();
        $this->post(self::EXT.'/verify', ['workspace_id' => $otherV->id, 'developer_code' => $code])->assertForbidden();
        $this->getJson(self::EXT.'/verify?developer_code='.$code)->assertStatus(405)->assertDontSee($code);
        $this->post(self::EXT.'/verify?developer_code='.$code, ['workspace_id' => $v->id])->assertUnprocessable()->assertDontSee($code);
        app('cookie')->setDefaultPathAndDomain('/', '.example.test', true);
        $ticket = $this->verify($v->id, $code);
        self::assertSame(hash('sha256', $ticket), DB::table('connect_developer_vendors')->where('id', $v->id)->value('session_hash'));
        $this->post(self::EXT.'/verify', ['workspace_id' => $v->id, 'developer_code' => $code])->assertForbidden();
        $this->get(self::EXT.'/workspace')->assertOk()->assertSee('Company '.$s['company'].' · Branch '.$s['branch'])
            ->assertSee('Request issue')->assertDontSee($otherV->id)->assertDontSee('Invite external developer')->assertDontSee($ticket);
        foreach (['web', 'health', 'pos', 'fbrpos', 'admin'] as $guard) {
            self::assertFalse(Auth::guard($guard)->check());
        }
        $this->get(self::OWNER)->assertRedirect();
        $this->get(self::ADMIN)->assertRedirect();
        $this->post(self::EXT.'/requests', $otherScope + ['access_id' => $v->id, 'action' => 'issue', 'generation' => '0'])->assertConflict();
        $this->post(self::EXT.'/requests', $s + ['access_id' => $otherV->id, 'action' => 'issue', 'generation' => '0'])->assertConflict();
        $this->post(self::EXT.'/requests', $s + ['access_id' => $v->id, 'action' => 'issue', 'generation' => '0'])->assertOk()->assertSee('awaiting owner');
        $request = DB::table('connect_developer_requests')->sole();
        self::assertSame($v->id, $request->vendor_id);
        self::assertNull($request->requested_by);
        $this->act($o, $b);
        $this->post(self::OWNER.'/requests/'.$request->id.'/confirm', $s)->assertOk();
        $this->actingAs($admin, 'admin');
        $this->post(self::ADMIN.'/'.$request->id.'/approve', ['company_id' => $s['company'], 'branch_id' => $s['branch'], 'service' => 'fbr_pos', 'action' => 'issue', 'grant_generation' => '0'])
            ->assertOk()->assertSee('tn_sandbox_');
        $this->guest();
        $this->get(self::EXT.'/workspace')->assertOk()->assertSee('Generation 1')->assertDontSee('tn_sandbox_');
        $this->act($o, $b);
        $this->post(self::OWNER.'/member', $s + ['version' => '1', 'decision' => 'revoke'])->assertOk();
        $this->guest();
        $this->get(self::EXT.'/workspace')->assertForbidden();
        $this->assertDatabaseCount('users', $nativeCount);
        $this->assertDatabaseHas('connect_developer_vendors', ['id' => $v->id, 'code_hash' => null, 'session_hash' => null, 'email_cipher' => null, 'status' => 'revoked']);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
    }

    public function test_expired_invite_code_attempt_limit_renewal_and_logout_never_create_an_erp_login(): void
    {
        [$o,$b,$s] = $this->owner();
        $nativeCount = DB::table('users')->count();
        $email = 'vendor@example.test';
        $v = $this->invite($o, $b, $s, $email);
        $admin = $this->admin();
        $this->approve($v);
        $one = $this->code($v->id, $email);
        $this->guest();
        $this->travel(16)->minutes();
        $this->post(self::EXT.'/verify', ['workspace_id' => $v->id, 'developer_code' => $one])->assertForbidden();
        $this->post(self::EXT.'/code', ['workspace_id' => $v->id, 'developer_email' => 'wrong@example.test'])->assertOk()->assertDontSee($email);
        Mail::assertSentCount(1);
        $this->post(self::EXT.'/code', ['workspace_id' => $v->id, 'developer_email' => $email])->assertOk();
        $two = $this->code($v->id, $email);
        self::assertNotSame($one, $two);
        for ($i = 0; $i < 5; $i++) {
            $this->post(self::EXT.'/verify', ['workspace_id' => $v->id, 'developer_code' => str_repeat('0', 48)])->assertForbidden();
        }
        $this->post(self::EXT.'/verify', ['workspace_id' => $v->id, 'developer_code' => $two])->assertForbidden();
        $this->travel(3)->minutes();
        $this->post(self::EXT.'/code', ['workspace_id' => $v->id, 'developer_email' => $email])->assertOk();
        $three = $this->code($v->id, $email);
        $ticket = $this->verify($v->id, $three);
        $this->travel(9)->hours();
        $this->get(self::EXT.'/workspace')->assertForbidden();
        $this->post(self::EXT.'/logout')->assertOk()->assertSee('You signed out.');
        $this->assertDatabaseHas('connect_developer_vendors', ['id' => $v->id, 'session_hash' => null, 'session_expires_at' => null]);
        $this->post(self::EXT.'/logout')->assertOk()->assertSee('You signed out.');
        $this->post(self::EXT.'/code', ['workspace_id' => $v->id, 'developer_email' => $email])->assertOk();
        $new = $this->verify($v->id, $this->code($v->id, $email));
        self::assertNotSame($ticket, $new);
        $this->post(self::EXT.'/logout')->assertOk();
        $this->get(self::EXT.'/workspace')->assertForbidden();
        $this->assertDatabaseCount('users', $nativeCount);
        $this->assertDatabaseCount('connect_api_grants', 0);
    }

    public function test_delivery_failure_returns_invitation_for_review_and_unaccepted_invitation_expires(): void
    {
        [$owner, $branch, $scope] = $this->owner();
        $email = 'external@example.test';
        $vendor = $this->invite($owner, $branch, $scope, $email);
        $this->admin();
        $working = Mail::getFacadeRoot();
        Mail::swap(new class($working->manager) extends MailFake {
            public function send($view, array $data = [], $callback = null)
            {
                throw new \RuntimeException('Synthetic delivery failure');
            }
        });
        $params = ['company_id' => $scope['company'], 'branch_id' => $scope['branch'], 'service' => $vendor->service, 'version' => '1'];
        $this->post(self::ADMIN.'/invitations/'.$vendor->id.'/approve', $params)->assertServiceUnavailable()->assertDontSee('Synthetic delivery failure');
        $this->assertDatabaseHas('connect_developer_vendors', ['id' => $vendor->id, 'status' => 'awaiting_admin', 'accept_by' => null, 'code_hash' => null]);
        Mail::swap($working);
        $this->approve($vendor);
        $this->guest();
        $this->travel(23)->hours();
        $this->travel(55)->minutes();
        $this->post(self::EXT.'/code', ['workspace_id' => $vendor->id, 'developer_email' => $email])->assertOk();
        $last = $this->code($vendor->id, $email);
        Mail::assertSentCount(2);
        $this->travel(6)->minutes();
        $this->post(self::EXT.'/verify', ['workspace_id' => $vendor->id, 'developer_code' => $last])->assertForbidden();
        $this->post(self::EXT.'/code', ['workspace_id' => $vendor->id, 'developer_email' => $email])->assertOk();
        Mail::assertSentCount(2);
        $this->assertDatabaseHas('connect_developer_vendors', ['id' => $vendor->id, 'session_hash' => null, 'accepted_at' => null]);
        $this->act($owner, $branch);
        $this->get(self::OWNER)->assertOk()->assertSee('External invitation status: expired')->assertDontSee($email);
        $replacement = $this->invite($owner, $branch, $scope, 'replacement@example.test', 1);
        $this->assertDatabaseHas('connect_developer_vendors', ['id' => $vendor->id, 'status' => 'revoked', 'email_cipher' => null]);
        self::assertSame('awaiting_admin', $replacement->status);
        Mail::assertSentCount(2);
    }

    public function test_invitation_whose_review_window_expired_is_shown_as_expired_to_its_owner(): void
    {
        [$owner, $branch, $scope] = $this->owner();
        $vendor = $this->invite($owner, $branch, $scope, 'unreviewed@example.test');
        DB::table('connect_developer_vendors')->where('id', $vendor->id)->update(['review_by' => now()->subSecond()]);

        $this->get(self::OWNER)->assertOk()->assertSee('External invitation status: expired')->assertSee('Send a new invitation');
        $this->assertDatabaseHas('connect_developer_vendors', ['id' => $vendor->id, 'status' => 'awaiting_admin']);
        $this->admin();
        $this->get(self::ADMIN)->assertOk()->assertDontSee('unreviewed@example.test');
        Mail::assertNothingSent();
    }

    public function test_public_portal_cannot_open_in_unknown_or_production_runtimes_or_when_disabled(): void
    {
        foreach (['production', 'preproduction', 'demo'] as $env) {
            $this->app->detectEnvironment(fn () => $env);
            $this->getJson(self::EXT)->assertNotFound();
            $this->getJson(self::EXT.'/workspace')->assertNotFound();
        }
        $this->app->detectEnvironment(fn () => 'testing');
        config(['connect-developer.sandbox_management' => false]);
        $this->getJson(self::EXT)->assertNotFound();
        Mail::assertNothingSent();
        $this->assertDatabaseCount('connect_developer_vendors', 0);
    }

    public function test_owner_demotion_blocks_sessions_and_transfer_invalidates_unapproved_request(): void
    {
        [$o,$b,$s] = $this->owner();
        $v = $this->invite($o, $b, $s, 'vendor@example.test');
        $this->admin();
        $this->approve($v);
        $this->guest();
        $this->verify($v->id, $this->code($v->id, 'vendor@example.test'));
        $this->post(self::EXT.'/requests', $s + ['access_id' => $v->id, 'generation' => '0', 'action' => 'issue'])->assertOk();
        $o->forceFill(['role' => 'employee', 'health_role' => 'health_lab_tech'])->save();
        $this->get(self::EXT.'/workspace')->assertForbidden();
        $o->forceFill(['role' => 'company_admin', 'health_role' => 'health_owner'])->save();
        $this->act($o,$b);
        $this->invite($o,$b,$s,'next-vendor@example.test',1);
        $this->assertDatabaseHas('connect_developer_requests',['vendor_id' => $v->id, 'status' => 'withdrawn']);
        $this->guest();
        $this->get(self::EXT.'/workspace')->assertForbidden();
        $this->assertDatabaseCount('connect_api_grants',0);
    }
}
