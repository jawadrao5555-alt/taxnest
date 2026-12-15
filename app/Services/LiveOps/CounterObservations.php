<?php

namespace App\Services\LiveOps;

use App\Models\PosAgentDevice;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Diagnostic facts only. Never use these observations for routing or retries. */
final class CounterObservations
{
    private const VERSION = '/^v?\d{1,6}(?:\.\d{1,6}){2,3}$/D';
    private const STAGES = ['check', 'manifest', 'install_access', 'download', 'verify', 'extract', 'locate', 'handoff', 'install'];
    private const ACKS = [
        'pra_ack_at' => 'PRA acknowledgement',
        'ims_local_ack_at' => 'IMS local acknowledgement',
        'ims_central_ack_at' => 'IMS central confirmation',
    ];

    public static function pending(mixed $count): ?int
    {
        if ((is_int($count) && $count >= 0) || (is_string($count) && preg_match('/^\d+$/D', $count))) {
            return min(100000, (int) $count);
        }

        return null;
    }

    private static function timestamp(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/D', $raw)) {
            return null;
        }
        try {
            $at = CarbonImmutable::parse($raw);
            $errors = \DateTimeImmutable::getLastErrors();

            return ($errors && ($errors['warning_count'] || $errors['error_count'])) || $at->isFuture() ? null : $at;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{0: ?int, 1: ?CarbonImmutable} */
    public static function queueSample(array $queue): array
    {
        $count = self::pending($queue['pending_callbacks'] ?? null);
        $at = self::timestamp($queue['sampled_at'] ?? null);
        // Old producers can only provide reliable positive counts. A new
        // producer explicitly reports null when its result spool is unreadable.
        if (! $at && ($count === 0 || array_key_exists('sampled_at', $queue))) {
            return [null, null];
        }

        return [$count, $count === null ? null : $at];
    }

    /** Keep the original observation time on gaps. Never refresh a missing count from a prior heartbeat. */
    public static function heartbeat(Request $request, array $previous): array
    {
        $poll = self::timestamp($request->input('agent_diagnostics.queue.last_sync_at'));
        $queue = $request->input('agent_diagnostics.queue');
        [$count, $queueAt] = self::queueSample(is_array($queue) ? $queue : []);
        $target = $request->input('update_target');
        $stage = $request->input('update_stage');
        $attempt = self::timestamp($request->input('update_attempted_at'));
        $validUpdate = $attempt && is_string($target) && preg_match(self::VERSION, $target)
            && in_array($stage, self::STAGES, true);

        return [
            'poll_at' => $poll?->toIso8601String() ?? ($previous['poll_at'] ?? null),
            'poll_reported' => $poll !== null,
            'queue_at' => $count === null ? ($previous['queue_at'] ?? null) : ($queueAt ?? now())->toIso8601String(),
            'pending' => $count,
            'update_at' => $validUpdate ? $attempt->toIso8601String() : ($previous['update_at'] ?? null),
            'update' => $validUpdate ? [
                'target' => $target,
                'stage' => $stage,
                'failed' => $request->filled('update_error'),
            ] : null,
        ];
    }

    // Use separate monotonic columns so a concurrent heartbeat can never erase a
    // confirmed callback. Only call on a new accepted transition, never on replay.
    public static function acknowledge(int $companyId, ?string $uid, string $column): void
    {
        if (! $uid || ! isset(self::ACKS[$column])) {
            return;
        }

        $at = now();
        DB::afterCommit(static function () use ($companyId, $uid, $column, $at) {
            try {
                if (! Schema::hasColumn('pos_agent_devices', $column)) {
                    return;
                }
                // Some database collations compare UIDs case-insensitively.
                $scope = DB::table('pos_agent_devices')->where('company_id', $companyId)->where('device_uid', $uid);
                $row = (clone $scope)->first(['id', 'device_uid']);
                if (! $row || $row->device_uid !== $uid) {
                    return;
                }
                $scope->where('id', $row->id)
                    ->where(fn ($q) => $q->whereNull($column)->orWhere($column, '<', $at))
                    ->update([$column => $at]);
            } catch (\Throwable) {
                // Monitoring must not change the callback outcome during schema rollout or outages.
            }
        });
    }

    private static function reading(?CarbonImmutable $at, ?string $value): string
    {
        if (! $at || $at->isFuture()) {
            return 'Unknown';
        }
        $status = $value === null ? 'Unknown' : ($at->lte(now()->subMinutes(2)) ? 'Stale' : $value);

        return $status.' · '.$at->toIso8601String();
    }

    public static function display(PosAgentDevice $device): array
    {
        $data = $device->counter_observations ?? [];
        $count = self::pending($data['pending'] ?? null);
        $update = $data['update'] ?? null;
        $status = null;
        if (is_array($update) && in_array($update['stage'] ?? null, self::STAGES, true)
            && is_string($update['target'] ?? null) && preg_match(self::VERSION, $update['target'])
            && is_bool($update['failed'] ?? null)) {
            $status = ($update['failed'] ? 'Failed at ' : 'Attempted ').$update['stage'].' → '.$update['target'];
        }
        $rows = [
            'Last completed poll' => self::reading(self::timestamp($data['poll_at'] ?? null),
                ($data['poll_reported'] ?? false) === true ? 'Completed' : null),
            'POS result retry queue' => self::reading(self::timestamp($data['queue_at'] ?? null),
                $count === null ? null : ($count === 100000 ? '100000+' : (string) $count).' pending'),
            'Last update attempt' => self::reading(self::timestamp($data['update_at'] ?? null), $status),
        ];
        foreach (self::ACKS as $column => $label) {
            $raw = $device->getRawOriginal($column);
            $at = null;
            if (is_string($raw) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $raw)) {
                try {
                    $parsed = CarbonImmutable::parse($raw);
                    $at = $parsed->toDateTimeString() === $raw ? $parsed : null;
                } catch (\Throwable) {
                    // A malformed retained timestamp is not evidence.
                }
            }
            $rows[$label] = self::reading($at, 'Recorded');
        }

        return $rows;
    }
}
