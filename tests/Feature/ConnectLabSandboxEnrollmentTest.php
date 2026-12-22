<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\TaxNestConnect\LabSandboxEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ConnectLabSandboxEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_owner_session_can_pair_once_and_record_only_reporting_off_heartbeats(): void
    {
        [$company, $branch, $owner] = $this->lab();
        $this->signedIn($owner, $branch);
        $service = app(LabSandboxEnrollment::class);
        $uid = $this->paired($company, $branch);
        $this->reject(404, fn () => $service->begin($uid));
        $this->enable();

        $nonce = $service->begin($uid);
        $this->assertDatabaseHas('connect_lab_pairings', [
            'company_id' => $company->id, 'branch_id' => $branch, 'device_uid' => $uid,
            'challenge_hash' => hash('sha256', $nonce), 'credential_hash' => null,
        ]);
        $this->assertDatabaseMissing('connect_lab_pairings', ['challenge_hash' => $nonce]);
        $this->reject(409, fn () => $service->confirm((string) Str::uuid(), $nonce));

        $sessionId = session()->getId();
        session()->setId(str_repeat('b', 40));
        $this->reject(409, fn () => $service->confirm($uid, $nonce));
        session()->setId($sessionId);

        $credential = $service->confirm($uid, $nonce);
        $this->assertDatabaseHas('connect_lab_pairings', [
            'challenge_hash' => null, 'session_hash' => null, 'credential_hash' => hash('sha256', $credential),
        ]);
        $this->assertDatabaseMissing('connect_lab_pairings', ['credential_hash' => $credential]);
        $this->reject(409, fn () => $service->confirm($uid, $nonce));
        $this->reject(409, fn () => $service->begin($uid));
        $this->reject(401, fn () => $service->heartbeat((string) Str::uuid(), $credential));

        $first = now()->toImmutable()->startOfSecond();
        $last = $first->addSeconds(5);
        try {
            $this->travelTo($first);
            $this->assertSame(['environment' => 'sandbox', 'status' => 'setup_seen', 'fiscal_dispatch' => 'off'],
                $service->heartbeat($uid, $credential));
            $this->assertDatabaseHas('connect_lab_pairings', [
                'device_uid' => $uid, 'first_seen_at' => $first->timestamp, 'last_seen_at' => $first->timestamp,
            ]);
            $this->travelTo($last);
            $service->heartbeat($uid, $credential);
            $this->assertDatabaseHas('connect_lab_pairings', [
                'device_uid' => $uid, 'first_seen_at' => $first->timestamp, 'last_seen_at' => $last->timestamp,
            ]);
        } finally {
            $this->travelBack();
        }

        // A setup proof is not accepted by either existing bearer surface.
        $this->getJson('/api/agent/pending-invoices?device_uid='.$uid, ['Authorization' => 'Bearer '.$credential])
            ->assertUnauthorized();
        $this->getJson('/api/connect/v1/capabilities', ['Authorization' => 'Bearer '.$credential])
            ->assertUnauthorized();
        $this->assertDatabaseHas('companies', [
            'id' => $company->id, 'agent_enabled' => true, 'agent_api_key' => null,
            'fbr_reporting_enabled' => false,
        ]);
        $this->assertDatabaseCount('pos_agent_devices', 1);
        $this->assertDatabaseCount('reviewed_device_proofs', 1);
        $this->assertDatabaseCount('lab_ims_dispatch_links', 0);
        $this->assertDatabaseCount('connect_api_grants', 0);

        $this->signedIn($owner, $branch);
        $service->revoke($uid);
        $this->reject(401, fn () => $service->heartbeat($uid, $credential));
        $this->assertNotSame($credential, $service->confirm($uid, $service->begin($uid)));
    }

    public function test_mismatched_scope_stale_nonce_and_environment_cannot_issue_or_use_setup_grant(): void
    {
        [$company, $branch, $owner] = $this->lab();
        [, $otherBranch, $other] = $this->lab();
        $this->enable();
        $service = app(LabSandboxEnrollment::class);
        $uid = $this->paired($company, $branch);

        $this->signedIn($owner, $otherBranch);
        $this->reject(403, fn () => $service->begin($uid));
        $this->signedIn($owner, $branch);
        session()->put('impersonation', ['readonly' => true]);
        $this->reject(403, fn () => $service->begin($uid));
        session()->forget('impersonation');
        $expired = $service->begin($uid);
        $this->travel(5)->minutes();
        $this->reject(409, fn () => $service->confirm($uid, $expired));

        $nonce = $service->begin($uid);
        $this->signedIn($other, $otherBranch);
        $this->reject(409, fn () => $service->confirm($uid, $nonce));
        $this->signedIn($owner, $branch);
        $credential = $service->confirm($uid, $nonce);
        $company->forceFill(['fbr_reporting_enabled' => true])->save();
        $this->reject(401, fn () => $service->heartbeat($uid, $credential));
        $company->forceFill(['fbr_reporting_enabled' => false, 'fbr_pos_environment' => 'production'])->save();
        $this->reject(401, fn () => $service->heartbeat($uid, $credential));
        $company->forceFill(['fbr_pos_environment' => 'sandbox'])->save();
        DB::table('lab_ims_onboarding_requests')->where('branch_id', $branch)->update(['authorized_environment' => 'sandbox']);
        $this->reject(401, fn () => $service->heartbeat($uid, $credential));
        DB::table('lab_ims_onboarding_requests')->where('branch_id', $branch)->update(['authorized_environment' => null]);
        $owner->forceFill(['is_active' => false])->save();
        $this->reject(401, fn () => $service->heartbeat($uid, $credential));
        $owner->forceFill(['is_active' => true])->save();
        $this->travel(60)->minutes();
        $this->reject(401, fn () => $service->heartbeat($uid, $credential));
        $this->assertDatabaseHas('connect_lab_pairings', ['device_uid' => $uid, 'first_seen_at' => null]);
    }

    public function test_owner_reviews_an_existing_device_then_agent_proves_setup_without_polling_for_invoices(): void
    {
        [$company, $branch, $owner] = $this->lab();
        $uid = $this->paired($company, $branch);
        $this->signedIn($owner, $branch);
        $this->enable();
        config(['connect-developer.preview' => false]);
        // In the standalone stacked PR the integration route loader is absent. Mount the actual
        // module routes under web using the existing stateless exclusions for the Agent endpoint.
        $router = app('router');
        if (! $router->has('connect.lab-setup.begin')) {
            $statelessMachine = $router->getRoutes()->getByName('connect.invoices.store')->excludedMiddleware();
            $router->middleware('web')->group(function () use ($statelessMachine): void {
                require base_path('routes/taxnest-connect-lab-setup.php');
            });
            $router->getRoutes()->refreshNameLookups();
        }
        $url = '/connect/developer/lab-sandbox/setup/';
        $this->get(rtrim($url, '/'))->assertOk()->assertSee('Review device')->assertSee('Reviewed counter');
        $review = $this->post($url.'begin', ['device_uid' => $uid])->assertOk();
        $nonce = $review->viewData('nonce');
        $this->withCookie(config('session.cookie'), session()->getId());
        $confirm = $this->post($url.'confirm', ['device_uid' => $uid, 'nonce' => $nonce])->assertOk();
        $this->assertStringContainsString('no-store', $confirm->headers->get('Cache-Control'));
        $token = $confirm->viewData('credential');
        $this->post($url.'confirm', ['device_uid' => $uid, 'nonce' => $nonce])->assertConflict();
        $beat = '/api/connect/v1/lab-setup/heartbeat';
        $this->postJson($beat, ['device_uid' => $uid], ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertExactJson(['environment' => 'sandbox', 'status' => 'setup_seen', 'fiscal_dispatch' => 'off']);
        $this->post($url.'revoke', ['device_uid' => $uid])->assertOk()->assertSee('revoked');
        $this->postJson($beat, ['device_uid' => $uid], ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->assertDatabaseCount('lab_ims_dispatch_links', 0);
        $this->assertDatabaseCount('connect_api_grants', 0);
    }

    public function test_private_staging_binds_one_operator_reviewed_target_and_consumes_heartbeat_once(): void
    {
        [$company, $branch, $owner] = $this->lab();
        [$otherCompany, $otherBranch, $otherOwner] = $this->lab();
        $uid = $this->paired($company, $branch);
        $this->paired($otherCompany, $otherBranch);
        $this->enable();
        $service = app(LabSandboxEnrollment::class);
        $this->signedIn($owner, $branch);
        $localCredential = $service->confirm($uid, $service->begin($uid));
        $service->revoke($uid); // Below, also restore the pre-staging hash to exercise isolation.
        $origin = 'https://lab.qa.internal:8443';
        $proof = (int) DB::table('reviewed_device_proofs')->where('company_id', $company->id)->value('id');
        $scope = ['company_id' => (int) $company->id, 'branch_id' => $branch, 'proof_id' => $proof];
        $this->app->instance('env', 'staging');
        config(['app.env' => 'staging', 'app.debug' => false, 'app.url' => $origin,
            'taxnest-connect.lab_staging_origin' => $origin, 'taxnest-connect.lab_staging_ipv4' => '10.4.5.6', 'taxnest-connect.lab_staging_scope' => $scope]);
        $requestAt = function (string $site, array $server = []) {
            $request = \Illuminate\Http\Request::create($site.'/api/connect/v1/lab-setup/heartbeat',
                'POST', [], [], [], $server + ['REMOTE_ADDR' => '192.168.2.10', 'SERVER_ADDR' => '10.4.5.6']);
            // Symfony derives SERVER_PORT from the synthetic URI. Model a misrouted socket independently.
            if (isset($server['SERVER_PORT'])) $request->server->set('SERVER_PORT', $server['SERVER_PORT']);
            $this->app->instance('request', $request);
        };
        $requestAt($origin);
        $this->reject(404, fn () => $service->begin($uid)); // Explicit opt-in required even on a dedicated origin.
        config(['taxnest-connect.lab_staging_setup' => true]);
        foreach (['https://taxnest.pk', 'https://shared.example.com', 'https://10.4.5.6', 'http://lab.qa.internal:8443',
            'https://lab.qa.internal:8444', 'https://other.internal:8443'] as $url) {
            $requestAt($url);
            $this->reject(404, fn () => $service->begin($uid));
        }
        foreach ([['REMOTE_ADDR' => '203.0.113.5'], ['SERVER_ADDR' => '198.51.100.2'], ['SERVER_ADDR' => '10.3.2.1'], ['SERVER_PORT' => '8444'], ['HTTP_X_FORWARDED_PROTO' => 'https'], ['HTTP_FORWARDED' => 'for=10.0.0.5']] as $bad) {
            $requestAt($origin, $bad);
            $this->reject(404, fn () => $service->begin($uid));
        }
        foreach (['https://taxnest.pk', 'https://qa.taxnest.pk', 'https://taxnest.com.pk', 'https://alt.taxnest.com.pk', 'https://<invalid>.internal', 'https://qa.internal/stage', 'https://8.8.8.8'] as $url) {
            config(['app.url' => $url, 'taxnest-connect.lab_staging_origin' => $url]);
            $requestAt($url === 'https://<invalid>.internal' ? $origin : $url);
            $this->reject(404, fn () => $service->begin($uid));
        }
        config(['app.url' => $origin, 'taxnest-connect.lab_staging_origin' => $origin]);
        $requestAt($origin);
        foreach (['production', 'preview', 'unknown'] as $badEnvironment) {
            $this->app->instance('env', $badEnvironment);
            $this->reject(404, fn () => $service->begin($uid));
        }
        $this->app->instance('env', 'staging');
        config(['app.debug' => true]); $this->reject(404, fn () => $service->begin($uid));
        config(['app.debug' => false, 'app.env' => 'production']); $this->reject(404, fn () => $service->begin($uid));
        config(['app.env' => 'staging']);
        $this->signedIn($otherOwner, $otherBranch);
        $this->reject(403, fn () => $service->begin($uid));
        $this->signedIn($owner, $branch);
        $requestAt($origin);
        $pair = DB::table('connect_lab_pairings')->where('company_id', $company->id);
        $pair->update(['revoked_at' => null, 'credential_hash' => hash('sha256', $localCredential), 'credential_expires_at' => now()->addMinute()->timestamp]);
        $this->reject(401, fn () => $service->heartbeat($uid, $localCredential));
        $service->revoke($uid);
        $nonce = $service->begin($uid);
        config(['taxnest-connect.lab_staging_scope' => array_replace($scope, ['proof_id' => $proof + 1])]);
        $this->reject(409, fn () => $service->confirm($uid, $nonce));
        config(['taxnest-connect.lab_staging_scope' => $scope]);
        $token = $service->confirm($uid, $nonce);
        $this->reject(409, fn () => $service->confirm($uid, $nonce));
        $this->assertNotSame(hash('sha256', $token), $pair->value('credential_hash'));
        $this->assertNotSame($token, $pair->value('credential_hash'));
        $activeHash = $pair->value('credential_hash');
        $this->assertNull($service->reviewedDevice()['setup_seen_at']);
        $this->assertSame('setup_seen', $service->heartbeat($uid, $token)['status']);
        $this->assertNotSame($activeHash, $pair->value('credential_hash'));
        $this->assertStringEndsWith('UTC', $service->reviewedDevice()['setup_seen_at']);
        $this->reject(401, fn () => $service->heartbeat($uid, $token));
        $this->assertDatabaseHas('connect_lab_pairings', ['device_uid' => $uid, 'company_id' => $company->id,
            'credential_expires_at' => null]);
        $expired = $service->confirm($uid, $service->begin($uid));
        $this->travel(5)->minutes();
        $this->reject(401, fn () => $service->heartbeat($uid, $expired));
        $this->assertDatabaseCount('connect_api_grants', 0);
        $this->assertDatabaseCount('lab_ims_dispatch_links', 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertFalse((bool) $company->fresh()->fbr_reporting_enabled);
    }

    public function test_private_staging_owner_and_agent_http_routes_recover_a_lost_setup_response_without_resend(): void
    {
        [$company, $branch, $owner] = $this->lab();
        $uid = $this->paired($company, $branch);
        $this->enable();
        $this->signedIn($owner, $branch);
        $origin = 'https://qa.lab.example.com';
        $this->withServerVariables(['SERVER_ADDR' => '10.4.5.6']);
        $proof = (int) DB::table('reviewed_device_proofs')->where('company_id', $company->id)->value('id');
        $this->app->instance('env', 'staging');
        config(['app.env' => 'staging', 'app.debug' => false, 'app.url' => $origin,
            'taxnest-connect.lab_staging_setup' => true, 'taxnest-connect.lab_staging_origin' => $origin,
            'taxnest-connect.lab_staging_ipv4' => '10.4.5.6',
            'taxnest-connect.lab_staging_scope' => ['company_id' => (int) $company->id, 'branch_id' => $branch, 'proof_id' => $proof]]);
        $setup = $origin.'/connect/developer/lab-sandbox/setup';
        $beat = $origin.'/api/connect/v1/lab-setup/heartbeat';
        $page = $this->get($setup)->assertOk()->assertSee($origin)->assertSee($uid);
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $cookie = session()->getId();
        $this->withCookie(config('session.cookie'), $cookie);
        $this->post($setup.'/begin', ['device_uid' => $uid], ['Accept' => 'application/json'])->assertStatus(419);
        $form = ['device_uid' => $uid, '_token' => session()->token()];
        $nonce = $this->post($setup.'/begin', $form)->assertOk()->viewData('nonce');
        $response = $this->post($setup.'/confirm', $form + ['nonce' => $nonce])->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('once within five minutes');
        $token = $response->viewData('credential');
        $this->assertStringContainsString("form-action 'self'", $response->headers->get('Content-Security-Policy'));
        $auth = ['Authorization' => 'Bearer '.$token];
        $this->postJson($beat, ['device_uid' => $uid, 'company_id' => $company->id], $auth)->assertBadRequest();
        $this->postJson($beat, ['device_uid' => $uid], $auth + ['Origin' => $origin])->assertBadRequest();
        $this->postJson($beat, ['device_uid' => $uid], $auth)->assertOk()
            ->assertExactJson(['environment' => 'sandbox', 'status' => 'setup_seen', 'fiscal_dispatch' => 'off']);
        $this->postJson($beat, ['device_uid' => $uid], $auth)->assertUnauthorized()->assertDontSee($token);
        $this->get($setup)->assertOk()->assertSee('Reporting-OFF heartbeat received')->assertDontSee($token)->assertDontSee($nonce);
        $this->post($setup.'/revoke', $form)->assertOk();
        $this->get($setup)->assertOk()->assertDontSee('Reporting-OFF heartbeat received');
        $this->assertDatabaseCount('connect_api_grants', 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('lab_ims_dispatch_links', 0);
    }

    private function paired(Company $company, int $branch): string
    {
        $native = 'dev-'.str_repeat('ab', 12);
        $company->forceFill(['agent_enabled' => true])->save();
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $native, 'name' => 'Reviewed counter']);
        DB::table('fbr_pos_identities')->insert(['company_id' => $company->id, 'branch_id' => $branch,
            'terminal_id' => 0, 'device_uid' => $native, 'pos_id' => '12345']);
        DB::table('reviewed_device_proofs')->insert(['company_id' => $company->id, 'device_uid' => $native,
            'pos_id' => '12345', 'environment' => 'sandbox', 'action' => 'approve', 'actor_id' => 1,
            'evidence_reference' => 'local fixture', 'evidence_sha256' => str_repeat('a', 64),
            'review_note' => 'Synthetic reviewed device', 'created_at' => now()]);

        return \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'urn:taxnest:lab-setup:'.$native)->toString();
    }

    public function test_unknown_device_or_withdrawn_review_cannot_continue_setup(): void
    {
        [$company, $branch, $owner] = $this->lab();
        $this->enable();
        $this->signedIn($owner, $branch);
        $setup = app(LabSandboxEnrollment::class);
        $this->reject(409, fn () => $setup->begin((string) Str::uuid()));
        $uid = $this->paired($company, $branch);
        $credential = $setup->confirm($uid, $setup->begin($uid));
        DB::table('reviewed_device_proofs')->update(['action' => 'revoke']);
        $this->reject(401, fn () => $setup->heartbeat($uid, $credential));
        $this->assertDatabaseHas('connect_lab_pairings', ['first_seen_at' => null]);
    }

    private function enable(): void
    {
        config(['taxnest-connect.enabled' => true, 'taxnest-connect.lab_enrollment' => true,
            'taxnest-connect.lab_ims_pilot' => false, 'lab-ims.production_enabled' => false]);
    }

    private function lab(): array
    {
        $company = Company::create([
            'name' => 'Fictional setup lab', 'ntn' => (string) random_int(7000000, 7999999),
            'product_type' => 'erps', 'erps_vertical' => 'health', 'health_org_type' => 'lab',
            'status' => 'approved', 'company_status' => 'active', 'fbr_pos_environment' => 'sandbox',
        ]);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Lab branch',
            'code' => 'LQA', 'is_active' => true]);
        DB::table('lab_ims_onboarding_requests')->insert(['company_id' => $company->id, 'branch_id' => $branch,
            'setup_case' => 'FICTIONAL-CASE']);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin',
            'health_role' => 'health_owner', 'is_active' => true]);

        return [$company, $branch, $owner];
    }

    private function signedIn(User $owner, int $branch): void
    {
        $this->actingAs($owner, 'health')->withSession([BranchContextService::SESSION_KEY => $branch]);
        app()->instance('currentCompanyId', $owner->company_id);
        app()->instance('currentBranchGuard', 'health');
        app()->forgetInstance(BranchContextService::class);
    }

    private function reject(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected enrollment guard to reject.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }
}
