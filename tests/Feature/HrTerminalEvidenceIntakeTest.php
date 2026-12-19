<?php

namespace Tests\Feature;

use App\Models\HrOrganization;
use App\Models\User;
use App\Services\HrTerminalEvidenceIntake;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

final class HrTerminalEvidenceIntakeTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_import_is_scoped_idempotent_and_never_creates_a_punch_or_payroll_line(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'UTC'));
        $site = HrOrganization::create(['name' => 'Fictional reviewed terminal site', 'timezone' => 'UTC', 'status' => 'active']);
        $foreign = HrOrganization::create(['name' => 'Fictional other site', 'timezone' => 'UTC', 'status' => 'active']);
        $owner = $this->member($site, 'owner');
        $viewer = $this->member($site, 'manager');
        $reviewer = $this->member($site, 'hr_admin');
        $otherOwner = $this->member($foreign, 'owner');
        $otherReviewer = $this->member($foreign, 'hr_admin');
        $employee = $site->employees()->create(['employee_number' => 'E01', 'full_name' => 'Fictional employee', 'status' => 'active']);
        $otherEmployee = $foreign->employees()->create(['employee_number' => 'E01', 'full_name' => 'Fictional foreign employee', 'status' => 'active']);
        $approved = ['enabled' => true, 'reviewed_by' => $reviewer->id, 'reviewed_at_utc' => '2027-01-04 10:00:00'];
        $terminalId = DB::table('hr_reviewed_terminals')->insertGetId($approved + [
            'organization_id' => $site->id, 'terminal_reference' => 'fictional-terminal-1',
        ]);
        $foreignTerminal = DB::table('hr_reviewed_terminals')->insertGetId(['reviewed_by' => $otherReviewer->id] + $approved + [
            'organization_id' => $foreign->id, 'terminal_reference' => 'fictional-terminal-1',
        ]);
        $bindingId = DB::table('hr_terminal_employee_bindings')->insertGetId($approved + [
            'organization_id' => $site->id, 'terminal_id' => $terminalId, 'employee_id' => $employee->id,
        ]);
        $otherBinding = DB::table('hr_terminal_employee_bindings')->insertGetId(['reviewed_by' => $otherReviewer->id] + $approved + [
            'organization_id' => $foreign->id, 'terminal_id' => $foreignTerminal, 'employee_id' => $otherEmployee->id,
        ]);
        $event = [
            'event_id' => 'fictional:event-1', 'binding_id' => $bindingId,
            'action' => 'check_in', 'occurred_at_utc' => '2027-01-04T11:00:00Z',
        ];

        $intake = app(HrTerminalEvidenceIntake::class);
        $invalid = function (string $class, callable $attempt): void {
            try {
                $attempt();
                $this->fail('Unauthorized or invalid evidence was recorded.');
            } catch (\Throwable $exception) {
                $this->assertInstanceOf($class, $exception);
            }
        };
        $invalid(AuthorizationException::class, fn () => $intake->record($site->id, $viewer->id, $terminalId, $event));
        $invalid(AuthorizationException::class, fn () => $intake->record($site->id, $otherOwner->id, $terminalId, $event));
        $invalid(NotFoundHttpException::class, fn () => $intake->record($site->id, $owner->id, $foreignTerminal, $event));
        $invalid(NotFoundHttpException::class, fn () => $intake->record($site->id, $owner->id, $terminalId,
            array_replace($event, ['binding_id' => $otherBinding])));
        $invalid(ValidationException::class, fn () => $intake->record($site->id, $owner->id, $terminalId,
            $event + ['biometric_template' => 'synthetic forbidden field']));
        $invalid(ValidationException::class, fn () => $intake->record($site->id, $owner->id, $terminalId,
            array_replace($event, ['occurred_at_utc' => '2027-01-04T12:00:01Z'])));
        DB::table('hr_reviewed_terminals')->where('id', $terminalId)->update(['reviewed_by' => $viewer->id]);
        $invalid(AuthorizationException::class, fn () => $intake->record($site->id, $owner->id, $terminalId, $event));
        DB::table('hr_reviewed_terminals')->where('id', $terminalId)->update(['reviewed_by' => $reviewer->id]);
        $this->assertDatabaseCount('hr_terminal_attendance_evidence', 0);

        $id = $intake->record($site->id, $owner->id, $terminalId, $event);
        $this->assertSame($id, $intake->record($site->id, $owner->id, $terminalId, $event));
        $invalid(ValidationException::class, fn () => $intake->record($site->id, $owner->id, $terminalId,
            array_replace($event, ['action' => 'check_out'])));
        $foreignId = $intake->record($foreign->id, $otherOwner->id, $foreignTerminal,
            array_replace($event, ['binding_id' => $otherBinding]));
        $this->assertNotSame($id, $foreignId);

        // A live terminal alone does not authorize an employee whose reviewed mapping was revoked.
        $original = (array) DB::table('hr_terminal_attendance_evidence')->find($id);
        DB::table('hr_terminal_employee_bindings')->where('id', $bindingId)->update(['enabled' => false]);
        $invalid(NotFoundHttpException::class, fn () => $intake->record($site->id, $owner->id, $terminalId, $event));
        $invalid(NotFoundHttpException::class, fn () => $intake->record($site->id, $owner->id, $terminalId,
            array_replace($event, ['event_id' => 'fictional:fresh-after-revocation'])));

        DB::table('hr_terminal_employee_bindings')->where('id', $bindingId)
            ->update(['enabled' => true, 'reviewed_by' => $viewer->id]);
        $invalid(AuthorizationException::class, fn () => $intake->record($site->id, $owner->id, $terminalId, $event));

        DB::table('hr_terminal_employee_bindings')->where('id', $bindingId)->update(['reviewed_by' => $reviewer->id]);
        $this->assertSame($id, $intake->record($site->id, $owner->id, $terminalId, $event));
        $this->assertSame($original, (array) DB::table('hr_terminal_attendance_evidence')->find($id));

        DB::table('hr_reviewed_terminals')->where('id', $terminalId)->update(['enabled' => false]);
        $invalid(NotFoundHttpException::class, fn () => $intake->record($site->id, $owner->id, $terminalId, $event));
        $this->assertDatabaseCount('hr_terminal_attendance_evidence', 2);
        $this->assertDatabaseHas('hr_terminal_attendance_evidence', [
            'id' => $id, 'organization_id' => $site->id, 'employee_id' => $employee->id, 'action' => 'check_in',
        ]);
        $this->assertStringNotContainsString($event['event_id'],
            json_encode(DB::table('hr_terminal_attendance_evidence')->where('id', $id)->first(), JSON_THROW_ON_ERROR));
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertDatabaseCount('hr_payroll_lines', 0);
    }

    private function member(HrOrganization $organization, string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => $role, 'active' => true]);

        return $user;
    }
}
