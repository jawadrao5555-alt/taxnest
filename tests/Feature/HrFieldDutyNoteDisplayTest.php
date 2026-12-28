<?php

namespace Tests\Feature;

use App\Models\HrEmployee;
use App\Models\HrOrganization;
use App\Models\HrShiftAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HrFieldDutyNoteDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_decision_note_is_visible_only_in_scoped_field_duty_rows(): void
    {
        $local = $this->workspace('Local fixture');
        $other = $this->workspace('Other fixture');
        $employee = $this->member($local, 'employee');
        $peer = $this->member($local, 'employee');
        $reviewer = $this->member($local, 'hr_admin');
        $manager = $this->member($local, 'manager');
        $foreign = $this->member($other, 'employee');
        $outside = $this->member($other, 'hr_admin');
        $rows = [
            [$employee, 'approved', '0'], [$employee, 'declined', '0'],
            [$employee, 'approved', null], [$employee, 'declined', ''],
            [$employee, 'approved', '00'], [$employee, 'declined', '<b>&'],
            [$peer, 'approved', 'Peer only'], [$foreign, 'approved', 'Other tenant'],
        ];
        $staff = [];
        foreach ($rows as $i => [$actor, $status, $note]) {
            $workspace = $actor === $foreign ? $other : $local;
            $staff[$actor->id] ??= $workspace->employees()->create([
                'employee_number' => 'E'.$i, 'full_name' => 'Fixture '.$i, 'user_id' => $actor->id,
            ]);
            $shift = $this->shift($workspace, $staff[$actor->id], '2025-01-0'.($i + 1));
            $shift->fieldDutyRequests()->create([
                'organization_id' => $workspace->id, 'requested_by' => $actor->id,
                'request_key' => (string) Str::uuid(), 'starts_at_utc' => $shift->starts_at_utc,
                'ends_at_utc' => $shift->ends_at_utc, 'timezone' => $workspace->timezone,
                'assignment_note' => 'Synthetic duty '.$i, 'status' => $status,
                'decision_note' => $note, 'decided_at_utc' => '2025-01-09 12:05:00',
                'decided_by' => $workspace === $other ? $outside->id : $reviewer->id,
            ]);
        }
        $url = route('hr.field-duty.index', ['organization' => $local->id]);
        foreach ([$employee, $reviewer] as $reader) {
            $page = $this->actingAs($reader, 'hr')->get($url)->assertOk()
                ->assertDontSeeText('Other tenant')->assertDontSeeText('Synthetic duty 7')
                ->assertDontSee('name="decision"', false)->assertDontSee('<b>&', false);
            $this->assertSame($reader === $employee ? 6 : 7, $page->viewData('requests')->total());
            if ($reader === $employee) {
                $page->assertDontSeeText('Peer only')->assertDontSeeText('Synthetic duty 6');
            } else {
                $page->assertSeeText('Peer only');
            }
            foreach (array_slice($rows, 0, 6) as $i => [, $status, $note]) {
                $expected = '<p>'.ucfirst($status).'</p>';
                if ($note !== null && $note !== '') {
                    $expected .= '<p>'.e($note).'</p>';
                }
                $this->assertStringContainsString('<td>Synthetic duty '.$i.'</td><td>'.$expected.'</td>',
                    preg_replace('/>\s+</', '><', $page->getContent()));
            }
        }
        foreach ([$manager, $outside] as $denied) {
            $this->actingAs($denied, 'hr')->getJson($url)->assertForbidden();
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
