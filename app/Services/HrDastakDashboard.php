<?php

namespace App\Services;

use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrShiftAssignment;
use App\Support\Hr\AttendanceRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only comparison of movement evidence, posting status and effective HR punches. */
final class HrDastakDashboard
{
    private const ZONE = 'Asia/Karachi';

    public function __construct(private HrAttendance $attendance)
    {
    }

    public function build(int $organization, string $day, array $profile): array
    {
        $now = CarbonImmutable::now(self::ZONE);
        $today = $now->toDateString();
        abort_unless($organization === $profile['organization_id'] && $day >= $profile['from']
            && $day <= min($today, $profile['until']), 422);

        $scope = [
            'organization_id' => $organization, 'linked_company_id' => $profile['linked_company_id'],
            'site' => $profile['site'], 'source_id' => $profile['source_id'],
        ];
        $source = DB::table('hr_dastak_sources')->where($scope)->first();
        // MariaDB may compare site and source values with a case-insensitive collation.
        abort_if($source && ($source->site !== $scope['site'] || $source->source_id !== $scope['source_id']), 409);
        $seen = $this->local($source?->last_seen_utc);
        $aligned = $source && hash_equals($source->mapping_hash, HrDastakProfile::mappingHash($profile));
        $complete = $aligned ? $this->local($source->last_complete_utc) : null;
        $recent = fn ($at) => $at && $at <= $now && $at > $now->subSeconds(180);
        $fresh = $day === $today && $recent($seen) && $recent($complete);

        $links = collect($profile['bindings'])->keyBy('employee_id');
        $team = HrEmployee::query()->where('organization_id', $organization)
            ->whereIntegerInRaw('id', $links->keys()->all())->where('status', 'active')
            ->orderBy('full_name')->orderBy('id')
            ->get(['id', 'employee_number', 'full_name', 'joined_on'])
            ->filter(fn ($e) => $e->employee_number === $links[$e->id]['number']
                && (!$e->joined_on || $e->joined_on->toDateString() <= $day));
        $ids = $team->pluck('id')->all();
        $automation = DB::table('hr_dastak_days')->where('organization_id', $organization)
            ->where('source_id', $profile['source_id'])->where('work_date', $day)
            ->whereIntegerInRaw('employee_id', $ids)->get()->keyBy('employee_id');
        $events = DB::table('hr_dastak_events')->where($scope)->where('work_date', $day)
            ->whereIntegerInRaw('employee_id', $ids)->whereNull('voided_at_utc')
            ->orderBy('clock')->orderBy('action_id')->get(['employee_id', 'person', 'clock', 'direction'])
            ->filter(fn ($e) => (int) $e->person === $links[$e->employee_id]['person'])
            ->groupBy('employee_id');

        $shifts = HrShiftAssignment::query()->where('organization_id', $organization)
            ->whereIntegerInRaw('employee_id', $ids)->where('work_date', $day)
            ->with([
                'punches' => fn ($q) => $q->where('organization_id', $organization)->orderBy('id'),
                'corrections' => fn ($q) => $q->where('organization_id', $organization)
                    ->where('status', 'approved')->latest('id'),
            ])->withExists([
                'corrections as pending_correction' => fn ($q) => $q->where('organization_id', $organization)
                    ->where('status', 'requested'),
                'fieldDutyRequests as has_duty' => fn ($q) => $q->where('organization_id', $organization)
                    ->whereIn('status', ['approved', 'requested']),
            ])->get()->keyBy('employee_id');
        $leave = HrLeaveRequest::query()->where('organization_id', $organization)
            ->whereIntegerInRaw('employee_id', $ids)->whereIn('status', ['requested', 'approved'])
            ->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->pluck('employee_id')->flip();

        $rows = [];
        $counts = array_fill_keys(['total', 'inside', 'out', 'done', 'unknown', 'review', 'late'], 0);
        foreach ($team as $employee) {
            $id = $employee->id;
            $row = $this->compare($events->get($id, []), $shifts->get($id), $day, $now,
                $leave->has($id), $fresh, $complete !== null);
            $posting = $automation->get($id);
            $row += [
                'autoIn' => (bool) $posting?->check_in_punch_id, 'autoOut' => (bool) $posting?->check_out_punch_id,
                'autoState' => $posting?->state, 'autoReason' => $posting?->reason,
            ];
            if ($posting?->state === 'pending' || ($posting?->state === 'review'
                && !($row['state'] === 'match' && $row['corrected']))) {
                $row['state'] = 'review';
                $row['reason'] = $posting->reason ?? 'Awaiting automatic attendance processing.';
            }
            $rows[$id] = $row + ['name' => $employee->full_name, 'number' => $employee->employee_number];
            $counts['total']++;
            $counts[$row['position']]++;
            $counts['late'] += (int) $row['late'];
            $counts['review'] += (int) in_array($row['state'], ['review', 'different', 'missing'], true);
        }

        return compact('rows', 'counts', 'day', 'today', 'fresh') + [
            'site' => $profile['site'], 'fromDay' => $profile['from'], 'toDay' => min($today, $profile['until']),
            'unavailable' => $links->count() - $counts['total'],
            'asOf' => $now->format('H:i:s'), 'lastSync' => $complete?->format('d M Y, H:i:s'),
            'sourceState' => match (true) {
                !$seen => 'Awaiting sync',
                !$aligned => 'Staff mapping changed',
                !$recent($seen) => 'Signal stale',
                !$complete => 'Catching up',
                !$recent($complete) => 'Sync delayed',
                default => 'Connected',
            },
        ];
    }

