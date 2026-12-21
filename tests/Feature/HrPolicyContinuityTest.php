<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrOrganization;
use App\Models\HrShiftAssignment;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HrPolicyContinuityTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_administrator_can_suspend_and_reactivate_a_workspace_without_changing_company_or_membership_state(): void
    {
        $this->withoutVite();
        $company = Company::create([
            'name' => 'Fictional linked shop', 'ntn' => '7000011', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin']);
        $workspace = HrOrganization::create([
            'name' => 'Fictional suspendable workspace', 'timezone' => 'Asia/Karachi',
            'status' => 'active', 'linked_company_id' => $company->id,
        ]);
        $membership = $workspace->memberships()->create([
            'user_id' => $owner->id, 'role' => 'owner', 'active' => true,
        ]);
        $subscription = Subscription::create([
            'company_id' => $company->id, 'billing_cycle' => 'annual', 'start_date' => now()->toDateString(),
            'end_date' => now()->addYear()->toDateString(), 'active' => true, 'final_price' => 19999,
        ]);
        $viewer = AdminUser::create([
            'role' => 'viewer', 'name' => 'Fixture status viewer',
            'email' => 'status-viewer@example.test', 'password' => 'SyntheticOnly123!',
        ]);
        $admin = AdminUser::create([
            'role' => 'super_admin', 'name' => 'Fixture status approver',
            'email' => 'status-approver@example.test', 'password' => 'SyntheticOnly123!',
        ]);
        $url = '/admin/hr-workspaces/'.$workspace->id.'/status';

        $this->actingAs($viewer, 'admin')->patchJson($url, ['status' => 'suspended'])->assertForbidden();
        $this->assertSame('active', $workspace->refresh()->status);

        $this->actingAs($admin, 'admin')->get('/admin/hr-workspaces')
            ->assertOk()->assertSee('Suspend workspace');
        $this->patch($url, ['status' => 'suspended'])->assertRedirect('/admin/hr-workspaces');
        $this->patch($url, ['status' => 'suspended'])->assertRedirect('/admin/hr-workspaces');

        $this->assertSame('suspended', $workspace->refresh()->status);
        $this->assertTrue($membership->refresh()->active);
        $this->assertTrue($workspace->linkedCompany->is($company));
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id, 'company_id' => $company->id,
            'active' => true, 'final_price' => 19999,
        ]);
        $this->assertDatabaseCount('admin_audit_logs', 1);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'hr_workspace_suspended', 'target_id' => $workspace->id,
        ]);
        $this->actingAs($owner, 'hr')->get('/hr/workspaces/'.$workspace->id)->assertForbidden();

        $this->actingAs($admin, 'admin')->get('/admin/hr-workspaces')
            ->assertOk()->assertSee('Reactivate workspace')->assertDontSee('Workspace sign-in');
        $this->patch($url, ['status' => 'active'])->assertRedirect('/admin/hr-workspaces');
        $this->patch($url, ['status' => 'active'])->assertRedirect('/admin/hr-workspaces');

        $this->assertSame('active', $workspace->refresh()->status);
        $this->assertTrue($membership->refresh()->active);
        $this->assertDatabaseCount('admin_audit_logs', 2);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'hr_workspace_reactivated', 'target_id' => $workspace->id,
        ]);
        $this->actingAs($owner, 'hr')->get('/hr/workspaces/'.$workspace->id)->assertOk();

        $archived = HrOrganization::create(['name' => 'Historical fixture', 'status' => 'archived']);
        $this->actingAs($admin, 'admin')->patchJson('/admin/hr-workspaces/'.$archived->id.'/status', ['status' => 'active'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('archived', $archived->refresh()->status);
        $this->assertDatabaseCount('admin_audit_logs', 2);
    }

    public function test_employee_cnic_is_encrypted_and_duplicate_checks_stay_inside_the_workspace(): void
    {
        $workspace = $this->workspace('Fictional secure directory');
        $otherWorkspace = $this->workspace('Fictional independent directory');
        $hr = $this->member($workspace, 'hr_admin');
        $otherHr = $this->member($otherWorkspace, 'hr_admin');
        $first = $this->member($workspace, 'employee');
        $second = $this->member($workspace, 'employee');
        $outside = $this->member($otherWorkspace, 'employee');
        $url = '/hr/workspaces/'.$workspace->id;
        $cnic = '00000-0000000-1';

        $this->actingAs($hr, 'hr')->post($url.'/employees', [
            'employee_number' => 'SEC-1', 'full_name' => 'Synthetic Private One',
            'user_id' => $first->id, 'cnic' => $cnic,
        ])->assertRedirect($url);

        $employee = HrEmployee::query()->where('organization_id', $workspace->id)->sole();
        $stored = DB::table('hr_employees')->where('id', $employee->id)->first();
        $this->assertSame('0000000000001', $employee->cnic_encrypted);
        $this->assertNotSame('0000000000001', $stored->cnic_encrypted);
        $this->assertSame(64, strlen($stored->cnic_lookup_hash));
        $this->get($url)->assertOk()->assertDontSee('0000000000001')->assertDontSee($cnic);

        $this->postJson($url.'/employees', [
            'employee_number' => 'SEC-2', 'full_name' => 'Synthetic Private Two',
            'user_id' => $second->id, 'cnic' => '0000000000001',
        ])->assertUnprocessable()->assertJsonValidationErrors('cnic');
        $this->postJson($url.'/employees', [
            'employee_number' => 'SEC-3', 'full_name' => 'Synthetic Invalid',
            'user_id' => $second->id, 'cnic' => '00000-0000000-X',
        ])->assertUnprocessable()->assertJsonValidationErrors('cnic');

        $this->postJson($url.'/employees', [
            'employee_number' => 'SEC-4', 'full_name' => 'Synthetic Malformed',
            'user_id' => $second->id, 'cnic' => [$cnic],
        ])->assertUnprocessable()->assertJsonValidationErrors('cnic');
        $this->post($url.'/employees', ['cnic' => $cnic, 'full_name' => 'Missing employee number'])
            ->assertSessionHasErrors('employee_number')->assertSessionMissing('_old_input.cnic');

        $this->patch($url.'/employees/'.$employee->id, ['full_name' => 'Synthetic Private Updated', 'cnic' => ''])
            ->assertRedirect($url);
        $this->assertSame($stored->cnic_lookup_hash, $employee->refresh()->cnic_lookup_hash);
        $this->assertSame('0000000000001', $employee->cnic_encrypted);

        $otherUrl = '/hr/workspaces/'.$otherWorkspace->id;
        $this->actingAs($otherHr, 'hr')->post($otherUrl.'/employees', [
            'employee_number' => 'SEC-1', 'full_name' => 'Synthetic Other Tenant',
            'user_id' => $outside->id, 'cnic' => $cnic,
        ])->assertRedirect($otherUrl);
        $this->assertDatabaseCount('hr_employees', 2);
        $this->assertNotSame(
            $employee->cnic_lookup_hash,
            HrEmployee::query()->where('organization_id', $otherWorkspace->id)->sole()->cnic_lookup_hash,
        );
    }

    public function test_employee_account_reassignment_preserves_leave_and_payroll_identity_history(): void
    {
        $workspace = $this->workspace('Fictional historical directory');
        $outside = $this->workspace('Fictional other directory');
        $owner = $this->member($workspace, 'owner');
        $first = $this->member($workspace, 'employee');
        $replacement = $this->member($workspace, 'employee');
        $leaveProfile = $this->profile($workspace, $first, 'Leave history fixture');
        $payrollProfile = $workspace->employees()->create(['employee_number' => 'PAY-1', 'full_name' => 'Payroll history fixture',
            'user_id' => $this->member($workspace, 'employee')->id]);
        $payrollUserId = $payrollProfile->user_id;
        $base = '/hr/workspaces/'.$workspace->id;

        $this->actingAs($first, 'hr')->post($base.'/leave', [
            'request_key' => (string) Str::uuid(), 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-01',
            'category' => 'unpaid',
        ])->assertRedirect();
        $this->actingAs($owner, 'hr')->patchJson($base.'/employees/'.$leaveProfile->id, ['user_id' => $replacement->id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->assertSame($first->id, $leaveProfile->refresh()->user_id);

        $this->post($base.'/payroll', ['month' => '2027-02'])->assertRedirect();
        $period = $workspace->payrollPeriods()->sole();
        $this->post($base.'/payroll/'.$period->id.'/lines', [
            'version' => 1, 'employee_id' => $payrollProfile->id, 'basic' => '100.00',
            'allowances' => '0', 'overtime' => '0', 'deductions' => '0', 'bonus' => '0',
        ])->assertRedirect();
        $this->patchJson($base.'/employees/'.$payrollProfile->id, ['user_id' => $replacement->id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');

        $outsideOwner = $this->member($outside, 'owner');
        $outsideProfile = $this->profile($outside, $outsideOwner, 'Other tenant history fixture');
        $outside->payrollPeriods()->create(['month' => '2027-02-01'])->lines()->create([
            'employee_id' => $outsideProfile->id, 'employee_number' => $outsideProfile->employee_number,
            'employee_name' => $outsideProfile->full_name, 'basic_minor' => 100, 'allowances_minor' => 0,
            'overtime_minor' => 0, 'deductions_minor' => 0, 'bonus_minor' => 0, 'net_minor' => 100,
        ]);
        $cleanProfile = $workspace->employees()->create(['employee_number' => 'CLEAN-1', 'full_name' => 'No history fixture',
            'user_id' => $this->member($workspace, 'employee')->id]);
        $this->patch($base.'/employees/'.$cleanProfile->id, ['user_id' => $replacement->id])->assertRedirect($base);
        $this->assertSame($replacement->id, $cleanProfile->refresh()->user_id);
        $this->assertSame($payrollUserId, $payrollProfile->refresh()->user_id);
    }

    public function test_terminal_history_alone_protects_the_existing_account_link(): void
    {
        $workspace = $this->workspace('Synthetic terminal directory');
        $owner = $this->member($workspace, 'owner');
        $replacement = $this->member($workspace, 'employee');
        $bound = $this->profile($workspace, $this->member($workspace, 'employee'), 'Synthetic terminal binding');
        $recorded = $this->profile($workspace, $this->member($workspace, 'employee'), 'Synthetic terminal evidence');
        $clean = $this->profile($workspace, $this->member($workspace, 'employee'), 'Unused profile');
        $review = ['organization_id' => $workspace->id, 'reviewed_by' => $owner->id, 'reviewed_at_utc' => now('UTC')];
        $terminalId = DB::table('hr_reviewed_terminals')->insertGetId($review + [
            'terminal_reference' => 'synthetic-disabled', 'enabled' => false,
        ]);
        DB::table('hr_terminal_employee_bindings')->insert($review + [
            'terminal_id' => $terminalId, 'employee_id' => $bound->id, 'enabled' => false,
        ]);
        // Keep older evidence independently of any currently available binding.
        DB::table('hr_terminal_attendance_evidence')->insert([
            'organization_id' => $workspace->id, 'terminal_id' => $terminalId,
            'binding_id' => 91001, 'employee_id' => $recorded->id, 'action' => 'check_in',
            'event_key' => hash('sha256', 'synthetic event'), 'content_hash' => hash('sha256', 'synthetic content'),
            'occurred_at_utc' => now('UTC'), 'recorded_by' => $owner->id, 'recorded_at_utc' => now('UTC'),
        ]);
        $base = '/hr/workspaces/'.$workspace->id;
        $this->actingAs($owner, 'hr');
        foreach ([$bound, $recorded] as $profile) {
            $original = $profile->user_id;
            $url = $base.'/employees/'.$profile->id;
            $this->patchJson($url, ['user_id' => $replacement->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
            $this->patchJson($url, ['user_id' => null])->assertUnprocessable()->assertJsonValidationErrors('user_id');
            $this->patch($url, ['user_id' => $original])->assertRedirect($base);
            $this->assertSame($original, $profile->refresh()->user_id);
        }
        $this->patch($base.'/employees/'.$clean->id, ['user_id' => $replacement->id])->assertRedirect($base);
        $this->assertSame($replacement->id, $clean->refresh()->user_id);
        $this->assertDatabaseCount('hr_shift_assignments', 0);
        $this->assertDatabaseCount('hr_terminal_employee_bindings', 1);
        $this->assertDatabaseCount('hr_terminal_attendance_evidence', 1);
    }

    public function test_resaving_a_future_shift_refreshes_its_effective_policy_snapshot_only_inside_the_workspace(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional future roster');
        $other = $this->workspace('Unrelated future roster');
        $owner = $this->member($workspace, 'owner');
        $employee = $this->member($workspace, 'employee');
        $profile = $this->profile($workspace, $employee, 'Future roster employee');
        $firstPolicy = $workspace->policyVersions()->create([
            'version' => 1, 'effective_from' => '2027-01-04',
            'rules' => ['grace_minutes' => 5, 'absent_after_minutes' => 30],
        ]);
        $input = ['employee_id' => $profile->id, 'work_date' => '2027-01-05', 'starts_at' => '09:00', 'ends_at' => '17:00'];
        $url = '/hr/workspaces/'.$workspace->id.'/shifts';

        $this->actingAs($owner, 'hr')->post($url, $input)->assertRedirect();
        $shift = HrShiftAssignment::query()->where('organization_id', $workspace->id)->sole();
        $this->assertSame($firstPolicy->id, (int) $shift->policy_version_id);

        $other->policyVersions()->create([
            'version' => 1, 'effective_from' => '2027-01-04',
            'rules' => ['grace_minutes' => 99, 'absent_after_minutes' => 120],
        ]);
        $secondPolicy = $workspace->policyVersions()->create([
            'version' => 2, 'effective_from' => '2027-01-04',
            'rules' => ['grace_minutes' => 15, 'absent_after_minutes' => 45],
        ]);

        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:01:00', 'UTC'));
        $this->post($url, $input)->assertRedirect();

        $this->assertDatabaseCount('hr_shift_assignments', 1);
        $this->assertSame($secondPolicy->id, (int) $shift->refresh()->policy_version_id);
        $this->assertSame(15, $shift->grace_minutes);
        $this->assertSame(45, $shift->absent_after_minutes);
        $this->assertTrue($shift->updated_at->greaterThan($shift->created_at));

        $workspace->policyVersions()->create([
            'version' => 3, 'effective_from' => '2027-01-05',
            'rules' => ['grace_minutes' => 20, 'absent_after_minutes' => 60],
        ]);
        $this->travelTo(CarbonImmutable::parse('2027-01-05 04:01:00', 'UTC'));
        $this->post($url, $input)->assertRedirect();
        $this->assertSame($secondPolicy->id, (int) $shift->refresh()->policy_version_id);
    }

    public function test_future_field_duty_freezes_the_original_shift_on_an_exact_retry(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00', 'UTC'));
        $workspace = $this->workspace('Synthetic frozen roster');
        $owner = $this->member($workspace, 'owner');
        $employee = $this->member($workspace, 'employee');
        $profile = $this->profile($workspace, $employee, 'Fictional field worker');
        $base = '/hr/workspaces/'.$workspace->id;
        $shiftUrl = $base.'/shifts';
        $input = ['employee_id' => $profile->id, 'work_date' => '2027-01-05', 'starts_at' => '22:00', 'ends_at' => '06:00'];
        $this->actingAs($owner, 'hr')->post($shiftUrl, $input)->assertRedirect();
        $shift = HrShiftAssignment::query()->sole();
        $this->assertNull($shift->policy_version_id);
        $this->post($base.'/policy', [
            'effective_from' => '2027-01-04', 'grace_minutes' => 12, 'absent_after_minutes' => 30,
            'annual_leave_days' => 2, 'manual_field_duty' => '1',
        ])->assertRedirect();

        $next = ['employee_id' => $profile->id, 'work_date' => '2027-01-06', 'starts_at' => '06:00', 'ends_at' => '14:00'];
        $this->post($shiftUrl, $next)->assertRedirect();
        $this->postJson($shiftUrl, array_replace($next, ['starts_at' => '05:59']))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $this->actingAs($employee, 'hr')->post($shiftUrl.'/'.$shift->id.'/field-duty', [
            'assignment_note' => 'Synthetic night duty', 'request_key' => (string) Str::uuid(),
        ])->assertRedirect($base.'/field-duty');
        $duty = $shift->fieldDutyRequests()->sole();
        $this->actingAs($owner, 'hr');
        foreach (['requested', 'approved'] as $state) {
            if ($state === 'approved') {
                $this->patch($base.'/field-duty/'.$duty->id.'/review', ['decision' => 'approved'])->assertRedirect();
            }
            $this->assertSame($state, $duty->refresh()->status);
            $this->post($shiftUrl, $input)->assertRedirect()->assertSessionHasNoErrors();
            $this->postJson($shiftUrl, array_replace($input, ['ends_at' => '05:59']))
                ->assertUnprocessable()->assertJsonValidationErrors('work_date');
            $this->assertNull($shift->refresh()->policy_version_id);
            $this->assertSame(5, $shift->grace_minutes);
            $this->assertSame($duty->ends_at_utc, $shift->ends_at_utc);
        }
        $this->assertDatabaseCount('hr_shift_assignments', 2);
    }

    public function test_separate_reviewers_cannot_spend_the_same_last_annual_leave_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional quota office');
        $owner = $this->member($workspace, 'owner');
        $reviewer = $this->member($workspace, 'manager');
        $employee = $this->member($workspace, 'employee');
        $this->profile($workspace, $employee, 'Fictional quota requester');
        $base = '/hr/workspaces/'.$workspace->id;

        $this->actingAs($owner, 'hr')->post($base.'/policy', [
            'effective_from' => '2027-01-04', 'grace_minutes' => 5,
            'absent_after_minutes' => 30, 'annual_leave_days' => 1,
        ])->assertRedirect();
        foreach (['2027-01-06', '2027-01-08'] as $date) {
            $this->actingAs($employee, 'hr')->post($base.'/leave', [
                'request_key' => (string) Str::uuid(), 'starts_on' => $date,
                'ends_on' => $date, 'category' => 'annual',
            ])->assertRedirect();
        }
        [$first, $second] = HrLeaveRequest::query()->orderBy('id')->get()->all();
        $this->actingAs($owner, 'hr')->patch($base.'/leave/'.$first->id.'/review', [
            'decision' => 'approved',
        ])->assertRedirect();
        $this->actingAs($reviewer, 'hr')->patchJson($base.'/leave/'.$second->id.'/review', [
            'decision' => 'approved',
        ])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertSame('approved', $first->refresh()->status);
        $this->assertSame('requested', $second->refresh()->status);
    }

    public function test_split_quota_is_optional_and_keeps_the_original_charge_of_an_approved_emergency(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional quota office');
        $owner = $this->member($workspace, 'owner');
        $owner->update(['name' => 'Local policy publisher']);
        $employee = $this->member($workspace, 'employee');
        $profile = $this->profile($workspace, $employee, 'Fictional requester');
        $other = $this->workspace('Unrelated office');
        $otherOwner = $this->member($other, 'owner');
        $otherOwner->update(['name' => 'Other policy publisher']);
        $base = '/hr/workspaces/'.$workspace->id;
        $policy = [
            'effective_from' => '2027-01-04', 'grace_minutes' => 5,
            'absent_after_minutes' => 30, 'annual_leave_days' => 3,
        ];
        $this->actingAs($otherOwner, 'hr')->post('/hr/workspaces/'.$other->id.'/policy', $policy + ['emergency_leave_days' => 99])
            ->assertRedirect();
        $this->postJson($base.'/policy', $policy)->assertForbidden();
        $this->actingAs($owner, 'hr')->post($base.'/policy', $policy + ['emergency_leave_days' => ''])->assertRedirect();
        $legacy = $workspace->policyVersions()->sole();
        $this->assertArrayNotHasKey('emergency_leave_days', $legacy->rules);
        $request = static fn (string $date) => [
            'category' => 'annual', 'emergency' => '1', 'request_key' => (string) Str::uuid(),
            'starts_on' => $date, 'ends_on' => $date,
        ];
        $this->actingAs($employee, 'hr')->post($base.'/leave', $request('2027-01-04'))->assertRedirect();
        $first = HrLeaveRequest::query()->sole();
        $this->actingAs($owner, 'hr')->patch($base.'/leave/'.$first->id.'/review', ['decision' => 'approved'])->assertRedirect();
        $this->assertSame($legacy->id, (int) $first->refresh()->policy_version_id);

        $this->postJson($base.'/policy', $policy + ['emergency_leave_days' => -1])->assertUnprocessable()
            ->assertJsonValidationErrors('emergency_leave_days');
        $this->post($base.'/policy', $policy + ['emergency_leave_days' => 1])->assertRedirect();
        $this->post($base.'/policy', $policy)->assertRedirect();
        $this->assertSame(2, $workspace->policyVersions()->count());
        $current = $workspace->policyVersions()->where('version', 2)->sole();
        $this->assertSame(1, $current->rules['emergency_leave_days']);
        $this->get($base.'/policy')->assertOk()->assertSee('Local policy publisher')->assertDontSee('Other policy publisher');
        $this->actingAs($employee, 'hr')->get($base.'/leave')->assertOk()
            ->assertSee('2027 annual leave balance: 2 calendar days.')
            ->assertSee('2027 emergency leave balance: 1 calendar day.');
        $this->postJson($base.'/leave', array_replace($request('2027-01-05'), ['category' => 'unpaid']))
            ->assertUnprocessable()->assertJsonValidationErrors('emergency');
        $second = $request('2027-01-06');
        $this->post($base.'/leave', $second)->assertRedirect();
        $this->post($base.'/leave', $second)->assertRedirect();
        $this->postJson($base.'/leave', array_replace($request('2027-01-06'), ['emergency' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->get($base.'/leave')->assertOk()->assertSee('Pending paid leave: 1 day (1 marked emergency)')
            ->assertSee('2027 emergency leave balance: 1 calendar day.');
        $pending = HrLeaveRequest::query()->where('status', 'requested')->sole();
        $this->actingAs($owner, 'hr')->patch($base.'/leave/'.$pending->id.'/review', ['decision' => 'approved'])->assertRedirect();
        $this->assertSame($current->id, (int) $pending->refresh()->policy_version_id);
        $this->actingAs($employee, 'hr')->get($base.'/leave')->assertOk()
            ->assertSee('2027 annual leave balance: 2 calendar days.')
            ->assertSee('2027 emergency leave balance: 0 calendar days.');

        $this->post($base.'/leave', $request('2027-01-07'))->assertRedirect();
        $excess = HrLeaveRequest::query()->where('status', 'requested')->sole();
        $this->actingAs($owner, 'hr')->patchJson($base.'/leave/'.$excess->id.'/review', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertSame('requested', $excess->refresh()->status);
        $this->actingAs($employee, 'hr')->patch($base.'/leave/'.$excess->id.'/cancel')->assertRedirect();
        $this->post($base.'/leave', array_replace($request('2027-01-07'), ['emergency' => false]))->assertRedirect();
        $annual = HrLeaveRequest::query()->where('status', 'requested')->sole();
        $this->actingAs($owner, 'hr')->patch($base.'/leave/'.$annual->id.'/review', ['decision' => 'approved'])->assertRedirect();
        $this->actingAs($employee, 'hr')->get($base.'/leave')->assertOk()
            ->assertSee('2027 annual leave balance: 1 calendar day.')
            ->assertSee('2027 emergency leave balance: 0 calendar days.');

        // An older conflicting pending record cannot be approved even across leave categories.
        $invalid = HrLeaveRequest::create(array_replace($request('2027-01-07'), [
            'organization_id' => $workspace->id, 'employee_id' => $profile->id, 'requested_by' => $employee->id,
            'category' => 'unpaid', 'emergency' => false,
        ]));
        $this->actingAs($owner, 'hr')->patchJson($base.'/leave/'.$invalid->id.'/review', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertSame('requested', $invalid->refresh()->status);
    }

    public function test_zero_allowance_is_not_an_omitted_policy_and_future_changes_apply_by_leave_start(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00', 'UTC'));
        $workspace = $this->workspace('Synthetic future allowance');
        $owner = $this->member($workspace, 'owner');
        $employee = $this->member($workspace, 'employee');
        $this->profile($workspace, $employee, 'Test requester');
        $base = '/hr/workspaces/'.$workspace->id;
        $rules = ['grace_minutes' => 5, 'absent_after_minutes' => 30, 'annual_leave_days' => 4];
        $this->actingAs($owner, 'hr')->post($base.'/policy', $rules + [
            'effective_from' => '2027-01-04', 'emergency_leave_days' => 0,
        ])->assertRedirect();
        $this->post($base.'/policy', $rules + [
            'effective_from' => '2027-01-10', 'emergency_leave_days' => 3,
        ])->assertRedirect();

        foreach (['2027-01-09', '2027-01-10'] as $date) {
            $this->actingAs($employee, 'hr')->post($base.'/leave', [
                'request_key' => (string) Str::uuid(), 'category' => 'annual', 'emergency' => true,
                'starts_on' => $date, 'ends_on' => $date,
            ])->assertRedirect();
        }
        [$first, $next] = HrLeaveRequest::query()->orderBy('id')->get()->all();
        $this->actingAs($owner, 'hr')->patchJson($base.'/leave/'.$first->id.'/review', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->patch($base.'/leave/'.$next->id.'/review', ['decision' => 'approved'])->assertRedirect();
        $this->assertSame('approved', $next->refresh()->status);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 07:00:00', 'UTC'));
        $this->actingAs($employee, 'hr')->get($base.'/leave')->assertOk()
            ->assertSee('2027 annual leave balance: 4 calendar days.')
            ->assertSee('2027 emergency leave balance: 2 calendar days.');
    }

    private function workspace(string $name): HrOrganization
    {
        return HrOrganization::create(['name' => $name, 'timezone' => 'Asia/Karachi']);
    }

    private function member(HrOrganization $workspace, string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $workspace->memberships()->create(['user_id' => $user->id, 'role' => $role, 'active' => true]);

        return $user;
    }

    private function profile(HrOrganization $workspace, User $user, string $name): HrEmployee
    {
        return $workspace->employees()->create(['user_id' => $user->id, 'employee_number' => 'E'.$user->id, 'full_name' => $name]);
    }
}
