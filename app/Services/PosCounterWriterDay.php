<?php

namespace App\Services;

use App\Models\AgentCoreScopeLease;
use App\Models\Company;
use App\Models\PosDayCloseReport;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A writer is an encrypted store, not a rotating login/lease or a heartbeat.
 * All changes and final checks serialize on the same company row as inbox admission. */
final class PosCounterWriterDay
{
    private const TABLE = 'pos_counter_writer_days';
    public const WAIT = 'Reconnect each enrolled counter, sync its original entries and freeze the journals before closing.';

    private function writers(int $company, ?int $branch, string $date)
    {
        return DB::table(self::TABLE)->where('company_id', $company)->where('branch_id', $branch ?? 0)
            ->where('business_date', $date)->orderBy('id');
    }

    // Only pre-projection Hold refusals. A rejected payment, a table conflict,
    // revocation or an unknown fiscal outcome must never enter this path.
    private function reviewable(int $company, int $branch, string $date, $rows, bool $confirmed = false): array
    {
        if (!Schema::hasColumns('agent_core_events', ['lease_chain_hash', 'projection_status', 'event_scope'])) return [];
        $devices = $rows->groupBy('device_uid')->filter(fn ($group) => $group->count() === 1);
        // Audit facts survive a canceled challenge and a new trading day.
        // Never carry over a writer seal, preview, or an unchecked old payload.
        $findings = [];
        foreach (DB::table(self::TABLE)->where('company_id', $company)->where('branch_id', $branch)
            ->whereIn('device_uid', $devices->keys())->where('business_date', '<=', $date)
            ->where('history', 'like', '%confirmed_unserved%')->lazyById(100) as $prior) {
            $current = $devices->get($prior->device_uid)?->first();
            if (!$current || $current->journal_id !== $prior->journal_id) continue;
            foreach (json_decode($prior->history, true, 512, JSON_THROW_ON_ERROR) as $audit) {
                if (($audit['action'] ?? null) === 'confirmed_unserved' && !empty($audit['actor'])
                    && !empty($audit['review_key']) && !empty($audit['challenge'])) {
                    $findings[$audit['review_key']] = true;
                }
            }
        }
        $events = \App\Models\AgentCoreEvent::query()->where('company_id', $company)
            ->whereIn('device_uid', $devices->keys())->where('event_type', 'order.held')
            ->whereNotNull('lease_id')->whereNotNull('lease_chain_hash')->where('projection_status', 'rejected')
            ->orderBy('id')->lazyById(100);
        $result = [];
        foreach ($events as $event) {
            $scope = $event->event_scope;
            $order = $event->payload['data']['order_snapshot'] ?? [];
            $day = $order['business_date'] ?? '';
            if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || $day >= $date ||
                (string) ($scope['branch_id'] ?? '') !== (string) $branch ||
                (string) ($scope['company_id'] ?? '') !== (string) $company ||
                ($scope['device_id'] ?? null) !== $event->device_uid || empty($scope['user_id']) ||
                ($event->payload['command_type'] ?? null) !== 'order.hold' ||
                !in_array($event->projection_result['code'] ?? null, ['delivery_conflict', 'inclusive_context', 'totals_mismatch'], true) ||
                !empty($order['table_id']) || empty($order['order_id']) ||
                $order['order_id'] !== ($event->payload['aggregate_id'] ?? null)) continue;
            $row = $devices->get($event->device_uid)?->first();
            if (!$row || !$row->challenge || $row->sealed_lease_id) continue;
            $review = ['event' => $event->event_id, 'order' => $order['order_id'], 'day' => $day,
                'actor' => (string) $scope['user_id'], 'outlet' => $branch, 'writer' => $row->id,
                'journal' => $row->journal_id, 'denial' => $event->projection_result['code'],
                'lease' => (int) $event->lease_id, 'sequence' => (int) $event->lease_sequence];
            // Re-derive from the original signed chain on every authenticated
            // refresh. A different writer day may use the same journal.
            $identity = $review;
            unset($identity['writer']);
            $key = hash('sha256', json_encode([$company, $row->device_uid, $row->journal_id,
                $identity, $event->lease_chain_hash, $event->projection_result['code']], JSON_THROW_ON_ERROR));
            if (isset($findings[$key]) === $confirmed) $result[$key] = $review;
        }
        return $result;
    }

    public function review(int $company, ?int $branch, string $date, int $actor, string $version, string $key): bool
    {
        return DB::transaction(function () use ($company, $branch, $date, $actor, $version, $key) {
            Company::whereKey($company)->lockForUpdate()->firstOrFail();
            $status = $this->status($company, $branch, $date);
            $review = $status['reviews'][$key] ?? null;
            if (!$review || !hash_equals($status['version'], $version) || $date > PosBusinessDay::current($company)
                || PosDayCloseReport::where('company_id', $company)->forBranch($branch)->whereDate('report_date', $date)->exists()) return false;
            $row = $this->writers($company, $branch, $date)->where('id', $review['writer'])->first();
            $this->change($row, 'confirmed_unserved', $actor, [], ['review_key' => $key, 'original' => $review]);
            return true;
        });
    }

    public function status(int $company, ?int $branch, string $date): ?array
    {
        if (!Schema::hasTable(self::TABLE)) return null;
        $rows = $this->writers($company, $branch, $date)->get();
        if ($rows->isEmpty()) return null;
        // A disconnected till can have a valid grant but no new snapshot.
        // Include every writing device with an overlapping lease, even if it
        // has since expired. Rotation of one journal is not another writer.
        [$from, $until] = PosBusinessDay::windowFor($company, $date, $date);
        $missing = AgentCoreScopeLease::query()->where('company_id', $company)
            ->where('branch_id', $branch ?? 0)->where('created_at', '<', $until)
            ->where('expires_at', '>=', $from)->orderBy('device_uid')
            ->get(['device_uid', 'allowed_actions'])
            ->filter(fn ($lease) => array_intersect((array) $lease->allowed_actions, [
                '*', 'order.hold', 'order.settle', 'order.cancel', 'cash.open', 'cash.expense',
                'stock.adjust', 'stock.set', 'refund.record', 'wasooli.record',
            ]))->pluck('device_uid')->uniqueStrict()->reject(fn ($uid) =>
                $rows->containsStrict('device_uid', $uid))->values();
        $version = hash('sha256', json_encode([$missing, $rows->map(fn ($row) => [
            $row->id, $row->challenge, $row->sealed_lease_id, $row->sealed_sequence, $row->sealed_hash, $row->history,
        ])], JSON_THROW_ON_ERROR));
        return ['reviews' => $rows->whereNotNull('challenge')->isEmpty() ? [] : $this->reviewable($company, $branch ?? 0, $date, $rows),
            'version' => $version, 'total' => $rows->count() + $missing->count(), 'missing' => $missing->count(),
            'waiting' => $rows->whereNull('sealed_lease_id')->count() + $missing->count(),
            'requested' => $rows->whereNotNull('challenge')->isNotEmpty()];
    }

    public function request(int $company, ?int $branch, string $date, int $actor, string $version, bool $cancel): bool
    {
        return DB::transaction(function () use ($company, $branch, $date, $actor, $version, $cancel) {
            Company::whereKey($company)->lockForUpdate()->firstOrFail();
            $status = $this->status($company, $branch, $date);
            if (!$status || !hash_equals($status['version'], $version)
                || PosDayCloseReport::where('company_id', $company)->forBranch($branch)->whereDate('report_date', $date)->exists()) {
                return false;
            }
            foreach ($this->writers($company, $branch, $date)->get() as $row) {
                if ((bool) $row->challenge !== $cancel) continue;
                $this->change($row, $cancel ? 'cancel' : 'request', $actor, [
                    'requested_by' => $actor, 'challenge' => $cancel ? null : (string) Str::uuid(),
                ] + $this->clearSeal());
            }
            return true;
        });
    }

    private function clearSeal(): array
    {
        return ['sealed_lease_id' => null, 'sealed_sequence' => null, 'sealed_hash' => null];
    }

    private function change(object $row, string $action, int $actor, array $fields, array $audit = []): void
    {
        $history = json_decode($row->history, true, 512, JSON_THROW_ON_ERROR);
        $history[] = ['action' => $action, 'actor' => $actor, 'at' => now()->toIso8601String(),
            'challenge' => $row->challenge, 'lease' => $row->sealed_lease_id,
            'sequence' => $row->sealed_sequence, 'hash' => $row->sealed_hash] + $audit;
        DB::table(self::TABLE)->where('id', $row->id)->update($fields + [
            'history' => json_encode($history, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
    }

    /** Called only for a newly accepted chain entry. Duplicate ACKs do not reopen the fence. */
    public function admit(AgentCoreScopeLease $lease): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        $rows = DB::table(self::TABLE)->where('company_id', $lease->company_id)
            ->where('branch_id', $lease->branch_id)->where('device_uid', $lease->device_uid)
            ->whereNotNull('sealed_lease_id')->get();
        foreach ($rows as $row) {
            if (PosDayCloseReport::where('company_id', $row->company_id)->forBranch($row->branch_id ?: null)
                ->whereDate('report_date', $row->business_date)->exists()) continue;
            $this->change($row, 'late_original', $lease->user_id,
                ['challenge' => (string) Str::uuid()] + $this->clearSeal());
        }
    }

    /** Called under company lock only after snapshot authentication. A client
     * cannot supply the roster, the business date, or the expected chain head. */
    public function exchange(AgentCoreScopeLease $lease, string $journal, ?array $proof): array
    {
        $company = (int) $lease->company_id;
        $branch = (int) $lease->branch_id;
        $day = PosBusinessDay::current($company);
        $device = $lease->device_uid;
        $key = ['company_id' => $company, 'branch_id' => $branch, 'device_uid' => $device, 'journal_id' => $journal];
        $closed = fn ($date) => PosDayCloseReport::where('company_id', $company)->forBranch($branch ?: null)
            ->whereDate('report_date', $date)->exists();
        if (!$closed($day) && !DB::table(self::TABLE)->where($key)->where('business_date', $day)->exists()) {
            DB::table(self::TABLE)->insert($key + ['business_date' => $day, 'history' => '[]',
                'created_at' => now(), 'updated_at' => now()]);
        }
        $requests = [];
        foreach (DB::table(self::TABLE)->where($key)->whereNotNull('challenge')->orderBy('id')->get() as $row) {
            if ($closed($row->business_date)) continue;
            $challenge = $row->challenge;
            if (($proof['challenge'] ?? null) === $challenge && !$row->sealed_lease_id) {
                $sequence = (int) $lease->last_sequence;
                $hash = $lease->last_chain_hash ?: str_repeat('0', 64);
                $message = implode('|', ['counter.freeze.v1', $company, $branch, $device, $journal,
                    $row->business_date, $challenge, $lease->id, $lease->user_id, $sequence, $hash]);
                $expected = hash_hmac('sha256', $message, Crypt::decryptString($lease->signing_secret));
                if (!hash_equals($expected, (string) ($proof['signature'] ?? ''))) {
                    throw ValidationException::withMessages(['proof' => ['Journal proof changed.']]);
                }
                $this->change($row, 'seal', $lease->user_id, ['sealed_lease_id' => $lease->id,
                    'sealed_sequence' => $sequence, 'sealed_hash' => $hash]);
                $row->sealed_lease_id = $lease->id;
            }
            $reviews = $row->sealed_lease_id ? [] : array_values($this->reviewable(
                $company, $branch, $row->business_date, $this->writers($company, $branch, $row->business_date)->get(), true
            ));
            $reviews = array_values(array_filter($reviews, fn ($review) => $review['writer'] === $row->id));
            $requests[$row->business_date] = ['challenge' => $challenge, 'sealed' => (bool) $row->sealed_lease_id, 'reviews' => $reviews];
        }
        [$opens, $cutoff] = PosBusinessDay::windowFor($company, $day, $day);
        return ['journal' => $journal, 'day' => $day, 'closed' => $closed($day), 'requests' => $requests,
            'opens_ms' => $opens->getTimestamp() * 1000, 'cutoff_ms' => $cutoff->getTimestamp() * 1000];
    }
}
