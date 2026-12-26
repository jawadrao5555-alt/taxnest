<?php

namespace App\Services;

use App\Models\HrEmployee;
use App\Models\HrLeaveRequest;
use App\Models\HrOrganization;
use App\Models\HrPayrollLine;
use App\Models\HrPayrollPeriod;
use App\Models\HrShiftAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Closed-month Dastak sign-offs prepare drafts. HR keeps its normal final approval authority. */
final class HrDastakPayroll
{
    public function __construct(
        private HrWorkspaceAccess $access,
        private HrDastakProfile $profiles,
        private HrPayroll $payroll,
        private HrPaidAccess $paid,
    ) {
    }

    /** Called in the authenticated, workspace-locked exchange transaction. Amounts are whole PKR. */
    public function receive(array $p, array $item): void
    {
        $fields = [...array_keys(HrPayrollLine::INPUTS), 'net'];
        abort_unless(HrDastakProfile::fields($item, ['kind', 'person', 'employee_id', 'period', 'revision',
            'fingerprint', 'state', ...$fields]) && $item['kind'] === 'salary'
            && HrDastakProfile::id($item['person']) && HrDastakProfile::id($item['employee_id'])
            && HrDastakProfile::id($item['revision']) && is_string($item['fingerprint'])
            && preg_match('/^[a-f0-9]{64}$/D', $item['fingerprint'])
            && in_array($item['state'], ['approved', 'withdrawn'], true)
            && is_string($item['period']) && HrDastakProfile::day($item['period'].'-01')
            && $item['period'] < now('Asia/Karachi')->format('Y-m'), 422);
        $amounts = [];
        foreach ($fields as $field) {
            $value = $item[$field];
            abort_unless(is_int($value) && $value >= 0 && $value <= 999999999
                && ($item['state'] === 'approved' || $value === 0), 422);
            $amounts[$field] = $value;
        }
        abort_unless($amounts['basic'] + $amounts['allowances'] + $amounts['overtime']
            + $amounts['bonus'] - $amounts['deductions'] === $amounts['net'], 422);

        $org = $p['organization_id'];
        $actor = $p['actor_id'] ?? null;
        $start = $item['period'].'-01';
        $end = CarbonImmutable::parse($start, 'Asia/Karachi')->endOfMonth()->toDateString();
        abort_unless(($p['payroll'] ?? false) === true && HrDastakProfile::id($actor)
            && $p['from'] <= $start && $end <= $p['until'], 403);
        $office = $this->access->membership($org, $actor, 'payroll.write', lock: true)->organization;
        $this->paid->requireForProtectedWrite($office, 'dastak.write');
        abort_unless($this->profiles->matches($office, $p), 403);
        $id = $item['employee_id'];
        $binding = array_column($p['bindings'], null, 'employee_id')[$id] ?? null;
        $employee = $office->employees()->where('status', 'active')->lockForUpdate()->find($id);
        abort_unless($employee && $binding && $binding['person'] === $item['person']
            && $binding['number'] === $employee->employee_number
            && (!$employee->joined_on || $employee->joined_on->toDateString() <= $end), 403);

        $period = $this->payroll->create($org, $actor, ['month' => $item['period']])->refresh();
        $key = ['organization_id' => $org, 'period_id' => $period->id, 'employee_id' => $id];
        $row = $key + [
            'person' => $item['person'], 'employee_number' => $employee->employee_number,
            'site' => $p['site'], 'source_id' => $p['source_id'], 'linked_company_id' => $p['linked_company_id'],
            'revision' => $item['revision'], 'fingerprint' => $item['fingerprint'], 'state' => $item['state'],
            'amounts' => json_encode($amounts, JSON_THROW_ON_ERROR),
        ];
        $prior = DB::table('hr_dastak_salaries')->where($key)->latest('id')->lockForUpdate()->first();
        if ($prior) {
            abort_unless($this->sameSource($prior, $p, $binding)
                && $item['revision'] >= (int) $prior->revision, 409);
            if ($item['revision'] === (int) $prior->revision) {
                abort_unless($prior->fingerprint === $row['fingerprint'] && $prior->amounts === $row['amounts']
                    && $prior->state === $row['state'], 409);
                return;
            }
        }
        $outcome = 'locked';
        $snapshot = null;
        if (!$period->isApproved()) {
            // Never replace an existing line or restore a line removed by a payroll editor.
            $line = $period->lines()->where('employee_id', $id)->first();
            if (!$line && !$prior && $item['state'] === 'approved') {
                $this->writeDraft($period, $actor, $id, $amounts);
                $line = $period->lines()->where('employee_id', $id)->firstOrFail();
                $evidence = $this->evidence($period, [$id])[$id];
                $outcome = $evidence['flag'] ? 'review' : 'imported';
                $snapshot = $this->snapshot($line, $evidence);
            } else {
                $outcome = !$line && $item['state'] === 'withdrawn' ? 'omitted' : 'review';
                $snapshot = $outcome === 'omitted' ? $this->snapshot(null, $this->evidence($period, [$id])[$id]) : null;
                $period->increment('version');
            }
        }
        DB::table('hr_dastak_salaries')->insert($row + [
            'received_by' => $actor, 'received_at_utc' => now('UTC')->toDateTimeString(),
            'outcome' => $outcome, 'snapshot' => $snapshot,
        ]);
    }

