<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Compare the frozen offline invoice manifest with projected originals.
 * Internal inputs only. Never take the roster or seals from a close request.
 * This is one precondition, not authorization to close. The caller must hold
 * the company/writer locks at finalization and supply authenticated, immutable
 * seals from every enrolled writer for the same close attempt.
 */
final class PosOfflineCloseCutoff
{
    public const PENDING = 'A counter has unsynced orders or cash for this day. Reconcile the original entries before closing.';

    public const CHANGED = 'Counter bills changed. Review the updated totals before closing.';

    /** Opaque comparison only. Never a substitute for a writer seal, authority or CSRF. */
    public function invoicePreview(int $company, ?int $branch, string $day, int $actor): ?string
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumns('pos_transactions', [
            'business_date', 'offline_uuid', 'company_id', 'id', 'total_amount',
        ])) return null;
        $rows = DB::table('pos_transactions')->where('company_id', $company)
            ->where('business_date', $day)->whereNotNull('offline_uuid')->orderBy('id');
        if ($branch && \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'branch_id')) {
            $rows->where(fn ($q) => $q->where('branch_id', $branch)->orWhereNull('branch_id'));
        }
        $stamp = hash_init('sha256');
        hash_update($stamp, json_encode([$company, $branch, $day, $actor], JSON_THROW_ON_ERROR));
        $roster = app(PosCounterWriterDay::class)->status($company, $branch, $day);
        if ($roster) hash_update($stamp, $roster['version']);
        foreach ($rows->select(['id', 'offline_uuid', 'total_amount'])->cursor() as $bill) {
            hash_update($stamp, json_encode($bill, JSON_THROW_ON_ERROR));
        }
        return hash_final($stamp);
    }

    // Positive evidence of a pending original. Absence here never establishes
    // that a disconnected counter has finished writing its journal.
    public function pending(int $company, ?int $branch, string $date): bool
    {
        if (PosOfflineRider::pending($company, $branch, $date)) return true;
        if (!\Illuminate\Support\Facades\Schema::hasColumns('agent_core_events', [
            'company_id', 'event_scope', 'lease_id', 'projection_status', 'payload',
        ])) return false;

        $events = \App\Models\AgentCoreEvent::query()->where('company_id', $company)
            ->whereNotNull('lease_id')
            ->whereIn('projection_status', ['received', 'blocked-dependency', 'retryable', 'reconciliation-required'])
            ->select(['id', 'event_scope', 'payload'])->lazyById(100);
        foreach ($events as $event) {
            if ((string) ($event->event_scope['branch_id'] ?? '') !== (string) ($branch ?? 0)) continue;
            $payload = $event->payload;
            $data = $payload['data'] ?? [];
            $day = match ($payload['command_type'] ?? null) {
                'order.hold' => $data['order_snapshot']['business_date'] ?? null,
                'order.settle' => $data['sale_snapshot']['business_date'] ?? null,
                'cash.open', 'cash.expense', 'refund.record', 'wasooli.record' => $data['business_date'] ?? null,
                default => null,
            };
            if ($day === $date) return true;
        }

        return false;
    }

    /**
     * @param array<int,int> $writers writer enrollment ID => cashier ID
     * @param array<int,array{scope:array, originals:list<string>}> $seals
     */
    public function revision(int $company, ?int $branch, string $date, string $attempt, array $writers, array $seals): string
    {
        if (!$writers || !Str::isUuid($attempt)) {
            $this->stop('Verify the offline counter roster before closing.');
        }
        ksort($writers);
        ksort($seals);
        if (array_keys($writers) !== array_keys($seals)) {
            $this->stop('Reconnect and reconcile every authorized counter before closing.');
        }
        $expected = [];
        foreach ($writers as $writer => $actor) {
            $seal = $seals[$writer];
            $ids = $seal['originals'] ?? null;
            if (!is_int($writer) || $writer <= 0 || !is_int($actor) || $actor <= 0
                || ($seal['scope'] ?? null) !== [$company, $branch, $date, $attempt, $writer, $actor]
                || !is_array($ids) || !array_is_list($ids)) {
                $this->stop('Refresh the counter reconciliation for this outlet and day.');
            }
            foreach ($ids as $id) {
                if (!is_string($id) || !Str::isUuid($id) || isset($expected[$id])) {
                    $this->stop('Check conflicting original invoice references.');
                }
                $expected[$id] = $actor;
            }
        }

        $rows = DB::table('pos_transactions')->where('company_id', $company)
            ->where('branch_id', $branch)->where('business_date', $date)
            ->orderBy('id')->get(['id', 'offline_uuid', 'created_by', 'status', 'total_amount', 'payment_method']);
        foreach ($rows as $row) {
            if ($row->offline_uuid === null) {
                continue;
            }
            if (!isset($expected[$row->offline_uuid]) || $expected[$row->offline_uuid] !== (int) $row->created_by) {
                $this->stop('Reconcile the changed invoice list before closing.');
            }
            unset($expected[$row->offline_uuid]);
        }
        if ($expected) {
            $this->stop('Wait for all original offline invoices to sync before closing.');
        }

        return hash('sha256', json_encode([$writers, $seals, $rows], JSON_THROW_ON_ERROR));
    }

    public function assertUnchanged(string $preview, string $current): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $current) || !hash_equals($current, $preview)) {
            $this->stop('The day changed. Review the updated totals before closing.');
        }
    }

    private function stop(string $message): never
    {
        throw ValidationException::withMessages(['day_close' => [$message]]);
    }
}
