<?php

namespace App\Services;

use App\Models\HrAttendancePunch;
use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrPayrollPeriod;
use App\Models\HrShiftAssignment;
use App\Support\Hr\AttendanceRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Called under the same HR workspace lock as the movement receipt. */
final class HrDastakAttendance
{
    private const ZONE = 'Asia/Karachi';

    public function __construct(private HrWorkspaceAccess $access, private HrDastakProfile $profiles)
    {
    }

    public function noteBatch(array $p, array $batch): void
    {
        if (($p['automation'] ?? null) !== true || !$batch) {
            return;
        }
        $days = [];
        foreach ($batch as $event) {
            if ($event['day'] < ($p['automation_from'] ?? $p['from'])) {
                continue;
            }
            $days[$event['employee_id'].'-'.$event['day']] = [
                'organization_id' => $p['organization_id'], 'source_id' => $p['source_id'],
                'employee_id' => $event['employee_id'], 'work_date' => $event['day'],
                'state' => 'pending', 'reason' => null, 'checked_at_utc' => null,
            ];
        }
        if ($days) {
            DB::table('hr_dastak_days')->upsert(array_values($days),
                ['organization_id', 'source_id', 'employee_id', 'work_date'], ['state', 'reason', 'checked_at_utc']);
        }
    }