    private function sameSource(object $row, array $p, ?array $binding): bool
    {
        return $row->source_id === $p['source_id'] && $row->site === $p['site']
            && ($row->linked_company_id === null ? null : (int) $row->linked_company_id) === $p['linked_company_id']
            && $binding && (int) $row->person === $binding['person'] && $row->employee_number === $binding['number'];
    }

    private function writeDraft(HrPayrollPeriod $period, int $actor, int $id, array $amounts): void
    {
        $this->payroll->saveLine($period->organization_id, $actor, $period->id,
            ['employee_id' => $id, 'version' => $period->version] + array_map('strval', array_intersect_key($amounts, HrPayrollLine::INPUTS)));
    }

    private function snapshot(?HrPayrollLine $line, array $evidence): string
    {
        return hash('sha256', json_encode([$line?->getRawOriginal(), $evidence], JSON_THROW_ON_ERROR));
    }

    /** Bind approvals to this month's shifts, corrections, leave, departures and existing payroll recipient. */
    private function evidence(HrPayrollPeriod $period, array $ids): array
    {
        $org = $period->organization_id;
        $range = [$period->month->toDateString(), $period->month->endOfMonth()->toDateString()];
        $rows = array_fill_keys($ids, ['flag' => false, 'pending' => false, 'shifts' => [], 'trips' => []]);
        $employees = HrEmployee::query()->where('organization_id', $org)->whereIntegerInRaw('id', $ids)
            ->get(['id', 'user_id', 'status', 'employee_number', 'joined_on'])->keyBy('id');
        foreach ($rows as $id => $unused) {
            $rows[$id]['employee'] = $employees->get($id)?->getRawOriginal();
        }
        $shifts = HrShiftAssignment::query()->where('organization_id', $org)->whereIntegerInRaw('employee_id', $ids)
            ->whereBetween('work_date', $range)->orderBy('id')
            ->with([
                'punches' => fn ($q) => $q->where('organization_id', $org)->orderBy('id'),
                'corrections' => fn ($q) => $q->where('organization_id', $org)->orderBy('id'),
                'fieldDutyRequests' => fn ($q) => $q->where('organization_id', $org)->orderBy('id'),
            ])->get();
        foreach ($shifts as $shift) {
            $id = $shift->employee_id;
            $rows[$id]['shifts'][$shift->work_date] = $shift->toArray();
            if ($shift->punches->count() !== 2 || $shift->corrections->isNotEmpty() || $shift->fieldDutyRequests->isNotEmpty()) {
                $rows[$id]['flag'] = true;
            }
            if ($shift->corrections->contains('status', 'requested') || $shift->fieldDutyRequests->contains('status', 'requested')) {
                $rows[$id]['pending'] = true;
            }
        }
        $leave = HrLeaveRequest::query()->where('organization_id', $org)->whereIntegerInRaw('employee_id', $ids)
            ->where('starts_on', '<=', $range[1])->where('ends_on', '>=', $range[0])->orderBy('id')
            ->get(['id', 'employee_id', 'status', 'starts_on', 'ends_on', 'category']);
        foreach ($leave as $request) {
            $rows[$request->employee_id]['leave'][] = $request->getRawOriginal();
            if ($request->status === 'requested') {
                $rows[$request->employee_id]['pending'] = true;
            } elseif ($request->status === 'approved') {
                $rows[$request->employee_id]['flag'] = true;
            }
        }
        $scope = fn ($table) => DB::table($table)->where('organization_id', $org)->whereIntegerInRaw('employee_id', $ids)
            ->whereBetween('work_date', $range)->orderBy('id');
        foreach ($scope('hr_dastak_events')->get(['employee_id', 'content_hash', 'voided_at_utc']) as $event) {
            $rows[$event->employee_id]['events'][] = $event;
        }
        foreach ($scope('hr_dastak_days')->get(['employee_id', 'work_date', 'state']) as $day) {
            $rows[$day->employee_id]['days'][$day->work_date] = $day;
            if ($day->state === 'pending') {
                $rows[$day->employee_id]['pending'] = true;
            } elseif ($day->state !== 'recorded') {
                $rows[$day->employee_id]['flag'] = true;
            }
        }
        foreach ($scope('hr_dastak_outings')->get(['id', 'employee_id', 'work_date', 'minutes', 'state', 'decision']) as $trip) {
            $rows[$trip->employee_id]['trips'][] = $trip;
            if ($trip->state === 'pending') {
                $rows[$trip->employee_id]['pending'] = true;
            } elseif ($trip->state !== 'approved' || ($trip->decision && $trip->decision !== $trip->state)) {
                $rows[$trip->employee_id]['flag'] = true;
            }
        }
        foreach ($rows as $id => $row) {
            if (!$row['shifts'] || array_diff_key($row['shifts'], $row['days'] ?? [])
                || array_diff_key($row['days'] ?? [], $row['shifts'])) {
                $rows[$id]['flag'] = true;
            }
        }

        return $rows;
    }

