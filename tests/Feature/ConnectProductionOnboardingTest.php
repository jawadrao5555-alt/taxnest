<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\User;
use App\Services\TaxNestConnect\ActivatePaidTerm;
use App\Services\TaxNestConnect\ProductionGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Concerns\ConnectPaidFixture;
use Tests\TestCase;

final class ConnectProductionOnboardingTest extends TestCase
{
    use ConnectPaidFixture, RefreshDatabase;

    private const OWNER = '/connect/developer/production';

    private const ADMIN = '/admin/connect/production-keys';

    private const REQUESTS = 'connect_production_key_requests';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['connect-developer.production_management' => true, 'taxnest-connect.enabled' => true,
            'taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.activation_enabled' => true]);
    }

    public function test_reviewed_di_branch_key_can_issue_rotate_and_revoke_without_touching_sandbox(): void
    {
        [$company, $branch, $owner] = $this->owner();
        $alternate = $this->branch($company, 'Other active branch');
        $admin = $this->admin();
        $this->paidTerm($company, $admin);
        $sandboxHash = hash('sha256', 'tn_sandbox_'.str_repeat('1', 64));
        DB::table('connect_api_grants')->insert(['company_id' => $company->id, 'branch_id' => $branch,
            'environment' => 'sandbox', 'service' => 'fbr_di', 'generation' => 7, 'token_hash' => $sandboxHash]);
        $this->actingAs($owner, 'web')->get(self::OWNER)->assertOk()->assertSee('Testing branch')->assertSee('Other active branch');
        $this->get(self::OWNER.'/'.$branch)->assertOk()->assertSee('Request issue');
        $issue = $this->request($owner, $branch, 'issue', '0');
        $form = $this->form($issue);
        $approve = self::ADMIN.'/'.$issue->id.'/approve';
        $this->actingAs($admin, 'admin')->get(self::ADMIN)->assertOk()->assertSee('Approve issue request');
        $this->post($approve, ['branch_id' => (string) $alternate] + $form)->assertConflict();
        $response = $this->post($approve, $form)->assertOk();
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $token = $this->token($response->getContent());
        $this->assertDatabaseHas('connect_api_grants', ProductionGrant::scope($company->id, $branch) + ['generation' => 1, 'token_hash' => hash('sha256', $token)]);
        $this->post($approve, $form)->assertConflict()->assertDontSee($token);
        $this->get(self::ADMIN)->assertOk()->assertDontSee($token);
        $this->getJson('/api/connect/v1/capabilities', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        DB::table('companies')->where('id', $company->id)->update(['agent_enabled' => true, 'agent_api_key' => $token,
            'agent_api_key_hash' => hash('sha256', $token), 'di_api_key_hash' => hash('sha256', $token)]);
        $this->getJson('/api/di/v1/invoices/status', ['Authorization' => 'Bearer '.$token])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_api_key');
        $agent = '/api/agent/pending-invoices?device_uid='.Str::uuid();
        $this->getJson($agent, ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->getJson($agent, ['X-Agent-Key' => $token])->assertUnauthorized();
        $this->actingAs($owner, 'web')->get(self::OWNER.'/'.$branch)->assertOk()->assertDontSee($token);
        self::assertSame($branch, ProductionGrant::run($token, 'fbr_di', fn ($grant) => (int) $grant->branch_id));

        $rotate = $this->request($owner, $branch, 'rotate', '1');
        $new = $this->token($this->actingAs($admin, 'admin')->post(self::ADMIN.'/'.$rotate->id.'/approve', $this->form($rotate))->assertOk()->getContent());
        $this->rejectToken($token, 401);
        self::assertSame(2, ProductionGrant::run($new, 'fbr_di', fn ($grant) => (int) $grant->generation));

        DB::table('scoped_product_entitlements')->where('scope_id', $company->id)->update(['revoked_at_epoch' => now()->timestamp]);
        $this->actingAs($owner, 'web')->get(self::OWNER.'/'.$branch)->assertOk()->assertSee('Request revoke')->assertDontSee('Request rotate');
        $revoke = $this->request($owner, $branch, 'revoke', '2');
        $this->actingAs($admin, 'admin')->post(self::ADMIN.'/'.$revoke->id.'/approve', $this->form($revoke))->assertOk()->assertDontSee('tn_live_');
        $this->rejectToken($new, 401);
        $this->assertDatabaseHas('connect_api_grants', ProductionGrant::scope($company->id, $branch) + ['generation' => 3, 'token_hash' => null]);
        $this->assertDatabaseHas('connect_api_grants', ['environment' => 'sandbox', 'generation' => 7, 'token_hash' => $sandboxHash]);
        $this->assertDatabaseCount('connect_api_grants', 2);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        Http::assertNothingSent();
    }

    public function test_onboarding_rejects_foreign_branch_unpaid_stale_owner_and_production_issuance(): void
    {
        [$company, $branch, $owner] = $this->owner();
        [, $foreignBranch] = $this->owner();
        $admin = $this->admin();
        $this->actingAs($owner, 'web');
        config(['connect-developer.production_management' => false]);
        $this->getJson(self::OWNER)->assertNotFound();
        config(['connect-developer.production_management' => true]);
        $this->getJson(self::OWNER.'/'.$foreignBranch)->assertNotFound();
        $scope = ['company' => (string) $company->id, 'branch' => (string) $branch];
        $this->get(self::OWNER.'/'.$branch)->assertOk()->assertDontSee('Request issue');
        $this->post(self::OWNER.'/'.$branch.'/requests', $scope + ['action' => 'issue', 'generation' => '0'])->assertConflict();
        $this->paidTerm($company, $admin);
        $request = $this->request($owner, $branch, 'issue', '0');
        $url = self::ADMIN.'/'.$request->id.'/approve';

        $this->app->instance('env', 'production');
        try {
            $this->get(self::OWNER.'/'.$branch)->assertOk()->assertSee('Production key issuance is paused')->assertDontSee('Request issue');
            $csrf = Str::random(40);
            $this->actingAs($admin, 'admin')->withSession(['_token' => $csrf])
                ->post('https://localhost'.$url, $this->form($request) + ['_token' => $csrf])->assertForbidden();
        } finally {
            $this->app->instance('env', 'testing');
        }
        $owner->forceFill(['role' => 'employee'])->save();
        $this->actingAs($owner, 'web')->get(self::OWNER.'/'.$branch)->assertForbidden();
        $this->actingAs($admin, 'admin')->post($url, $this->form($request))->assertForbidden();
        $this->post(self::ADMIN.'/'.$request->id.'/decline', $this->form($request))->assertOk();
        $this->assertDatabaseHas(self::REQUESTS, ['id' => $request->id, 'status' => 'declined']);
        $this->assertDatabaseCount('connect_api_grants', 0);
        Http::assertNothingSent();
    }

    public function test_enrolled_lab_portal_rechecks_paired_production_identity_before_approval(): void
    {
        $this->exerciseProductionPortal('health', 'fbr_pos', [
            'product_type' => 'erps', 'erps_vertical' => 'health', 'health_org_type' => 'lab',
            'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => true, 'agent_enabled' => true,
            'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => 'production',
        ]);
    }

    public function test_enrolled_pra_portal_rechecks_scoped_cloud_profile_before_approval(): void
    {
        $this->exerciseProductionPortal('pos', 'pra_eims', [
            'product_type' => 'pos', 'pra_environment' => 'production', 'pra_pos_id' => '123',
            'pra_reporting_enabled' => true, 'pra_production_token' => 'synthetic-only',
            'agent_enabled' => false, 'pra_connection_mode' => 'cloud',
        ]);
    }

    public function test_approved_di_profile_and_paid_account_are_required_at_review_in_production(): void
    {
        [$company, $branch, $owner] = $this->owner();
        $admin = $this->admin();
        $this->paidConnectTerm($company, 'fbr_di');
        $company->forceFill(['ntn' => '9990432', 'address' => 'Fixture street', 'province' => 'Punjab', 'standard_tax_rate' => 18,
            'fbr_production_token' => \Illuminate\Support\Facades\Crypt::encryptString(str_repeat('test', 10))])->save();
        config(['taxnest-connect-billing.production_purchase_enabled' => true,
            'taxnest-connect-billing.production_usage_enabled' => true,
            'taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id,
            'taxnest-connect.di_production_dispatch' => true,
            'taxnest-connect.di_production_profiles' => [$company->id => [$branch => [
                'review_reference' => 'TEST-REVIEW', 'seller_tax_id' => $company->ntn, 'seller_name' => $company->name,
                'seller_address' => 'Fixture street', 'seller_province' => 'Punjab',
                'items' => ['CODE' => ['hs_code' => '2523.2900', 'description' => 'Fixture item',
                    'default_uom' => 'Numbers, pieces, units', 'schedule_type' => 'standard', 'tax_rate' => '18.00']],
            ]]]]);
        $csrf = Str::random(40);
        $this->app->instance('env', 'production');
        try {
            $this->actingAs($owner, 'web')->withSession(['_token' => $csrf])
                ->post('https://localhost'.self::OWNER.'/'.$branch.'/requests', [
                    'company' => (string) $company->id, 'branch' => (string) $branch, '_token' => $csrf,
                    'action' => 'issue', 'generation' => '0',
                ])->assertOk();
            $request = DB::table(self::REQUESTS)->where('status', 'pending')->sole();
            $approve = 'https://localhost'.self::ADMIN.'/'.$request->id.'/approve';
            $form = $this->form($request) + ['_token' => $csrf];
            $this->actingAs($admin, 'admin');
            config(['taxnest-connect-billing.production_purchase_company_ids' => '']);
            $this->post($approve, $form)->assertForbidden();
            config(['taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id]);
            $token = $this->token($this->post($approve, $form)->assertOk()->getContent());
            self::assertTrue(ProductionGrant::run($token, 'fbr_di', fn ($grant) => ProductionGrant::reviewed($grant)));
            Http::assertNothingSent();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    private function exerciseProductionPortal(string $guard, string $service, array $attributes): void
    {
        [$company, $branch, $owner] = $this->owner();
        $company->forceFill($attributes)->save();
        $other = $this->branch($company, 'Unenrolled branch');
        $admin = $this->admin();
        $this->paidConnectTerm($company, $service === 'fbr_pos' ? 'fbr_pos_ims' : $service);
        $lab = $service === 'fbr_pos';
        if ($lab) {
            $device = 'synthetic-device-314159';
            $scope = ['company_id' => $company->id, 'branch_id' => $branch];
            DB::table('lab_ims_onboarding_requests')->insert($scope + ['setup_case' => 'SYNTHETIC', 'authorized_environment' => 'production']);
            DB::table('fbr_pos_identities')->insert($scope + ['terminal_id' => 0, 'pos_id' => '999999', 'device_uid' => $device]);
            DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device, 'last_seen_at' => '2026-11-01 00:00:00']);
            DB::table('reviewed_device_proofs')->insert([
                'company_id' => $company->id, 'device_uid' => $device, 'pos_id' => '999999', 'environment' => 'production',
                'action' => 'approve', 'actor_id' => $admin->id, 'evidence_reference' => 'TEST ONLY',
                'evidence_sha256' => str_repeat('a', 64), 'review_note' => 'Synthetic pairing only.', 'created_at' => now(),
            ]);
            config(['lab-ims.production_enabled' => true, 'taxnest-connect.ims_production_dispatch' => true,
                'lab-ims-vendor.fiscal.service_maps' => ['production' => [$company->id => [$branch => [
                    'SVC' => ['name' => 'Synthetic', 'pct' => '12345678', 'rate' => '16.00'],
                ]]]]]);
        } else {
            config(['taxnest-connect.pra_cloud_production' => true, 'taxnest-connect.pra_production_profiles' => [
                $company->id.':'.$branch => ['pos_id' => 123, 'services' => ['SVC' => ['pct' => '01234567', 'rate' => '16.00', 'name' => 'Fixture']]],
            ]]);
        }
        config(['taxnest-connect-billing.production_purchase_enabled' => true,
            'taxnest-connect-billing.production_usage_enabled' => true,
            'taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id]);
        $base = 'https://localhost'.self::OWNER.'/'.$guard;
        $adminBase = 'https://localhost'.self::ADMIN;
        $csrf = Str::random(40);
        $scope = ['company' => (string) $company->id, 'branch' => (string) $branch, '_token' => $csrf];
        $this->app->instance('env', 'production');
        try {
            $this->actingAs($owner, $guard)->withSession(['_token' => $csrf]);
            $endpoint = '/api/connect/v1/production/'.$service;
            $guide = 'https://localhost'.$endpoint.'/guide';
            $this->get($base)->assertOk()->assertSee(ProductionGrant::LABELS[$service])->assertSee('Connect purchase and billing');
            $this->get($base.'/'.$other)->assertOk()->assertDontSee('Request issue')->assertDontSee('999999');
            $view = $this->get($base.'/'.$branch)->assertOk()->assertSee('Request issue')
                ->assertSee($endpoint.'/guide')->assertSee($endpoint.'/invoices/recovery');
            $this->get($guide, ['Accept' => 'application/json'])->assertUnauthorized();
            if ($lab) {
                $view->assertSee('999999')->assertSee('314159')->assertSee('2026-11-01 00:00:00')->assertDontSee($device);
            }
            foreach (['issue', 'rotate', 'revoke'] as $generation => $action) {
                $this->actingAs($owner, $guard)->post($base.'/'.$branch.'/requests', $scope + [
                    'action' => $action, 'generation' => (string) $generation,
                ])->assertOk();
                $request = DB::table(self::REQUESTS)->where('status', 'pending')->sole();
                self::assertSame($service, $request->service);
                $queue = $this->actingAs($admin, 'admin')->get($adminBase)->assertOk()->assertSee(ProductionGrant::LABELS[$service]);
                if ($lab) {
                    $queue->assertSee('999999')->assertDontSee($device);
                    config(['taxnest-connect.enabled' => false]);
                    $this->get('https://localhost/admin/taxnest-connect?company='.$company->id.'&branch='.$branch)
                        ->assertOk()->assertSee('Production enrollment')->assertSee('999999')
                        ->assertSee('Negotiated quotes')->assertDontSee('Sandbox FBR POS credential')->assertDontSee($device);
                }
                $approve = $adminBase.'/'.$request->id.'/approve';
                $form = $this->form($request) + ['_token' => $csrf];
                if ($action === 'issue') {
                    $this->post($approve, ['service' => 'fbr_di'] + $form)->assertConflict();
                    $setting = $lab ? 'lab-ims.production_enabled' : 'taxnest-connect.pra_cloud_production';
                    config([$setting => false]);
                    $this->post($approve, $form)->assertForbidden();
                    config([$setting => true]);
                }
                $response = $this->post($approve, $form)->assertOk();
                if ($action !== 'issue') {
                    $this->assertDatabaseMissing('connect_api_grants', ['token_hash' => hash('sha256', $token)]);
                    $this->get($guide, ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token])->assertUnauthorized();
                }
                if ($action !== 'revoke') {
                    $token = $this->token($response->getContent());
                    self::assertTrue(ProductionGrant::run($token, $service, fn ($grant) => ProductionGrant::reviewed($grant)));
                    $this->rejectToken($token, 401);
                    $headers = ['Authorization' => 'Bearer '.$token];
                    $this->get($guide, $headers)->assertOk()->assertSee('Company '.$company->id.' · Branch '.$branch)
                        ->assertSee($endpoint.'/invoices')->assertSee($endpoint.'/invoices/recovery')
                        ->assertSee('X-Connect-External-Invoice-Id')->assertSee('fiscal_number')
                        ->assertSee('X-Connect-Diagnostics: 1')->assertSee('node production-readonly.mjs '.$service.' recover EXISTING_INVOICE_ID')
                        ->assertSee(route('connect.public.readonly-client', [], false))
                        ->assertDontSee('Request rotate')->assertDontSee($token)->assertDontSee('tn_live_');
                    $this->get($guide.'?branch='.$other, $headers + ['Accept' => 'application/json'])->assertUnprocessable();
                    $this->get('https://localhost/api/connect/v1/production/fbr_di/guide', $headers + ['Accept' => 'application/json'])->assertUnauthorized();
                }
            }
            $this->assertDatabaseHas('connect_api_grants', ProductionGrant::scope($company->id, $branch, $service)
                + ['generation' => 3, 'token_hash' => null]);
            $this->assertDatabaseCount('connect_api_grants', 1);
            Http::assertNothingSent();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    private function owner(): array
    {
        $company = Company::forceCreate(['name' => 'Fictional DI customer', 'ntn' => (string) random_int(10000000, 99999999),
            'product_type' => 'di', 'fbr_environment' => 'production', 'status' => 'approved', 'company_status' => 'active',
            'onboarding_completed' => true]);
        $branch = $this->branch($company, 'Testing branch');
        $owner = User::forceCreate(['company_id' => $company->id, 'default_branch_id' => $branch, 'role' => 'company_admin',
            'name' => 'Fictional owner', 'email' => Str::uuid().'@example.test', 'password' => 'test-only', 'is_active' => true]);

        return [$company, $branch, $owner];
    }

    private function branch(Company $company, string $name): int
    {
        return DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => $name, 'code' => Str::random(5), 'is_active' => true]);
    }

    private function admin(): AdminUser
    {
        return AdminUser::create(['name' => 'Fictional reviewer', 'email' => Str::uuid().'@example.test', 'password' => 'test-only', 'role' => 'super_admin']);
    }

    private function paidTerm(Company $company, AdminUser $admin): void
    {
        $this->actingAs($admin, 'admin');
        $reference = $this->postJson('/admin/connect/billing/companies/'.$company->id.'/quotes', [
            'request_id' => (string) Str::uuid(), 'service' => 'fbr_di', 'term_months' => 1,
            'subtotal_minor' => 9000, 'discount_minor' => 0, 'invoice_allowance' => 32,
            'overage_unit_minor' => 145, 'expires_on' => today()->addDay()->toDateString(),
        ])->assertCreated()->json('reference');
        $quote = DB::table('connect_billing_quotes')->where('reference', $reference)->sole();
        $proof = new PaymentProof(['company_id' => $company->id, 'amount' => '90.00', 'payment_method' => 'bank',
            'reference' => 'SYN-'.Str::uuid(), 'proof_path' => 'fictional.txt', 'status' => 'verified',
            'request_type' => PaymentProof::CONNECT_PURCHASE, 'verified_by' => $admin->id, 'verified_at' => now()]);
        $proof->forceFill(['connect_quote_id' => $quote->id])->save();
        app(ActivatePaidTerm::class)->activate($company->id, $proof->id);
    }

    private function request(User $owner, int $branch, string $action, string $generation): object
    {
        $this->actingAs($owner, 'web')->post(self::OWNER.'/'.$branch.'/requests', ['company' => (string) $owner->company_id,
            'branch' => (string) $branch, 'action' => $action, 'generation' => $generation])->assertOk()->assertSee('Withdraw '.$action.' request');

        return DB::table(self::REQUESTS)->where('branch_id', $branch)->where('status', 'pending')->sole();
    }

    private function form(object $row): array
    {
        return ['company_id' => (string) $row->company_id, 'branch_id' => (string) $row->branch_id,
            'service' => $row->service, 'generation' => (string) $row->generation, 'action' => $row->action];
    }

    private function token(string $html): string
    {
        self::assertSame(1, preg_match('/<code>(tn_live_[a-f0-9]{64})<\/code>/', $html, $matches));

        return $matches[1];
    }

    private function rejectToken(string $token, int $status): void
    {
        try {
            ProductionGrant::run($token, 'fbr_di', static fn () => self::fail('Retired key authenticated.'));
            self::fail('Retired key was not rejected.');
        } catch (HttpExceptionInterface $error) {
            self::assertSame($status, $error->getStatusCode());
        }
    }
}
