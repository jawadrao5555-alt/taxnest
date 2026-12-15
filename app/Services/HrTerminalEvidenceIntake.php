<?php

namespace App\Services;

use App\Models\HrEmployee;
use App\Support\Hr\BiometricEventKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Internal, staff-authorized intake of already normalized terminal-event evidence.
 * This is not a device-facing route or a credential, punch, or payroll adapter.
 */
final class HrTerminalEvidenceIntake
{
    public function __construct(private HrWorkspaceAccess $access)
    {
    }

    public function record(int $organizationId, int $actorId, int $terminalId, array $event): int
    {
        $this->access->membership($organizationId, $actorId, 'attendance.approve');
        $data = validator(['event' => $event], [
            'event' => ['required', 'array:event_id,binding_id,action,occurred_at_utc'],
            'event.event_id' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D'],
            'event.binding_id' => ['required', 'integer', 'min:1'],
            'event.action' => ['required', 'in:check_in,check_out'],
            'event.occurred_at_utc' => ['required', 'date_format:Y-m-d\\TH:i:s\\Z'],
        ])->validate()['event'];
        $recorded = CarbonImmutable::now('UTC');
        $occurred = CarbonImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $data['occurred_at_utc'], 'UTC');
        if ($occurred->isAfter($recorded)) {
            throw ValidationException::withMessages(['event.occurred_at_utc' => 'Future events need review.']);
        }

        return DB::transaction(function () use ($organizationId, $actorId, $terminalId, $data, $occurred, $recorded): int {
            $this->access->membership($organizationId, $actorId, 'attendance.approve', lock: true);
            $stamp = $recorded->format('Y-m-d H:i:s');
            $terminal = DB::table('hr_reviewed_terminals')->where('organization_id', $organizationId)->where('id', $terminalId)
                ->where('enabled', true)->where('reviewed_by', '>', 0)->where('reviewed_at_utc', '<=', $stamp)
                ->lockForUpdate()->first();
            abort_unless($terminal, 404);
            $this->access->membership($organizationId, (int) $terminal->reviewed_by, 'attendance.approve');

            $binding = DB::table('hr_terminal_employee_bindings')->where('organization_id', $organizationId)
                ->where('terminal_id', $terminalId)->where('id', $data['binding_id'])->where('enabled', true)
                ->where('reviewed_by', '>', 0)->where('reviewed_at_utc', '<=', $stamp)->lockForUpdate()->first();
            abort_unless($binding && HrEmployee::query()->where('organization_id', $organizationId)
                ->where('status', 'active')->whereKey($binding->employee_id)->lockForUpdate()->first(), 404);
            $this->access->membership($organizationId, (int) $binding->reviewed_by, 'attendance.approve');

            $key = BiometricEventKey::make($organizationId, (string) $terminal->id, $data['event_id']);
            $canonical = [$terminalId, (int) $binding->id, (int) $binding->employee_id, $data['action'], $occurred->toIso8601String()];
            $digest = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
            $evidence = DB::table('hr_terminal_attendance_evidence');
            $original = (clone $evidence)->where('organization_id', $organizationId)->where('terminal_id', $terminalId)
                ->where('event_key', $key)->lockForUpdate()->first();
            if ($original) {
                if (! hash_equals($original->content_hash, $digest)) {
                    throw ValidationException::withMessages(['event.event_id' => 'This event already has different evidence.']);
                }

                return (int) $original->id;
            }

            return $evidence->insertGetId([
                'organization_id' => $organizationId,
                'terminal_id' => $terminalId,
                'binding_id' => $binding->id,
                'employee_id' => $binding->employee_id,
                'event_key' => $key,
                'content_hash' => $digest,
                'action' => $data['action'],
                'occurred_at_utc' => $occurred->format('Y-m-d H:i:s'),
                'recorded_by' => $actorId,
                'recorded_at_utc' => $stamp,
            ]);
        }, 3);
    }
}
