<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\OwnerDeploymentApprovalRequest;
use App\Services\GitHubActionsOidcVerifier;
use App\Services\OwnerDeploymentApprovalService;
use App\Support\OwnerApprovalPickupStatus;
use App\Support\OwnerApprovalPollerHeartbeat;
use App\Support\OwnerApprovalImmediateDispatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OwnerDeploymentApprovalRelayTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const MERGE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const OWNER_SHA = 'cccccccccccccccccccccccccccccccccccccccc';
    private const NONCE = '0123456789abcdef0123456789abcdef';

    private function admin(string $role = 'super_admin'): AdminUser
    {
        return AdminUser::create([
            'name' => 'Relay Admin',
            'email' => uniqid('relay-', true).'@example.test',
            'password' => Hash::make('correct-password'),
            'role' => $role,
        ]);
    }

    private function github(bool $shaMatches = true, ?string $mergedSha = null, string $branch = 'cursor/forensic-release-readiness', ?callable $onPull = null): void
    {
        $head = $shaMatches ? self::SHA : str_repeat('c', 40);
        Http::fake(function ($request) use ($head, $mergedSha, $branch, $onPull) {
            $url = $request->url();
            if (str_ends_with($url, '/commits/main')) {
                return Http::response(['sha' => $mergedSha]);
            }
            if (str_contains($url, '/check-runs')) {
                return Http::response([
                    'total_count' => 2, 'check_runs' => [
                        ['head_sha' => self::SHA, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success'],
                        ['head_sha' => self::SHA, 'name' => 'validate', 'status' => 'completed', 'conclusion' => 'success'],
                    ],
                ]);
            }
            if (str_contains($url, '/pulls/')) {
                if ($onPull) {
                    $onPull();
                }
                return Http::response([
                'number' => 17,
                'title' => 'Relay approval test',
                'html_url' => 'https://github.com/'.config('deployment_approval.repository').'/pull/17',
                'state' => $mergedSha ? 'closed' : 'open',
                'merged' => (bool) $mergedSha,
                'merge_commit_sha' => $mergedSha,
                'draft' => false, 'base' => [
                    'ref' => 'main', 'repo' => ['full_name' => config('deployment_approval.repository')],
                ], 'head' => [
                    'ref' => $branch,
                    'sha' => $head,
                    'repo' => ['full_name' => config('deployment_approval.repository')],
                ],
                ]);
            }

            return Http::response([], 404);
        });
    }

    private function row(array $extra = []): OwnerDeploymentApprovalRequest
    {
        if (($extra['status'] ?? null) === 'v2_dispatching') {
            $extra['dispatch_protocol'] ??= 'v2';
            $extra['dispatch_lease_id'] ??= (string) \Illuminate\Support\Str::uuid();
        }

        $admin = $this->admin();
        if (($extra['status'] ?? 'approved') !== 'pending') {
            $extra += ['approved_at' => now(), 'approved_admin_id' => $admin->id];
        }

        return OwnerDeploymentApprovalRequest::create(array_merge([
            'pull_request_number' => 17, 'head_sha' => self::SHA,
            'repository' => config('deployment_approval.repository'), 'status' => 'approved',
            'requested_admin_id' => $admin->id, 'expires_at' => now()->addHour(),
        ], $extra));
    }

    public function test_guest_and_non_super_admin_are_denied_browser_routes(): void
    {
        $this->get('/admin/deployment-approval')->assertRedirect();
        $this->actingAs($this->admin('admin'), 'admin')
            ->get('/admin/deployment-approval')->assertForbidden();
    }

    public function test_cached_super_admin_is_revoked_before_a_deployment_approval_request(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin');
        AdminUser::whereKey($admin->id)->update(['role' => 'support']);

        $this->get('/admin/deployment-approval')->assertForbidden();
        $this->post('/admin/deployment-approval', [
            'pull_request_number' => 17,
            'password' => 'correct-password',
        ])->assertForbidden();
        $this->assertDatabaseCount('owner_deployment_approval_requests', 0);
    }

    public function test_immediate_dispatch_seam_is_credential_free_and_fail_closed(): void
    {
        config(['deployment_approval.immediate_dispatch.driver' => 'github_app']);
        $row = $this->row();

        $status = OwnerApprovalImmediateDispatch::status();
        $result = app(OwnerApprovalImmediateDispatch::class)->dispatch($row);

        $this->assertFalse($status['enabled']);
        $this->assertSame('github_app', $status['driver']);
        $this->assertFalse($result['dispatched']);
        $this->assertSame('scheduled_oidc', $result['mode']);
        $this->assertSame($row->request_id, $result['approval_request_id']);
    }

    public function test_creation_validates_exact_pr_sha_and_named_validate_check(): void
    {
        $admin = $this->admin();
        $this->github();
        $this->actingAs($admin, 'admin')->post('/admin/deployment-approval', [
            'pull_request_number' => 17, 'password' => 'correct-password',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('owner_deployment_approval_requests', [
            'pull_request_number' => 17, 'head_sha' => self::SHA, 'status' => 'approved',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        app(OwnerDeploymentApprovalService::class)->validatePullRequest(18, 'moved-sha');
    }

    public function test_replit_release_branch_is_accepted_by_the_same_exact_sha_gates(): void
    {
        $admin = $this->admin();
        $this->github(true, null, 'replit/bootstrap-release');

        $approval = app(OwnerDeploymentApprovalService::class)->create([
            'pull_request_number' => 17,
            'head_sha' => self::SHA,
        ], $admin->id);

        $this->assertSame('pending', $approval->status);
        $this->assertSame(self::SHA, $approval->head_sha);
    }

    public function test_bad_password_stale_sha_and_expired_approval_are_rejected(): void
    {
        $admin = $this->admin();
        $this->github();
        $row = $this->row(['status' => 'pending', 'expires_at' => now()->subMinute()]);
        $this->actingAs($admin, 'admin')->post("/admin/deployment-approval/{$row->request_id}/approve", [
            'password' => 'wrong',
        ])->assertSessionHasErrors('password');
        try {
            app(OwnerDeploymentApprovalService::class)->approve($row, $admin->id);
            $this->fail('Expired approvals must not be approved.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('This approval request has expired.', $e->getMessage());
        }
        $this->assertSame('pending', $row->fresh()->status);

        $valid = $this->row(['status' => 'pending']);
        $this->assertNotSame(self::SHA, str_repeat('c', 40));
        $this->assertSame('pending', $valid->status);
    }

    public function test_duplicate_creation_and_approval_are_idempotent(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github();
        $admin = $this->admin();
        $first = $service->create(['pull_request_number' => 17, 'head_sha' => self::SHA], $admin->id);
        $second = $service->create(['pull_request_number' => 17, 'head_sha' => self::SHA], $admin->id);
        $this->assertSame($first->request_id, $second->request_id);
        $service->approve($first, $admin->id);
        $this->assertSame($first->request_id, $service->approve($first, $admin->id)->request_id);
    }

    public function test_expired_active_request_does_not_block_fresh_approval(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github();
        $admin = $this->admin();
        $expired = $this->row(['status' => 'claimed', 'expires_at' => now()->subMinute()]);
        $fresh = $service->create([
            'pull_request_number' => 17,
            'head_sha' => self::SHA,
        ], $admin->id);

        $this->assertNotSame($expired->request_id, $fresh->request_id);
        $this->assertSame('pending', $fresh->status);
    }

    private function mockWorkflowIdentities(): void
    {
        $this->mock(GitHubActionsOidcVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->andReturnUsing(function ($request, $workflow) {
                $owner = $request->is('*/approval-claims');
                $this->assertSame($owner ? 'owner-merge-and-deploy.yml' : 'approval-dispatch.yml', $workflow);

                return ['run_id' => $owner ? 701 : 38, 'run_attempt' => 1, 'workflow_sha' => self::OWNER_SHA];
            });
        });
    }

    public function test_legacy_queue_requests_cannot_consume_or_rotate_a_generation_during_cutover(): void
    {
        $this->mockWorkflowIdentities();
        Http::fake();
        $row = $this->row(['expires_at' => now()->addMinutes(30)]);
        $repo = ['repository' => $row->repository];
        $legacy = '/api/deployment-approval/v1/';
        $queue = '/api/deployment-approval/v2/';
        $this->postJson($legacy.'dispatch-claims', $repo)->assertNotFound();
        $this->assertSame('approved', $row->fresh()->status);
        $binding = $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $deadline = $row->fresh()->dispatch_lease_expires_at;
        $this->postJson($legacy.'dispatch-queued', $binding)->assertNotFound();
        $this->postJson($legacy.'approval-claims', $binding)->assertNotFound();
        unset($binding['dispatch_lease_id']);
        $this->postJson($legacy.'approval-claims', $binding)->assertNotFound();
        $this->postJson($queue.'approval-claims', $binding)->assertUnprocessable()->assertJsonValidationErrors('dispatch_lease_id');
        $this->assertTrue($row->fresh()->dispatch_lease_expires_at->equalTo($deadline));
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        Http::assertNothingSent();
    }

    public function test_interrupted_merge_recovers_only_with_fresh_history_approval_and_matching_protocol(): void
    {
        $this->freezeSecond();
        $this->github(true, self::MERGE);
        $admin = $this->admin();
        $old = $this->row([
            'status' => 'failed', 'merge_sha' => self::MERGE, 'expires_at' => now()->subMinute(),
            'provenance_receipt_hash' => hash('sha256', str_repeat('z', 64)),
        ]);
        $this->actingAs($admin, 'admin')->post('/admin/deployment-approval', [
            'pull_request_number' => 17, 'merge_sha' => self::MERGE, 'password' => 'correct-password',
        ])->assertRedirect()->assertSessionHas('success');
        $fresh = OwnerDeploymentApprovalRequest::where('status', 'approved')->sole();
        $this->assertNotSame($old->request_id, $fresh->request_id);
        $this->assertSame(self::MERGE, $fresh->merge_sha);
        $this->mock(GitHubActionsOidcVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->andReturnUsing(function ($request, $workflow) {
                $run = match ($workflow) {
                    'approval-dispatch.yml' => 38,
                    'owner-merge-and-deploy.yml' => 701,
                    'deploy-production.yml' => 999,
                };

                return ['run_id' => $run, 'run_attempt' => 1, 'workflow_sha' => self::MERGE];
            });
        });

        $repo = ['repository' => $fresh->repository];
        $queue = '/api/deployment-approval/v2/';
        $callback = '/api/deployment-approval/v1/';
        $input = $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $this->assertSame($fresh->request_id, $input['approval_request_id']);
        $this->postJson($queue.'dispatch-queued', $input)->assertOk();
        $this->travel(142)->seconds();
        $receipt = $this->postJson($queue.'approval-claims', $input)->assertOk()->json('provenance_receipt');
        $this->postJson($queue.'approval-claims', $input)->assertConflict();
        $record = $repo + [
            'approval_request_id' => $fresh->request_id, 'provenance_receipt' => $receipt, 'merge_sha' => self::MERGE,
        ];
        $this->postJson($callback.'merge-complete', ['provenance_receipt' => str_repeat('z', 64)] + $record)->assertConflict();
        $this->postJson($callback.'merge-complete', $record)->assertOk();
        $this->postJson($callback.'deploy-run', $record + [
            'deployment_run_id' => 999, 'deployment_run_attempt' => 1, 'handoff_nonce' => self::NONCE,
        ])->assertOk();
        $run = ['approval_request_id' => $fresh->request_id, 'handoff_nonce' => self::NONCE, 'run_id' => 999, 'run_attempt' => 1];
        $verify = $repo + $run + ['target_sha' => self::MERGE];
        $this->postJson($callback.'provenance/verify', ['run_attempt' => 2] + $verify)->assertConflict();
        $this->postJson($callback.'provenance/verify', $verify)->assertOk();
        $this->postJson($callback.'status', $run + ['outcome' => 'success', 'deployed_sha' => self::MERGE])->assertOk();
        $this->assertSame('succeeded', $fresh->fresh()->status);
        $this->assertTrue($fresh->fresh()->expires_at->equalTo($fresh->expires_at));
        $this->assertSame('failed', $old->fresh()->status);
        $this->assertTrue($old->fresh()->expires_at->equalTo($old->expires_at));
    }

    private function delayedRelayPickup(): array
    {
        $this->freezeSecond();
        $this->mockWorkflowIdentities();
        $this->github();
        $start = now()->copy();
        $row = $this->row(['status' => 'pending']);
        $row = app(OwnerDeploymentApprovalService::class)->approve($row, $row->requested_admin_id);
        $this->assertTrue($row->approved_at->equalTo($start));
        $this->assertTrue($row->expires_at->equalTo($start->copy()->addMinutes(30)));
        $this->travelTo($start->copy()->addSeconds(20 * 60 + 17));
        $repo = ['repository' => $row->repository];
        $path = '/api/deployment-approval/v2/';
        $binding = $this->postJson($path.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $this->postJson($path.'dispatch-queued', $binding)->assertOk();
        $this->travelTo($start->copy()->addSeconds(24 * 60 + 58));
        $this->postJson($path.'dispatch-queued', $binding)->assertOk();
        $this->postJson($path.'dispatch-claims', $repo)->assertJsonPath('claims', []);
        $this->assertSame($binding['dispatch_lease_id'], $row->fresh()->dispatch_lease_id);
        $this->assertTrue($row->fresh()->dispatch_lease_expires_at->equalTo($start->copy()->addMinutes(25)));
        $this->assertTrue($row->fresh()->expires_at->equalTo($row->expires_at));

        return [$start, $row, $binding, $path];
    }

    public function test_owner_to_relay_20m17s_then_worker_14m06s_cannot_use_expired_approval(): void
    {
        [$start, $row, $binding, $path] = $this->delayedRelayPickup();
        $this->travelTo($start->copy()->addSeconds(34 * 60 + 23));
        $this->postJson($path.'approval-claims', $binding)->assertConflict()->assertExactJson(['code' => 'approval_expired']);
        $this->postJson($path.'dispatch-queued', $binding)->assertConflict();
        $this->postJson($path.'dispatch-claims', ['repository' => $row->repository])->assertJsonPath('claims', []);
        $this->assertTrue($row->fresh()->expires_at->equalTo($row->expires_at));
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        $this->assertNull($row->fresh()->claimed_at);
        $this->assertNull($row->fresh()->merge_sha);
    }

    public function test_delayed_pickup_still_allows_exactly_one_claim_at_24m59s(): void
    {
        [$start, $row, $binding, $path] = $this->delayedRelayPickup();
        $this->travelTo($start->copy()->addSeconds(24 * 60 + 59));
        $this->postJson($path.'approval-claims', $binding)->assertOk();
        $this->postJson($path.'approval-claims', $binding)->assertConflict()->assertExactJson(['code' => 'not_dispatching']);
        $this->assertTrue($row->fresh()->expires_at->equalTo($row->expires_at));
    }

    public function test_old_worker_without_generation_is_refused_and_unacknowledged_queue_drains(): void
    {
        $this->freezeSecond();
        $this->mockWorkflowIdentities();
        Http::fake();
        $row = $this->row(['expires_at' => now()->addMinutes(30)]);
        $repo = ['repository' => $row->repository];
        $path = '/api/deployment-approval/v2/';
        $legacy = $this->postJson($path.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        unset($legacy['dispatch_lease_id']);
        $this->postJson($path.'approval-claims', $legacy)->assertUnprocessable()->assertJsonValidationErrors('dispatch_lease_id');
        $this->postJson($path.'dispatch-queued', $legacy)->assertUnprocessable()->assertJsonValidationErrors('dispatch_lease_id');
        $this->assertTrue($row->fresh()->dispatch_lease_expires_at->equalTo(now()->addMinutes(2)));
        $this->travel(30)->minutes();
        $this->postJson($path.'dispatch-claims', $repo)->assertJsonPath('claims', []);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        Http::assertNothingSent();
    }

    public function test_queued_workflow_claim_after_fourteen_minutes_keeps_fixed_owner_cutoff_and_single_receipt(): void
    {
        $this->freezeSecond();
        $this->mockWorkflowIdentities();
        $this->github();
        $row = $this->row(['expires_at' => now()->addMinutes(30)]);
        $repo = ['repository' => $row->repository];
        $path = '/api/deployment-approval/v2/';
        $binding = $this->postJson($path.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $this->assertTrue($row->fresh()->dispatch_lease_expires_at->equalTo(now()->addMinutes(2)));
        $this->postJson($path.'dispatch-queued', $binding)->assertExactJson(['ok' => true]);
        $deadline = $row->expires_at->copy()->subMinutes(5);
        $this->travel(14)->minutes();
        $this->travel(6)->seconds();
        $this->postJson($path.'dispatch-queued', $binding)->assertOk();
        $this->assertTrue($row->fresh()->dispatch_lease_expires_at->equalTo($deadline));
        $this->assertTrue($row->fresh()->expires_at->equalTo($row->expires_at));
        $this->postJson($path.'dispatch-claims', $repo)->assertJsonPath('claims', []);
        $this->postJson($path.'approval-claims', ['pull_number' => 18] + $binding)
            ->assertConflict()->assertExactJson(['code' => 'binding_mismatch']);
        $receipt = $this->postJson($path.'approval-claims', $binding)->assertOk()->json('provenance_receipt');
        $this->assertSame(hash('sha256', $receipt), $row->fresh()->provenance_receipt_hash);
        $this->postJson($path.'approval-claims', $binding)->assertConflict()->assertExactJson(['code' => 'not_dispatching']);
        $this->postJson($path.'dispatch-queued', $binding)->assertConflict();
        $this->assertSame(hash('sha256', $receipt), $row->fresh()->provenance_receipt_hash);
    }

    public function test_unacknowledged_dispatch_expires_and_old_worker_cannot_borrow_the_next_lease(): void
    {
        $this->freezeSecond();
        $this->mockWorkflowIdentities();
        Http::fake();
        $row = $this->row(['expires_at' => now()->addMinutes(30)]);
        $repo = ['repository' => $row->repository];
        $path = '/api/deployment-approval/v2/';
        $old = $this->postJson($path.'dispatch-claims', $repo)->json('claims.0') + $repo;
        $this->travel(2)->minutes();
        $this->postJson($path.'dispatch-queued', $old)->assertConflict();
        $this->postJson($path.'approval-claims', $old)->assertConflict()->assertExactJson(['code' => 'dispatch_expired']);
        $next = $this->postJson($path.'dispatch-claims', $repo)->json('claims.0') + $repo;
        $this->assertNotSame($old['dispatch_lease_id'], $next['dispatch_lease_id']);
        $this->postJson($path.'dispatch-queued', $old)->assertConflict();
        $this->postJson($path.'approval-claims', $old)->assertConflict()->assertExactJson(['code' => 'stale_dispatch']);
        $this->postJson($path.'dispatch-queued', $next)->assertOk();
        $this->travel(23)->minutes();
        $this->postJson($path.'approval-claims', $next)->assertConflict()->assertExactJson(['code' => 'handoff_window_closed']);
        $this->postJson($path.'dispatch-queued', $next)->assertConflict();
        $this->travel(5)->minutes();
        $this->postJson($path.'approval-claims', $next)->assertConflict()->assertExactJson(['code' => 'approval_expired']);
        $this->postJson($path.'dispatch-queued', $next)->assertConflict();
        $this->assertTrue($row->fresh()->expires_at->equalTo($row->expires_at));
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        Http::assertNothingSent();
    }

    public function test_rotation_during_github_validation_refuses_receipt_under_row_lock(): void
    {
        $this->mockWorkflowIdentities();
        $row = $this->row();
        $binding = app(OwnerDeploymentApprovalService::class)->leaseApprovedRequests()[0] + ['repository' => $row->repository];
        $other = (string) \Illuminate\Support\Str::uuid();
        Http::fake(function ($request) use ($row, $other) {
            if (str_contains($request->url(), '/check-runs')) {
                $row->update(['dispatch_lease_id' => $other]);

                return Http::response(['total_count' => 1, 'check_runs' => [
                    ['head_sha' => self::SHA, 'name' => 'validate', 'status' => 'completed', 'conclusion' => 'success'],
                ]]);
            }

            return Http::response([
                'number' => 17, 'title' => 'Synthetic', 'state' => 'open', 'draft' => false,
                'head' => ['ref' => 'codex/test', 'sha' => self::SHA, 'repo' => ['full_name' => $row->repository]],
                'base' => ['ref' => 'main', 'repo' => ['full_name' => $row->repository]],
            ]);
        });
        $this->postJson('/api/deployment-approval/v2/approval-claims', $binding)
            ->assertConflict()->assertExactJson(['code' => 'stale_dispatch']);
        $this->assertSame($other, $row->fresh()->dispatch_lease_id);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
    }

    public function test_queue_ack_requires_relay_identity(): void
    {
        $this->mock(GitHubActionsOidcVerifier::class, fn ($m) => $m->shouldReceive('verify')
            ->with(\Mockery::any(), 'approval-dispatch.yml')->once()
            ->andThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class, 403));
        $this->postJson('/api/deployment-approval/v2/dispatch-queued', [])->assertForbidden();
    }

    public function test_dispatch_lease_is_idempotent_until_expiry_and_retries_after_expiry(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row();
        $first = $service->leaseApprovedRequests();
        $second = $service->leaseApprovedRequests();
        $this->assertCount(1, $first);
        $this->assertCount(0, $second);
        $row->refresh()->update(['dispatch_lease_expires_at' => now()->subSecond()]);
        $retry = $service->leaseApprovedRequests();
        $this->assertCount(1, $retry);
        $this->assertNotSame($first[0]['approval_request_id'], ''); // returned binding remains stable
        $this->assertSame($first[0]['approval_request_id'], $retry[0]['approval_request_id']);
        $this->assertSame(17, $retry[0]['pull_number']);
        $this->assertSame(self::SHA, $retry[0]['expected_head_sha']);
    }

    public function test_expiring_approval_is_not_leased_or_claimed_before_merge(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row(['expires_at' => now()->addMinutes(4)]);

        $this->assertSame([], $service->leaseApprovedRequests());
        $row->refresh()->update([
            'status' => 'v2_dispatching', 'dispatch_protocol' => 'v2',
            'dispatch_lease_id' => (string) \Illuminate\Support\Str::uuid(),
            'dispatch_lease_expires_at' => now()->addMinute(),
        ]);
        $this->github();

        try {
            $service->claimForMerge([
                'dispatch_lease_id' => $row->fresh()->dispatch_lease_id,
                'approval_request_id' => $row->request_id,
                'repository' => $row->repository,
                'pull_number' => 17,
                'expected_head_sha' => self::SHA,
            ], ['workflow_sha' => self::OWNER_SHA, 'run_id' => 701, 'run_attempt' => 1]);
            $this->fail('A nearly expired approval must not permit a GitHub merge.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame('v2_dispatching', $row->fresh()->status);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        Http::assertNothingSent();
    }

    public function test_approval_with_handoff_time_remains_claimable(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row(['expires_at' => now()->addMinutes(6)]);
        $this->github();

        $this->assertCount(1, $service->leaseApprovedRequests());
        $claim = $service->claimForMerge([
            'dispatch_lease_id' => $row->fresh()->dispatch_lease_id,
            'approval_request_id' => $row->request_id,
            'repository' => $row->repository,
            'pull_number' => 17,
            'expected_head_sha' => self::SHA,
        ], ['workflow_sha' => self::OWNER_SHA, 'run_id' => 701, 'run_attempt' => 1]);

        $this->assertSame(64, strlen($claim['provenance_receipt']));
        $this->assertSame('claimed', $row->fresh()->status);
    }

    public function test_empty_dispatch_claims_are_success_and_record_poller_heartbeat(): void
    {
        OwnerApprovalPollerHeartbeat::forget();
        $this->mock(GitHubActionsOidcVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn([
                'run_id' => 38,
                'run_attempt' => 1,
                'workflow_sha' => self::SHA,
            ]);
        });

        $response = $this->postJson('/api/deployment-approval/v2/dispatch-claims', [
            'repository' => config('deployment_approval.repository'),
        ])->assertOk()->assertJson([
            'claims' => [],
            'run_id' => 38,
            'run_attempt' => 1,
        ]);
        $this->assertNotEmpty($response->json('polled_at'));

        $this->assertNotNull(OwnerApprovalPollerHeartbeat::lastSuccessAt());
        $this->assertSame(38, OwnerApprovalPollerHeartbeat::snapshot()['run_id']);
    }

    public function test_failed_oidc_does_not_record_a_poller_heartbeat(): void
    {
        OwnerApprovalPollerHeartbeat::forget();
        $this->mock(GitHubActionsOidcVerifier::class, fn ($m) => $m->shouldReceive('verify')->once()->andThrow(
            \Symfony\Component\HttpKernel\Exception\HttpException::class,
            403
        ));

        $this->postJson('/api/deployment-approval/v2/dispatch-claims', [
            'repository' => config('deployment_approval.repository'),
        ])->assertForbidden();

        $this->assertNull(OwnerApprovalPollerHeartbeat::lastSuccessAt());
    }

    public function test_concurrent_pollers_do_not_double_dispatch_the_same_approval(): void
    {
        $this->row();
        $this->mock(GitHubActionsOidcVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->twice()->andReturn([
                'run_id' => 39,
                'run_attempt' => 1,
                'workflow_sha' => self::SHA,
            ]);
        });

        $first = $this->postJson('/api/deployment-approval/v2/dispatch-claims', [
            'repository' => config('deployment_approval.repository'),
        ])->assertOk()->json('claims');
        $second = $this->postJson('/api/deployment-approval/v2/dispatch-claims', [
            'repository' => config('deployment_approval.repository'),
        ])->assertOk()->json('claims');

        $this->assertCount(1, $first);
        $this->assertCount(0, $second);
        $this->assertSame(self::SHA, $first[0]['expected_head_sha']);
    }

    public function test_stale_leased_request_is_reclaimed_without_a_second_admin_approval(): void
    {
        $row = $this->row([
            'status' => 'v2_dispatching',
            'dispatch_lease_expires_at' => now()->subMinute(),
        ]);
        $retry = app(OwnerDeploymentApprovalService::class)->leaseApprovedRequests();

        $this->assertCount(1, $retry);
        $this->assertSame($row->request_id, $retry[0]['approval_request_id']);
        $this->assertSame('v2_dispatching', $row->fresh()->status);
        $this->assertTrue($row->fresh()->dispatch_lease_expires_at->isFuture());
    }

    public function test_delayed_schedule_status_warns_only_when_heartbeat_is_stale_and_approval_is_waiting(): void
    {
        OwnerApprovalPollerHeartbeat::forget();
        $waiting = $this->row(['status' => 'approved']);

        $missing = OwnerApprovalPickupStatus::summarize([$waiting], ['recorded_at' => null, 'run_id' => 0]);
        $this->assertTrue($missing['delayed_schedule']);
        $this->assertTrue($missing['recovery_needed']);
        $this->assertStringContainsString('Do not approve again', $missing['guidance']);

        $recent = OwnerApprovalPickupStatus::summarize([$waiting], [
            'recorded_at' => now()->subMinutes(3),
            'run_id' => 38,
        ]);
        $this->assertFalse($recent['delayed_schedule']);
        $this->assertFalse($recent['recovery_needed']);
        $this->assertSame(1, $recent['waiting_count']);

        $stale = OwnerApprovalPickupStatus::summarize([$waiting], [
            'recorded_at' => now()->subMinutes(45),
            'run_id' => 38,
        ]);
        $this->assertTrue($stale['recovery_needed']);
        $this->assertSame(
            'https://github.com/'.config('deployment_approval.repository').'/actions/runs/38',
            $stale['poller_run_url']
        );

        $idle = OwnerApprovalPickupStatus::summarize([], [
            'recorded_at' => now()->subMinutes(45),
            'run_id' => 38,
        ]);
        $this->assertTrue($idle['delayed_schedule']);
        $this->assertFalse($idle['recovery_needed']);
    }

    public function test_wrong_oidc_workflow_is_denied_at_each_machine_boundary(): void
    {
        $row = $this->row(['status' => 'v2_dispatching', 'dispatch_lease_expires_at' => now()->addMinute()]);
        $this->mock(GitHubActionsOidcVerifier::class, fn ($m) => $m->shouldReceive('verify')->once()->andThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class, 403));
        $this->postJson('/api/deployment-approval/v2/approval-claims', [
            'dispatch_lease_id' => $row->fresh()->dispatch_lease_id,
            'approval_request_id' => $row->request_id, 'repository' => config('deployment_approval.repository'),
            'pull_number' => 17, 'expected_head_sha' => self::SHA,
        ])->assertForbidden();
    }

    public function test_upstream_github_failure_is_a_safe_503_without_claiming_or_mutating_approval(): void
    {
        $row = $this->row(['status' => 'v2_dispatching', 'dispatch_lease_expires_at' => now()->addMinute()]);
        $this->mock(GitHubActionsOidcVerifier::class, fn ($m) => $m->shouldReceive('verify')->once()->andReturn([
            'workflow_sha' => self::OWNER_SHA, 'run_id' => 701, 'run_attempt' => 1,
        ]));
        Http::fake(['*' => Http::response(['message' => 'secret-upstream-body'], 403, ['Retry-After' => '120'])]);
        $response = $this->postJson('/api/deployment-approval/v2/approval-claims', [
            'dispatch_lease_id' => $row->fresh()->dispatch_lease_id,
            'approval_request_id' => $row->request_id, 'repository' => $row->repository,
            'pull_number' => 17, 'expected_head_sha' => self::SHA,
        ])->assertStatus(503)->assertHeader('Retry-After', '120')->assertJson([
            'code' => 'github_validation_unavailable', 'stage' => 'pull_request', 'upstream_status' => 403,
        ]);
        $this->assertStringNotContainsString('secret-upstream-body', $response->getContent());
        $this->assertSame('v2_dispatching', $row->fresh()->status);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        $this->assertNull($row->fresh()->claimed_at);
        $this->assertNull($row->fresh()->merge_sha);
        Http::assertSentCount(1);
    }

    public function test_stale_head_is_an_ineligible_409_without_claiming_approval(): void
    {
        $row = $this->row(['status' => 'v2_dispatching', 'dispatch_lease_expires_at' => now()->addMinute()]);
        $this->github(false);
        $this->mock(GitHubActionsOidcVerifier::class, fn ($m) => $m->shouldReceive('verify')->once()->andReturn([
            'workflow_sha' => self::OWNER_SHA, 'run_id' => 701, 'run_attempt' => 1,
        ]));
        $this->postJson('/api/deployment-approval/v2/approval-claims', [
            'dispatch_lease_id' => $row->fresh()->dispatch_lease_id,
            'approval_request_id' => $row->request_id, 'repository' => $row->repository,
            'pull_number' => 17, 'expected_head_sha' => self::SHA,
        ])->assertStatus(409)->assertJson(['code' => 'deployment_ineligible']);
        $this->assertSame('v2_dispatching', $row->fresh()->status);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
    }

    public function test_claim_binds_request_and_stores_only_hash_returning_raw_receipt_once(): void
    {
        $this->github();
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row(['status' => 'v2_dispatching', 'dispatch_lease_expires_at' => now()->addMinute()]);
        $claim = $service->claimForMerge([
            'dispatch_lease_id' => $row->fresh()->dispatch_lease_id,
            'approval_request_id' => $row->request_id, 'repository' => $row->repository,
            'pull_number' => 17, 'expected_head_sha' => strtoupper(self::SHA),
        ]);
        $this->assertSame(64, strlen($claim['provenance_receipt']));
        $stored = $row->fresh();
        $this->assertNotSame($claim['provenance_receipt'], $stored->provenance_receipt_hash);
        $this->assertSame(hash('sha256', $claim['provenance_receipt']), $stored->provenance_receipt_hash);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->claimForMerge(['dispatch_lease_id' => $row->fresh()->dispatch_lease_id, 'approval_request_id' => $row->request_id, 'repository' => $row->repository, 'pull_number' => 17, 'expected_head_sha' => self::SHA]);
    }

    public function test_duplicate_claim_wrong_binding_merge_binding_and_provenance_replay_are_rejected(): void
    {
        $this->github();
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row(['status' => 'v2_dispatching', 'dispatch_lease_expires_at' => now()->addMinute()]);
        $claim = $service->claimForMerge(['dispatch_lease_id' => $row->fresh()->dispatch_lease_id, 'approval_request_id' => $row->request_id, 'repository' => $row->repository, 'pull_number' => 17, 'expected_head_sha' => self::SHA]);
        try {
            $service->claimForMerge(['dispatch_lease_id' => $row->fresh()->dispatch_lease_id, 'approval_request_id' => $row->request_id, 'repository' => $row->repository, 'pull_number' => 99, 'expected_head_sha' => self::SHA]);
            $this->fail();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        try {
            $service->claimForMerge(['dispatch_lease_id' => $row->fresh()->dispatch_lease_id, 'approval_request_id' => $row->request_id, 'repository' => $row->repository, 'pull_number' => 17, 'expected_head_sha' => self::SHA]);
            $this->fail('A claimed request must not be claimed twice.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $service->recordMerge($row->request_id, $claim['provenance_receipt'], self::MERGE);
        $service->recordMerge($row->request_id, $claim['provenance_receipt'], self::MERGE);
    }

    public function test_status_requires_merge_sha_and_failure_callbacks_are_idempotent(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row(['status' => 'merged', 'merge_sha' => self::MERGE, 'provenance_receipt_hash' => hash('sha256', 'receipt'), 'deployment_workflow_sha' => self::MERGE]);
        $claims = ['run_id' => 700, 'run_attempt' => 1, 'workflow_sha' => self::MERGE];
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->recordDeploymentResult($row->request_id, ['run_id' => 700, 'run_attempt' => 1, 'outcome' => 'success', 'deployed_sha' => self::SHA], $claims);
    }

    public function test_register_verify_and_callbacks_bind_deploy_run_and_are_idempotent(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row(['status' => 'merged', 'merge_sha' => self::MERGE, 'provenance_receipt_hash' => hash('sha256', 'receipt'), 'owner_workflow_sha' => self::OWNER_SHA, 'owner_workflow_run_id' => 700, 'owner_workflow_run_attempt' => 1]);
        $claims = ['run_id' => 700, 'run_attempt' => 1, 'workflow_sha' => self::OWNER_SHA];
        $input = ['approval_request_id' => $row->request_id, 'repository' => $row->repository, 'provenance_receipt' => 'receipt', 'merge_sha' => self::MERGE, 'deployment_run_id' => 999, 'deployment_run_attempt' => 1, 'handoff_nonce' => self::NONCE];
        try {
            $service->registerDeployRun($input, array_merge($claims, ['workflow_sha' => str_repeat('d', 40)]));
            $this->fail('A mismatched owner workflow must be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $service->registerDeployRun($input, $claims);
        $this->assertSame(999, $row->fresh()->deployment_run_id);
        $service->registerDeployRun($input, $claims);
        try {
            $service->registerDeployRun(array_merge($input, ['deployment_run_id' => 998]), $claims);
            $this->fail('A different deployment run must not reuse the receipt.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        try {
            $service->verifyRegistered(['approval_request_id' => $row->request_id, 'repository' => $row->repository, 'target_sha' => self::MERGE, 'run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => str_repeat('e', 32)], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);
            $this->fail('A different handoff nonce must be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        try {
            $service->verifyRegistered(['approval_request_id' => $row->request_id, 'repository' => $row->repository, 'target_sha' => self::MERGE, 'run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => str_repeat('d', 40)]);
            $this->fail('A deployment workflow SHA not matching the target must be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $service->verifyRegistered(['approval_request_id' => $row->request_id, 'repository' => $row->repository, 'target_sha' => self::MERGE, 'run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);
        $this->assertSame('deploying', $row->fresh()->status);
        $service->recordDeploymentResult($row->request_id, ['run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE, 'outcome' => 'success', 'deployed_sha' => self::MERGE, 'run_url' => 'https://github.com/run/999'], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);
        $service->recordDeploymentResult($row->request_id, ['run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE, 'outcome' => 'success', 'deployed_sha' => self::MERGE], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);
        $this->assertSame('succeeded', $row->fresh()->status);
        try {
            $service->recordDeploymentResult($row->request_id, ['run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE, 'outcome' => 'failure'], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);
            $this->fail('A success callback must not be overwritten by failure.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->recordDeploymentResult($row->request_id, ['run_id' => 998, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE, 'outcome' => 'success', 'deployed_sha' => self::MERGE], ['run_id' => 998, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);
    }

    public function test_exact_owner_failure_releases_claim_and_invalidates_old_receipt(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github();
        $originalExpiry = now()->addHour()->startOfSecond();
        $row = $this->row([
            'status' => 'claimed', 'dispatch_protocol' => 'v2',
            'expires_at' => $originalExpiry,
            'provenance_receipt_hash' => hash('sha256', 'old-receipt'),
            'owner_workflow_sha' => self::OWNER_SHA,
            'owner_workflow_run_id' => 700,
            'owner_workflow_run_attempt' => 1,
        ]);
        $claims = ['workflow_sha' => self::OWNER_SHA, 'run_id' => 700, 'run_attempt' => 1];

        try {
            $service->recordOwnerWorkflowFailure($row->request_id, [
                'outcome' => 'failure',
            ], array_merge($claims, ['run_attempt' => 2]));
            $this->fail('A different owner workflow attempt must not release the claim.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $released = $service->recordOwnerWorkflowFailure($row->request_id, [
            'outcome' => 'failure',
            'failure_summary' => 'Dispatch did not complete.',
        ], $claims);

        $this->assertSame('v2_retry', $released->status);
        $this->assertNull($released->provenance_receipt_hash);
        $this->assertNull($released->owner_workflow_run_id);
        $this->assertSame('Dispatch did not complete.', $released->failure_summary);
        $this->assertTrue($originalExpiry->equalTo($released->expires_at));
        $this->assertCount(1, $service->leaseApprovedRequests());
    }

    public function test_owner_failure_after_expiry_fails_closed_and_cannot_revive_approval(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $expiredAt = now()->subMinute()->startOfSecond();
        $row = $this->row([
            'status' => 'claimed',
            'expires_at' => $expiredAt,
            'provenance_receipt_hash' => hash('sha256', 'expired-receipt'),
            'owner_workflow_sha' => self::OWNER_SHA,
            'owner_workflow_run_id' => 700,
            'owner_workflow_run_attempt' => 1,
        ]);

        $result = $service->recordOwnerWorkflowFailure(
            $row->request_id,
            ['outcome' => 'failure'],
            ['workflow_sha' => self::OWNER_SHA, 'run_id' => 700, 'run_attempt' => 1]
        );

        $this->assertSame('failed', $result->status);
        $this->assertTrue($expiredAt->equalTo($result->expires_at));
        $this->assertNull($result->provenance_receipt_hash);
        $this->assertNull($result->owner_workflow_run_id);
        $this->assertStringContainsString('expired', $result->failure_summary);
        $this->assertCount(0, $service->leaseApprovedRequests());
    }

    public function test_expired_old_workflow_cannot_supersede_fresh_pending_approval(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github();
        $admin = $this->admin();
        $expired = $this->row([
            'status' => 'claimed',
            'expires_at' => now()->subMinute(),
            'provenance_receipt_hash' => hash('sha256', 'expired-receipt'),
            'owner_workflow_sha' => self::OWNER_SHA,
            'owner_workflow_run_id' => 700,
            'owner_workflow_run_attempt' => 1,
        ]);
        $fresh = $service->create([
            'pull_request_number' => 17,
            'head_sha' => self::SHA,
        ], $admin->id);

        $service->recordOwnerWorkflowFailure(
            $expired->request_id,
            ['outcome' => 'failure'],
            ['workflow_sha' => self::OWNER_SHA, 'run_id' => 700, 'run_attempt' => 1]
        );

        $this->assertSame('failed', $expired->fresh()->status);
        $this->assertSame('pending', $fresh->fresh()->status);
        $this->assertCount(0, $service->leaseApprovedRequests());
    }

    public function test_repeated_owner_failure_recovery_never_extends_original_approval_ttl(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github();
        $originalExpiry = now()->addHour()->startOfSecond();
        $row = $this->row([
            'status' => 'claimed', 'dispatch_protocol' => 'v2',
            'expires_at' => $originalExpiry,
            'provenance_receipt_hash' => hash('sha256', 'first-receipt'),
            'owner_workflow_sha' => self::OWNER_SHA,
            'owner_workflow_run_id' => 700,
            'owner_workflow_run_attempt' => 1,
        ]);

        $service->recordOwnerWorkflowFailure(
            $row->request_id,
            ['outcome' => 'failure'],
            ['workflow_sha' => self::OWNER_SHA, 'run_id' => 700, 'run_attempt' => 1]
        );
        $this->assertTrue($originalExpiry->equalTo($row->fresh()->expires_at));

        $service->leaseApprovedRequests();
        $service->claimForMerge([
            'dispatch_lease_id' => $row->fresh()->dispatch_lease_id,
            'approval_request_id' => $row->request_id,
            'repository' => $row->repository,
            'pull_number' => 17,
            'expected_head_sha' => self::SHA,
        ], ['workflow_sha' => self::OWNER_SHA, 'run_id' => 701, 'run_attempt' => 1]);
        $service->recordOwnerWorkflowFailure(
            $row->request_id,
            ['outcome' => 'failure'],
            ['workflow_sha' => self::OWNER_SHA, 'run_id' => 701, 'run_attempt' => 1]
        );

        $this->assertSame('v2_retry', $row->fresh()->status);
        $this->assertTrue($originalExpiry->equalTo($row->fresh()->expires_at));
    }

    public function test_legacy_merged_owner_failure_requires_new_authority(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github(true, self::MERGE);
        $row = $this->row([
            'status' => 'merged',
            'merge_sha' => self::MERGE,
            'provenance_receipt_hash' => hash('sha256', 'old-receipt'),
            'owner_workflow_sha' => self::OWNER_SHA,
            'owner_workflow_run_id' => 700,
            'owner_workflow_run_attempt' => 1,
        ]);
        $this->assertSame(self::MERGE, $row->fresh()->merge_sha);
        $service->recordOwnerWorkflowFailure($row->request_id, ['outcome' => 'failure'], [
            'workflow_sha' => self::OWNER_SHA,
            'run_id' => 700,
            'run_attempt' => 1,
        ]);
        $this->assertSame(self::MERGE, $row->fresh()->merge_sha);
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        $this->assertSame([], $service->leaseApprovedRequests(self::MERGE));
    }

    public function test_open_v2_failure_after_github_merge_requires_new_history_decision(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github(true, self::MERGE);
        $row = $this->row([
            'status' => 'claimed', 'dispatch_protocol' => 'v2',
            'merge_sha' => null,
            'provenance_receipt_hash' => hash('sha256', 'old-receipt'),
            'owner_workflow_sha' => self::OWNER_SHA,
            'owner_workflow_run_id' => 700,
            'owner_workflow_run_attempt' => 1,
        ]);

        $released = $service->recordOwnerWorkflowFailure($row->request_id, [
            'outcome' => 'failure',
        ], ['workflow_sha' => self::OWNER_SHA, 'run_id' => 700, 'run_attempt' => 1]);

        $this->assertSame('failed', $released->status);
        $this->assertSame(self::MERGE, $released->merge_sha);
        $this->assertNull($released->provenance_receipt_hash);
        $this->assertSame([], $service->leaseApprovedRequests(self::MERGE));
    }

    public function test_registered_run_can_record_failure_before_provenance_gate_succeeds(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row([
            'status' => 'deploy_registered',
            'merge_sha' => self::MERGE,
            'deployment_run_id' => 999,
            'deployment_run_attempt' => 1,
            'handoff_nonce_hash' => hash('sha256', self::NONCE),
            'deployment_workflow_sha' => null,
        ]);

        try {
            $service->recordDeploymentResult($row->request_id, [
                'run_id' => 999,
                'run_attempt' => 1,
                'handoff_nonce' => self::NONCE,
                'outcome' => 'failure',
            ], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => str_repeat('d', 40)]);
            $this->fail('An unrelated workflow SHA must not report a pre-provenance failure.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $result = $service->recordDeploymentResult($row->request_id, [
            'run_id' => 999,
            'run_attempt' => 1,
            'handoff_nonce' => self::NONCE,
            'outcome' => 'failure',
            'failure_summary' => 'Provenance gate failed.',
        ], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);

        $this->assertSame('failed', $result->status);
        $this->assertSame(self::MERGE, $result->deployment_workflow_sha);
    }

    public function test_failed_deployment_requires_fresh_owner_approval_and_same_main_tip(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $this->github(true, self::MERGE);
        $admin = $this->admin();
        $failed = $this->row([
            'status' => 'failed',
            'merge_sha' => self::MERGE,
            'deploy_result' => 'failure',
            'deployment_run_id' => 999,
            'deployment_run_attempt' => 1,
        ]);

        $fresh = $service->create([
            'pull_request_number' => 17,
            'head_sha' => self::SHA,
        ], $admin->id);

        $this->assertNotSame($failed->request_id, $fresh->request_id);
        $this->assertSame('pending', $fresh->status);
        $this->assertSame(self::MERGE, $fresh->merge_sha);
        $this->assertNull($fresh->approved_at);
        $approved = $service->approve($fresh, $admin->id);
        $this->assertSame('approved', $approved->status);
        $this->assertNull($approved->owner_recovery_sha);
        $this->assertSame([], $service->leaseApprovedRequests(self::MERGE));
        $this->assertNull($approved->fresh()->provenance_receipt_hash);
    }

    public function test_index_renders_requester_approver_result_and_run_link(): void
    {
        Http::fake();
        $requester = $this->admin();
        $approver = $this->admin();
        $row = $this->row(['requested_admin_id' => $requester->id, 'approved_admin_id' => $approver->id, 'status' => 'succeeded', 'deploy_result' => 'success', 'workflow_run_url' => 'https://github.com/run/1']);
        $this->actingAs($requester, 'admin')->get('/admin/deployment-approval')
            ->assertOk()->assertSee($requester->name)->assertSee($approver->name)
            ->assertSee('Success')->assertSee('https://github.com/run/1')
            ->assertSee('Relay pickup')
            ->assertSee('Last poller heartbeat')
            ->assertSee('Scheduled OIDC relay active')
            ->assertSee('Approval Relay Dispatch remains the emergency wake-up.');
    }

    public function test_index_keeps_history_visible_when_github_eligibility_is_unavailable(): void
    {
        Http::fake(fn () => Http::response([], 503));
        $admin = $this->admin();
        $row = $this->row([
            'requested_admin_id' => $admin->id,
            'approved_admin_id' => $admin->id,
            'status' => 'succeeded',
            'deploy_result' => 'success',
        ]);

        $this->actingAs($admin, 'admin')->get('/admin/deployment-approval')
            ->assertOk()
            ->assertSee('GitHub eligibility unavailable.')
            ->assertSee('HTTP 503')
            ->assertSee($row->head_sha);
    }

    public function test_index_shows_delayed_pickup_recovery_without_asking_for_a_second_approval(): void
    {
        Http::fake();
        OwnerApprovalPollerHeartbeat::forget();
        $admin = $this->admin();
        $this->row([
            'requested_admin_id' => $admin->id,
            'approved_admin_id' => $admin->id,
            'status' => 'approved',
        ]);

        $this->actingAs($admin, 'admin')->get('/admin/deployment-approval')
            ->assertOk()
            ->assertSee('GitHub scheduled pickup is delayed')
            ->assertSee('Do not approve this PR again.')
            ->assertSee('Approval Relay Dispatch')
            ->assertDontSee('Approve this release again');
    }

    public function test_expired_approval_cannot_register_deploy_run(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row(['status' => 'merged', 'merge_sha' => self::MERGE, 'expires_at' => now()->subSecond(), 'provenance_receipt_hash' => hash('sha256', 'receipt')]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->registerDeployRun([
            'approval_request_id' => $row->request_id, 'repository' => $row->repository,
            'provenance_receipt' => 'receipt', 'merge_sha' => self::MERGE, 'deployment_run_id' => 999,
        ], ['run_id' => 700, 'run_attempt' => 1]);
    }

    public function test_slow_success_callback_after_approval_expiry_is_allowed_once_deploying(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row([
            'status' => 'deploying', 'expires_at' => now()->subMinute(),
            'deployment_run_id' => 999, 'deployment_run_attempt' => 1,
            'merge_sha' => self::MERGE, 'deployment_workflow_sha' => self::MERGE,
            'handoff_nonce_hash' => hash('sha256', self::NONCE),
        ]);
        $result = $service->recordDeploymentResult($row->request_id, [
            'run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE, 'outcome' => 'success', 'deployed_sha' => self::MERGE,
        ], ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE]);
        $this->assertSame('succeeded', $result->status);
    }

    public function test_machine_routes_bind_owner_and_deployment_claims_over_http(): void
    {
        $service = app(OwnerDeploymentApprovalService::class);
        $row = $this->row([
            'status' => 'merged', 'merge_sha' => self::MERGE,
            'provenance_receipt_hash' => hash('sha256', str_repeat('r', 64)),
            'owner_workflow_sha' => self::OWNER_SHA, 'owner_workflow_run_id' => 700,
            'owner_workflow_run_attempt' => 1,
        ]);
        $ownerClaims = ['run_id' => 700, 'run_attempt' => 1, 'workflow_sha' => self::OWNER_SHA];
        $deployClaims = ['run_id' => 999, 'run_attempt' => 1, 'workflow_sha' => self::MERGE];
        $this->mock(GitHubActionsOidcVerifier::class, function ($mock) use ($ownerClaims, $deployClaims) {
            $mock->shouldReceive('verify')->andReturnUsing(
                fn ($request, $workflow) => $workflow === 'owner-merge-and-deploy.yml' ? $ownerClaims : $deployClaims
            );
        });
        $base = [
            'approval_request_id' => $row->request_id, 'repository' => $row->repository,
            'provenance_receipt' => str_repeat('r', 64), 'merge_sha' => self::MERGE,
            'deployment_run_id' => 999, 'deployment_run_attempt' => 1, 'handoff_nonce' => self::NONCE,
        ];
        $this->postJson('/api/deployment-approval/v1/deploy-run', $base)->assertOk();
        $this->assertSame(999, $row->fresh()->deployment_run_id);
        $this->assertSame(hash('sha256', self::NONCE), $row->fresh()->handoff_nonce_hash);

        $missingAttempt = $base;
        unset($missingAttempt['deployment_run_attempt']);
        $fresh = $this->row([
            'status' => 'merged', 'merge_sha' => self::MERGE,
            'provenance_receipt_hash' => hash('sha256', str_repeat('s', 64)),
            'owner_workflow_sha' => self::OWNER_SHA, 'owner_workflow_run_id' => 700, 'owner_workflow_run_attempt' => 1,
        ]);
        $missingAttempt['approval_request_id'] = $fresh->request_id;
        $missingAttempt['provenance_receipt'] = str_repeat('s', 64);
        $this->postJson('/api/deployment-approval/v1/deploy-run', $missingAttempt)->assertStatus(422);

        $provenance = [
            'approval_request_id' => $row->request_id, 'repository' => $row->repository,
            'target_sha' => self::MERGE, 'run_id' => 999, 'run_attempt' => 1, 'handoff_nonce' => self::NONCE,
        ];
        $this->postJson('/api/deployment-approval/v1/provenance/verify', $provenance)->assertOk();
        $this->postJson('/api/deployment-approval/v1/provenance/verify', array_merge($provenance, ['handoff_nonce' => str_repeat('e', 32)]))->assertStatus(409);

        $status = [
            'approval_request_id' => $row->request_id, 'handoff_nonce' => self::NONCE,
            'run_id' => 999, 'run_attempt' => 1, 'outcome' => 'success', 'deployed_sha' => self::MERGE,
        ];
        $this->postJson('/api/deployment-approval/v1/status', $status)->assertOk();
        $this->assertSame('succeeded', $row->fresh()->status);
        $this->postJson('/api/deployment-approval/v1/status', array_merge($status, ['handoff_nonce' => str_repeat('e', 32)]))->assertStatus(409);
    }

    public function test_ordinary_safe_fix_can_auto_approve_through_the_relay(): void
    {
        $this->admin();
        $this->github();
        $row = app(OwnerDeploymentApprovalService::class)->approveOrdinarySafeFix([
            'pull_request_number' => 17,
            'head_sha' => self::SHA,
            'paths' => ['public/js/pos-print-attempt.js', 'pra-agent/src/printer-poll-policy.js'],
        ]);
        $this->assertSame('approved', $row->status);
        $this->assertSame(self::SHA, $row->head_sha);
    }

    public function test_high_risk_change_set_cannot_auto_approve(): void
    {
        $this->admin();
        $this->expectException(\InvalidArgumentException::class);
        app(OwnerDeploymentApprovalService::class)->approveOrdinarySafeFix([
            'pull_request_number' => 17,
            'head_sha' => self::SHA,
            'paths' => ['database/migrations/2026_01_01_drop.php', 'app/Services/PosTaxMath.php'],
        ]);
    }
    public function test_safe_auto_approval_of_a_failed_merge_is_not_owner_recovery_authority(): void
    {
        $this->freezeSecond();
        $this->github(true, self::MERGE);
        $admin = $this->admin();
        $this->row(['status' => 'failed', 'merge_sha' => self::MERGE, 'expires_at' => now()->subMinute()]);
        $token = str_repeat('x', 40);
        config(['live_ops.runner_token' => $token]);
        $id = $this->postJson('/api/live-ops/v1/safe-auto-deploy', [
            'pull_request_number' => 17, 'head_sha' => self::SHA,
            'paths' => ['public/js/pos-print-attempt.js', 'pra-agent/src/printer-poll-policy.js'],
            'owner_recovery_sha' => self::MERGE,
        ], ['X-Live-Ops-Token' => $token])->assertOk()->assertJsonPath('status', 'approved')->json('approval_request_id');
        $row = OwnerDeploymentApprovalRequest::findOrFail($id);
        $this->assertSame(self::MERGE, $row->merge_sha);
        $this->assertSame(AdminUser::where('role', 'super_admin')->min('id'), $row->approved_admin_id);
        $this->assertNotNull($row->approved_at);
        $this->assertNull($row->owner_recovery_sha);
        $this->machineIdentity(self::MERGE);
        $this->postJson('/api/deployment-approval/v2/dispatch-claims', ['repository' => $row->repository])
            ->assertOk()->assertJsonPath('claims', []);
        $this->assertNull($row->fresh()->dispatch_protocol);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
    }

    public function test_owner_recovery_is_rechecked_after_github_validation_under_the_claim_lock(): void
    {
        $this->freezeSecond();
        $target = null;
        $this->github(true, self::MERGE, onPull: function () use (&$target) {
            if ($target) {
                OwnerDeploymentApprovalRequest::whereKey($target)->update(['owner_recovery_sha' => null]);
            }
        });
        $this->actingAs($this->admin(), 'admin')->post('/admin/deployment-approval', [
            'pull_request_number' => 17, 'merge_sha' => self::MERGE, 'password' => 'correct-password',
        ])->assertRedirect()->assertSessionHas('success');
        $row = OwnerDeploymentApprovalRequest::where('status', 'approved')->sole();
        $this->assertSame(self::MERGE, $row->owner_recovery_sha);
        $this->machineIdentity(self::MERGE);
        $repo = ['repository' => $row->repository];
        $queue = '/api/deployment-approval/v2/';
        $input = $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $target = $row->request_id;
        $this->postJson($queue.'approval-claims', $input)->assertConflict()->assertJsonPath('code', 'binding_mismatch');
        $this->assertNull($row->fresh()->owner_recovery_sha);
        $this->postJson($queue.'dispatch-queued', $input)->assertConflict();
        $this->postJson($queue.'approval-claims', $input)->assertConflict();
        $this->travel(121)->seconds();
        $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->assertJsonPath('claims', []);
        $this->assertSame('v2_dispatching', $row->fresh()->status);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        $this->assertTrue($row->fresh()->expires_at->equalTo($row->expires_at));
    }

    public function test_legacy_handles_are_callback_only_and_cannot_rotate_into_v2(): void
    {
        $this->freezeSecond();
        $this->machineIdentity(self::OWNER_SHA);
        $this->github();
        $handle = (string) \Illuminate\Support\Str::uuid();
        $row = $this->row([
            'status' => 'dispatching', 'dispatch_protocol' => 'v1',
            'dispatch_lease_id' => $handle, 'dispatch_lease_expires_at' => now()->addMinutes(2),
        ]);
        $repo = ['repository' => $row->repository];
        $queue = '/api/deployment-approval/v2/';
        $path = '/api/deployment-approval/v1/';
        foreach ([$handle, $row->request_id] as $id) {
            $binding = $repo + ['approval_request_id' => $id, 'dispatch_lease_id' => $handle,
                'pull_number' => 17, 'expected_head_sha' => self::SHA];
            $this->postJson($queue.'dispatch-queued', $binding)->assertConflict();
            $this->postJson($queue.'approval-claims', $binding)->assertConflict();
        }
        $this->travel(121)->seconds();
        $this->postJson($queue.'dispatch-claims', $repo)->assertJsonPath('claims', []);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        $this->assertSame($handle, $row->fresh()->dispatch_lease_id);
        $this->assertSame('Reconciliation required', OwnerApprovalPickupStatus::forRequest($row, [])['label']);
        Http::assertNothingSent();

        // A second release already claimed on phase A completes with its opaque handle.
        $receipt = str_repeat('a', 64);
        $claimed = $this->row([
            'status' => 'claimed', 'dispatch_protocol' => 'v1',
            'dispatch_lease_id' => (string) \Illuminate\Support\Str::uuid(),
            'provenance_receipt_hash' => hash('sha256', $receipt),
            'owner_workflow_sha' => self::OWNER_SHA, 'owner_workflow_run_id' => 701,
            'owner_workflow_run_attempt' => 1,
        ]);
        $id = ['approval_request_id' => $claimed->dispatch_lease_id];
        $merge = $repo + $id + ['provenance_receipt' => $receipt, 'merge_sha' => self::MERGE];
        $this->postJson($path.'merge-complete', ['approval_request_id' => $claimed->request_id] + $merge)->assertConflict();
        $this->postJson($path.'merge-complete', $merge)->assertOk();
        $this->postJson($path.'deploy-run', $merge + [
            'deployment_run_id' => 999, 'deployment_run_attempt' => 1, 'handoff_nonce' => self::NONCE,
        ])->assertOk();
        $run = $id + ['handoff_nonce' => self::NONCE, 'run_id' => 999, 'run_attempt' => 1];
        $this->postJson($path.'provenance/verify', $run + $repo + ['target_sha' => self::MERGE])->assertOk();
        $result = $run + ['outcome' => 'success', 'deployed_sha' => self::MERGE];
        $this->postJson($path.'status', ['approval_request_id' => $claimed->request_id] + $result)->assertConflict();
        $this->postJson($path.'status', ['run_attempt' => 2] + $result)->assertConflict();
        $this->postJson($path.'status', $result)->assertOk();
        $this->postJson($path.'status', $result)->assertOk();
        $this->assertSame('succeeded', $claimed->fresh()->status);
        $this->assertSame(2, OwnerDeploymentApprovalRequest::count());
    }

    public function test_phase_a_owner_failure_resolves_only_the_original_handle_and_never_requeues(): void
    {
        $this->machineIdentity(self::OWNER_SHA);
        $row = $this->row([
            'status' => 'merged', 'merge_sha' => self::MERGE, 'dispatch_protocol' => 'v1',
            'dispatch_lease_id' => (string) \Illuminate\Support\Str::uuid(),
            'provenance_receipt_hash' => hash('sha256', 'old'),
            'owner_workflow_sha' => self::OWNER_SHA, 'owner_workflow_run_id' => 701,
            'owner_workflow_run_attempt' => 1,
        ]);
        $url = '/api/deployment-approval/v1/owner-status';
        $failure = ['outcome' => 'failure', 'approval_request_id' => $row->dispatch_lease_id];
        $this->postJson($url, ['approval_request_id' => $row->request_id] + $failure)->assertConflict();
        $this->postJson($url, $failure)->assertOk()->assertJsonPath('request_id', $row->request_id);
        $this->postJson($url, $failure)->assertOk()->assertJsonPath('status', 'failed');
        $this->assertSame(self::MERGE, $row->fresh()->merge_sha);
        $this->assertNull($row->fresh()->provenance_receipt_hash);
        $this->assertSame([], app(OwnerDeploymentApprovalService::class)->leaseApprovedRequests(self::MERGE));
    }

    private function machineIdentity(string $sha): void
    {
        $this->mock(GitHubActionsOidcVerifier::class, function ($mock) use ($sha) {
            $mock->shouldReceive('verify')->andReturnUsing(function ($request, $workflow) use ($sha) {
                $run = match ($workflow) {
                    'approval-dispatch.yml' => 38,
                    'owner-merge-and-deploy.yml' => 701,
                    'deploy-production.yml' => 999,
                };

                return ['run_id' => $run, 'run_attempt' => 1, 'workflow_sha' => $run === 999 ? self::MERGE : $sha];
            });
        });
    }

    public function test_merged_recovery_is_pinned_across_queue_rotation_worker_failure_and_expiry(): void
    {
        $this->freezeSecond();
        $start = now()->copy();
        $this->github(true, self::MERGE);
        $owner = $this->admin();
        $this->actingAs($owner, 'admin')->post('/admin/deployment-approval', [
            'pull_request_number' => 17, 'merge_sha' => self::MERGE, 'password' => 'correct-password',
        ])->assertRedirect()->assertSessionHas('success');
        $row = OwnerDeploymentApprovalRequest::where('status', 'approved')->sole();
        $this->assertSame(self::MERGE, $row->owner_recovery_sha);
        $approvalCalls = Http::recorded()->count();
        $this->assertGreaterThan(0, $approvalCalls);
        $repo = ['repository' => $row->repository];
        $queue = '/api/deployment-approval/v2/';
        $legacy = '/api/deployment-approval/v1/';
        $this->machineIdentity(self::OWNER_SHA);
        $this->postJson($legacy.'dispatch-claims', $repo)->assertNotFound();
        $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->assertJsonPath('claims', []);
        $this->machineIdentity(self::MERGE);
        $first = $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $this->travel(121)->seconds();
        $this->postJson($legacy.'dispatch-claims', $repo)->assertNotFound();
        $next = $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $this->assertNotSame($first['dispatch_lease_id'], $next['dispatch_lease_id']);
        $this->postJson($queue.'dispatch-queued', $first)->assertConflict();
        $this->postJson($queue.'approval-claims', $first)->assertConflict();
        $this->machineIdentity(self::OWNER_SHA);
        $this->postJson($queue.'dispatch-queued', $next)->assertConflict();
        $this->postJson($queue.'approval-claims', $next)->assertConflict();
        Http::assertSentCount($approvalCalls);
        $this->machineIdentity(self::MERGE);
        $this->postJson($queue.'approval-claims', $next)->assertOk();
        $this->postJson($legacy.'owner-status', ['approval_request_id' => $row->request_id, 'outcome' => 'failure'])->assertOk();
        $this->assertSame('v2_retry', $row->fresh()->status);
        $this->postJson($legacy.'dispatch-claims', $repo)->assertNotFound();
        $this->travelTo($start->copy()->addMinutes(20));
        $last = $this->postJson($queue.'dispatch-claims', $repo)->assertOk()->json('claims.0') + $repo;
        $this->postJson($queue.'dispatch-queued', $last)->assertOk();
        $this->travel(50)->seconds();
        $this->postJson($queue.'dispatch-queued', $last)->assertOk();
        $this->assertTrue($row->fresh()->dispatch_lease_expires_at->equalTo($start->copy()->addMinutes(25)));
        $this->travelTo($start->copy()->addMinutes(25));
        $this->postJson($queue.'approval-claims', $last)->assertConflict();
        $this->travelTo($start->copy()->addMinutes(34));
        $this->postJson($queue.'approval-claims', $last)->assertConflict();
        $this->assertTrue($row->fresh()->expires_at->equalTo($start->copy()->addMinutes(30)));
        $this->assertNull($row->fresh()->provenance_receipt_hash);
    }

}
