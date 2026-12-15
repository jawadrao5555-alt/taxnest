<?php

namespace Tests\Feature;

use App\Models\HrOrganization;
use App\Models\User;
use App\Services\HrReviewedTerminals;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class HrReviewedTerminalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_review_enrollment_mapping_import_and_revocation_preserve_intact_evidence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC'));
        $site = HrOrganization::create(['name'=>'Fictional HR site','timezone'=>'UTC','status'=>'active']);
        $other = HrOrganization::create(['name'=>'Fictional other site','timezone'=>'UTC','status'=>'active']);
        $owner = $this->member($site, 'owner');
        $manager = $this->member($site, 'manager');
        $employee = $site->employees()->create(['employee_number'=>'E01','full_name'=>'Fictional employee','status'=>'active']);
        $otherEmployee = $other->employees()->create(['employee_number'=>'E01','full_name'=>'Fictional other employee','status'=>'active']);
        $service = app(HrReviewedTerminals::class);

        $denied = function (callable $action, int $status): void {
            try {
                $action();
                $this->fail('Unexpected terminal action accepted.');
            } catch (AuthorizationException $exception) {
                $this->assertSame(403, $status);
            } catch (ModelNotFoundException) {
                $this->assertSame(404, $status);
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame($status, $exception->getStatusCode());
            }
        };

        $denied(fn () => $service->import($site->id, 99, [
            'source'=>'adms','serial'=>'synthetic-untrusted-serial',
        ]), 403);
        $this->actingAs($manager, 'hr');
        $denied(fn () => $service->register($site->id, 'fictional-terminal'), 403);
        $this->actingAs($owner, 'hr');
        $denied(fn () => $service->register($other->id, 'fictional-terminal'), 403);
        $terminalId = $service->register($site->id, 'fictional-terminal');
        $this->assertSame($terminalId, $service->register($site->id, 'fictional-terminal'));
        $denied(fn () => $service->bind($site->id, $terminalId, $otherEmployee->id), 404);
        $bindingId = $service->bind($site->id, $terminalId, $employee->id);
        $this->assertSame($bindingId, $service->bind($site->id, $terminalId, $employee->id));

        $event = ['event_id'=>'synthetic-event','binding_id'=>$bindingId,'action'=>'check_in',
            'occurred_at_utc'=>'2027-02-01T11:00:00Z'];
        try {
            $service->import($site->id, $terminalId, $event + [
                'source'=>'adms','device_pin'=>'synthetic-not-accepted','raw_data'=>'synthetic legacy row',
            ]);
            $this->fail('A raw legacy ADMS row was accepted as reviewed HR evidence.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('event', $exception->errors());
            $this->assertDatabaseCount('hr_terminal_attendance_evidence', 0);
        }

        $id = $service->import($site->id, $terminalId, $event);
        $this->assertSame($id, $service->import($site->id, $terminalId, $event));
        $service->revoke($site->id, $terminalId, $bindingId);
        $service->revoke($site->id, $terminalId, $bindingId);
        $denied(fn () => $service->import($site->id, $terminalId, $event), 404);
        $service->revoke($site->id, $terminalId);
        $denied(fn () => $service->register($site->id, 'fictional-terminal'), 409);
        $this->assertDatabaseCount('hr_terminal_review_events', 5);
        $this->assertDatabaseHas('hr_terminal_review_events', [
            'organization_id'=>$site->id,'evidence_id'=>$id,'action'=>'evidence_imported','actor_user_id'=>$owner->id,
        ]);
        $this->assertDatabaseHas('hr_terminal_attendance_evidence', ['id'=>$id,'employee_id'=>$employee->id]);
        $this->assertDatabaseCount('hr_terminal_attendance_evidence', 1);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertDatabaseCount('hr_payroll_lines', 0);
    }

    private function member(HrOrganization $workspace, string $role): User
    {
        $user = User::factory()->create(['is_active'=>true]);
        $workspace->memberships()->create(['user_id'=>$user->id,'role'=>$role,'active'=>true]);

        return $user;
    }
}
