<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\Company;
use App\Models\HrAttendanceCorrection;
use App\Models\HrEmployee;
use App\Models\HrFieldDutyRequest;
use App\Models\HrLeaveRequest;
use App\Models\HrOrganization;
use App\Models\HrPolicyVersion;
use App\Models\HrShiftAssignment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TwoStepLogin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HrWorkspaceRuntimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_administrator_can_provision_an_explicit_owner_and_idempotently_grant_membership(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $employee = User::factory()->create();
        $viewer = AdminUser::create(['role' => 'viewer', 'name' => 'Fixture viewer', 'email' => 'viewer@example.test', 'password' => 'SyntheticOnly123!']);
        $admin = AdminUser::create(['role' => 'super_admin', 'name' => 'Fixture approver', 'email' => 'approver@example.test', 'password' => 'SyntheticOnly123!']);
        $data = ['name' => 'Fictional worksite', 'timezone' => 'Asia/Karachi', 'owner_id' => $owner->id];

        $this->actingAs($viewer, 'admin')->post('/admin/hr-workspaces', $data)->assertForbidden();
        $this->actingAs($admin, 'admin')->post('/admin/hr-workspaces', $data + ['user_id' => $employee->id])
            ->assertRedirect('/admin/hr-workspaces');
        $workspace = HrOrganization::query()->sole();
        $this->assertNull($workspace->linked_company_id);
        $this->assertDatabaseHas('hr_organization_memberships', ['organization_id' => $workspace->id, 'user_id' => $owner->id, 'role' => 'owner']);

        $grant = ['role' => 'employee', 'user_id' => $employee->id];
        $url = '/admin/hr-workspaces/'.$workspace->id.'/members';
        $this->post($url, $grant)->assertRedirect('/admin/hr-workspaces');
        $this->post($url, $grant)->assertRedirect('/admin/hr-workspaces');
        $this->postJson($url, array_replace($grant, ['role' => 'manager']))->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->assertDatabaseCount('hr_organization_memberships', 2);
        $this->get('/admin/hr-workspaces')->assertOk()->assertSee('Fictional worksite')->assertSee('/hr/login?workspace='.$workspace->id, false);
        $membership = $workspace->memberships()->where('user_id', $employee->id)->sole();
        $this->get($url)->assertOk()->assertSee($employee->email)->assertSee('Revoke access');
        $this->patch($url.'/'.$membership->id, ['active' => '0'])->assertRedirect($url);
        $this->patch($url.'/'.$membership->id, ['active' => '0'])->assertRedirect($url);
        $this->assertFalse($membership->refresh()->active);
        $this->assertDatabaseCount('admin_audit_logs', 3);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'hr_membership_revoked', 'target_id' => $membership->id]);
        $this->patch($url.'/'.$membership->id, ['active' => '1'])->assertRedirect($url);
        $this->assertTrue($membership->refresh()->active);
    }

    public function test_super_administrator_can_link_only_an_existing_company_of_the_selected_owner(): void
    {
        $this->withoutVite();
        $company = Company::create(['name' => 'Fictional shop', 'ntn' => '7000001', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'active']);
        $other = Company::create(['name' => 'Fictional second shop', 'ntn' => '7000002', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'active']);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin']);
        $employee = User::factory()->create(['company_id' => $company->id, 'role' => 'employee']);
        $subscription = Subscription::create([
            'company_id' => $company->id, 'billing_cycle' => 'annual', 'start_date' => now()->toDateString(),
            'end_date' => now()->addYear()->toDateString(), 'active' => true, 'final_price' => 19999,
        ]);
        $admin = AdminUser::create(['role' => 'super_admin', 'name' => 'Fixture link approver',
            'email' => 'link-approver@example.test', 'password' => 'SyntheticOnly123!']);
        $input = ['name' => 'Fictional HR workspace', 'timezone' => 'Asia/Karachi', 'owner_id' => $owner->id,
            'linked_company_id' => $company->id];

        $this->actingAs($admin, 'admin')->postJson('/admin/hr-workspaces', array_replace($input, ['linked_company_id' => $other->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('linked_company_id');
        $this->postJson('/admin/hr-workspaces', array_replace($input, ['owner_id' => $employee->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('linked_company_id');
        $this->assertDatabaseCount('hr_organizations', 0);

        $this->post('/admin/hr-workspaces', $input)->assertRedirect('/admin/hr-workspaces');
        $workspace = HrOrganization::query()->sole();
        $this->assertTrue($workspace->linkedCompany->is($company));
        $this->assertEquals($company->id, AdminAuditLog::query()->where('action', 'hr_workspace_created')->sole()->metadata['linked_company_id']);
        $this->get('/admin/hr-workspaces')->assertOk()->assertSee('Fictional shop')
            ->assertSee(route('saas.admin.companies.show', ['id' => $company->id]), false);

        $this->postJson('/admin/hr-workspaces', $input)->assertUnprocessable()->assertJsonValidationErrors('linked_company_id');
        $this->assertDatabaseCount('hr_organizations', 1);
        $this->assertDatabaseCount('hr_organization_memberships', 1);
        $this->assertSame('pos', $company->refresh()->product_type);
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id, 'active' => true, 'final_price' => 19999]);
        $this->actingAs($employee, 'hr')->get('/hr/workspaces/'.$workspace->id)->assertForbidden();
    }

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
    }

    public function test_hr_login_requires_an_active_explicit_membership_and_shared_factor(): void
    {
        $workspace = $this->workspace('Fictional factory');
        $other = $this->workspace('Fictional tenant');
        $employee = $this->member($workspace, 'employee');
        $input = ['workspace' => $workspace->id, 'email' => $employee->email, 'password' => 'password'];
        $this->actingAs($employee, 'web')->get('/hr/workspaces/'.$workspace->id)->assertRedirect('/hr/login');
        $this->get('/hr/login?workspace='.$workspace->id)->assertOk()->assertSee('Sign in to Nest HR');
        $this->postJson('/hr/login', array_replace($input, ['workspace' => $other->id]))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest('hr');

        $secret = TwoStepLogin::secret();
        DB::table('two_step_credentials')->insert(TwoStepLogin::identity($employee) + [
            'secret' => Crypt::encryptString($secret), 'recovery_hashes' => json_encode([]), 'failed_attempts' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post('/hr/login', $input)->assertRedirect('/security/two-step/hr/challenge');
        $this->assertAuthenticatedAs($employee, 'hr');
        $this->get('/hr/workspaces/'.$workspace->id)->assertRedirect('/security/two-step/hr/challenge');
        $this->post('/security/two-step/hr/verify', ['code' => TwoStepLogin::code($secret, intdiv(now()->timestamp, 30))])
            ->assertRedirect('/hr/dashboard');
        $this->get('/hr/workspaces/'.$workspace->id)->assertOk()->assertSee('My attendance')->assertDontSee('Employee directory');
        $this->get('/hr/workspaces/'.$other->id)->assertForbidden();

        $workspace->memberships()->where('user_id', $employee->id)->update(['active' => false]);
        $this->get('/hr/workspaces/'.$workspace->id)->assertForbidden();
    }

    public function test_only_hr_roles_can_manage_directory_and_foreign_user_ids_cannot_be_linked(): void
    {
        $workspace = $this->workspace('Fictional site');
        $other = $this->workspace('Fictional outside site');
        $hr = $this->member($workspace, 'hr_admin');
        $manager = $this->member($workspace, 'manager');
        $employee = $this->member($workspace, 'employee');
        $outside = $this->member($other, 'employee');
        $url = '/hr/workspaces/'.$workspace->id;
        $data = ['employee_number' => 'E001', 'full_name' => 'Synthetic Employee', 'user_id' => $employee->id];

        $this->actingAs($manager, 'hr')->postJson($url.'/employees', $data)->assertForbidden();
        $this->actingAs($hr, 'hr')->postJson($url.'/employees', array_replace($data, ['user_id' => $outside->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->assertDatabaseCount('hr_employees', 0);
        $this->post($url.'/employees', $data)->assertRedirect($url);
        $this->postJson($url.'/employees', array_replace($data, ['employee_number' => 'E002']))->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($url.'/employees', $data)->assertUnprocessable()->assertJsonValidationErrors('employee_number');
        $this->get($url)->assertOk()->assertSee('Synthetic Employee')->assertSee('Assign a shift');
        $employeeId = HrEmployee::query()->sole()->id;
        $this->patch($url.'/employees/'.$employeeId, ['designation' => 'Synthetic Operator'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Synthetic Operator');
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
        // Keep the saved value distinct from the form's illustrative placeholder
        // so this assertion proves that employee data is not rendered.
        $cnic = '37405-9876543-1';

        $this->actingAs($hr, 'hr')->post($url.'/employees', [
            'employee_number' => 'SEC-1', 'full_name' => 'Synthetic Private One',
            'user_id' => $first->id, 'cnic' => $cnic,
        ])->assertRedirect($url);

        $employee = HrEmployee::query()->where('organization_id', $workspace->id)->sole();
        $stored = DB::table('hr_employees')->where('id', $employee->id)->first();
        $this->assertSame('3740598765431', $employee->cnic_encrypted);
        $this->assertNotSame('3740598765431', $stored->cnic_encrypted);
        $this->assertSame(64, strlen($stored->cnic_lookup_hash));
        $this->get($url)->assertOk()->assertDontSee('3740598765431')->assertDontSee($cnic);

        $this->postJson($url.'/employees', [
            'employee_number' => 'SEC-2', 'full_name' => 'Synthetic Private Two',
            'user_id' => $second->id, 'cnic' => '3740598765431',
        ])->assertUnprocessable()->assertJsonValidationErrors('cnic');
        $this->postJson($url.'/employees', [
            'employee_number' => 'SEC-3', 'full_name' => 'Synthetic Invalid',
            'user_id' => $second->id, 'cnic' => '37405-9876543-X',
        ])->assertUnprocessable()->assertJsonValidationErrors('cnic');

        $this->patch($url.'/employees/'.$employee->id, ['full_name' => 'Synthetic Private Updated', 'cnic' => ''])
            ->assertRedirect($url);
        $this->assertSame($stored->cnic_lookup_hash, $employee->refresh()->cnic_lookup_hash);
        $this->assertSame('3740598765431', $employee->cnic_encrypted);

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

    public function test_employee_attendance_is_scoped_uses_policy_snapshots_and_retries_are_safe(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 14:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional site');
        $owner = $this->member($workspace, 'owner');
        $employee = $this->member($workspace, 'employee');
        $other = $this->member($workspace, 'employee');
        $profile = $this->profile($workspace, $employee, 'Synthetic Employee');
        $otherProfile = $this->profile($workspace, $other, 'Restricted Record');
        $workspace->policyVersions()->create(['version' => 1, 'effective_from' => '2027-01-04',
            'rules' => ['grace_minutes' => 5, 'absent_after_minutes' => 30]]);
        $baseUrl = '/hr/workspaces/'.$workspace->id;
        $shiftInput = ['employee_id' => $profile->id, 'work_date' => '2027-01-04', 'starts_at' => '22:00', 'ends_at' => '06:00'];
        $this->actingAs($owner, 'hr')->post($baseUrl.'/shifts', $shiftInput)->assertRedirect();
        $this->post($baseUrl.'/shifts', $shiftInput)->assertRedirect();
        $shift = HrShiftAssignment::query()->sole();
        $this->assertSame('2027-01-05 01:00:00', $shift->ends_at_utc);
        $this->post($baseUrl.'/shifts', array_replace($shiftInput, ['employee_id' => $otherProfile->id]))->assertRedirect();
        $this->postJson($baseUrl.'/shifts', array_replace($shiftInput, ['work_date' => '2027-01-05', 'starts_at' => '05:00', 'ends_at' => '08:00']))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $workspace->policyVersions()->create(['version' => 2, 'effective_from' => '2027-01-04',
            'rules' => ['grace_minutes' => 20, 'absent_after_minutes' => 30]]);

        $this->travelTo(CarbonImmutable::parse('2027-01-04 17:08:00', 'UTC'));
        $punchUrl = $baseUrl.'/shifts/'.$shift->id.'/punch';
        $this->actingAs($other, 'hr')->postJson($punchUrl, ['action' => 'check_in', 'request_key' => (string) Str::uuid()])->assertNotFound();
        $this->actingAs($employee, 'hr')->postJson($punchUrl, ['action' => 'check_out', 'request_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $checkin = ['action' => 'check_in', 'request_key' => (string) Str::uuid(), 'occurred_at_utc' => '2027-01-04 17:00:00'];
        $this->post($punchUrl, $checkin)->assertRedirect();
        $this->post($punchUrl, array_replace($checkin, ['request_key' => strtoupper($checkin['request_key'])]))->assertRedirect();
        $this->postJson($punchUrl, array_replace($checkin, ['action' => 'check_out']))->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->assertDatabaseCount('hr_attendance_punches', 1);
        $this->assertDatabaseHas('hr_attendance_punches', ['shift_id' => $shift->id, 'occurred_at_utc' => '2027-01-04 17:08:00']);
        $this->get($baseUrl)->assertOk()->assertSee('Late by 8 min')->assertDontSee('Restricted Record');

        $this->travelTo(CarbonImmutable::parse('2027-01-05 01:00:00', 'UTC'));
        $this->post($punchUrl, ['action' => 'check_out', 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->assertDatabaseCount('hr_attendance_punches', 2);
        $this->actingAs($owner, 'hr')->postJson($baseUrl.'/shifts', array_replace($shiftInput, ['ends_at' => '07:00']))
            ->assertUnprocessable()->assertJsonValidationErrors('work_date');
        $this->assertDatabaseCount('hr_shift_assignments', 2);
        $this->assertSame(1, (int) $shift->refresh()->policy_version_id);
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
    }

    public function test_approved_attendance_correction_updates_the_report_and_retains_the_original(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 03:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional attendance review');
        $other = $this->workspace('Another fictional workspace');
        $owner = $this->member($workspace, 'owner');
        $outside = $this->member($other, 'owner');
        $employee = $this->member($workspace, 'employee');
        $coworker = $this->member($workspace, 'employee');
        $profile = $this->profile($workspace, $employee, 'Fictional employee');
        $base = '/hr/workspaces/'.$workspace->id;

        $this->actingAs($owner, 'hr')->post($base.'/shifts', [
            'employee_id' => $profile->id, 'work_date' => '2027-01-04', 'starts_at' => '09:00', 'ends_at' => '17:00',
        ])->assertRedirect();
        $shift = HrShiftAssignment::query()->sole();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 04:10:00', 'UTC'));
        $url = $base.'/shifts/'.$shift->id;
        $recorded = ['action' => 'check_in', 'request_key' => (string) Str::uuid()];
        $this->actingAs($employee, 'hr')->post($url.'/punch', $recorded)->assertRedirect();
        $this->get($base)->assertOk()->assertSee('Late by 10 min')->assertSee('Request time correction');

        $claim = [
            'action' => 'check_in', 'request_key' => (string) Str::uuid(),
            'corrected_at' => '2027-01-04T09:02', 'reason' => 'Fictional device clock correction',
        ];
        $this->actingAs($coworker, 'hr')->postJson($url.'/correction', $claim)->assertNotFound();
        $this->actingAs($employee, 'hr')->get($url.'/correction')->assertOk()->assertSee('Actual time (Asia/Karachi)');
        $this->post($url.'/correction', $claim)->assertRedirect($base.'/attendance-corrections');
        $this->post($url.'/correction', array_replace($claim, ['request_key' => strtoupper($claim['request_key'])]))->assertRedirect();
        $this->postJson($url.'/correction', array_replace($claim, ['reason' => 'Altered reason']))
            ->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->get($base)->assertOk()->assertSee('Late by 10 min')->assertDontSee('Approved check-in correction');
        $correction = HrAttendanceCorrection::query()->sole();
        $review = '/attendance-corrections/'.$correction->id;
        $this->patchJson($base.$review, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($outside, 'hr')->patchJson('/hr/workspaces/'.$other->id.$review, ['decision' => 'approved'])->assertNotFound();
        $this->actingAs($coworker, 'hr')->get($base.'/attendance-corrections')->assertOk()->assertDontSee($claim['reason']);
        $this->actingAs($owner, 'hr')->get($base.'/attendance-corrections')->assertOk()->assertSee($claim['reason']);
        $this->patch($base.$review, ['decision' => 'approved'])->assertRedirect();
        $this->patch($base.$review, ['decision' => 'approved'])->assertRedirect();
        $this->patchJson($base.$review, ['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertDatabaseHas('hr_attendance_corrections', [
            'id' => $correction->id, 'status' => 'approved', 'decided_by' => $owner->id, 'corrected_at_utc' => '2027-01-04 04:02:00',
        ]);
        $this->actingAs($employee, 'hr')->get($base)->assertOk()->assertSee('On time')->assertSee('Approved check-in correction')
            ->assertSee('09:10')->assertSee('09:02');
        $this->post($url.'/punch', $recorded)->assertRedirect();
        $this->assertDatabaseCount('hr_attendance_punches', 1);
        $this->assertDatabaseHas('hr_attendance_punches', ['shift_id' => $shift->id, 'occurred_at_utc' => '2027-01-04 04:10:00']);
    }

    public function test_missed_punch_corrections_require_a_separate_reviewer_and_ordered_times(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 01:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional evening shift');
        $worker = $this->member($workspace, 'owner');
        $reviewer = $this->member($workspace, 'hr_admin');
        $profile = $this->profile($workspace, $worker, 'Fictional owner-employee');
        $base = '/hr/workspaces/'.$workspace->id;
        $this->actingAs($worker, 'hr')->post($base.'/shifts', [
            'employee_id' => $profile->id, 'work_date' => '2027-01-04', 'starts_at' => '22:00', 'ends_at' => '06:00',
        ])->assertRedirect();
        $shift = HrShiftAssignment::query()->sole();
        $url = $base.'/shifts/'.$shift->id;
        $this->travelTo(CarbonImmutable::parse('2027-01-05 02:00:00', 'UTC'));
        $claim = ['action' => 'check_out', 'request_key' => (string) Str::uuid(), 'corrected_at' => '2027-01-05T06:02', 'reason' => 'Missed time entry'];
        $this->postJson($url.'/correction', array_replace($claim, ['corrected_at' => '2027-01-05T07:01']))
            ->assertUnprocessable()->assertJsonValidationErrors('corrected_at');
        $this->post($url.'/correction', $claim)->assertRedirect();
        $checkout = HrAttendanceCorrection::query()->sole();
        $decision = $base.'/attendance-corrections/';
        $this->patchJson($decision.$checkout->id, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($reviewer, 'hr')->patchJson($decision.$checkout->id, ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');

        $this->actingAs($worker, 'hr')->post($url.'/correction', array_replace($claim, [
            'action' => 'check_in', 'request_key' => (string) Str::uuid(), 'corrected_at' => '2027-01-04T22:01',
        ]))->assertRedirect();
        $arrival = HrAttendanceCorrection::query()->where('action', 'check_in')->sole();
        $this->actingAs($reviewer, 'hr')->patch($decision.$arrival->id, ['decision' => 'approved'])->assertRedirect();
        $this->actingAs($worker, 'hr')->post($url.'/punch', ['action' => 'check_out', 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->actingAs($reviewer, 'hr')->patch($decision.$checkout->id, ['decision' => 'approved'])->assertRedirect();
        $this->actingAs($worker, 'hr')->postJson($url.'/punch', ['action' => 'check_out', 'request_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->get($base)->assertOk()->assertSee('Approved check-in correction')->assertSee('Approved check-out correction');
        $this->assertDatabaseCount('hr_attendance_punches', 1);
        $this->assertDatabaseHas('hr_attendance_punches', [
            'shift_id' => $shift->id, 'action' => 'check_out', 'occurred_at_utc' => '2027-01-05 02:00:00',
        ]);
    }

    public function test_leave_requests_require_another_reviewer_isolate_tenants_and_preserve_quota_on_failure(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional payroll office');
        $other = $this->workspace('Unrelated office');
        $owner = $this->member($workspace, 'owner');
        $this->profile($workspace, $owner, 'Fictional proprietor');
        $employee = $this->member($workspace, 'employee');
        $this->profile($workspace, $employee, 'Fictional leave requester');
        $manager = $this->member($workspace, 'manager');
        $outsider = $this->member($other, 'manager');
        $owner->update(['name' => 'Synthetic policy publisher']);
        $outsider->update(['name' => 'Foreign policy publisher']);
        $base = '/hr/workspaces/'.$workspace->id;
        $policy = ['effective_from' => '2027-01-04', 'grace_minutes' => 5, 'absent_after_minutes' => 30,
            'annual_leave_days' => 2, 'emergency_leave_days' => 2];
        $this->actingAs($employee, 'hr')->postJson($base.'/policy', $policy)->assertForbidden();
        $this->actingAs($owner, 'hr')->postJson($base.'/policy', array_replace($policy, ['absent_after_minutes' => 4]))
            ->assertUnprocessable()->assertJsonValidationErrors('absent_after_minutes');
        $this->post($base.'/policy', $policy)->assertRedirect($base.'/policy');
        $this->post($base.'/policy', $policy)->assertRedirect($base.'/policy');
        $version = HrPolicyVersion::query()->sole();
        $other->policyVersions()->create([
            'version' => 1,
            'effective_from' => '2027-01-04',
            'rules' => ['annual_leave_days' => 99],
            'created_by' => $outsider->id,
        ]);
        $this->get($base.'/policy')->assertOk()
            ->assertSee('Policy history')->assertSee('2027-01-04')->assertSee('2 days')
            ->assertSee('Synthetic policy publisher')
            ->assertDontSee('Foreign policy publisher')
            ->assertDontSee($owner->email);

        $leave = ['starts_on' => '2027-01-06', 'ends_on' => '2027-01-07', 'category' => 'annual', 'request_key' => (string) Str::uuid(),
            'employee_note' => 'Synthetic leave note', 'emergency' => '1'];
        $this->actingAs($employee, 'hr')->get($base.'/leave')->assertOk()
            ->assertSee('2027 annual leave balance: 2 calendar days.')
            ->assertSee('2027 emergency leave balance: 2 calendar days.');
        $this->post($base.'/leave', $leave)->assertRedirect($base.'/leave?view=mine');
        $this->post($base.'/leave', $leave)->assertRedirect();
        $record = HrLeaveRequest::query()->sole();
        $this->get($base.'/leave')->assertOk()
            ->assertSee('annual: 0, emergency: 2.')
            ->assertSee('2027 annual leave balance: 2 calendar days.');
        $this->postJson($base.'/leave', array_replace($leave, ['request_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->patchJson($base.'/leave/'.$record->id.'/review', ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($outsider, 'hr')->get($base.'/leave')->assertForbidden();
        $this->patchJson('/hr/workspaces/'.$other->id.'/leave/'.$record->id.'/review', ['decision' => 'approved'])->assertNotFound();
        $this->actingAs($manager, 'hr')->get($base.'/leave')->assertOk()->assertSee('Synthetic leave note')->assertSee('Emergency');
        $this->patch($base.'/leave/'.$record->id.'/review', ['decision' => 'approved'])->assertRedirect($base.'/leave');
        $this->patch($base.'/leave/'.$record->id.'/review', ['decision' => 'approved'])->assertRedirect();
        $this->assertSame($version->id, (int) $record->refresh()->policy_version_id);

        $this->actingAs($employee, 'hr')->get($base.'/leave')->assertOk()
            ->assertSee('2027 annual leave balance: 2 calendar days.')
            ->assertSee('2027 emergency leave balance: 0 calendar days.');
        $next = array_replace($leave, ['starts_on' => '2027-01-08', 'ends_on' => '2027-01-08',
            'request_key' => (string) Str::uuid(), 'emergency' => '0']);
        $this->post($base.'/leave', $next)->assertRedirect();
        $pending = HrLeaveRequest::query()->where('status', 'requested')->sole();
        $this->get($base.'/leave')->assertOk()
            ->assertSee('annual: 1, emergency: 0.')
            ->assertSee('2027 annual leave balance: 2 calendar days.');
        $this->actingAs($manager, 'hr')->patchJson($base.'/leave/'.$pending->id.'/review', ['decision' => 'approved'])
            ->assertRedirect();
        $this->assertSame('approved', $pending->refresh()->status);
        $tooMuch = array_replace($next, ['starts_on' => '2027-01-09', 'ends_on' => '2027-01-10',
            'request_key' => (string) Str::uuid()]);
        $this->actingAs($employee, 'hr')->post($base.'/leave', $tooMuch)->assertRedirect();
        $excess = HrLeaveRequest::query()->where('status', 'requested')->sole();
        $this->actingAs($manager, 'hr')->patchJson($base.'/leave/'.$excess->id.'/review', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertSame('requested', $excess->refresh()->status);
        $this->actingAs($employee, 'hr')->patch($base.'/leave/'.$excess->id.'/cancel')->assertRedirect();
        $this->patch($base.'/leave/'.$excess->id.'/cancel')->assertRedirect();
        $this->assertSame('cancelled', $excess->refresh()->status);
        $this->get($base.'/leave')->assertOk()
            ->assertSee('annual: 0, emergency: 0.')
            ->assertSee('2027 annual leave balance: 1 calendar day.');
        $this->patchJson($base.'/leave/'.$record->id.'/cancel')->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->actingAs($owner, 'hr')->postJson($base.'/leave', array_replace($next, [
            'request_key' => (string) Str::uuid(), 'category' => 'unpaid', 'emergency' => '1',
        ]))->assertUnprocessable()->assertJsonValidationErrors('emergency');
        $this->assertDatabaseMissing('hr_leave_requests', [
            'requested_by' => $owner->id, 'category' => 'unpaid', 'emergency' => true,
        ]);
        $this->actingAs($owner, 'hr')->post($base.'/leave', array_replace($next, ['request_key' => (string) Str::uuid(), 'category' => 'unpaid']))->assertRedirect();
        $own = HrLeaveRequest::query()->where('requested_by', $owner->id)->sole();
        $this->patchJson($base.'/leave/'.$own->id.'/review', ['decision' => 'approved'])->assertForbidden();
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

    public function test_leave_retry_must_keep_the_exact_employee_note(): void
    {
        $workspace = $this->workspace('Fictional leave retry office');
        $other = $this->workspace('Other leave retry office');
        $employee = $this->member($workspace, 'employee');
        $otherEmployee = $this->member($other, 'employee');
        $this->profile($workspace, $employee, 'First leave requester');
        $this->profile($other, $otherEmployee, 'Second leave requester');
        $base = '/hr/workspaces/'.$workspace->id.'/leave';
        $input = [
            'starts_on' => '2027-01-07', 'ends_on' => '2027-01-08', 'category' => 'unpaid',
            'request_key' => (string) Str::uuid(), 'employee_note' => '0042',
        ];

        $this->actingAs($employee, 'hr')->post($base, $input)->assertRedirect($base.'?view=mine');
        $this->post($base, array_replace($input, ['emergency' => '0']))->assertRedirect($base.'?view=mine');
        $this->postJson($base, array_replace($input, ['employee_note' => '42']))
            ->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->assertDatabaseCount('hr_leave_requests', 1);
        $this->assertDatabaseHas('hr_leave_requests', [
            'organization_id' => $workspace->id, 'request_key' => $input['request_key'], 'employee_note' => '0042',
        ]);

        $otherBase = '/hr/workspaces/'.$other->id.'/leave';
        $this->actingAs($otherEmployee, 'hr')->post($otherBase, array_replace($input, ['employee_note' => '42']))
            ->assertRedirect($otherBase.'?view=mine');
        $this->assertDatabaseCount('hr_leave_requests', 2);
        $this->assertDatabaseHas('hr_leave_requests', [
            'organization_id' => $other->id, 'request_key' => $input['request_key'], 'employee_note' => '42',
        ]);
    }

    public function test_field_duty_requires_an_enabled_policy_an_own_shift_and_a_separate_reviewer(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional field site');
        $other = $this->workspace('Unrelated site');
        $owner = $this->member($workspace, 'owner');
        $employee = $this->member($workspace, 'employee');
        $teammate = $this->member($workspace, 'employee');
        $outsider = $this->member($other, 'hr_admin');
        $profile = $this->profile($workspace, $employee, 'Fictional field employee');
        $base = '/hr/workspaces/'.$workspace->id;
        $assignment = ['employee_id' => $profile->id, 'work_date' => '2027-01-05', 'starts_at' => '09:00', 'ends_at' => '17:00'];
        $this->actingAs($owner, 'hr')->post($base.'/shifts', $assignment)->assertRedirect();
        $shift = HrShiftAssignment::query()->sole();
        $requestForm = $base.'/shifts/'.$shift->id.'/field-duty';
        $data = ['assignment_note' => 'Fictional offsite training', 'request_key' => (string) Str::uuid(), 'latitude' => '24.000000'];
        $this->actingAs($employee, 'hr')->get($requestForm)->assertOk()->assertDontSee('Submit request');
        $this->get($base)->assertOk()->assertDontSee('Request field duty');
        $this->postJson($requestForm, $data)->assertUnprocessable()->assertJsonValidationErrors('assignment_note');
        $this->actingAs($teammate, 'hr')->postJson($requestForm, $data)->assertNotFound();

        $policy = ['effective_from' => '2027-01-04', 'grace_minutes' => 5, 'absent_after_minutes' => 30, 'annual_leave_days' => 2, 'manual_field_duty' => '1'];
        $this->actingAs($owner, 'hr')->post($base.'/policy', $policy)->assertRedirect();
        $version = HrPolicyVersion::query()->sole();
        $this->actingAs($employee, 'hr')->get($requestForm)->assertOk()->assertSee('Submit request');
        $this->get($base)->assertOk()->assertSee('Request field duty');
        $this->post($requestForm, $data)->assertRedirect($base.'/field-duty');
        $this->post($requestForm, $data)->assertRedirect();
        $request = HrFieldDutyRequest::query()->sole();
        $review = '/field-duty/'.$request->id.'/review';
        $this->assertSame($version->id, (int) $request->policy_version_id);
        $this->assertSame($shift->starts_at_utc, $request->starts_at_utc);
        $this->assertSame($shift->ends_at_utc, $request->ends_at_utc);
        $this->assertArrayNotHasKey('latitude', $request->getAttributes());
        $this->postJson($requestForm, array_replace($data, ['request_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('assignment_note');
        $this->patchJson($base.$review, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($teammate, 'hr')->get($base.'/field-duty')->assertOk()->assertDontSee('Fictional offsite training');
        $this->actingAs($outsider, 'hr')->patchJson('/hr/workspaces/'.$other->id.$review, ['decision' => 'approved'])->assertNotFound();

        $this->actingAs($owner, 'hr')->postJson($base.'/shifts', array_replace($assignment, ['ends_at' => '18:00']))
            ->assertUnprocessable()->assertJsonValidationErrors('work_date');
        $this->get($base.'/field-duty')->assertOk()->assertSee('Fictional offsite training')->assertSee('Pending review');
        $decision = ['decision' => 'approved', 'decision_note' => 'Fictional review approved'];
        $this->patch($base.$review, $decision)->assertRedirect($base.'/field-duty');
        $this->patch($base.$review, $decision)->assertRedirect();
        $this->patchJson($base.$review, ['decision' => 'declined'])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertSame('approved', $request->refresh()->status);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->actingAs($employee, 'hr')->get($base.'/field-duty')->assertOk()->assertSee('Fictional review approved');
        $this->get($base)->assertOk()->assertSee('Field duty approved');
    }

    public function test_login_and_attendance_limits_isolate_accounts_on_the_same_network(): void
    {
        $workspace = $this->workspace('Fictional shared-network site');
        $first = $this->member($workspace, 'employee');
        $second = $this->member($workspace, 'employee');
        $input = ['workspace' => $workspace->id, 'email' => $first->email, 'password' => 'incorrect'];
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('/hr/login', $input)->assertUnprocessable();
        }
        $this->postJson('/hr/login', array_replace($input, ['email' => strtoupper($first->email), 'password' => 'password']))->assertTooManyRequests();
        $this->post('/hr/login', array_replace($input, ['email' => $second->email, 'password' => 'password']))->assertRedirect();

        $url = '/hr/workspaces/'.$workspace->id.'/shifts/500/punch';
        $punch = ['action' => 'check_in', 'request_key' => (string) Str::uuid()];
        $this->actingAs($first, 'hr');
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $this->postJson($url, $punch)->assertNotFound();
        }
        $this->postJson($url, $punch)->assertTooManyRequests();
        $this->actingAs($second, 'hr')->postJson($url, $punch)->assertNotFound();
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
