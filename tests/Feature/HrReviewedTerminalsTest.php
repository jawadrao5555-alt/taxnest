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

    public function test_staff_can_page_only_own_terminal_evidence_even_after_revocation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC'));
        $site = HrOrganization::create(['name' => 'Fictional evidence site', 'timezone' => 'UTC', 'status' => 'active']);
        $foreign = HrOrganization::create(['name' => 'Fictional foreign site', 'timezone' => 'UTC', 'status' => 'active']);
        $owner = $this->member($site, 'owner');
        $foreignOwner = $this->member($foreign, 'owner');
        $manager = $this->member($site, 'manager');
        $employee = $site->employees()->create(['employee_number' => 'E01', 'full_name' => 'Fictional employee', 'status' => 'active']);
        $foreignEmployee = $foreign->employees()->create(['employee_number' => 'E01', 'full_name' => 'Fictional other employee', 'status' => 'active']);
        $service = app(HrReviewedTerminals::class);
        $expectStatus = function (int $status, callable $call): void {
            try {
                $call();
                $this->fail('Expected a rejected read.');
            } catch (AuthorizationException $exception) {
                $this->assertSame(403, $status);
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame($status, $exception->getStatusCode());
            }
        };

        $this->get(route('hr.terminal-evidence.index', ['organization' => $site->id]))
            ->assertRedirect(route('hr.login'));
        $expectStatus(403, fn () => $service->evidenceForReview($site->id, 1));
        $this->actingAs($foreignOwner, 'hr');
        $foreignTerminal = $service->register($foreign->id, 'fictional-terminal');
        $foreignBinding = $service->bind($foreign->id, $foreignTerminal, $foreignEmployee->id);
        $event = ['event_id' => 'synthetic-source-1', 'binding_id' => $foreignBinding, 'action' => 'check_in',
            'occurred_at_utc' => '2027-02-01T11:00:00Z'];
        $foreignId = $service->import($foreign->id, $foreignTerminal, $event);

        $this->actingAs($owner, 'hr');
        $terminal = $service->register($site->id, 'fictional-terminal');
        $binding = $service->bind($site->id, $terminal, $employee->id);
        $event['binding_id'] = $binding;
        $older = $service->import($site->id, $terminal, $event);
        $newer = $service->import($site->id, $terminal, array_replace($event, [
            'event_id' => 'synthetic-source-2', 'action' => 'check_out',
        ]));
        $anotherTerminal = $service->register($site->id, 'fictional-terminal-2');
        $service->revoke($site->id, $terminal, $binding);
        $service->revoke($site->id, $terminal);

        $expectStatus(403, fn () => $service->evidenceForReview($foreign->id, $foreignTerminal));
        $expectStatus(404, fn () => $service->evidenceForReview($site->id, $foreignTerminal));
        $expectStatus(422, fn () => $service->evidenceForReview($site->id, $terminal, limit: 101));
        $expectStatus(422, fn () => $service->evidenceForReview($site->id, $terminal, beforeId: 0));
        $this->assertSame(['rows' => [], 'next_before_id' => null],
            $service->evidenceForReview($site->id, $anotherTerminal));
        $first = $service->evidenceForReview($site->id, $terminal, limit: 1);
        $this->assertSame($newer, $first['next_before_id']);
        $this->assertSame([[
            'id' => $newer, 'terminal_id' => $terminal, 'employee_id' => $employee->id, 'action' => 'check_out',
            'occurred_at_utc' => '2027-02-01 11:00:00', 'recorded_at_utc' => '2027-02-01 12:00:00',
        ]], $first['rows']);
        $second = $service->evidenceForReview($site->id, $terminal, beforeId: $first['next_before_id'], limit: 1);
        $this->assertSame([$older], array_column($second['rows'], 'id'));
        $this->assertNull($second['next_before_id']);
        $this->assertSame(['rows' => [], 'next_before_id' => null],
            $service->evidenceForReview($site->id, $terminal, beforeId: $foreignId));

        $view = fn (array $query = []): string => route('hr.terminal-evidence.index', ['organization' => $site->id] + $query);
        $this->get(route('hr.attendance-corrections.index', ['organization' => $site->id]))
            ->assertOk()->assertSee('Review terminal evidence')->assertSee($view(), false);
        $response = $this->get($view())->assertOk()->assertSee('Terminal evidence review')->assertSee('Not recorded as attendance');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertViewHas('rows', fn (array $rows) => array_column($rows, 'id') === [$newer, $older])
            ->assertDontSee('synthetic-source-1')->assertDontSee('fictional-terminal');
        $this->get($view(['terminal' => $terminal, 'before' => $newer]))->assertOk()
            ->assertViewHas('rows', fn (array $rows) => array_column($rows, 'id') === [$older]);
        $this->get($view(['terminal' => $foreignTerminal]))->assertRedirect('/dashboard')
            ->assertSessionHas('error', 'Page not found or has been deleted.')
            ->assertDontSee('Terminal evidence review');
        foreach ([$foreignTerminal, $anotherTerminal + 1] as $unavailableTerminal) {
            $this->getJson($view(['terminal' => $unavailableTerminal]))->assertNotFound()
                ->assertExactJson(['error' => 'Resource not found.']);
        }
        $this->getJson($view(['before' => 'invalid']))->assertUnprocessable();
        $this->postJson($view())->assertStatus(405)->assertExactJson(['error' => 'Method not allowed.']);

        $this->actingAs($manager, 'hr');
        $expectStatus(403, fn () => $service->evidenceForReview($site->id, $terminal));
        $this->get($view())->assertForbidden();
        $this->actingAs($foreignOwner, 'hr');
        $this->get($view())->assertForbidden();
        $this->assertDatabaseCount('hr_terminal_attendance_evidence', 3);
        $this->assertDatabaseCount('hr_terminal_review_events', 10);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertDatabaseCount('hr_payroll_lines', 0);
    }

    public function test_terminal_review_older_link_keeps_every_event_reachable_during_new_intake(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC'));
        $site = HrOrganization::create(['name' => 'Fictional pagination site', 'timezone' => 'UTC', 'status' => 'active']);
        $this->actingAs($this->member($site, 'owner'), 'hr');
        $employee = $site->employees()->create([
            'employee_number' => 'E01', 'full_name' => 'Fictional employee', 'status' => 'active',
        ]);
        $service = app(HrReviewedTerminals::class);
        $terminal = $service->register($site->id, 'fictional-pagination-terminal');
        $binding = $service->bind($site->id, $terminal, $employee->id);
        $import = fn (int $sequence): int => $service->import($site->id, $terminal, [
            'event_id' => 'pagination-event-'.$sequence,
            'binding_id' => $binding,
            'action' => 'check_in',
            'occurred_at_utc' => '2027-02-01T11:00:00Z',
        ]);
        $ids = array_map($import, range(1, 51));
        $query = ['organization' => $site->id, 'terminal' => $terminal];
        $page = route('hr.terminal-evidence.index', $query);
        $older = route('hr.terminal-evidence.index', $query + ['before' => $ids[1]]);
        $this->get($page)->assertOk()
            ->assertViewHas('rows', fn (array $rows) => array_column($rows, 'id') === array_reverse(array_slice($ids, 1)))
            ->assertSee('Older events')->assertSee($older);

        // A newly recorded event above the cursor must not shift or repeat any older row.
        $import(52);
        $this->get($older)->assertOk()
            ->assertViewHas('rows', fn (array $rows) => array_column($rows, 'id') === [$ids[0]])
            ->assertDontSee('Older events');

        $this->assertDatabaseCount('hr_terminal_attendance_evidence', 52);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertDatabaseCount('hr_payroll_lines', 0);
    }

    public function test_retained_terminal_review_checks_mapping_and_workspace_before_paging(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC'));
        $site = HrOrganization::create(['name' => 'Fictional site', 'timezone' => 'UTC', 'status' => 'active']);
        $other = HrOrganization::create(['name' => 'Fictional other site', 'timezone' => 'UTC', 'status' => 'active']);
        $this->actingAs($this->member($site, 'owner'), 'hr');
        $member = fn ($org, $number) => $org->employees()->create([
            'employee_number' => $number, 'full_name' => 'Synthetic staff', 'status' => 'active',
        ]);
        $first = $member($site, 'E01');
        $second = $member($site, 'E02');
        $foreign = $member($other, 'E01');
        $service = app(HrReviewedTerminals::class);
        $terminal = $service->register($site->id, 'fixture-1');
        $secondTerminal = $service->register($site->id, 'fixture-2');
        $binding = $service->bind($site->id, $terminal, $first->id);
        $record = fn (string $id): int => $service->import($site->id, $terminal, [
            'event_id' => $id, 'binding_id' => $binding, 'action' => 'check_in',
            'occurred_at_utc' => '2027-02-01T11:00:00Z',
        ]);
        $oldest = $record('valid-1');
        $wrongPerson = $record('wrong-person');
        $wrongTerminal = $record('wrong-terminal');
        $unknown = $record('unrecognized-action');
        $misbound = $record('foreign-person');
        $good = $record('valid-2');
        $service->revoke($site->id, $terminal, $binding);
        $service->revoke($site->id, $terminal);

        // Simulate retained inconsistent references without changing the trusted importer.
        $row = fn (int $id) => \Illuminate\Support\Facades\DB::table('hr_terminal_attendance_evidence')->where('id', $id);
        $row($wrongPerson)->update(['employee_id' => $second->id]);
        $row($wrongTerminal)->update(['terminal_id' => $secondTerminal]);
        $row($unknown)->update(['action' => 'invalid']);
        $row($misbound)->update(['employee_id' => $foreign->id]);
        $page = $service->evidenceForReview($site->id, limit: 2);
        $this->assertSame([$good, $unknown], array_column($page['rows'], 'id'));
        $this->assertSame($unknown, $page['next_before_id']);
        $older = $service->evidenceForReview($site->id, $terminal, $page['next_before_id'], 2);
        $this->assertSame([$oldest], array_column($older['rows'], 'id'));
        $this->assertNull($older['next_before_id']);
        $this->assertSame([], $service->evidenceForReview($site->id, $secondTerminal)['rows']);
        $this->get(route('hr.terminal-evidence.index', ['organization' => $site->id]))
            ->assertOk()->assertSee('Unknown action')->assertSee('Check-in')->assertDontSee('Check-out')
            ->assertViewHas('rows', fn (array $rows) => array_column($rows, 'id') === [$good, $unknown, $oldest]);
        $this->assertDatabaseCount('hr_terminal_attendance_evidence', 6);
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
