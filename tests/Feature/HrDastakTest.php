<?php

namespace Tests\Feature;

use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrOrganization;
use App\Models\HrShiftAssignment;
use App\Models\User;
use App\Services\HrDastakProfile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HrDastakTest extends TestCase
{
    use RefreshDatabase;

    private const SYNC = '/api/hr/dastak/v1/sync';
    private const DAY = '2026-11-30';
    private const TODAY = '2026-12-01';

    private HrOrganization $office;
    private HrEmployee $employee;
    private string $token;
    private array $profile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 07:00:00', 'UTC'));
        $this->office = $this->workspace('Day office');
        $this->employee = $this->employee($this->office, 1);
        $this->token = bin2hex(random_bytes(32));
        $this->profile = [
            'organization_id' => $this->office->id, 'linked_company_id' => null,
            'site' => 'TEST-01', 'source_id' => 'gate-01',
            'from' => '2026-11-01', 'until' => '2026-12-31',
            'token_sha256' => hash('sha256', $this->token),
            'bindings' => [$this->binding($this->employee, 1)],
        ];
        $this->configure();
    }

    public function test_live_route_requires_its_own_credential_and_revocation_stops_replays(): void
    {
        $batch = $this->batch([$this->event(1)]);
        $this->actingAs($this->member($this->office, 'owner'), 'hr');
        $this->postJson(self::SYNC, $batch)->assertUnauthorized();
        $this->postJson(self::SYNC, $batch, ['Authorization' => 'Bearer '.bin2hex(random_bytes(32))])
            ->assertUnauthorized();
        $this->assertDatabaseCount('hr_dastak_events', 0);
        $this->assertDatabaseCount('hr_dastak_sources', 0);

        $this->sendBatch($batch)->assertOk()->assertJsonPath('accepted', [1]);
        $this->profile['token_sha256'] = hash('sha256', bin2hex(random_bytes(32)));
        $this->configure();
        $this->sendBatch($batch)->assertUnauthorized();
        config(['dastak.profiles' => []]);
        $this->sendBatch($this->batch([$this->event(2)]))->assertUnauthorized();
        $this->getJson($this->dashboard())->assertNotFound();
        $this->assertDatabaseCount('hr_dastak_events', 1);
    }

    public function test_scope_mismatch_or_unbound_employee_blocks_the_entire_batch(): void
    {
        $other = $this->workspace('Second office');
        $foreign = $this->employee($other, 1);
        $batch = $this->batch([$this->event(1)]);
        foreach (['linked_company_id' => 72, 'source_id' => 'gate-99', 'site' => 'TEST-02'] as $key => $value) {
            $this->sendBatch(array_replace($batch, [$key => $value]))->assertForbidden();
        }

        // Same employee number in another workspace must never grant access.
        $bad = array_replace($this->event(2), ['employee_id' => $foreign->id]);
        $this->sendBatch($this->batch([$this->event(1), $bad]))->assertForbidden();
        $this->assertDatabaseCount('hr_dastak_events', 0);
        $this->assertDatabaseCount('hr_dastak_sources', 0);
    }

    public function test_workspace_credentials_are_distinct_even_with_identical_site_and_action_ids(): void
    {
        $other = $this->workspace('Different tenant');
        $employee = $this->employee($other, 1);
        $otherProfile = array_replace($this->profile, [
            'organization_id' => $other->id, 'bindings' => [$this->binding($employee, 1)],
        ]);
        $otherBody = array_replace($this->batch([]), [
            'organization_id' => $other->id, 'mapping_hash' => HrDastakProfile::mappingHash($otherProfile),
            'events' => [array_replace($this->event(1), ['employee_id' => $employee->id])],
        ]);
        config(['dastak.profiles.'.$other->id => $otherProfile]);
        $batch = $this->batch([$this->event(1)]);
        $this->sendBatch($batch)->assertUnauthorized();
        $this->sendBatch($otherBody)->assertUnauthorized();
        $otherToken = bin2hex(random_bytes(32));
        config(['dastak.profiles.'.$other->id.'.token_sha256' => hash('sha256', $otherToken)]);
        $this->sendBatch($otherBody)->assertUnauthorized();
        $this->sendBatch($batch)->assertOk();
        $this->postJson(self::SYNC, $otherBody, ['Authorization' => 'Bearer '.$otherToken])->assertOk();
        $this->assertDatabaseCount('hr_dastak_events', 2);
        foreach ([$this->employee, $employee] as $person) {
            $this->assertDatabaseHas('hr_dastak_events', [
                'organization_id' => $person->organization_id, 'employee_id' => $person->id, 'action_id' => 1,
            ]);
        }
    }

    public function test_invalid_input_is_rejected_without_any_partial_record(): void
    {
        foreach ([['direction' => 'BACK'], ['clock' => '24:08:16'], ['day' => '2026-11-31'],
                  ['day' => self::TODAY, 'clock' => '12:00:01'], ['action_id' => 1],
                  ['voided' => 'false'], ['note' => 'Private note must not enter HR']] as $bad) {
            $this->sendBatch($this->batch([$this->event(1), array_replace($this->event(2), $bad)]))
                ->assertUnprocessable();
        }
        $this->sendBatch($this->batch(array_map(fn (int $id) => $this->event($id), range(1, 101))))
            ->assertUnprocessable();
        $this->assertDatabaseCount('hr_dastak_events', 0);
    }

    public function test_mapping_dates_and_stale_employee_numbers_are_checked_again_on_retry(): void
    {
        $this->sendBatch($this->batch([array_replace($this->event(1), ['day' => '2026-10-31'])]))
            ->assertForbidden();
        $batch = $this->batch([$this->event(1)]);
        $this->sendBatch($batch)->assertOk();
        $this->employee->update(['employee_number' => 'HR-RENAMED']);
        $this->sendBatch($batch)->assertForbidden();
        $this->sendBatch($this->batch([$this->event(2)]))->assertForbidden();
        $this->assertDatabaseCount('hr_dastak_events', 1);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 19:00:00', 'UTC'));
        $this->sendBatch($this->batch([]))->assertForbidden();
    }

    public function test_duplicate_delivery_is_safe_changed_replay_rolls_back_and_void_is_monotonic(): void
    {
        $original = $this->event(10);
        $batch = $this->batch([$original]);
        for ($i = 0; $i < 2; $i++) {
            $this->sendBatch($batch)->assertOk()->assertJson([
                'organization_id' => $this->office->id, 'site' => 'TEST-01',
                'source_id' => 'gate-01', 'accepted' => [10],
            ]);
        }
        $this->assertDatabaseCount('hr_dastak_events', 1);
        $this->sendBatch($this->batch([$this->event(11, '12:00:00', 'OUT'),
            array_replace($original, ['clock' => '09:20:00']),
        ]))->assertStatus(409);
        $this->assertDatabaseCount('hr_dastak_events', 1);
        $this->assertDatabaseHas('hr_dastak_events', ['action_id' => 10, 'clock' => '08:58:00', 'voided_at_utc' => null]);

        $void = array_replace($original, ['voided' => true]);
        $this->sendBatch($this->batch([$void]))->assertOk()->assertJsonPath('accepted', [10]);
        $removed = DB::table('hr_dastak_events')->where('action_id', 10)->value('voided_at_utc');
        $this->assertNotNull($removed);
        $this->travel(10)->seconds();
        $this->sendBatch($batch)->assertOk()->assertJsonPath('accepted', [10]);
        $this->sendBatch($this->batch([$void]))->assertOk();
        $this->assertDatabaseHas('hr_dastak_events', ['action_id' => 10, 'voided_at_utc' => $removed]);
        $this->assertDatabaseCount('hr_dastak_events', 1);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $this->assertDatabaseCount('hr_payroll_lines', 0);
    }

    public function test_dashboard_and_export_require_active_membership_and_approval_permissions(): void
    {
        $this->getJson($this->dashboard())->assertUnauthorized();
        $this->postJson($this->exportUrl(), ['day' => self::DAY])->assertUnauthorized();
        $other = $this->workspace('Other company');
        $disabled = $this->member($this->office, 'hr_admin');
        $this->office->memberships()->where('user_id', $disabled->id)->update(['active' => false]);
        foreach ([$this->member($other, 'owner'), $this->member($this->office, 'employee'),
                  $this->member($this->office, 'manager'), $disabled] as $user) {
            $this->actingAs($user, 'hr')->getJson($this->dashboard())->assertForbidden();
            $this->postJson($this->exportUrl(), ['day' => self::DAY])->assertForbidden();
        }
    }

    public function test_backfill_and_silence_do_not_assert_presence_or_generate_phantom_departures(): void
    {
        $this->shift($this->employee, self::TODAY);
        $arrival = array_replace($this->event(1), ['day' => self::TODAY]);
        $this->sendBatch($this->batch([$arrival]))->assertOk();
        $url = $this->dashboard(self::TODAY);
        $this->actingAs($this->member($this->office, 'owner'), 'hr')
            ->get($url)->assertOk()->assertViewHas('fresh', false);
        $this->sendBatch($this->batch([]))->assertOk()->assertJsonPath('accepted', []);
        $view = $this->get($url)->assertOk()->assertViewHas('fresh', true);
        $this->assertSame('inside', $view->viewData('rows')[$this->employee->id]['position']);
        $this->travel(181)->seconds();
        $view = $this->get($url)->assertOk()->assertViewHas('fresh', false);
        $this->assertSame('unknown', $view->viewData('rows')[$this->employee->id]['position']);
        $this->assertDatabaseCount('hr_dastak_events', 1);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
    }

    public function test_first_seen_void_and_an_unpaired_lunch_never_create_a_final_checkout(): void
    {
        $this->shift($this->employee);
        $void = array_replace($this->event(3, '12:49:00'), ['voided' => true]);
        $this->sendBatch($this->batch([$this->event(1), $this->event(2, '12:30:00', 'OUT'), $void]))->assertOk();
        $this->sendBatch($this->batch([]))->assertOk();
        $view = $this->actingAs($this->member($this->office, 'owner'), 'hr')->get($this->dashboard())->assertOk();
        $row = $view->viewData('rows')[$this->employee->id];
        $this->assertSame('review', $row['state']);
        $this->assertCount(2, $row['events']);
        $this->assertNull($row['last']);
        $this->assertSame(0, $row['trips']);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
    }

    public function test_ordered_day_matches_effective_hr_shift_and_keeps_both_outings_separate(): void
    {
        $owner = $this->member($this->office, 'owner');
        $reviewer = $this->member($this->office, 'hr_admin');
        $shift = $this->shift($this->employee);
        foreach (['check_in' => '04:12:00', 'check_out' => '12:05:00'] as $action => $time) {
            $shift->punches()->create([
                'organization_id' => $this->office->id, 'actor_user_id' => $owner->id, 'request_key' => (string) Str::uuid(),
                'action' => $action, 'occurred_at_utc' => self::DAY.' '.$time,
            ]);
        }
        $shift->corrections()->create([
            'organization_id' => $this->office->id, 'requested_by' => $owner->id, 'request_key' => (string) Str::uuid(),
            'action' => 'check_in', 'corrected_at_utc' => self::DAY.' 03:58:00', 'reason' => 'Synthetic correction',
            'status' => 'approved', 'decided_by' => $reviewer->id, 'decided_at_utc' => self::DAY.' 12:06:00',
        ]);
        $before = DB::table('hr_attendance_punches')->orderBy('id')->get()->toJson();
        // First send the later movements. Offline recovery can deliver earlier evidence afterwards.
        $this->sendBatch($this->batch([
            $this->event(4, '15:00:00', 'OUT'), $this->event(5, '15:12:00'), $this->event(6, '17:05:00', 'OUT'),
        ]))->assertOk()->assertJsonPath('accepted', [4, 5, 6]);
        $this->sendBatch($this->batch([
            $this->event(1), $this->event(2, '12:30:00', 'OUT'), $this->event(3, '12:49:00'),
        ]))->assertOk();
        $this->sendBatch($this->batch([]))->assertOk();
        $view = $this->actingAs($reviewer, 'hr')->get($this->dashboard())->assertOk()
            ->assertSee($this->employee->full_name)->assertDontSee($this->token)
            ->assertDontSee($this->profile['token_sha256']);
        $row = $view->viewData('rows')[$this->employee->id];
        $this->assertSame('08:58:00', $row['first']);
        $this->assertSame('17:05:00', $row['last']);
        $this->assertSame($row['first'], $row['hrIn']);
        $this->assertSame($row['last'], $row['hrOut']);
        $this->assertSame('match', $row['state']);
        $this->assertSame(2, $row['trips']);
        $this->assertSame(31 * 60, $row['away']);

        $file = $this->postJson($this->exportUrl(), ['day' => self::DAY])->assertOk()
            ->assertDownload('shifts-'.self::DAY.'.json')
            ->assertJsonPath('format', 'dastak.shift-check.v1')
            ->assertJsonPath('shifts.0.check_in', self::DAY.' 03:58:00')
            ->assertJsonPath('shifts.0.check_out', self::DAY.' 12:05:00')
            ->assertJsonPath('shifts.0.corrected', true)
            ->assertDontSee($this->employee->full_name)
            ->assertDontSee($this->employee->employee_number);
        $this->assertStringContainsString('no-store', $file->headers->get('Cache-Control'));

        HrLeaveRequest::create([
            'organization_id' => $this->office->id, 'employee_id' => $this->employee->id, 'requested_by' => $owner->id,
            'request_key' => (string) Str::uuid(), 'starts_on' => self::DAY, 'ends_on' => self::DAY,
            'category' => 'annual', 'status' => 'approved', 'decided_by' => $reviewer->id,
            'decided_at_utc' => self::DAY.' 13:05:00',
        ]);
        $row = $this->get($this->dashboard())->assertOk()->viewData('rows')[$this->employee->id];
        $this->assertSame('review', $row['state']);
        $this->assertSame($before, DB::table('hr_attendance_punches')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('hr_attendance_corrections', 1);
        $this->assertDatabaseCount('hr_payroll_periods', 0);
        $this->assertDatabaseCount('hr_payroll_lines', 0);
    }

    public function test_dashboard_and_download_include_all_60_bound_shifts_and_exclude_every_other_scope(): void
    {
        $this->shift($this->employee);
        for ($index = 2; $index <= 60; $index++) {
            $employee = $this->employee($this->office, $index);
            $this->shift($employee);
            $this->profile['bindings'][] = $this->binding($employee, $index);
        }
        $this->configure();
        $unbound = $this->employee($this->office, 61);
        $this->shift($unbound);
        $foreign = $this->employee($this->workspace('Foreign office'), 62);
        $this->shift($foreign);
        $view = $this->actingAs($this->member($this->office, 'owner'), 'hr')
            ->get($this->dashboard())->assertOk()
            ->assertDontSee($unbound->full_name)->assertDontSee($foreign->full_name);
        $this->assertCount(60, $view->viewData('rows'));
        $response = $this->postJson($this->exportUrl(), ['day' => self::DAY])->assertOk()->assertJsonCount(60, 'shifts');
        $this->assertEqualsCanonicalizing(array_column($this->profile['bindings'], 'employee_id'),
            array_column($response->json('shifts'), 'employee_id'));
        $this->postJson($this->exportUrl(), ['day' => self::TODAY])->assertUnprocessable();
    }

    public function test_outdated_roster_cannot_renew_live_status_after_link_change(): void
    {
        $this->shift($this->employee, self::TODAY);
        $this->sendBatch($this->batch([array_replace($this->event(1), ['day' => self::TODAY])]))->assertOk();
        $old = $this->batch([]);
        $this->sendBatch($old)->assertOk()->assertJsonPath('mapping_hash', $old['mapping_hash']);
        $this->actingAs($this->member($this->office, 'owner'), 'hr');
        $this->get($this->dashboard(self::TODAY))->assertViewHas('fresh', true);

        $this->profile['bindings'][] = $this->binding($this->employee($this->office, 2), 2);
        $this->configure();
        $this->sendBatch($old)->assertStatus(409);
        $view = $this->get($this->dashboard(self::TODAY))->assertOk()->assertViewHas('fresh', false);
        $this->assertSame('unknown', $view->viewData('rows')[$this->employee->id]['position']);
        $this->sendBatch($this->batch([]))->assertOk();
        $this->get($this->dashboard(self::TODAY))->assertViewHas('fresh', true);
    }

    public function test_worker_receipts_round_trip_through_laravel_and_only_new_movements_are_sent(): void
    {
        // Only fictional data. The loopback relay checks the bearer locally.
        // The disposable test token is passed privately via stdin, never via argv.
        $this->shift($this->employee);
        $process = proc_open(['python3', '-B', base_path('tools/dastak/contract_fixture.py')],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 15);
            $write = static function (array $value) use ($pipes): void {
                fwrite($pipes[0], json_encode($value, JSON_THROW_ON_ERROR)."\n");
                fflush($pipes[0]);
            };
            $write([array_diff_key($this->profile, ['token_sha256' => 1, 'source_id' => 1]), $this->token]);
            foreach ([[1, 2, 3, 4], [], []] as $expected) {
                [$path, $raw] = json_decode((string) fgets($pipes[1]), true, 16, JSON_THROW_ON_ERROR);
                $this->assertSame(self::SYNC, $path);
                $response = $this->call('POST', $path, [], [], [], [
                    'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                ], $raw);
                $response->assertOk()->assertJsonPath('accepted', $expected);
                $write($response->json());
            }
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exit = proc_close($process);
        }
        $this->assertSame(0, $exit);
        $this->assertDatabaseCount('hr_dastak_events', 4);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
        $view = $this->actingAs($this->member($this->office, 'owner'), 'hr')->get($this->dashboard())->assertOk();
        $row = $view->viewData('rows')[$this->employee->id];
        $this->assertSame(1, $row['trips']);
        $this->assertSame(19 * 60, $row['away']);
        $this->assertSame('17:05:00', $row['last']);
    }

    private function configure(): void
    {
        config(['dastak.profiles' => [$this->office->id => $this->profile]]);
    }

    private function dashboard(string $day = self::DAY): string
    {
        return route('hr.dastak.index', ['organization' => $this->office->id, 'day' => $day]);
    }

    private function exportUrl(): string
    {
        return route('hr.dastak.export', ['organization' => $this->office->id]);
    }

    private function batch(array $events): array
    {
        return [
            'organization_id' => $this->office->id, 'linked_company_id' => null,
            'site' => 'TEST-01', 'source_id' => 'gate-01', 'events' => $events,
            'mapping_hash' => HrDastakProfile::mappingHash($this->profile),
        ];
    }

    private function sendBatch(array $batch): TestResponse
    {
        return $this->postJson(self::SYNC, $batch, ['Authorization' => 'Bearer '.$this->token]);
    }

    private function event(int $id, string $clock = '08:58:00', string $direction = 'IN'): array
    {
        return [
            'action_id' => $id, 'person' => 1, 'code' => 'RS-1', 'employee_id' => $this->employee->id,
            'number' => $this->employee->employee_number, 'day' => self::DAY, 'clock' => $clock,
            'direction' => $direction, 'voided' => false,
        ];
    }

    private function workspace(string $name): HrOrganization
    {
        return HrOrganization::create(['name' => $name, 'timezone' => 'Asia/Karachi']);
    }

    private function member(HrOrganization $office, string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $office->memberships()->create(['user_id' => $user->id, 'role' => $role, 'active' => true]);

        return $user;
    }

    private function employee(HrOrganization $office, int $index): HrEmployee
    {
        return $office->employees()->create(['employee_number' => 'HR-'.$index,
            'full_name' => 'Synthetic employee '.$index, 'status' => 'active', 'joined_on' => '2026-01-01']);
    }

    private function binding(HrEmployee $employee, int $index): array
    {
        return ['person' => $index, 'code' => 'RS-'.$index, 'employee_id' => $employee->id, 'number' => $employee->employee_number];
    }

    private function shift(HrEmployee $employee, string $date = self::DAY): HrShiftAssignment
    {
        return HrShiftAssignment::create([
            'organization_id' => $employee->organization_id, 'employee_id' => $employee->id,
            'work_date' => $date, 'starts_at_utc' => $date.' 04:00:00', 'ends_at_utc' => $date.' 12:00:00',
            'timezone' => 'Asia/Karachi', 'grace_minutes' => 5, 'absent_after_minutes' => 30,
        ]);
    }
}
