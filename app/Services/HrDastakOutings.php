<?php

namespace App\Services;

use App\Models\HrEmployee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HrDastakOutings
{
    private const ZONE = 'Asia/Karachi';

    public function __construct(private HrWorkspaceAccess $access, private HrDastakProfile $profiles)
    {
    }

    private function clock(mixed $time): bool
    {
        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $time);
    }

    private function validateItem(array $p, array $i, HrEmployee $staff): void
    {
        $now = CarbonImmutable::now(self::ZONE);
        abort_unless(HrDastakProfile::fields($i, [
            'kind', 'person', 'employee_id', 'id', 'parent', 'day', 'requested', 'expires',
            'minutes', 'purpose', 'reason', 'state', 'decided', 'note',
        ]) && HrDastakProfile::id($i['id'])
            && ($i['kind'] === 'exit' ? $i['parent'] === 0 : HrDastakProfile::id($i['parent']))
            && HrDastakProfile::day($i['day']) && $this->clock($i['requested'])
            && $i['day'].' '.$i['requested'] <= $now->toDateTimeString()
            && is_int($i['expires']) && $i['expires'] > 0 && $i['expires'] <= 86400
            && is_int($i['minutes']) && $i['minutes'] >= 1 && $i['minutes'] <= 1439
            && in_array($i['purpose'], ['Personal', 'Office work', 'Lunch', 'Other'], true)
            && is_string($i['reason']) && trim($i['reason']) !== '' && mb_strlen($i['reason']) <= 180
            && is_string($i['note']) && mb_strlen($i['note']) <= 180
            && in_array($i['state'], ['pending', 'approved', 'rejected', 'expired'], true), 422);
        abort_unless($i['day'] >= $p['from'] && $i['day'] <= $p['until']
            && (!$staff->joined_on || $staff->joined_on->toDateString() <= $i['day']), 403);
        if (in_array($i['state'], ['approved', 'rejected'], true)) {
            abort_unless($this->clock($i['decided']) && $i['decided'] >= $i['requested']
                && $i['day'].' '.$i['decided'] <= $now->toDateTimeString()
                && ($i['state'] !== 'rejected' || trim($i['note']) !== ''), 422);
        } else {
            abort_unless($i['decided'] === '' && $i['note'] === '', 422);
        }
    }

    private function scope(array $p)
    {
        return DB::table('hr_dastak_outings')->where('organization_id', $p['organization_id'])
            ->where('source_id', $p['source_id']);
    }

    private function usable(object $row, array $p, array $binding, CarbonImmutable $now): bool
    {
        return $row->source_id === $p['source_id'] && $row->work_date === $now->toDateString()
            && (int) $row->employee_id === $binding['employee_id'] && (int) $row->person === $binding['person']
            && $row->staff_code === $binding['code'] && $row->employee_number === $binding['number']
            && $row->requested <= $now->format('H:i:s') && $row->expires > $now->secondsSinceMidnight();
    }

    /** The device applies a queued decision only after rechecking the actual trip under its write lock. */
    public function receive(array $p, array $binding, HrEmployee $staff, array $item): ?array
    {
        $this->validateItem($p, $item, $staff);
        $identity = [
            'organization_id' => $p['organization_id'], 'source_id' => $p['source_id'],
            'kind' => $item['kind'], 'external_id' => $item['id'],
        ];
        $request = $identity + [
            'person' => $item['person'], 'employee_id' => $item['employee_id'],
            'staff_code' => $binding['code'], 'employee_number' => $binding['number'],
            'work_date' => $item['day'], 'parent_external_id' => $item['parent'],
            'minutes' => $item['minutes'], 'requested' => $item['requested'], 'expires' => $item['expires'],
            'reason' => $item['reason'], 'purpose' => $item['purpose'],
        ];
        $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
        $stamp = now('UTC')->toDateTimeString();
        $pending = $item['state'] === 'pending';
        $outcome = [
            'state' => $item['state'], 'decided_clock' => $item['decided'] ?: null,
            'local_note' => $item['note'] === '' ? null : $item['note'],
            'confirmed_at_utc' => $pending ? null : $stamp,
        ];
        $table = DB::table('hr_dastak_outings');
        $row = (clone $table)->where($identity)->lockForUpdate()->first();
        if (!$row) {
            if ($item['kind'] === 'extension') {
                $parent = $this->scope($p)->where('kind', 'exit')->where('external_id', $item['parent'])->first();
                abort_unless($parent && $parent->state === 'approved' && $parent->work_date === $item['day']
                    && (int) $parent->employee_id === $item['employee_id'] && (int) $parent->person === $item['person']
                    && $parent->employee_number === $binding['number'] && $parent->staff_code === $binding['code']
                    && $parent->purpose === $item['purpose'] && $parent->decided_clock <= $item['requested'], 409);
            }
            $table->insert($request + $outcome + ['request_hash' => $hash, 'received_at_utc' => $stamp]);
            return null;
        }

        abort_unless(hash_equals($row->request_hash, $hash), 409);
        if ($row->state !== 'pending') {
            // Never deliver an old instruction to an office that has already decided.
            abort_unless($row->state === $item['state'] && $row->decided_clock === $outcome['decided_clock']
                && $row->local_note === $outcome['local_note'], 409);
            return null;
        }
        if (!$pending) {
            // A local decision or expiration may have won a race. Keep both outcomes for review.
            $table->where('id', $row->id)->update($outcome);
            return null;
        }
        if (!$row->decision || !$this->usable($row, $p, $binding, CarbonImmutable::now(self::ZONE))
            || (int) $staff->user_id === (int) $row->decided_by) {
            return null;
        }
        $this->access->membership($p['organization_id'], $row->decided_by, 'attendance.approve', true);
        $this->access->membership($p['organization_id'], $row->decided_by, 'leave.approve', true);
        return ['accept' => $row->decision === 'approved', 'note' => (string) $row->decision_note];
    }

    public function review(int $org, int $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($org, $actor, $id, $data) {
            $office = $this->access->membership($org, $actor, 'attendance.approve', true)->organization;
            $this->access->membership($org, $actor, 'leave.approve', true);
            $p = $this->profiles->get($org);
            abort_unless(($p['approvals'] ?? false) && $this->profiles->matches($office, $p), 403);
            app(HrPaidAccess::class)->requireForProtectedWrite($office, 'dastak.write');
            $row = $this->scope($p)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $staff = HrEmployee::where('organization_id', $org)->whereKey($row->employee_id)
                ->where('status', 'active')->lockForUpdate()->first();
            $binding = array_column($p['bindings'], null, 'employee_id')[$row->employee_id] ?? null;
            abort_unless($staff && $binding && $actor !== (int) $staff->user_id
                && $binding['number'] === $staff->employee_number
                && (!$staff->joined_on || $staff->joined_on->toDateString() <= $row->work_date), 403);

            $now = CarbonImmutable::now(self::ZONE);
            $source = DB::table('hr_dastak_sources')->where('organization_id', $org)
                ->where('source_id', $p['source_id'])->where('linked_company_id', $p['linked_company_id'])->first();
            if (!$source || $source->site !== $p['site'] || $source->source_id !== $p['source_id']
                || !HrDastakExchange::fresh($source->last_complete_utc)
                || $source->mapping_hash !== HrDastakProfile::mappingHash($p)
                || !$this->usable($row, $p, $binding, $now) || $p['from'] > $row->work_date || $row->work_date > $p['until']
                || $row->state !== 'pending' || $row->decision !== null || !hash_equals($row->request_hash, $data['version'])) {
                throw ValidationException::withMessages(['decision' => 'This request is no longer available. Refresh the dashboard.']);
            }
            $note = trim(preg_replace('/\s+/u', ' ', (string) ($data['note'] ?? '')));
            if (preg_match('/[\p{C}\p{Z}]/u', str_replace(' ', '', $note))) {
                throw ValidationException::withMessages(['note' => 'Use plain text in the decision note.']);
            }
            if ($data['decision'] === 'rejected' && $note === '') {
                throw ValidationException::withMessages(['note' => 'Enter a reason for rejection.']);
            }
            DB::table('hr_dastak_outings')->where('id', $id)->update([
                'decision' => $data['decision'], 'decision_note' => $note,
                'decided_by' => $actor, 'decision_utc' => $now->utc()->toDateTimeString(),
            ]);
        }, 3);
    }

    public function listing(array $p, array $day, int $actor): array
    {
        if (!($p['approvals'] ?? false) || !$day['rows']) {
            return [];
        }

        $links = array_column($p['bindings'], null, 'employee_id');
        $now = CarbonImmutable::now(self::ZONE);
        $items = [];
        $requests = $this->scope($p)->where('work_date', $day['day'])
            ->whereIntegerInRaw('employee_id', array_keys($day['rows']))
            ->orderByRaw("CASE WHEN state='pending' AND decision IS NULL THEN 0 ELSE 1 END")
            ->orderByDesc('requested')->orderByDesc('id')->get();
        $own = HrEmployee::where('organization_id', $p['organization_id'])->where('user_id', $actor)->pluck('id')->all();
        foreach ($requests as $row) {
            $binding = $links[$row->employee_id];
            if ($row->source_id !== $p['source_id'] || $binding['person'] !== (int) $row->person
                || $binding['number'] !== $row->employee_number || $binding['code'] !== $row->staff_code) {
                continue;
            }
            $open = $row->state === 'pending' && $this->usable($row, $p, $binding, $now);
            $row->canDecide = $open && !$row->decision && $day['fresh'] && !in_array($row->employee_id, $own);
            $row->status = match (true) {
                $row->state === 'pending' && !$open => 'Expired',
                $row->state === 'pending' && $row->decision !== null => 'Awaiting office confirmation',
                $row->state === 'pending' && !$day['fresh'] => 'Awaiting sync',
                $row->state === 'pending' => 'Pending',
                $row->decision && $row->decision !== $row->state => 'Office '.ucfirst($row->state).' · Review',
                default => ucfirst($row->state),
            };
            $items[] = $row;
        }
        return $items;
    }
}