    public function review(HrPayrollPeriod $period): array
    {
        $org = $period->organization_id;
        $latest = DB::table('hr_dastak_salaries')->where('organization_id', $org)->where('period_id', $period->id)
            ->selectRaw('MAX(id)')->groupBy('employee_id');
        $records = DB::table('hr_dastak_salaries')->whereIn('id', $latest)->orderBy('employee_id')->get();
        if ($records->isEmpty()) {
            return [];
        }
        $decisions = DB::table('hr_dastak_pay_reviews')->whereIntegerInRaw('salary_id', $records->pluck('id')->all())
            ->orderBy('id')->get()->keyBy('salary_id');
        $lines = $period->lines()->get()->keyBy('employee_id');
        $evidence = $this->evidence($period, $records->pluck('employee_id')->all());
        $result = [];
        $ready = true;
        foreach ($records as $salary) {
            $id = (int) $salary->employee_id;
            $choice = $decisions->get($salary->id);
            $details = $evidence[$id];
            $line = $lines->get($id);
            $snapshot = $this->snapshot($line, $details);
            $outcome = $choice?->decision ?? $salary->outcome;
            $person = $details['employee'];
            $recipientChanged = !$person || $person['status'] !== 'active'
                || $person['employee_number'] !== $salary->employee_number
                || ($line && ($line->employee_number !== $salary->employee_number
                    || (int) $line->employee_user_id !== (int) $person['user_id']));
            $pending = $details['pending'];
            $conflict = $outcome === 'review' || $recipientChanged
                || ($choice?->snapshot ?? $salary->snapshot) !== $snapshot;
            $ready = $ready && !$conflict && !$pending;
            $result[$id] = compact('salary', 'choice', 'snapshot', 'outcome', 'pending', 'conflict', 'recipientChanged') + [
                'amounts' => json_decode($salary->amounts, true, 8, JSON_THROW_ON_ERROR),
                'trips' => count($details['trips']), 'shifts' => count($details['shifts']),
                'hasLine' => (bool) $line, 'flag' => $details['flag'],
            ];
        }
        $token = hash('sha256', json_encode([$org, $period->id, $period->version, $result], JSON_THROW_ON_ERROR));
        return compact('result', 'ready', 'token');
    }