    /** Enrol prior comparison-only evidence only on explicit request. One page per poll. */
    private function backfill(array $scope, object $source, array $p): void
    {
        $from = $p['automation_from'] ?? null;
        if (!$from) {
            return;
        }
        $cursor = $source->backfill_from === $from ? (int) $source->backfill_event_id : 0;
        $events = DB::table('hr_dastak_events')->where($scope)->where('id', '>', $cursor);
        $last = (clone $events)->max('id');
        if (!$last) {
            return;
        }
        $page = $events->whereBetween('work_date', [$from, $p['until']])
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('hr_dastak_days as d')
                    ->whereColumn('d.organization_id', 'hr_dastak_events.organization_id')
                    ->whereColumn('d.source_id', 'hr_dastak_events.source_id')
                    ->whereColumn('d.employee_id', 'hr_dastak_events.employee_id')
                    ->whereColumn('d.work_date', 'hr_dastak_events.work_date');
            })->orderBy('id')->limit(100)->get(['id', 'employee_id', 'work_date']);
        $this->noteBatch($p, $page->map(fn ($event) => [
            'employee_id' => $event->employee_id, 'day' => $event->work_date,
        ])->all());
        DB::table('hr_dastak_sources')->where($scope)->update([
            'backfill_from' => $from, 'backfill_event_id' => $page->count() === 100 ? $page->last()->id : $last,
        ]);
    }

    /** A complete heartbeat drains a bounded queue. Never infer an OUT from silence. */
    public function reconcile(array $p): void
    {
        if (($p['automation'] ?? null) !== true) {
            return;
        }
        $org = $p['organization_id'];
        abort_unless(HrDastakProfile::id($p['actor_id'] ?? null), 403);
        $actor = $p['actor_id'];
        $membership = $this->access->membership($org, $actor, 'attendance.approve', lock: true);
        $this->access->membership($org, $actor, 'leave.approve', lock: true);
        abort_unless($this->profiles->matches($membership->organization, $p), 403);
        $scope = [
            'organization_id' => $org, 'linked_company_id' => $p['linked_company_id'],
            'site' => $p['site'], 'source_id' => $p['source_id'],
        ];
        $source = DB::table('hr_dastak_sources')->where($scope)->first();
        abort_unless($source && $source->last_complete_utc && $source->source_id === $p['source_id']
            && $source->site === $p['site'] && hash_equals($source->mapping_hash, HrDastakProfile::mappingHash($p)), 409);

        $this->backfill($scope, $source, $p);
        $days = DB::table('hr_dastak_days')->where('organization_id', $org)->where('source_id', $p['source_id'])
            ->where('state', 'pending')->orderBy('id')->limit(100)->lockForUpdate()->get();
        $links = array_column($p['bindings'], null, 'employee_id');
        $now = CarbonImmutable::now('UTC');
        foreach ($days as $item) {
            $link = $links[$item->employee_id] ?? null;
            $outcome = (!$link || $item->source_id !== $p['source_id']
                || $item->work_date < ($p['automation_from'] ?? $p['from']) || $item->work_date > $p['until'])
                ? $this->review('Check the employee mapping and date range.')
                : $this->applyDay($scope, $item, $link, $actor, $now);
            DB::table('hr_dastak_days')->where('organization_id', $org)->where('id', $item->id)
                ->update($outcome + ['checked_at_utc' => $now->toDateTimeString()]);
        }
    }

    private function review(string $reason): array
    {
        return ['state' => 'review', 'reason' => $reason];
    }

    private function applyDay(array $scope, object $item, array $link, int $actor, CarbonImmutable $now): array
    {
        $org = $scope['organization_id'];
        $date = $item->work_date;
        $employee = HrEmployee::query()->where('organization_id', $org)->where('status', 'active')
            ->lockForUpdate()->find($item->employee_id);
        if (!$employee || $employee->employee_number !== $link['number']
            || ($employee->joined_on && $employee->joined_on->toDateString() > $date)) {
            return $this->review('Check the active employee and join date.');
        }
        $staff = ['organization_id' => $org, 'employee_id' => $employee->id];
        $shift = HrShiftAssignment::query()->where($staff)->where('work_date', $date)->lockForUpdate()->first();
        if (!$shift || $shift->timezone !== self::ZONE) {
            return $this->review('Check the assigned shift and timezone.');
        }
        $start = CarbonImmutable::parse($shift->starts_at_utc, 'UTC')->setTimezone(self::ZONE);
        $end = CarbonImmutable::parse($shift->ends_at_utc, 'UTC')->setTimezone(self::ZONE);
        if ($start >= $end || $start->toDateString() !== $date || $end->toDateString() !== $date) {
            return $this->review('Overnight or invalid shift. Record attendance in HR.');
        }
        if (HrPayrollPeriod::query()->where('organization_id', $org)->whereDate('month', substr($date, 0, 7).'-01')
            ->whereNotNull('approved_at_utc')->exists()) {
            return $this->review('Payroll is locked. Review new evidence separately.');
        }
        $hold = ['requested', 'approved'];
        if ($shift->corrections()->where('organization_id', $org)->whereIn('status', $hold)->exists()
            || $shift->fieldDutyRequests()->where('organization_id', $org)->whereIn('status', $hold)->exists()
            || HrLeaveRequest::query()->where($staff)->whereIn('status', $hold)
                ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists()) {
            return $this->review('Check leave, field duty or attendance corrections in HR.');
        }

        // Validate the whole day, including events received in preceding batches.
        $events = DB::table('hr_dastak_events')->where($scope)->where('employee_id', $employee->id)
            ->where('work_date', $date)->whereNull('voided_at_utc')
            ->orderBy('clock')->orderBy('action_id')->get();
        if ($events->isEmpty()) {
            return $this->review('Movements voided. Check any existing HR punches.');
        }
        $previous = null;
        $expected = [];
        foreach ($events as $index => $event) {
            $time = CarbonImmutable::parse($date.' '.$event->clock, self::ZONE);
            $row = $scope + [
                'action_id' => (int) $event->action_id, 'employee_id' => $link['employee_id'],
                'person' => $link['person'], 'work_date' => $date, 'clock' => $event->clock, 'direction' => $event->direction,
            ];
            $hash = HrDastakSync::contentHash($row, $link['code'], $link['number']);
            if ((int) $event->person !== $link['person'] || !hash_equals($hash, $event->content_hash)
                || $time > $now || ($previous && $time <= $previous)
                || $event->direction !== ($index % 2 === 0 ? 'IN' : 'OUT')) {
                return $this->review('Check overlapping, missing or remapped movements.');
            }
            if ($index === 0) {
                if ($time >= $end) {
                    return $this->review('First arrival was outside the shift window.');
                }
                $expected['check_in'] = [$event->id, $time->utc()->toDateTimeString()];
            }
            if ($index === $events->count() - 1 && $event->direction === 'OUT' && AttendanceRules::canCheckout($time, $end)) {
                $expected['check_out'] = [$event->id, $time->utc()->toDateTimeString()];
            }
            $previous = $time;
        }

        // Never amend a manual, corrected or already posted attendance record.
        $punches = $shift->punches()->where('organization_id', $org)->lockForUpdate()->get()->keyBy('action');
        foreach (['check_in', 'check_out'] as $action) {
            $punch = $punches->get($action);
            $postedEvent = $item->{$action.'_event_id'};
            if (($postedEvent && (!$punch || (int) $item->{$action.'_punch_id'} !== (int) $punch->id
                || (int) $postedEvent !== (int) ($expected[$action][0] ?? null)))
                || ($punch && $punch->occurred_at_utc !== ($expected[$action][1] ?? null))) {
                return $this->review('An existing HR punch differs or its source was voided. Check in HR.');
            }
        }

        $result = ['state' => 'recorded', 'reason' => null];
        foreach ($expected as $action => [$eventId, $utc]) {
            if ($punches->has($action)) {
                continue;
            }
            $punch = HrAttendancePunch::create([
                'organization_id' => $org, 'shift_id' => $shift->id, 'actor_user_id' => $actor,
                'request_key' => (string) Str::uuid(), 'action' => $action, 'occurred_at_utc' => $utc,
            ]);
            $result[$action.'_event_id'] = $eventId;
            $result[$action.'_punch_id'] = $punch->id;
        }
        return $result;
    }
}
