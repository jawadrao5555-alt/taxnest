<?php

namespace Tests\Feature;

use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrPayrollPeriod;
use App\Models\HrOrganization;
use App\Models\HrShiftAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HrPayrollTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_enters_salary_reviewer_locks_exact_version_and_export_uses_the_frozen_amounts(): void
    {
        $workspace = $this->workspace('Fictional payroll workspace');
        $owner = $this->member($workspace, 'owner');
        $reviewer = $this->member($workspace, 'hr_admin');
        $employee = $workspace->employees()->create(['employee_number' => '+S1', 'full_name' => '=Fictional employee']);
        $base = '/hr/workspaces/'.$workspace->id.'/payroll';
        $input = ['employee_id' => $employee->id, 'version' => 1, 'basic' => '50000.25',
            'allowances' => '2000.50', 'overtime' => '100.25', 'deductions' => '500.50', 'bonus' => '1000.25'];

        $this->actingAs($owner, 'hr')->get($base)->assertOk()->assertSee('Open a payroll draft');
        $this->post($base, ['month' => '2026-11'])->assertRedirect();
        $period = HrPayrollPeriod::query()->sole();
        $path = $base.'/'.$period->id;
        $this->post($base, ['month' => '2026-11'])->assertRedirect($path);
        $this->assertDatabaseCount('hr_payroll_periods', 1);
        $this->postJson($path.'/approve', ['version' => 1])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->postJson($path.'/lines', array_replace($input, ['deductions' => '90000']))
            ->assertUnprocessable()->assertJsonValidationErrors('deductions');
        $this->post($path.'/lines', $input)->assertRedirect($path);
        $line = $period->lines()->sole();
        $this->assertSame(5260075, (int) $line->net_minor);
        $this->get($path)->assertOk()->assertSee('52600.75')->assertDontSee('Download approved payroll CSV');
        $this->getJson($path.'/export')->assertNotFound();

        $this->actingAs($reviewer, 'hr')->get($path)->assertOk()->assertSee('Approve and lock this payroll')->assertDontSee('Save payroll line');
        $this->postJson($path.'/lines', $input)->assertForbidden();
        $this->postJson($path.'/approve', ['version' => 1])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->post($path.'/approve', ['version' => 2])->assertRedirect($path);
        $this->post($path.'/approve', ['version' => 2])->assertRedirect($path);
        $this->assertSame($reviewer->id, (int) $period->refresh()->approved_by);

        $this->actingAs($owner, 'hr')->postJson($path.'/lines', array_replace($input, ['version' => 2, 'basic' => '1']))
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->deleteJson($path.'/lines/'.$line->id, ['version' => 2])->assertUnprocessable();
        $employee->update(['full_name' => 'Renamed profile']);

        // An opted-in workspace without an eligible HR term keeps its approved history.
        \Illuminate\Support\Facades\DB::table('hr_organizations')->where('id', $workspace->id)
            ->update(['paid_access_required' => true]);
        $this->postJson('/hr/workspaces/'.$workspace->id.'/employees', [
            'employee_number' => 'NEW', 'full_name' => 'Protected employee',
        ])->assertForbidden();
        $frozenPayroll = $period->refresh()->getRawOriginal();
        $frozenLine = $line->refresh()->getRawOriginal();
        $this->get($path.'/payslips/'.$line->id)->assertOk()->assertSee('=Fictional employee')->assertDontSee('Renamed profile');
        $export = $this->get($path.'/export')->assertOk()->assertDownload('payroll-2026-11.csv');
        $this->assertStringContainsString('no-store', $export->headers->get('Cache-Control'));
        $this->assertStringContainsString("'+S1,\"'=Fictional employee\",50000.25,2000.50,100.25,500.50,1000.25,52600.75,PKR", $export->streamedContent());
        $this->assertSame($frozenPayroll, $period->refresh()->getRawOriginal());
        $this->assertSame($frozenLine, $line->refresh()->getRawOriginal());
    }

    public function test_rejected_payroll_input_is_only_restored_on_the_submitted_draft_version(): void
    {
        $workspace = $this->workspace('Fictional payroll workspace');
        $owner = $this->member($workspace, 'owner');
        $employee = $workspace->employees()->create(['employee_number' => 'S1', 'full_name' => 'Fictional employee']);
        $base = '/hr/workspaces/'.$workspace->id.'/payroll';
        $this->actingAs($owner, 'hr')->post($base, ['month' => '2026-11'])->assertRedirect();
        $period = HrPayrollPeriod::query()->sole();
        $path = $base.'/'.$period->id;
        $input = ['employee_id' => (string) $employee->id, 'version' => '1', 'basic' => '51000.25',
            'allowances' => '0', 'overtime' => '0', 'deductions' => '0', 'bonus' => '0'];
        $this->post($path.'/lines', $input)->assertRedirect($path);

        $stale = array_replace($input, ['basic' => '12345.67']);
        $this->from($path)->post($path.'/lines', $stale)
            ->assertRedirect($path)->assertSessionHasErrors('version');
        $this->get($path)->assertOk()
            ->assertSee('name="version" value="2"', false)
            ->assertSee('value="51000.25"', false)
            ->assertDontSee('value="12345.67"', false)
            ->assertDontSee('option value="'.$employee->id.'" selected', false);

        $invalid = array_replace($input, ['version' => '2', 'basic' => '41234.56', 'deductions' => '60000']);
        $this->from($path)->post($path.'/lines', $invalid)
            ->assertRedirect($path)->assertSessionHasErrors('deductions');
        $this->get($path)->assertOk()
            ->assertSee('value="41234.56"', false)
            ->assertSee('option value="'.$employee->id.'" selected', false);
        $this->assertSame(2, (int) $period->refresh()->version);
        $this->assertSame(5100025, (int) $period->lines()->sole()->basic_minor);
    }

    public function test_only_the_approved_recipient_can_read_their_payslip_and_ids_never_cross_workspaces(): void
    {
        $first = $this->workspace('First fictional workspace');
        $second = $this->workspace('Second fictional workspace');
        $owner = $this->member($first, 'owner');
        $recipient = $this->member($first, 'employee');
        $colleague = $this->member($first, 'employee');
        $otherOwner = $this->member($second, 'owner');
        $employee = $first->employees()->create(['employee_number' => 'E1', 'full_name' => 'Recipient fixture', 'user_id' => $recipient->id]);
        $foreign = $second->employees()->create(['employee_number' => 'F1', 'full_name' => 'Foreign fixture']);
        $base = '/hr/workspaces/'.$first->id;

        $this->actingAs($owner, 'hr')->post($base.'/payroll', ['month' => '2026-10'])->assertRedirect();
        $period = $first->payrollPeriods()->sole();
        $path = $base.'/payroll/'.$period->id;
        $input = ['employee_id' => $foreign->id, 'version' => 1, 'basic' => '1500', 'allowances' => '0', 'overtime' => '0', 'deductions' => '0', 'bonus' => '0'];
        $this->postJson($path.'/lines', $input)->assertNotFound();
        $this->post($path.'/lines', array_replace($input, ['employee_id' => $employee->id]))->assertRedirect($path);
        $line = $period->lines()->sole();
        $ownPath = $base.'/payslips/'.$period->id.'/'.$line->id;

        $this->actingAs($recipient, 'hr')->get($base.'/payslips')->assertOk()->assertSee('No approved payslips yet.');
        $this->getJson($ownPath)->assertNotFound();
        $this->getJson($path)->assertForbidden();
        $this->actingAs($owner, 'hr')->post($path.'/approve', ['version' => 2])->assertRedirect($path);
        $this->actingAs($recipient, 'hr')->get($base.'/payslips')->assertOk()->assertSee('October 2026 payslip');
        $this->get($ownPath)->assertOk()->assertSee('1500.00');
        $employee->update(['user_id' => $colleague->id]);
        $this->actingAs($colleague, 'hr')->get($base.'/payslips')->assertOk()->assertSee('No approved payslips yet.');
        $this->getJson($ownPath)->assertNotFound();
        $this->actingAs($otherOwner, 'hr')->getJson($path.'/export')->assertForbidden();
        $this->getJson('/hr/workspaces/'.$second->id.'/payroll/'.$period->id.'/export')->assertNotFound();
        $this->actingAs($recipient, 'hr')->get($ownPath)->assertOk()->assertSee('Recipient fixture');
        $first->memberships()->where('user_id', $recipient->id)->update(['active' => false]);
        $this->getJson($ownPath)->assertForbidden();
    }

    public function test_annual_bonus_review_uses_corrected_attendance_field_duty_and_tenant_scoped_leave(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 00:00:00', 'UTC'));
        $workspace = $this->workspace('Fictional annual bonus workspace');
        $other = $this->workspace('Foreign annual bonus workspace');
        $owner = $this->member($workspace, 'owner');
        $reviewer = $this->member($workspace, 'hr_admin');
        $manager = $this->member($workspace, 'manager');
        $employee = $workspace->employees()->create(['employee_number' => 'B1', 'full_name' => 'Bonus candidate']);
        $foreignEmployee = $other->employees()->create(['employee_number' => 'F1', 'full_name' => 'Foreign employee']);
        $base = '/hr/workspaces/'.$workspace->id.'/payroll';

        $first = $this->shift($workspace, $employee, '2025-01-02');
        $first->punches()->create([
            'organization_id' => $workspace->id, 'actor_user_id' => $owner->id, 'request_key' => (string) Str::uuid(),
            'action' => 'check_in', 'occurred_at_utc' => '2025-01-02 04:10:00',
        ]);
        $first->punches()->create([
            'organization_id' => $workspace->id, 'actor_user_id' => $owner->id, 'request_key' => (string) Str::uuid(),
            'action' => 'check_out', 'occurred_at_utc' => '2025-01-02 12:00:00',
        ]);
        $first->corrections()->create([
            'organization_id' => $workspace->id, 'requested_by' => $owner->id, 'request_key' => (string) Str::uuid(),
            'action' => 'check_in', 'corrected_at_utc' => '2025-01-02 04:05:00', 'reason' => 'Synthetic correction',
            'status' => 'approved', 'decided_by' => $reviewer->id, 'decided_at_utc' => '2025-01-02 12:05:00',
        ]);
        $second = $this->shift($workspace, $employee, '2025-01-03');
        $second->fieldDutyRequests()->create([
            'organization_id' => $workspace->id, 'requested_by' => $owner->id, 'request_key' => (string) Str::uuid(),
            'starts_at_utc' => $second->starts_at_utc, 'ends_at_utc' => $second->ends_at_utc,
            'timezone' => $workspace->timezone, 'assignment_note' => 'Synthetic field duty',
            'status' => 'approved', 'decided_by' => $reviewer->id, 'decided_at_utc' => '2025-01-03 12:05:00',
        ]);
        $this->shift($other, $foreignEmployee, '2025-01-02');

        $this->actingAs($owner, 'hr')->post($base, ['month' => '2025-12'])->assertRedirect();
        $period = $workspace->payrollPeriods()->sole();
        $path = $base.'/'.$period->id;
        $this->get($path)->assertOk()->assertSee('Annual perfect-attendance bonus review')
            ->assertSee('2 / 2')->assertSee('Passes recorded checks')->assertSee('It makes no automatic payroll change')
            ->assertDontSee('Foreign employee');
        $this->assertDatabaseCount('hr_payroll_lines', 0);

        HrLeaveRequest::create([
            'organization_id' => $workspace->id, 'employee_id' => $employee->id, 'requested_by' => $owner->id,
            'request_key' => (string) Str::uuid(), 'starts_on' => '2025-01-02', 'ends_on' => '2025-01-02',
            'category' => 'annual', 'status' => 'approved', 'decided_by' => $reviewer->id,
            'decided_at_utc' => '2025-01-01 12:00:00',
        ]);
        $this->get($path)->assertOk()->assertSee('Does not pass recorded checks')->assertSee('Approved leave: 1');
        $this->assertDatabaseCount('hr_payroll_lines', 0);
        $this->actingAs($manager, 'hr')->get($path)->assertForbidden();
    }

    private function workspace(string $name): HrOrganization
    {
        return HrOrganization::create(['name' => $name, 'timezone' => 'Asia/Karachi']);
    }

    private function member(HrOrganization $workspace, string $role): User
    {
        $member = User::factory()->create(['is_active' => true]);
        $workspace->memberships()->create(['user_id' => $member->id, 'role' => $role, 'active' => true]);

        return $member;
    }

    private function shift(HrOrganization $workspace, HrEmployee $employee, string $date): HrShiftAssignment
    {
        return HrShiftAssignment::create([
            'organization_id' => $workspace->id,
            'employee_id' => $employee->id,
            'work_date' => $date,
            'starts_at_utc' => $date.' 04:00:00',
            'ends_at_utc' => $date.' 12:00:00',
            'timezone' => $workspace->timezone,
            'grace_minutes' => 5,
            'absent_after_minutes' => 30,
        ]);
    }

    public function test_six_views_payroll_recovery_is_scoped_to_workspace_and_recipient(): void
    {
        $first = $this->workspace('First fictional workspace');
        $second = $this->workspace('Second fictional workspace');
        $owner = $this->member($first, 'owner');
        $recipient = $this->member($first, 'employee');
        $colleague = $this->member($first, 'employee');
        $otherOwner = $this->member($second, 'owner');
        $employee = $first->employees()->create(['employee_number' => 'E1', 'full_name' => 'Recipient fixture', 'user_id' => $recipient->id]);
        $foreign = $second->employees()->create(['employee_number' => 'F1', 'full_name' => 'Foreign fixture']);
        $base = '/hr/workspaces/'.$first->id;

        $this->actingAs($owner, 'hr')->get($base.'/payroll?page=2')->assertOk()
            ->assertSeeText('No payroll periods yet.')->assertDontSeeText('Go to first page');
        $this->post($base.'/payroll', ['month' => '2026-10'])->assertRedirect();
        $period = $first->payrollPeriods()->sole();
        $path = $base.'/payroll/'.$period->id;
        $input = ['employee_id' => $foreign->id, 'version' => 1, 'basic' => '1500', 'allowances' => '0', 'overtime' => '0', 'deductions' => '0', 'bonus' => '0'];
        $this->postJson($path.'/lines', $input)->assertNotFound();
        $this->post($path.'/lines', array_replace($input, ['employee_id' => $employee->id]))->assertRedirect($path);
        $line = $period->lines()->sole();
        $ownPath = $base.'/payslips/'.$period->id.'/'.$line->id;

        $index = $this->get($base.'/payroll?page=2')->assertOk()->assertSeeText('No payroll periods on this page.')
            ->assertDontSeeText('No payroll periods yet.');
        $link = $index->viewData('periods')->url(1);
        $this->assertSame(url($base.'/payroll').'?page=1', $link);
        $index->assertSee('href="'.e($link).'">Go to first page</a>', false);
        $this->get($link)->assertOk()->assertSeeText('October 2026')->assertDontSeeText('Go to first page');
        $self = $base.'/payslips?page=2';
        $this->actingAs($recipient, 'hr')->get($self)->assertOk()
            ->assertSeeText('No approved payslips yet.')->assertDontSeeText('Go to first page');
        $this->getJson($base.'/payroll?page=2')->assertForbidden();
        $this->actingAs($owner, 'hr')->post($path.'/approve', ['version' => 2])->assertRedirect($path);
        $page = $this->actingAs($recipient, 'hr')->get($self)->assertOk()
            ->assertSeeText('No approved payslips on this page.')->assertDontSeeText('No approved payslips yet.');
        $link = $page->viewData('payslips')->url(1);
        $this->assertSame(url($base.'/payslips').'?page=1', $link);
        $page->assertSee('href="'.e($link).'">Go to first page</a>', false);
        $this->get($link)->assertOk()->assertSeeText('October 2026 payslip')->assertSee(url($ownPath));
        $this->actingAs($colleague, 'hr')->get($self)->assertOk()
            ->assertSeeText('No approved payslips yet.')->assertDontSeeText('Go to first page');
        $this->getJson($ownPath)->assertNotFound();
        $this->actingAs($otherOwner, 'hr')->getJson($link)->assertForbidden();
    }
}
