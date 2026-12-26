<?php

namespace Tests\Feature;

use App\Models\HrEmployee;
use App\Models\HrOrganization;
use App\Models\HrPayrollPeriod;
use App\Models\HrShiftAssignment;
use App\Models\User;
use App\Services\HrDastakProfile;
use App\Services\HrPayroll;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HrDastakPayrollTest extends TestCase
{
    use RefreshDatabase;

    private HrOrganization $office;
    private HrEmployee $employee;
    private User $owner;
    private User $admin;
    private array $profile;
    private string $movement;
    private string $salary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 07:00:00', 'UTC'));
        $this->office = HrOrganization::create(['name' => 'Fictional pay office', 'timezone' => 'Asia/Karachi']);
        $this->owner = User::factory()->create(['is_active' => true]);
        $this->admin = User::factory()->create(['is_active' => true]);
        foreach (['owner' => $this->owner, 'hr_admin' => $this->admin] as $role => $person) {
            $this->office->memberships()->create(['user_id' => $person->id, 'role' => $role, 'active' => true]);
        }
        $this->employee = $this->office->employees()->create(['employee_number' => 'O-1', 'full_name' => 'Sample staff',
            'status' => 'active', 'joined_on' => '2026-01-01']);
        $this->movement = bin2hex(random_bytes(32));
        $this->salary = bin2hex(random_bytes(32));
        $this->profile = [
            'organization_id' => $this->office->id, 'linked_company_id' => null, 'actor_id' => $this->owner->id,
            'automation' => true, 'payroll' => true, 'site' => 'TEST-01', 'source_id' => 'gate-01',
            'from' => '2026-11-01', 'until' => '2026-12-31',
            'token_sha256' => hash('sha256', $this->movement), 'salary_token_sha256' => hash('sha256', $this->salary),
            'bindings' => [['person' => 9, 'code' => 'C-9', 'employee_id' => $this->employee->id, 'number' => 'O-1']],
        ];
        $this->configure();
        HrShiftAssignment::create([
            'organization_id' => $this->office->id, 'employee_id' => $this->employee->id,
            'work_date' => '2026-11-20', 'starts_at_utc' => '2026-11-20 04:00:00',
            'ends_at_utc' => '2026-11-20 12:00:00', 'timezone' => 'Asia/Karachi',
            'grace_minutes' => 5, 'absent_after_minutes' => 30,
        ]);
        $this->attendance(false);
    }

    private function configure(): void
    {
        config(['dastak.profiles' => [$this->office->id => $this->profile]]);
    }

    private function header(): array
    {
        return array_intersect_key($this->profile, array_flip(['organization_id', 'linked_company_id', 'site', 'source_id']))
            + ['mapping_hash' => HrDastakProfile::mappingHash($this->profile)];
    }

    private function attendance(bool $void): void
    {
        $staff = $this->profile['bindings'][0] + ['day' => '2026-11-20'];
        $events = [
            $staff + ['direction' => 'IN', 'clock' => '08:59:00', 'action_id' => 1, 'voided' => false],
            $staff + ['direction' => 'OUT', 'clock' => '17:04:00', 'action_id' => 2, 'voided' => $void],
        ];
        foreach ([$events, []] as $batch) {
            $this->postJson('/api/hr/dastak/v1/sync', $this->header() + ['events' => $batch],
                ['Authorization' => 'Bearer '.$this->movement])->assertOk();
        }
    }

    private function item(int $revision = 2, bool $withdrawn = false): array
    {
        $values = ['basic' => 50000, 'allowances' => 2000, 'bonus' => 1100, 'overtime' => 500,
            'deductions' => 400, 'net' => 53200];
        return [
            'kind' => 'salary', 'person' => 9, 'employee_id' => $this->employee->id, 'period' => '2026-11',
            'revision' => $revision, 'fingerprint' => hash('sha256', 'test-'.$revision),
            'state' => $withdrawn ? 'withdrawn' : 'approved',
        ] + ($withdrawn ? array_fill_keys(array_keys($values), 0) : $values);
    }

    private function sendItem(array $item, ?string $token = null): TestResponse
    {
        ksort($item);
        $receipt = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
        return $this->postJson('/api/hr/dastak/v1/exchange', $this->header() + compact('item', 'receipt'),
            ['Authorization' => 'Bearer '.($token ?? $this->salary)]);
    }

    private function path(): string
    {
        return '/hr/workspaces/'.$this->office->id.'/payroll/'.$this->office->payrollPeriods()->sole()->id;
    }

    private function reviewed(): array
    {
        $data = $this->get($this->path())->assertOk()->assertSee('Dastak salary review')->viewData('dastak');
        return ['dastak_token' => $data['token'], 'version' => $this->office->payrollPeriods()->sole()->version];
    }

    public function test_december_rollover_needs_matching_extension_and_both_fresh_sweeps_for_one_payslip(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Karachi'));
        $heartbeat = fn () => $this->postJson('/api/hr/dastak/v1/sync', $this->header() + ['events' => []],
            ['Authorization' => 'Bearer '.$this->movement]);
        HrShiftAssignment::create([
            'organization_id' => $this->office->id, 'employee_id' => $this->employee->id,
            'work_date' => '2026-12-30', 'starts_at_utc' => '2026-12-30 04:00:00',
            'ends_at_utc' => '2026-12-30 12:00:00', 'timezone' => 'Asia/Karachi',
            'grace_minutes' => 5, 'absent_after_minutes' => 30,
        ]);
        $day = $this->profile['bindings'][0] + ['day' => '2026-12-30', 'voided' => false];
        $this->postJson('/api/hr/dastak/v1/sync', $this->header() + ['events' => [
            $day + ['direction' => 'IN', 'clock' => '08:59:00', 'action_id' => 3],
            $day + ['direction' => 'OUT', 'clock' => '17:04:00', 'action_id' => 4],
        ]], ['Authorization' => 'Bearer '.$this->movement])->assertOk();
        $salary = ['period' => '2026-12'] + $this->item();
        $complete = ['kind' => 'salary_complete'];
        $heartbeat()->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 4);
        $this->sendItem($complete)->assertOk();
        $this->sendItem($salary)->assertUnprocessable();

        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:00', 'Asia/Karachi'));
        $heartbeat()->assertForbidden();
        $this->sendItem($salary)->assertForbidden();
        $old = $this->profile;
        $this->profile['until'] = '2027-01-31';
        $extended = $this->profile;
        // Only the worker has changed its mapping.
        $heartbeat()->assertConflict();
        $this->sendItem($salary)->assertConflict();
        $this->configure();
        // Only HR has the extended window.
        $this->profile = $old;
        $heartbeat()->assertConflict();
        $this->sendItem($salary)->assertConflict();
        $this->profile = $extended;
        $this->sendItem($salary)->assertConflict();
        $this->assertDatabaseCount('hr_dastak_salaries', 0);
        $this->assertSame(0, $this->office->payrollPeriods()->count());

        $heartbeat()->assertOk();
        $this->assertNull(DB::table('hr_dastak_sources')->sole()->salary_complete_utc);
        $this->sendItem($salary)->assertOk();
        $this->sendItem($salary)->assertOk();
        $period = $this->office->payrollPeriods()->sole();
        $this->assertSame('2026-12-01', $period->month->toDateString());
        $this->assertFalse($period->isApproved());
        $line = $period->lines()->sole();
        $this->actingAs($this->admin, 'hr');
        $slip = $this->path().'/payslips/'.$line->id;
        $this->getJson($slip)->assertNotFound();
        $approval = $this->reviewed() + ['dastak_checked' => '1'];
        $this->postJson($this->path().'/approve', $approval)->assertUnprocessable();
        $this->sendItem($complete)->assertOk();
        $this->post($this->path().'/approve', $approval)->assertSessionHasNoErrors()->assertRedirect($this->path());
        $this->assertTrue($period->refresh()->isApproved());
        $this->sendItem($salary)->assertOk();
        $this->assertDatabaseCount('hr_dastak_salaries', 1);
        $this->assertSame($line->id, $this->office->payrollPeriods()->sole()->lines()->sole()->id);
        $this->get($slip)->assertOk()->assertSee('53200.00');
    }

    public function test_closed_month_prepares_once_requires_fresh_attestation_and_preserves_locked_payroll(): void
    {
        $this->assertDatabaseCount('hr_attendance_punches', 2);
        $this->sendItem($this->item())->assertOk();
        $this->sendItem($this->item())->assertOk();
        $this->assertDatabaseCount('hr_dastak_salaries', 1);
        $period = HrPayrollPeriod::query()->sole();
        $line = $period->lines()->sole();
        $this->assertSame(5320000, (int) $line->net_minor);
        $this->assertSame(40000, (int) $line->deductions_minor);
        $this->assertSame(2, $period->version);
        $this->assertFalse($period->isApproved());

        $this->actingAs($this->admin, 'hr');
        $this->get($this->path())->assertSee('Imported into draft')->assertSee('53,200');
        $data = $this->reviewed();
        $approval = $data + ['dastak_checked' => '1'];
        $this->postJson($this->path().'/approve', $approval)->assertUnprocessable();
        $this->sendItem(['kind' => 'salary_complete'])->assertOk();
        $this->postJson($this->path().'/approve', $data)->assertUnprocessable();
        $this->travel(181)->seconds();
        $this->postJson($this->path().'/approve', $approval)->assertUnprocessable();
        $this->postJson('/api/hr/dastak/v1/sync', $this->header() + ['events' => []],
            ['Authorization' => 'Bearer '.$this->movement])->assertOk();
        $this->postJson($this->path().'/approve', $approval)->assertUnprocessable();
        $this->sendItem(['kind' => 'salary_complete'])->assertOk();
        $this->post($this->path().'/approve', $approval)->assertRedirect($this->path());
        $this->assertTrue($period->refresh()->isApproved());
        $frozen = $period->getRawOriginal();
        $this->sendItem($this->item(3, true))->assertOk();
        $this->assertSame($frozen, $period->refresh()->getRawOriginal());
        $this->assertSame(5320000, (int) $line->refresh()->net_minor);
        $this->get($this->path())->assertSee('Check changes after approval.');
        $this->get($this->path().'/payslips/'.$line->id)->assertOk()->assertSee('53200.00');
    }

    public function test_manual_pay_survives_a_conflict_and_new_signoffs_invalidate_review_before_lock(): void
    {
        $hr = app(HrPayroll::class);
        $period = $hr->create($this->office->id, $this->owner->id, ['month' => '2026-11']);
        $hr->saveLine($this->office->id, $this->owner->id, $period->id, [
            'version' => 1, 'employee_id' => $this->employee->id, 'basic' => '1234.56', 'allowances' => '0',
            'overtime' => '0', 'bonus' => '0', 'deductions' => '0',
        ]);
        $this->sendItem($this->item())->assertOk();
        $this->sendItem(['kind' => 'salary_complete'])->assertOk();
        $this->assertSame(123456, (int) $period->lines()->sole()->net_minor);
        $this->actingAs($this->admin, 'hr');
        $resolve = $this->path().'/dastak/'.$this->employee->id;
        $review = $this->reviewed() + ['decision' => 'apply', 'reason' => 'Checked times and signed office pay.'];
        $this->postJson($resolve, $review)->assertForbidden();
        $this->postJson($this->path().'/approve', $review + ['dastak_checked' => 1])->assertUnprocessable();
        $this->actingAs($this->owner, 'hr')->post($resolve, $review)->assertRedirect($this->path());
        $this->assertSame(5320000, (int) $period->lines()->sole()->net_minor);
        $this->postJson($resolve, $review)->assertStatus(409);
        $before = $this->reviewed() + ['dastak_checked' => 1];
        $this->sendItem($this->item(3, true))->assertOk();
        $this->sendItem(['kind' => 'salary_complete'])->assertOk();
        $this->postJson($this->path().'/approve', $before)->assertUnprocessable();
        $this->postJson($this->path().'/approve', $this->reviewed() + ['dastak_checked' => 1])->assertUnprocessable();
        $this->postJson($resolve, $this->reviewed() + ['decision' => 'keep', 'reason' => 'Withdrawn'])->assertStatus(409);
        $this->sendItem($this->item(4))->assertOk();
        $this->sendItem(['kind' => 'salary_complete'])->assertOk();
        $this->post($resolve, $this->reviewed() + ['decision' => 'keep', 'reason' => 'Check complete.'])->assertRedirect();
        $this->post($this->path().'/approve', $this->reviewed() + ['dastak_checked' => 1])->assertRedirect($this->path());
        $this->assertTrue($period->refresh()->isApproved());
    }

    public function test_changed_movement_blocks_both_a_saved_and_a_new_unresolved_approval(): void
    {
        $this->sendItem($this->item())->assertOk();
        $this->actingAs($this->owner, 'hr');
        $approval = $this->reviewed() + ['dastak_checked' => 1];
        $this->attendance(true);
        $this->sendItem(['kind' => 'salary_complete'])->assertOk();
        $this->postJson($this->path().'/approve', $approval)->assertUnprocessable();
        $this->postJson($this->path().'/approve', $this->reviewed() + ['dastak_checked' => 1])->assertUnprocessable();
        $this->assertFalse($this->office->payrollPeriods()->sole()->isApproved());
    }

    public function test_separate_permission_closed_month_arithmetic_and_replay_are_enforced(): void
    {
        $item = $this->item();
        $this->sendItem($item, $this->movement)->assertUnauthorized();
        $this->sendItem(array_replace($item, ['net' => 12]))->assertUnprocessable();
        $this->sendItem(array_replace($item, ['basic' => '50000']))->assertUnprocessable();
        $this->sendItem(array_replace($item, ['period' => '2026-12']))->assertUnprocessable();
        $this->sendItem(array_replace($item, ['period' => '2026-10']))->assertForbidden();
        $this->sendItem(array_replace($item, ['employee_id' => $this->employee->id + 10]))->assertForbidden();
        $this->profile['actor_id'] = $this->admin->id;
        $this->configure();
        $this->sendItem($item)->assertForbidden();
        $this->assertDatabaseCount('hr_payroll_periods', 0);
        $this->profile['actor_id'] = $this->owner->id;
        $this->configure();
        $this->sendItem($item)->assertOk();
        $this->sendItem(array_replace($item, ['allowances' => 2001, 'net' => 53201]))->assertStatus(409);
        $this->sendItem($this->item(1))->assertStatus(409);
        DB::table('hr_organizations')->where('id', $this->office->id)->update(['paid_access_required' => true]);
        $this->sendItem($this->item(4))->assertForbidden();
        $this->assertDatabaseCount('hr_dastak_salaries', 1);
    }
}
