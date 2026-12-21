<?php

namespace App\Services;

use App\Models\HrEmployee;
use Illuminate\Support\Facades\DB;

final class HrReviewedTerminals
{
    public function __construct(private HrWorkspaceAccess $access, private HrTerminalEvidenceIntake $intake)
    {
    }

    public function register(int $organizationId, string $reference): int
    {
        $actorId = $this->actorId();
        validator(['reference' => $reference], [
            'reference' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9.-]{3,79}$/D'],
        ])->validate();

        return DB::transaction(function () use ($organizationId, $reference, $actorId): int {
            $this->access->membership($organizationId, $actorId, 'attendance.approve', lock: true);
            $table = DB::table('hr_reviewed_terminals');
            $existing = (clone $table)->where('organization_id', $organizationId)
                ->where('terminal_reference', $reference)->lockForUpdate()->first();
            if ($existing) {
                abort_unless((bool) $existing->enabled, 409, 'A revoked terminal cannot be silently re-enabled.');

                return (int) $existing->id;
            }

            $id = $table->insertGetId([
                'organization_id' => $organizationId, 'terminal_reference' => $reference,
                'enabled' => true, 'reviewed_by' => $actorId, 'reviewed_at_utc' => now('UTC')->format('Y-m-d H:i:s'),
            ]);
            $this->audit($organizationId, $actorId, $id, null, 'terminal_reviewed');

            return $id;
        }, 3);
    }

    public function bind(int $organizationId, int $terminalId, int $employeeId): int
    {
        $actorId = $this->actorId();

        return DB::transaction(function () use ($organizationId, $terminalId, $employeeId, $actorId): int {
            $this->access->membership($organizationId, $actorId, 'attendance.approve', lock: true);
            $terminal = DB::table('hr_reviewed_terminals')->where('organization_id', $organizationId)
                ->where('id', $terminalId)->where('enabled', true)->lockForUpdate()->first();
            abort_unless($terminal, 404);
            $this->access->membership($organizationId, (int) $terminal->reviewed_by, 'attendance.approve');
            HrEmployee::query()->where('organization_id', $organizationId)->where('status', 'active')
                ->lockForUpdate()->findOrFail($employeeId);

            $table = DB::table('hr_terminal_employee_bindings');
            $existing = (clone $table)->where('organization_id', $organizationId)->where('terminal_id', $terminalId)
                ->where('employee_id', $employeeId)->where('enabled', true)->lockForUpdate()->first();
            if ($existing) {
                return (int) $existing->id;
            }

            $id = $table->insertGetId([
                'organization_id' => $organizationId, 'terminal_id' => $terminalId, 'employee_id' => $employeeId,
                'enabled' => true, 'reviewed_by' => $actorId, 'reviewed_at_utc' => now('UTC')->format('Y-m-d H:i:s'),
            ]);
            $this->audit($organizationId, $actorId, $terminalId, $id, 'binding_reviewed');

            return $id;
        }, 3);
    }

    public function revoke(int $organizationId, int $terminalId, ?int $bindingId = null): void
    {
        $actorId = $this->actorId();
        DB::transaction(function () use ($organizationId, $terminalId, $bindingId, $actorId): void {
            $this->access->membership($organizationId, $actorId, 'attendance.approve', lock: true);
            $terminal = DB::table('hr_reviewed_terminals')->where('organization_id', $organizationId)
                ->where('id', $terminalId);
            $record = (clone $terminal)->lockForUpdate()->first();
            abort_unless($record, 404);

            $target = $terminal;
            if ($bindingId !== null) {
                $target = DB::table('hr_terminal_employee_bindings')->where('organization_id', $organizationId)
                    ->where('terminal_id', $terminalId)->where('id', $bindingId);
                $record = (clone $target)->lockForUpdate()->first();
                abort_unless($record, 404);
            }
            if (! (bool) $record->enabled) {
                return;
            }

            $target->update(['enabled' => false]);
            $this->audit($organizationId, $actorId, $terminalId, $bindingId,
                $bindingId === null ? 'terminal_revoked' : 'binding_revoked');
        }, 3);
    }

    /** Called by a reviewed staff import flow only; not a device-facing protocol. */
    public function import(int $organizationId, int $terminalId, array $normalizedEvent): int
    {
        $actorId = $this->actorId();
        // Audit only the first acceptance, not an idempotent retry.
        return DB::transaction(function () use ($organizationId, $terminalId, $normalizedEvent, $actorId): int {
            $this->access->membership($organizationId, $actorId, 'attendance.approve', lock: true);
            $id = $this->intake->record($organizationId, $actorId, $terminalId, $normalizedEvent);
            $seen = DB::table('hr_terminal_review_events')->where('organization_id', $organizationId)
                ->where('terminal_id', $terminalId)->where('evidence_id', $id)->exists();
            if (! $seen) {
                $this->audit($organizationId, $actorId, $terminalId, (int) $normalizedEvent['binding_id'], 'evidence_imported', $id);
            }

            return $id;
        }, 3);
    }

    /**
     * Retained normalized evidence, not accepted punches. No raw device identity or replay material.
     *
     * @return array{rows: list<array{id: int, terminal_id: int, employee_id: int, action: string, occurred_at_utc: string, recorded_at_utc: string}>, next_before_id: ?int}
     */
    public function evidenceForReview(int $organizationId, ?int $terminalId = null, ?int $beforeId = null, int $limit = 50): array
    {
        $this->access->membership($organizationId, $this->actorId(), 'attendance.approve');
        abort_unless($limit >= 1 && $limit <= 100 && ($beforeId === null || $beforeId > 0), 422);
        if ($terminalId !== null) {
            abort_unless(DB::table('hr_reviewed_terminals')->where('organization_id', $organizationId)
                ->where('id', $terminalId)->exists(), 404);
        }

        // These retained IDs have no composite foreign keys. Check their original
        // workspace and mapping before paginating, including on the unfiltered page.
        // Revoking a terminal or binding must not discard valid historical evidence.
        $evidence = DB::table('hr_terminal_attendance_evidence as e')
            ->join('hr_reviewed_terminals as t', 't.id', '=', 'e.terminal_id')
            ->join('hr_terminal_employee_bindings as b', 'b.id', '=', 'e.binding_id')
            ->join('hr_employees as h', 'h.id', '=', 'e.employee_id')
            ->where('e.organization_id', $organizationId)
            ->whereColumn('t.organization_id', 'e.organization_id')
            ->whereColumn('b.organization_id', 'e.organization_id')
            ->whereColumn('h.organization_id', 'e.organization_id')
            ->whereColumn('b.terminal_id', 'e.terminal_id')
            ->whereColumn('b.employee_id', 'e.employee_id')
            ->when($terminalId !== null, fn ($query) => $query->where('e.terminal_id', $terminalId))
            ->when($beforeId !== null, fn ($query) => $query->where('e.id', '<', $beforeId))
            ->orderByDesc('e.id')->limit($limit + 1)
            ->get(['e.id', 'e.terminal_id', 'e.employee_id', 'e.action', 'e.occurred_at_utc', 'e.recorded_at_utc']);
        $rows = $evidence->take($limit)->map(static fn ($row): array => [
            'id' => (int) $row->id,
            'terminal_id' => (int) $row->terminal_id,
            'employee_id' => (int) $row->employee_id,
            'action' => (string) $row->action,
            'occurred_at_utc' => (string) $row->occurred_at_utc,
            'recorded_at_utc' => (string) $row->recorded_at_utc,
        ])->values()->all();

        return ['rows' => $rows, 'next_before_id' => $evidence->count() > $limit ? $rows[count($rows) - 1]['id'] : null];
    }

    private function actorId(): int
    {
        $id = (int) auth('hr')->id();
        abort_unless($id > 0, 403, 'HR staff sign-in required.');

        return $id;
    }

    private function audit(int $organizationId, int $actorId, int $terminalId, ?int $bindingId, string $action, ?int $evidenceId = null): void
    {
        DB::table('hr_terminal_review_events')->insert([
            'organization_id' => $organizationId, 'actor_user_id' => $actorId, 'terminal_id' => $terminalId,
            'binding_id' => $bindingId, 'evidence_id' => $evidenceId, 'action' => $action,
            'created_at' => now('UTC')->format('Y-m-d H:i:s'),
        ]);
    }
}
