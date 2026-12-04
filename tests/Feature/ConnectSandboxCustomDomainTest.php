<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\TaxNestConnect\CustomDomainEnrollment;
use App\Services\TaxNestConnect\CustomDomainHost;
use App\Services\TaxNestConnect\CustomDomainTxt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ConnectSandboxCustomDomainTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'receipts.transit-labs.co.uk';

    private $dns;

    protected function setUp(): void
    {
        parent::setUp();
        // A fake resolver is the only resolver used by these tests.
        $this->dns = new class extends CustomDomainTxt
        {
            public array $answers = [];

            public array $names = [];

            public $whileResolving = null;

            public function records(string $absoluteName): array
            {
                $this->names[] = $absoluteName;
                if ($this->whileResolving) {
                    ($this->whileResolving)();
                }

                return $this->answers;
            }
        };
        $this->app->instance(CustomDomainTxt::class, $this->dns);
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-domains.enabled' => true]);
    }

    public function test_public_suffix_and_reserved_hosts_fail_closed_including_private_wildcards_and_idn(): void
    {
        foreach (['co.uk', 'UK.', 'blogspot.com', 'github.io', 'a.ck', 'unknown-taxnest-tld', 'a.unknown-taxnest-tld',
            '127.0.0.1', '::1', 'localhost', 'example.org', 'x.example.net', 'a.internal', 'taxnest.pk', 'sub.taxnest.com.pk',
            'https://receipts.merchant.pk', 'x.merchant.pk:80', '*.merchant.pk', 'a..pk', '-x.pk', 'x.pk..',
            "x.pk\n", 'x_b.pk', 'x.pk/user@site.net', str_repeat('z', 64).'.pk'] as $host) {
            self::assertNull(CustomDomainHost::canonical($host), $host);
        }
        self::assertSame(self::HOST, CustomDomainHost::canonical(strtoupper(self::HOST).'.'));
        self::assertSame('www.ck', CustomDomainHost::canonical('www.ck'));
        self::assertSame('foo.github.io', CustomDomainHost::canonical('foo.github.io'));
        self::assertSame('xn--bcher-kva.de', CustomDomainHost::canonical('Bücher.DE'));
        self::assertSame('a.b.ck', CustomDomainHost::canonical('a.b.ck'));
        $this->assertSame([], $this->dns->names);
    }

    public function test_superadmin_control_plane_and_scoped_lookup_never_route_an_incoming_host(): void
    {
        [$a, $branch] = $this->company();
        [$b, $other] = $this->company();
        $path = "/admin/taxnest-connect/companies/{$a->id}/branches/$branch/domains";
        $admin = $this->admin();
        $this->actingAs($admin, 'admin');
        $page = $this->get($path, ['Host' => 'unrelated.tn-custom.pk'])->assertOk()->assertSee('Custom domains');
        self::assertStringNotContainsString('unrelated.tn-custom.pk', $page->getContent());
        $response = $this->post($path, ['hostname' => self::HOST])->assertOk()->assertSee('Publish this TXT record');
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame(1, preg_match('/taxnest-connect=[a-f0-9]{64}/', $response->getContent(), $m));
        $proof = $m[0];
        $row = DB::table('connect_custom_domains')->sole();
        self::assertSame(hash('sha256', $proof), $row->challenge_hash);
        self::assertStringNotContainsString($proof, json_encode($row));
        $this->get($path)->assertOk()->assertDontSee($proof);
        $status = app(CustomDomainEnrollment::class);
        self::assertFalse($status->matches($a, $branch, self::HOST));
        $this->dns->answers = [$this->txt($proof, ['host' => 'elsewhere.transit-labs.co.uk'])];
        $this->postJson("$path/$row->id/verify", ['generation' => 1])->assertConflict();
        $this->dns->answers = [$this->txt($proof), $this->txt('taxnest-connect=extra')];
        $this->postJson("$path/$row->id/verify", ['generation' => 1])->assertConflict();
        $this->dns->answers = [$this->txt('unrelated=record'), $this->txt($proof)];
        $this->post("$path/$row->id/verify", ['generation' => 1])->assertOk()->assertSee('Verified');
        $this->assertSame([CustomDomainHost::PREFIX.self::HOST.'.', CustomDomainHost::PREFIX.self::HOST.'.',
            CustomDomainHost::PREFIX.self::HOST.'.'], $this->dns->names);
        self::assertTrue($status->matches($a, $branch, self::HOST));
        self::assertFalse($status->matches($a, $other, self::HOST));
        self::assertFalse($status->matches($b, $other, self::HOST));
        self::assertFalse($status->matches($a, $branch, 'nested.'.self::HOST));
        // Tenant-selected Host does not publish a route or resolve another workspace.
        $this->getJson('/connect/domain/resolve', ['Host' => self::HOST])->assertNotFound();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'connect_domain_verified', 'admin_id' => $admin->id]);
    }

    public function test_replacement_and_two_tenant_claims_require_fresh_proof_and_no_live_conflict(): void
    {
        [$a, $ab] = $this->company();
        [$b, $bb] = $this->company();
        $svc = app(CustomDomainEnrollment::class);
        $op = $this->admin();
        $first = $svc->issue($op, $a->id, $ab, self::HOST);
        $second = $svc->issue($op, $b->id, $bb, self::HOST);
        $idA = DB::table('connect_custom_domains')->where('company_id', $a->id)->value('id');
        $idB = DB::table('connect_custom_domains')->where('company_id', $b->id)->value('id');
        $this->dns->answers = [$this->txt($first['value'])];
        $svc->verify($op, $a->id, $ab, $idA, 1);
        $this->dns->answers = [$this->txt($second['value'])];
        $this->denied(409, fn () => $svc->verify($op, $b->id, $bb, $idB, 1));
        $svc->revoke($op, $a->id, $ab, $idA, 1);
        self::assertFalse($svc->matches($a, $ab, self::HOST));
        $this->denied(409, fn () => $svc->verify($op, $a->id, $ab, $idA, 1));
        $svc->verify($op, $b->id, $bb, $idB, 1);
        self::assertTrue($svc->matches($b, $bb, self::HOST));
        $this->travel(31)->days();
        self::assertFalse($svc->matches($b, $bb, self::HOST));
        $rotated = $svc->rotate($op, $a->id, $ab, $idA, 2);
        $this->dns->answers = [$this->txt($first['value'])];
        $this->denied(409, fn () => $svc->verify($op, $a->id, $ab, $idA, 3));
        $this->dns->answers = [$this->txt($rotated['value'])];
        $svc->verify($op, $a->id, $ab, $idA, 3);
        $this->assertDatabaseHas('connect_custom_domains', ['id' => $idB, 'state' => 'expired', 'verified_host' => null]);
        self::assertTrue($svc->matches($a, $ab, self::HOST));
    }

    public function test_dns_in_flight_rotation_expiry_and_sandbox_switches_fail_closed(): void
    {
        [$a, $b] = $this->company();
        $svc = app(CustomDomainEnrollment::class);
        $op = $this->admin();
        $p = $svc->issue($op, $a->id, $b, self::HOST);
        $id = DB::table('connect_custom_domains')->value('id');
        $this->dns->answers = [$this->txt($p['value'])];
        $this->dns->whileResolving = fn () => $svc->rotate($op, $a->id, $b, $id, 1);
        $this->denied(409, fn () => $svc->verify($op, $a->id, $b, $id, 1));
        $this->dns->whileResolving = null;
        $this->travel(25)->hours();
        $this->denied(409, fn () => $svc->verify($op, $a->id, $b, $id, 2));
        self::assertCount(1, $this->dns->names);
        $this->travelBack();
        config(['taxnest-connect-domains.enabled' => false]);
        $this->denied(404, fn () => $svc->rotate($op, $a->id, $b, $id, 2));
        config(['taxnest-connect-domains.enabled' => true, 'taxnest-connect-domains.operator_dns_checks_enabled' => true]);
        $this->denied(503, fn () => (new CustomDomainTxt)->records('_taxnest-connect.fake.invalid.'));
        $this->app->detectEnvironment(fn () => 'production');
        self::assertFalse(CustomDomainEnrollment::available());
        self::assertFalse($svc->matches($a, $b, self::HOST));
        $this->denied(404, fn () => $svc->rotate($op, $a->id, $b, $id, 2));
        $this->app->detectEnvironment(fn () => 'testing');
    }

    public function test_owner_is_bound_to_authenticated_tenant_and_entitlement_loss_allows_only_revocation(): void
    {
        [$a, $b] = $this->company();
        [$other, $foreignBranch] = $this->company();
        $s = app(CustomDomainEnrollment::class);
        $op = $this->admin();
        $owner = User::factory()->create(['company_id' => $a->id, 'role' => 'company_admin', 'is_active' => true]);
        $staff = User::factory()->create(['company_id' => $a->id, 'role' => 'employee', 'is_active' => true]);
        $path = "/di/connect/branches/$b/domains";
        $this->actingAs($owner, 'web');
        $this->post($path, ['hostname' => self::HOST, 'company_id' => $other->id, 'branch_id' => $foreignBranch])->assertOk();
        $this->assertDatabaseCount('connect_custom_domains', 1);
        $this->assertDatabaseHas('connect_custom_domains', ['company_id' => $a->id, 'branch_id' => $b]);
        $this->getJson("/di/connect/branches/$foreignBranch/domains")->assertNotFound();
        $row = DB::table('connect_custom_domains')->sole();
        $this->denied(403, fn () => $s->verify($owner, $a->id, $b, $row->id, 1));
        $p = $s->rotate($op, $a->id, $b, $row->id, 1);
        $this->dns->answers = [$this->txt($p['value'])];
        $s->verify($op, $a->id, $b, $row->id, 2);
        $this->actingAs($staff, 'web')->getJson($path)->assertForbidden();
        $this->actingAs($this->admin('support'), 'admin')->getJson("/admin/taxnest-connect/companies/$a->id/branches/$b/domains")->assertForbidden();
        DB::table('scoped_product_entitlements')->where('scope_id', $a->id)->update(['revoked_at_epoch' => now()->timestamp]);
        self::assertFalse($s->matches($a, $b, self::HOST));
        $this->denied(403, fn () => $s->rotate($owner, $a->id, $b, $row->id, 2));
        $s->revoke($owner, $a->id, $b, $row->id, 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'connect_domain_revoked', 'user_id' => $owner->id]);
        $this->assertCount(1, $this->dns->names);
    }

    public function test_control_cannot_be_completed_after_owner_or_operator_rights_change(): void
    {
        [$a, $b] = $this->company();
        $svc = app(CustomDomainEnrollment::class);
        $op = $this->admin();
        $challenge = $svc->issue($op, $a->id, $b, self::HOST);
        $id = DB::table('connect_custom_domains')->value('id');
        $this->dns->answers = [$this->txt($challenge['value'])];
        $this->dns->whileResolving = fn () => $op->update(['role' => 'support']);
        $this->denied(403, fn () => $svc->verify($op, $a->id, $b, $id, 1));
        $op->update(['role' => 'super_admin']);
        $this->dns->whileResolving = fn () => DB::table('scoped_product_entitlements')->where('scope_id', $a->id)
            ->update(['revoked_at_epoch' => now()->timestamp]);
        $this->denied(403, fn () => $svc->verify($op, $a->id, $b, $id, 1));
        self::assertFalse($svc->matches($a, $b, self::HOST));
        $this->assertDatabaseHas('connect_custom_domains', ['id' => $id, 'state' => 'pending', 'verified_host' => null]);
        $this->app['session']->put('impersonation', ['readonly' => true]);
        $this->denied(403, fn () => $svc->revoke($op, $a->id, $b, $id, 1));
    }

    private function company(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $company = Company::create(['name' => 'Domain Test '.$suffix, 'ntn' => $suffix, 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active', 'onboarding_completed' => true]);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'code' => $suffix, 'name' => 'Synthetic branch', 'is_active' => true]);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'domain-fixture-'.$suffix,
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDays(90)->timestamp]);

        return [$company, $branch];
    }

    private function admin(string $role = 'super_admin'): AdminUser
    {
        return AdminUser::create(['name' => 'Test Operator', 'email' => bin2hex(random_bytes(6)).'@invalid.test', 'password' => 'synthetic', 'role' => $role]);
    }

    private function txt(string $value, array $fields = []): array
    {
        return $fields + ['host' => CustomDomainHost::PREFIX.self::HOST, 'type' => 'TXT', 'class' => 'IN', 'entries' => str_split($value, 30)];
    }

    private function denied(int $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected denied.');
        } catch (HttpException $e) {
            self::assertSame($code, $e->getStatusCode());
        }
    }
}
