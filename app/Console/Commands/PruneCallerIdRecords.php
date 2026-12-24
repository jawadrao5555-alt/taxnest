<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PruneCallerIdRecords extends Command
{
    protected $signature = 'caller-id:prune {--limit=500 : Maximum rows per table}';

    protected $description = 'Remove transient Caller ID rings and callbacks older than 48 hours';

    public function handle(): int
    {
        $limit = min(500, max(0, (int) $this->option('limit')));
        $now = now();
        $cutoff = $now->copy()->subHours(48);
        $rings = $callbacks = 0;

        $events = 'pos_caller_events';
        if (Schema::hasColumns($events, ['id', 'created_at'])) {
            // A delayed handset upload must not restart the retention clock.
            $age = Schema::hasColumn($events, 'ring_at') ? 'COALESCE(ring_at, created_at)' : 'created_at';
            $rings = $this->prune(DB::table($events)->whereRaw("$age < ?", [$cutoff]), $limit);
        }

        $dial = 'pos_caller_dial_requests';
        if (Schema::hasColumns($dial, ['id', 'created_at', 'expires_at', 'status', 'delivered_at'])) {
            // Empty polls update updated_at on expiry. Keep claimable requests
            // and allow recently delivered requests to report their result.
            $eligible = DB::table($dial)->where('created_at', '<', $cutoff)
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '<=', $now))
                ->where(fn (Builder $q) => $q->where('status', '!=', 'delivered')
                    ->orWhereNull('delivered_at')->orWhere('delivered_at', '<', $cutoff));
            $callbacks = $this->prune($eligible, $limit);
        }

        $this->info("Removed $rings rings and $callbacks callbacks.");

        return self::SUCCESS;
    }

    private function prune(Builder $eligible, int $limit): int
    {
        $ids = (clone $eligible)->orderBy('id')->limit($limit)->pluck('id');

        // Check eligibility again in case a row changed after selection.
        return $ids->isEmpty() ? 0 : $eligible->whereIn('id', $ids)->delete();
    }
}
