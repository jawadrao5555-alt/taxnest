<?php

namespace App\Services;

use App\Models\HrAttendanceCorrection;
use App\Models\HrShiftAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HrAttendanceCorrections
{
    public function __construct(private HrWorkspaceAccess $access, private HrAttendance $attendance)
    {
    }

    public function ownShift(int $organization, int $actor, int $shift, bool $lock = false): HrShiftAssignment
    {
        $this->access->membership($organization, $actor, 'self.attendance', lock: $lock);

        return HrShiftAssignment::query()->where('organization_id', $organization)
            ->whereHas('employee', fn ($query) => $query->where('organization_id', $organization)
                ->where('status', 'active')->where('user_id', $actor))
            ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($shift);
    }

    public function submit(int $organization, int $actor, int $shift, array $attributes): HrAttendanceCorrection
    {
        $data = validator($attributes, [
            'request_key' => ['required', 'uuid'],
            'action' => ['required', 'in:check_in,check_out'],
            'corrected_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();

        return DB::transaction(function () use ($organization, $actor, $shift, $data) {
            $assignment = $this->ownShift($organization, $actor, $shift, lock: true);
            $corrected = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['corrected_at'], $assignment->timezone);
            $end = CarbonImmutable::parse($assignment->ends_at_utc, 'UTC');
            if (!$corrected || $corrected->format('Y-m-d\TH:i') !== $data['corrected_at']
                || $corrected > CarbonImmutable::now('UTC') || $corrected->toDateString() < $assignment->work_date
                || $corrected->toDateString() > $end->setTimezone($assignment->timezone)->toDateString()
                || ($data['action'] === 'check_in' && $corrected >= $end)) {
                throw ValidationException::withMessages(['corrected_at' => 'Choose a past time within the assigned shift dates.']);
            }

            $values = [
                'shift_id' => $shift, 'requested_by' => $actor, 'action' => $data['action'],
                'corrected_at_utc' => $corrected->utc()->format('Y-m-d H:i:s'), 'reason' => $data['reason'],
            ];
            $key = strtolower($data['request_key']);
            $existing = HrAttendanceCorrection::query()->where('organization_id', $organization)->where('request_key', $key)->first();
            if ($existing) {
                foreach ($values as $field => $value) {
                    if ($existing->{$field} !== $value) {
                        throw ValidationException::withMessages(['request_key' => 'This key belongs to a different correction.']);
                    }
                }

                return $existing;
            }
            if ($assignment->corrections()->where('organization_id', $organization)
                ->where('action', $data['action'])->where('status', 'requested')->exists()) {
                throw ValidationException::withMessages(['action' => 'There is already a pending correction for this time.']);
            }

            return HrAttendanceCorrection::create($values + [
                'organization_id' => $organization, 'request_key' => $key, 'status' => 'requested',
            ]);
        }, 3);
    }

    public function review(int $organization, int $actor, int $id, string $decision): void
    {
        validator(['decision' => $decision], ['decision' => ['required', 'in:approved,rejected']])->validate();

        DB::transaction(function () use ($organization, $actor, $id, $decision) {
            $this->access->membership($organization, $actor, 'attendance.approve', lock: true);
            $correction = HrAttendanceCorrection::query()->where('organization_id', $organization)->lockForUpdate()->findOrFail($id);
            abort_if((int) $correction->requested_by === $actor, 403);
            if ($correction->status === $decision && (int) $correction->decided_by === $actor) {
                return;
            }
            if ($correction->status !== 'requested') {
                throw ValidationException::withMessages(['decision' => 'This correction has already been decided.']);
            }
            if ($decision === 'approved') {
                $shift = $correction->shift()->where('organization_id', $organization)->lockForUpdate()->firstOrFail();
                $time = $correction->corrected_at_utc;
                $arrival = $this->attendance->effectiveTime($shift, 'check_in');
                $departure = $this->attendance->effectiveTime($shift, 'check_out');
                if (($correction->action === 'check_out' && ($arrival === null || $time < $arrival))
                    || ($correction->action === 'check_in' && $departure !== null && $time > $departure)) {
                    throw ValidationException::withMessages(['decision' => 'Check-in must be recorded before or at check-out.']);
                }
            }

            $correction->update([
                'status' => $decision, 'decided_by' => $actor,
                'decided_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
            ]);
        }, 3);
    }
}
