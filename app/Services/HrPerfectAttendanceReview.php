<?php

namespace App\Services;

use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrOrganization;
use App\Models\HrShiftAssignment;
use App\Support\Hr\AttendanceRules;
use App\Support\Hr\PayrollRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class HrPerfectAttendanceReview
{
    public function forYear(HrOrganization $organization, Collection $employees, int $year): Collection
    {
        $employees = $employees->filter(
            fn (HrEmployee $employee) => (int) $employee->organization_id === (int) $organization->id
        )->values();
        $employeeIds = $employees->pluck('id');
        if ($employeeIds->isEmpty()) {
            return collect();
        }

        $from = "$year-01-01";
        $to = "$year-12-31";
        $shifts = HrShiftAssignment::query()
            ->where('organization_id', $organization->id)
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('work_date', [$from, $to])
            ->with([
                'punches' => fn ($query) => $query->where('organization_id', $organization->id)->orderBy('id'),
                'corrections' => fn ($query) => $query->where('organization_id', $organization->id)->latest('id'),
                'fieldDutyRequests' => fn ($query) => $query->where('organization_id', $organization->id)->latest('id'),
            ])
            ->orderBy('work_date')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');
        $leaves = HrLeaveRequest::query()
            ->where('organization_id', $organization->id)
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('status', ['requested', 'approved'])
            ->whereDate('starts_on', '<=', $to)
            ->whereDate('ends_on', '>=', $from)
            ->get()
            ->groupBy('employee_id');
        $now = CarbonImmutable::now('UTC');
        $yearComplete = $now->greaterThan(
            CarbonImmutable::create($year, 12, 31, 23, 59, 59, $organization->timezone)->utc()
        );

        return $employees->mapWithKeys(function (HrEmployee $employee) use ($shifts, $leaves, $now, $yearComplete, $year) {
            $employeeShifts = $shifts->get($employee->id, collect());
            $employeeLeaves = $leaves->get($employee->id, collect());
            $review = [
                'year' => $year,
                'expected_days' => $employeeShifts->count(),
                'verified_days' => 0,
                'late' => 0,
                'absent' => 0,
                'leave_used' => $this->approvedLeaveDays($employeeLeaves, $year),
                'unauthorized_exits' => 0,
                'pending_requests' => 0,
                'eligible' => false,
                'reasons' => [],
            ];

            foreach ($employeeShifts as $shift) {
                $review['pending_requests'] += $shift->corrections->where('status', 'requested')->count();
                $review['pending_requests'] += $shift->fieldDutyRequests->where('status', 'requested')->count();
                if (CarbonImmutable::parse($shift->ends_at_utc, 'UTC')->isAfter($now)) {
                    continue;
                }
                if ($shift->fieldDutyRequests->contains(fn ($duty) => $duty->status === 'approved'
                    && $duty->decided_at_utc !== null && (int) $duty->decided_by > 0
                    && (int) $duty->decided_by !== (int) $duty->requested_by)) {
                    $review['verified_days']++;

                    continue;
                }

                $arrival = $this->effectiveTime($shift, 'check_in');
                if ($arrival === null) {
                    $review['absent']++;

                    continue;
                }
                $classification = AttendanceRules::classify(
                    CarbonImmutable::parse($arrival, 'UTC'),
                    CarbonImmutable::parse($shift->starts_at_utc, 'UTC'),
                    (int) $shift->grace_minutes,
                    (int) $shift->absent_after_minutes
                );
                if ($classification['status'] === 'late') {
                    $review['late']++;
                } elseif ($classification['status'] === 'absent_cutoff') {
                    $review['absent']++;
                }

                $checkout = $this->effectiveTime($shift, 'check_out');
                if ($checkout === null || !AttendanceRules::canCheckout(
                    CarbonImmutable::parse($checkout, 'UTC'),
                    CarbonImmutable::parse($shift->ends_at_utc, 'UTC')
                )) {
                    $review['unauthorized_exits']++;
                } elseif ($classification['status'] !== 'absent_cutoff') {
                    $review['verified_days']++;
                }
            }
            $review['pending_requests'] += $employeeLeaves->where('status', 'requested')->count();
            $review['eligible'] = $yearComplete && $review['pending_requests'] === 0
                && PayrollRules::perfectAttendanceBonusEligible(
                    $review['expected_days'],
                    $review['verified_days'],
                    $review['late'],
                    $review['absent'],
                    $review['leave_used'],
                    $review['unauthorized_exits']
                );
            $review['reasons'] = $this->reasons($review, $yearComplete);

            return [$employee->id => $review];
        });
    }

    private function effectiveTime(HrShiftAssignment $shift, string $action): ?string
    {
        return $shift->corrections
            ->first(fn ($correction) => $correction->status === 'approved' && $correction->action === $action
                && $correction->decided_at_utc !== null && (int) $correction->decided_by > 0
                && (int) $correction->decided_by !== (int) $correction->requested_by)
            ?->corrected_at_utc
            ?? $shift->punches->firstWhere('action', $action)?->occurred_at_utc;
    }

    private function approvedLeaveDays(Collection $leaves, int $year): int
    {
        $days = [];
        foreach ($leaves->where('status', 'approved') as $leave) {
            $date = CarbonImmutable::parse(max("$year-01-01", $leave->starts_on));
            $end = CarbonImmutable::parse(min("$year-12-31", $leave->ends_on));
            while ($date->lessThanOrEqualTo($end)) {
                $days[$date->toDateString()] = true;
                $date = $date->addDay();
            }
        }

        return count($days);
    }

    private function reasons(array $review, bool $yearComplete): array
    {
        $reasons = [];
        if (!$yearComplete) {
            $reasons[] = 'Year still in progress';
        }
        if ($review['expected_days'] === 0) {
            $reasons[] = 'No scheduled shifts';
        }
        foreach ([
            'leave_used' => 'Approved leave',
            'late' => 'Late arrivals',
            'absent' => 'Absences or after-cutoff arrivals',
            'unauthorized_exits' => 'Missing or early checkouts',
            'pending_requests' => 'Pending attendance or leave requests',
        ] as $field => $label) {
            if ($review[$field] > 0) {
                $reasons[] = $label.': '.$review[$field];
            }
        }

        return $reasons;
    }
}

