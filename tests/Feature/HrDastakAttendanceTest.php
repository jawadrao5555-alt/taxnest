<?php

namespace Tests\Feature;

use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrOrganization;
use App\Models\HrShiftAssignment;
use App\Models\User;
use App\Services\HrAttendance;
use App\Services\HrDastakProfile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HrDastakAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-30';

    private HrOrganization $office;
    private HrEmployee $employee;
    private HrShiftAssignment $shift;
    private User $owner;
    private string $token;
    private array $profile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 07:00:00', 'UTC'));
        $this->office = HrOrganization::create(['name' => 'Posting fixture', 'timezone' => 'Asia/Karachi']);
        $this->owner = User::factory()->create(['is_active' => true]);
        $this->office->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner', 'active' => true]);
        $this->employee = $this->office->employees()->create([
            'employee_number' => 'EMP-11', 'full_name' => 'Fictional employee', 'status' => 'active', 'joined_on' => '2026-01-01',
        ]);
        $this->shift = $this->schedule(self::DAY);
        $this->token = bin2hex(random_bytes(32));
        $this->profile = [
            'organization_id' => $this->office->id, 'linked_company_id' => null,
            'site' => 'TEST', 'source_id' => 'room', 'from' => '2026-11-01', 'until' => '2026-12-31',
            'token_sha256' => hash('sha256', $this->token), 'automation' => true, 'actor_id' => $this->owner->id,
            'bindings' => [['person' => 1, 'code' => 'P1', 'employee_id' => $this->employee->id, 'number' => 'EMP-11']],
        ];
    }

    public function test_live_arrival_then_temporary_out_then_final_checkout_posts_only_two_auditable_punches(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::DAY.' 04:12:00', 'UTC'));
        $arrival = $this->event(1, '09:12:00');
        $this->sync([$arrival])->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->sync()->assertOk();
        $punch = $this->shift->punches()->sole();
        $this->assertSame('check_in', $punch->action);
        $this->assertSame(self::DAY.' 04:12:00', $punch->occurred_at_utc);
        $this->assertSame($this->owner->id, (int) $punch->actor_user_id);
        $this->assertSame('Late by 12 min', app(HrAttendance::class)->status($this->shift));
        $this->travelTo(CarbonImmutable::parse(self::DAY.' 07:30:00', 'UTC'));
        $trip = $this->event(2, '12:30:00', 'OUT');
        $this->sync([$trip])->assertOk();
        $this->sync()->assertOk();
        $this->assertSame('out', $this->dashboard()['position']);
        $this->assertDatabaseCount('hr_attendance_punches', 1);

        $this->travelTo(CarbonImmutable::parse(self::DAY.' 12:05:00', 'UTC'));
        $return = $this->event(3, '12:35:00');
        $exit = $this->event(4, '17:05:00', 'OUT');
        // Out-of-order delivery cannot post the final punch before a complete cycle.
        $this->sync([$exit])->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 1);
        $this->sync([$return])->assertOk();
        $this->sync()->assertOk();
        $snapshot = DB::table('hr_attendance_punches')->orderBy('id')->get()->toJson();
        $this->sync([$arrival, $trip, $return, $exit])->assertOk();
        $this->sync()->assertOk();
        $this->sync()->assertOk();
        $this->assertSame($snapshot, DB::table('hr_attendance_punches')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('hr_attendance_punches', 2);
        $this->assertDatabaseHas('hr_attendance_punches', ['action' => 'check_out', 'occurred_at_utc' => self::DAY.' 12:05:00']);
        $this->assertDatabaseHas('hr_dastak_days', [
            'state' => 'recorded', 'check_in_punch_id' => $punch->id,
            'check_out_event_id' => DB::table('hr_dastak_events')->where('action_id', 4)->value('id'),
        ]);
        $row = $this->dashboard();
        $this->assertTrue($row['autoIn'] && $row['autoOut']);
        $this->assertSame('match', $row['state']);
        $this->assertSame(300, $row['away']);
        $this->assertDatabaseCount('hr_payroll_lines', 0);
    }

    public function test_no_duplicate_or_replacement_of_conflicting_manual_punch(): void
    {
        $this->shift->punches()->create([
            'organization_id' => $this->office->id, 'actor_user_id' => $this->owner->id, 'request_key' => (string) Str::uuid(),
            'action' => 'check_in', 'occurred_at_utc' => self::DAY.' 03:57:00',
        ]);
        $this->postDay();
        $this->assertSame(self::DAY.' 03:57:00', $this->shift->punches()->sole()->occurred_at_utc);
        $this->assertSame('review', $this->dashboard()['autoState']);
    }

    public function test_void_or_replayed_departure_keeps_official_history_and_requests_hr_review(): void
    {
        $this->postDay();
        $this->assertDatabaseCount('hr_attendance_punches', 2);
        $exit = $this->event(2, '17:00:00', 'OUT');
        $this->sync([array_replace($exit, ['voided' => true])])->assertOk();
        $this->sync()->assertOk();
        $this->sync([$exit])->assertOk();
        $this->sync()->assertOk();
        $row = $this->dashboard();
        $this->assertSame('review', $row['state']);
        $this->assertSame('review', $row['autoState']);
        $this->assertNull($row['last']);
        $this->assertSame('17:00:00', $row['hrOut']);
        $this->assertDatabaseCount('hr_attendance_punches', 2);
    }

    public function test_an_unpaired_lunch_is_never_the_final_exit_even_after_shift_end(): void
    {
        $this->sync([$this->event(1, '09:00:00'), $this->event(2, '12:00:00', 'OUT')])->assertOk();
        $this->sync()->assertOk();
        $this->assertSame('check_in', $this->shift->punches()->sole()->action);
        $this->assertSame('review', $this->dashboard()['state']);
    }

    public function test_malformed_or_overnight_days_do_not_block_another_shift(): void
    {
        $this->schedule('2026-11-29')->update(['ends_at_utc' => self::DAY.' 01:00:00']);
        $other = $this->schedule('2026-11-28');
        $this->sync([
            $this->event(1, '09:01:00'), $this->event(2, '09:05:00'),
            $this->event(3, '09:00:00', 'IN', '2026-11-29'),
            $this->event(4, '09:01:00', 'IN', '2026-11-28'),
        ])->assertOk();
        $this->sync()->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 1);
        $this->assertSame('check_in', $other->punches()->sole()->action);
        $this->assertSame(2, DB::table('hr_dastak_days')->where('state', 'review')->count());
    }

    public function test_existing_corrections_leave_and_field_assignments_are_protected(): void
    {
        $request = ['organization_id' => $this->office->id, 'requested_by' => $this->owner->id, 'status' => 'requested'];
        $this->shift->corrections()->create($request + [
            'request_key' => (string) Str::uuid(), 'action' => 'check_in',
            'corrected_at_utc' => self::DAY.' 04:00:00', 'reason' => 'Fixture',
        ]);
        $this->schedule('2026-11-29');
        HrLeaveRequest::create($request + [
            'employee_id' => $this->employee->id, 'request_key' => (string) Str::uuid(),
            'starts_on' => '2026-11-29', 'ends_on' => '2026-11-29', 'category' => 'annual',
        ]);
        $this->schedule('2026-11-28')->fieldDutyRequests()->create($request + [
            'request_key' => (string) Str::uuid(), 'starts_at_utc' => '2026-11-28 04:00:00',
            'ends_at_utc' => '2026-11-28 12:00:00', 'timezone' => 'Asia/Karachi', 'assignment_note' => 'Fixture',
        ]);
        $this->sync([
            $this->event(1, '09:00:00'), $this->event(2, '09:00:00', 'IN', '2026-11-29'),
            $this->event(3, '09:00:00', 'IN', '2026-11-28'),
        ])->assertOk();
        $this->sync()->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertSame(3, DB::table('hr_dastak_days')->where('state', 'review')->count());
    }

    public function test_locked_payroll_month_prevents_late_attendance_posting(): void
    {
        $this->office->payrollPeriods()->create([
            'month' => '2026-11-01', 'created_by' => $this->owner->id,
            'approved_by' => $this->owner->id, 'approved_at_utc' => '2026-12-01 05:00:00',
        ]);
        $this->postDay();
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertStringContainsString('locked', $this->dashboard()['autoReason']);
    }

    public function test_rechecking_the_configured_reviewer_prevents_cross_tenant_or_revoked_authority(): void
    {
        $this->sync([$this->event(1, '09:00:00')])->assertOk();
        $other = HrOrganization::create(['name' => 'Other fixture', 'timezone' => 'Asia/Karachi']);
        $user = User::factory()->create(['is_active' => true]);
        $other->memberships()->create(['user_id' => $user->id, 'role' => 'owner', 'active' => true]);
        $this->profile['actor_id'] = $user->id;
        $this->sync()->assertForbidden();
        $this->profile['actor_id'] = $this->owner->id;
        $this->office->memberships()->update(['active' => false]);
        $this->sync()->assertForbidden();
        $this->assertDatabaseHas('hr_dastak_sources', ['last_complete_utc' => null]);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->office->memberships()->update(['active' => true]);
        $this->sync()->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 1);
    }

    public function test_prior_comparison_data_needs_explicit_backfill_and_respects_the_start_date(): void
    {
        $this->profile['automation'] = false;
        $this->schedule('2026-11-29');
        $this->sync([$this->event(9, '09:00:00', 'IN', '2026-11-29')])->assertOk();
        $this->postDay();
        $this->profile['automation'] = true;
        $this->sync()->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->profile['automation_from'] = self::DAY;
        $this->sync()->assertOk();
        $this->sync()->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 2);
        $this->assertDatabaseCount('hr_dastak_days', 1);
        $this->assertSame('match', $this->dashboard()['state']);
    }

    public function test_a_different_person_code_cannot_adopt_previous_evidence(): void
    {
        $this->profile['automation'] = false;
        $this->postDay();
        $this->profile['automation'] = true;
        $this->profile['automation_from'] = self::DAY;
        $this->profile['bindings'][0]['code'] = 'P2';
        $this->sync()->assertOk();
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertSame('review', $this->dashboard()['autoState']);
    }

    private function schedule(string $day): HrShiftAssignment
    {
        return HrShiftAssignment::create([
            'organization_id' => $this->office->id, 'employee_id' => $this->employee->id, 'work_date' => $day,
            'starts_at_utc' => $day.' 04:00:00', 'ends_at_utc' => $day.' 12:00:00',
            'timezone' => 'Asia/Karachi', 'grace_minutes' => 5, 'absent_after_minutes' => 30,
        ]);
    }

    private function event(int $id, string $clock, string $direction = 'IN', string $day = self::DAY): array
    {
        return $this->profile['bindings'][0] + [
            'action_id' => $id, 'day' => $day, 'clock' => $clock, 'direction' => $direction, 'voided' => false,
        ];
    }

    private function postDay(): void
    {
        $this->sync([$this->event(1, '09:00:00'), $this->event(2, '17:00:00', 'OUT')])->assertOk();
        $this->sync()->assertOk();
    }

    private function sync(array $events = []): TestResponse
    {
        config(['dastak.profiles' => [$this->office->id => $this->profile]]);
        return $this->postJson('/api/hr/dastak/v1/sync', [
            'organization_id' => $this->office->id, 'linked_company_id' => null,
            'site' => 'TEST', 'source_id' => 'room', 'mapping_hash' => HrDastakProfile::mappingHash($this->profile),
            'events' => $events,
        ], ['Authorization' => 'Bearer '.$this->token]);
    }

    private function dashboard(): array
    {
        $url = route('hr.dastak.index', ['organization' => $this->office->id, 'day' => self::DAY]);
        $response = $this->actingAs($this->owner, 'hr')->get($url)->assertOk();
        return $response->viewData('rows')[$this->employee->id];
    }
}