    private function checkReview(array $board, array $input): void
    {
        if (!$board || ($input['dastak_token'] ?? null) !== $board['token']) {
            throw ValidationException::withMessages(['version' => 'Attendance or salary changed. Reload and review the payroll.']);
        }
    }

    public function resolve(int $org, int $actor, int $periodId, int $employee, array $input): void
    {
        $data = validator($input, [
            'version' => ['required', 'integer', 'min:1'], 'dastak_token' => ['required', 'string'],
            'decision' => ['required', 'in:apply,keep,omit'], 'reason' => ['required', 'string', 'max:500'],
        ])->validate();
        DB::transaction(function () use ($org, $actor, $periodId, $employee, $data) {
            $office = $this->access->membership($org, $actor, 'payroll.write', lock: true)->organization;
            $this->paid->requireForProtectedWrite($office, 'dastak.write');
            $period = $office->payrollPeriods()->lockForUpdate()->findOrFail($periodId);
            abort_if($period->isApproved() || $period->version !== (int) $data['version'], 409);
            $board = $this->review($period);
            $this->checkReview($board, $data);
            $entry = $board['result'][$employee] ?? null;
            abort_unless($entry && !$entry['pending'] && !$entry['recipientChanged'], 409);
            $salary = $entry['salary'];
            $action = $data['decision'];
            $snapshot = $entry['snapshot'];
            if ($action === 'apply') {
                abort_unless($salary->state === 'approved', 409);
                $this->writeDraft($period, $actor, $employee, $entry['amounts']);
                $line = $period->lines()->where('employee_id', $employee)->firstOrFail();
                $snapshot = $this->snapshot($line, $this->evidence($period, [$employee])[$employee]);
            } else {
                // A withdrawal never authorizes keeping a stale line. Remove it or await a new sign-off.
                abort_unless(($action === 'omit' && !$entry['hasLine'])
                    || ($action === 'keep' && $entry['hasLine'] && $salary->state === 'approved'), 409);
                $period->increment('version');
            }
            DB::table('hr_dastak_pay_reviews')->insert([
                'salary_id' => $salary->id, 'reviewed_by' => $actor, 'reviewed_at_utc' => now('UTC')->toDateTimeString(),
                'decision' => $action, 'reason' => $data['reason'], 'snapshot' => $snapshot,
            ]);
        }, 3);
    }

    /** Called under the same organization and period locks used for ordinary payroll approval. */
    public function assertReady(HrOrganization $office, HrPayrollPeriod $period, array $input): void
    {
        $board = $this->review($period);
        if (!$board) {
            return;
        }
        $this->paid->requireForProtectedWrite($office, 'dastak.write');
        $this->checkReview($board, $input);
        if (!$board['ready'] || !in_array($input['dastak_checked'] ?? null, ['1', 1, true], true)) {
            throw ValidationException::withMessages(['version' => 'Resolve all Dastak exceptions and confirm the amounts before approval.']);
        }
        $p = $this->profiles->get($office->id);
        $active = ($p['payroll'] ?? false) && $this->profiles->matches($office, $p)
            && $p['from'] <= $period->month->toDateString() && $period->month->endOfMonth()->toDateString() <= $p['until']
            && now('Asia/Karachi')->toDateString() <= $p['until'];
        if ($active) {
            $this->access->membership($office->id, $p['actor_id'], 'payroll.write', lock: true);
            $bindings = array_column($p['bindings'], null, 'employee_id');
            $source = DB::table('hr_dastak_sources')->where('organization_id', $office->id)
                ->where('source_id', $p['source_id'])->where('linked_company_id', $p['linked_company_id'])->first();
            $active = $source && $source->source_id === $p['source_id'] && $source->site === $p['site']
                && hash_equals($source->mapping_hash, HrDastakProfile::mappingHash($p));
            $active = $active && HrDastakExchange::fresh($source->last_complete_utc)
                && HrDastakExchange::fresh($source->salary_complete_utc);
            foreach ($board['result'] as $id => $entry) {
                $active = $active && $this->sameSource($entry['salary'], $p, $bindings[$id] ?? null);
            }
        }
        if (!$active) {
            throw ValidationException::withMessages(['version' => 'Check the enrolled office and wait for fresh attendance and salary sync.']);
        }
    }
}
