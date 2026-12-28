<?php

namespace Tests\Feature;

use App\Models\HrEmployee;
use App\Models\HrOrganization;
use App\Models\HrShiftAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HrAttendanceCorrectionPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_page_recovers_only_visible_attendance_corrections(): void
    {
        $local = $this->workspace('Local fixture');
        $other = $this->workspace('Other fixture');
        $employee = $this->member($local, 'employee');
        $peer = $this->member($local, 'employee');
        $reviewer = $this->member($local, 'hr_admin');
        $manager = $this->member($local, 'manager');
        $foreign = $this->member($other, 'employee');
        $outside = $this->member($other, 'hr_admin');
        $idle = $this->member($local, 'employee');
        $staff = [];
        for ($i = 1; $i <= 27; $i++) {
            $actor = $i === 27 ? $foreign : ($i === 1 ? $employee : $peer);
            $workspace = $actor === $foreign ? $other : $local;
            $staff[$actor->id] ??= $workspace->employees()->create([
                'employee_number' => 'EMP'.$i, 'user_id' => $actor->id, 'full_name' => 'Fixture '.$i,
            ]);
            $date = sprintf('2025-01-%02d', $i);
            $shift = $this->shift($workspace, $staff[$actor->id], $date);
            $shift->corrections()->create([
                'organization_id' => $workspace->id, 'requested_by' => $actor->id,
                'request_key' => (string) Str::uuid(), 'status' => 'requested',
                'action' => 'check_in', 'corrected_at_utc' => $date.' 04:05:00',
                'reason' => $i === 27 ? 'Outside tenant' : ($i === 1 ? 'Own <row>' : 'Peer row '.$i),
            ]);
        }

        $url = route('hr.attendance-corrections.index', ['organization' => $local->id]);
        $first = $url.'?page=1';
        $anchor = 'href="'.e($first).'">Go to first page</a>';
        $this->actingAs($idle, 'hr')->get($url.'?page=2')->assertOk()
            ->assertSeeText('No attendance corrections.')->assertDontSeeText('Go to first page');
        $mine = $this->actingAs($employee, 'hr')->get($url.'?page=2')->assertOk()
            ->assertSeeText('No attendance corrections on this page.')->assertSee($anchor, false);
        $this->assertSame(1, $mine->viewData('rows')->total());
        $this->get($first)->assertOk()->assertSee('Own <row>')->assertDontSee('Own <row>', false)
            ->assertDontSeeText('Peer row')->assertDontSeeText('Outside tenant')->assertDontSeeText('Approve correction');
        $team = $this->actingAs($reviewer, 'hr')->get($url.'?page=2')->assertOk()
            ->assertSee('Own <row>')->assertSeeText('Approve correction')->assertDontSeeText('Go to first page');
        $this->assertSame(26, $team->viewData('rows')->total());
        $this->assertCount(1, $team->viewData('rows')->items());
        $this->get($url.'?page=3')->assertOk()->assertSee($anchor, false);
        $this->get($first)->assertOk()->assertSeeText('Peer row 26')->assertDontSeeText('Outside tenant');
        foreach ([$manager, $outside] as $denied) {
            $this->actingAs($denied, 'hr')->getJson($first)->assertForbidden();
        }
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
}
