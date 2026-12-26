<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PruneCallerIdRecords extends Command
{
    protected $signature = 'caller-id:prune {--limit=500 : Maximum rows per table}';

    protected $description = 'Remove transient Caller ID rings and callbacks older than 48 hours';

    public function handle(): int
    {
        if (config('features.enable_caller_id_pruning') !== true) {
            $this->info('Caller ID pruning disabled.');

            return self::SUCCESS;
        }

        $limit = min(500, max(0, (int) $this->option('limit')));
        if (!$limit) {
            $this->info('Removed 0 rings and 0 callbacks.');

            return self::SUCCESS;
        }

        // Scheduler cache locks expire and can be host-local. Hold a writer-session
        // lock through commit, even across scheduler expiry. A lost session releases
        // it and the transaction prevents a silent reconnect mid-batch.
        $lock = 'caller-prune:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 40);
        $held = false;
        $progress = [];
        try {
            $counts = DB::transaction(function () use ($lock, $limit, &$held, &$progress) {
                if (DB::connection()->getDriverName() === 'mysql') {
                    $held = (int) DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock], false)->acquired === 1;
                    if (!$held) {
                        return null;
                    }
                }

                return $this->batch($limit, $progress);
            });
            if ($counts === null) {
                $this->info('Caller ID pruning lock unavailable; skipped.');

                return self::SUCCESS;
            }
            foreach ($progress as $key => $cursor) {
                Cache::put($key, $cursor, now()->addDay());
            }
        } finally {
            if ($held) {
                DB::selectOne('SELECT RELEASE_LOCK(?)', [$lock], false);
            }
        }

        [$rings, $callbacks] = $counts;
        $this->info("Removed $rings rings and $callbacks callbacks.");

        return self::SUCCESS;
    }

    private function batch(int $limit, array &$progress): array
    {
        $now = now();
        $cutoff = $now->copy()->subHours(48);
        $rings = $callbacks = 0;

        $events = 'pos_caller_events';
        if (Schema::hasColumns($events, ['id', 'created_at'])) {
            // A delayed handset upload must not restart the retention clock.
            $age = Schema::hasColumn($events, 'ring_at') ? 'COALESCE(ring_at, created_at)' : 'created_at';
            $rings = $this->prune(DB::table($events)->whereRaw("$age < ?", [$cutoff]), $limit, $progress);
        }

        $dial = 'pos_caller_dial_requests';
        if (Schema::hasColumns($dial, ['id', 'created_at', 'expires_at', 'status', 'delivered_at'])) {
            // Empty polls update updated_at on expiry. Keep claimable requests
            // and allow recently delivered requests to report their result.
            $eligible = DB::table($dial)->where('created_at', '<', $cutoff)
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '<=', $now))
                ->where(fn (Builder $q) => $q->where('status', '!=', 'delivered')
                    ->orWhereNull('delivered_at')->orWhere('delivered_at', '<', $cutoff));
            $callbacks = $this->prune($eligible, $limit, $progress);
        }

        return [$rings, $callbacks];
    }

    private function prune(Builder $eligible, int $limit, array &$progress): int
    {
        // LIMIT alone scans the whole table when few records qualify. Seek past
        // holes and visit at most 5,000 consecutive primary keys per invocation.
        // Freeze the sweep ceiling so continuous inserts cannot starve older rows.
        $table = $eligible->from;
        $key = 'caller-prune:v1:'.DB::connection()->getDatabaseName().':'.$table;
        [$after, $ceiling] = Cache::get($key, [0, 0]);
        if (!$ceiling) {
            $ceiling = (int) DB::table($table)->max('id');
        }
        $first = DB::table($table)->where('id', '>', $after)->where('id', '<=', $ceiling)
            ->orderBy('id')->value('id');
        if ($first === null) {
            $progress[$key] = [0, 0];

            return 0;
        }

        $end = min($first + 4999, $ceiling);
        $scan = (clone $eligible)->whereBetween('id', [$first, $end]);
        if (DB::connection()->getDriverName() === 'mysql') {
            $scan->forceIndex('PRIMARY');
        }
        $ids = $scan->orderBy('id')->limit($limit)->pluck('id');
        $last = $ids->count() === $limit ? $ids->last() : $end;
        $progress[$key] = $last < $ceiling ? [$last, $ceiling] : [0, 0];

        // Check eligibility again in case a row changed after selection.
        return $ids->isEmpty() ? 0 : $eligible->whereIn('id', $ids)->delete();
    }
}