    private function local(?string $stamp): ?CarbonImmutable
    {
        return $stamp === null ? null : CarbonImmutable::parse($stamp, 'UTC')->setTimezone(self::ZONE);
    }

    private function compare(iterable $events, ?HrShiftAssignment $shift, string $day,
        CarbonImmutable $now, bool $leave, bool $fresh, bool $complete): array
    {
        $row = [
            'first' => null, 'last' => null, 'hrIn' => null, 'hrOut' => null,
            'trips' => 0, 'away' => 0, 'events' => [], 'position' => 'unknown',
            'classification' => 'No arrival', 'late' => false, 'corrected' => false, 'hours' => null,
        ];
        $finish = static function (string $state, string $reason) use (&$row): array {
            return $row + compact('state', 'reason');
        };

        $previous = null;
        $out = null;
        $invalid = false;
        foreach ($events as $event) {
            $time = CarbonImmutable::parse($day.' '.$event->clock, self::ZONE);
            $in = $event->direction === 'IN';
            $invalid = $invalid || $time > $now || ($previous && $time <= $previous)
                || $in !== (count($row['events']) % 2 === 0);
            $row['events'][] = ['clock' => $event->clock, 'direction' => $event->direction];
            if (!$previous && $in) {
                $row['first'] = $event->clock;
            }
            if ($in && $out && !$invalid) {
                $row['trips']++;
                $row['away'] += $time->getTimestamp() - $out->getTimestamp();
            }
            $out = $in ? null : $time;
            $previous = $time;
        }

        if (!$shift) {
            $row['classification'] = 'Unscheduled';
            return $finish($previous ? 'review' : 'open', $previous ? 'No assigned HR shift.' : 'No shift scheduled.');
        }
        $start = $this->local($shift->starts_at_utc);
        $end = $this->local($shift->ends_at_utc);
        $hrIn = $this->local($this->attendance->effectiveTime($shift, 'check_in'));
        $hrOut = $this->local($this->attendance->effectiveTime($shift, 'check_out'));
        $row['hrIn'] = $hrIn?->format('H:i:s');
        $row['hrOut'] = $hrOut?->format('H:i:s');
        $row['corrected'] = $shift->corrections->isNotEmpty();
        $row['hours'] = $start->format('H:i').' – '.$end->format('H:i');
        if ($shift->timezone !== self::ZONE || $start->toDateString() !== $day || $end->toDateString() !== $day
            || $start >= $end || ($hrIn && $hrIn->toDateString() !== $day) || ($hrOut && $hrOut->toDateString() !== $day)) {
            return $finish('review', 'Check overnight hours or dates in HR.');
        }
        if ($invalid) {
            return $finish('review', 'Check duplicate, missing or out-of-order movements.');
        }
        if ($out && AttendanceRules::canCheckout($out, $end)) {
            $row['last'] = $out->format('H:i:s');
        }
        $observed = $row['first'] ? CarbonImmutable::parse($day.' '.$row['first'], self::ZONE) : null;
        if ($arrival = $hrIn ?? $observed) {
            $rule = AttendanceRules::classify($arrival, $start, $shift->grace_minutes, $shift->absent_after_minutes);
            $row['late'] = $rule['status'] === 'late';
            $row['classification'] = match ($rule['status']) {
                'on_time' => 'On time',
                'late' => 'Late by '.$rule['late_minutes'].' min',
                default => 'After cutoff',
            };
        }
        if ($leave || $shift->has_duty || $shift->pending_correction) {
            return $finish('review', $leave ? 'Check leave in HR.' : ($shift->has_duty
                ? 'Check field duty in HR.' : 'An HR correction is pending.'));
        }
        if (!$complete || ($day === $now->toDateString() && !$fresh)) {
            return $finish('review', 'Wait for a complete sync.');
        }
        if (($observed && $observed >= $end) || ($hrIn && $hrIn >= $end)
            || ($hrOut && (!$hrIn || $hrOut < $end || $hrOut > $now)) || ($hrIn && $hrIn > $now)) {
            return $finish('review', 'Check the arrival or departure time.');
        }
        if ($row['last']) {
            $row['position'] = 'done';
        } elseif ($previous && $fresh && $now < $end) {
            $row['position'] = $out ? 'out' : 'inside';
        }
        if ($hrIn && $observed && $hrIn != $observed) {
            return $finish('different', 'Arrival differs from HR.');
        }
        if ($now < $end) {
            if (!$previous && ($hrIn || $now > $start->addMinutes($shift->absent_after_minutes))) {
                return $finish('missing', 'No Dastak arrival recorded.');
            }
            return $finish('open', $out ? 'Awaiting return.' : ($previous ? 'Shift in progress.' : 'Awaiting arrival.'));
        }
        if ($out && !$row['last']) {
            return $finish('review', 'Early exit or missing return. Check the last OUT.');
        }
        if (!$previous || !$row['last'] || !$hrIn || !$hrOut) {
            return $finish('missing', !$previous ? 'No Dastak movements.' : (!$row['last']
                ? 'Missing final OUT.' : 'HR attendance is incomplete.'));
        }
        return $hrOut == $out ? $finish('match', 'Arrival and final exit match.')
            : $finish('different', 'Departure differs from HR.');
    }
}
