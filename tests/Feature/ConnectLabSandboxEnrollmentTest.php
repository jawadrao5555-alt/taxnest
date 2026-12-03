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
        $uid = (string) Str::uuid();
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

        $first = now()->timestamp;
        $this->assertSame(['environment' => 'sandbox', 'status' => 'setup_seen', 'fiscal_dispatch' => 'off'],
            $service->heartbeat($uid, $credential));
        $this->travel(5)->seconds();
        $service->heartbeat($uid, $credential);
        $this->assertDatabaseHas('connect_lab_pairings', ['first_seen_at' => $first, 'last_seen_at' => now()->timestamp]);

        // A setup proof is not accepted by either existing bearer surface.
        $this->getJson('/api/agent/pending-invoices?device_uid='.$uid, ['Authorization' => 'Bearer '.$credential])
            ->assertUnauthorized();
        $this->getJson('/api/connect/v1/capabilities', ['Authorization' => 'Bearer '.$credential])
            ->assertUnauthorized();
        $this->assertDatabaseHas('companies', [
            'id' => $company->id, 'agent_enabled' => false, 'agent_api_key' => null,
            'fbr_reporting_enabled' => false,
        ]);
        $this->assertDatabaseCount('pos_agent_devices', 0);
        $this->assertDatabaseCount('reviewed_device_proofs', 0);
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
        $uid = (string) Str::uuid();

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
