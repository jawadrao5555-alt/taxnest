<?php

namespace App\Services\LiveOps;

use App\Models\SystemSetting;
use App\Services\HeartbeatHealth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PlatformSamples
{
    private const COLLECTOR_STARTED_AT = 'live_ops_platform_samples_started_at';

    private function age(string $key, int $threshold): string
    {
        $raw = SystemSetting::get($key);
        if (! $raw) {
            return 'unknown';
        }
        try {
            $seconds = now()->timestamp - Carbon::parse($raw)->timestamp;

            return $seconds < 0 ? 'unknown' : ($seconds > $threshold * 60 ? 'stale' : 'current');
        } catch (Throwable) {
            return 'unknown';
        }
    }

    // Scheduled independently from the admin request. No shell, message sends or job payloads.
    public function capture(): void
    {
        $time = now('Asia/Karachi');
        $metrics = app(LiveOpsPlatformHealth::class)->resourceSample();
        $uptime = is_readable('/proc/uptime') ? @file_get_contents('/proc/uptime') : false;
        $seconds = explode(' ', (string) $uptime)[0];
        $metrics['uptime'] = is_numeric($seconds) ? (int) $seconds : null;
        try {
            $start = hrtime(true);
            DB::select('SELECT 1');
            $metrics['ping'] = round((hrtime(true) - $start) / 1e6, 1);
        } catch (Throwable) {
            $metrics['ping'] = null;
        }
        try {
            $metrics['jobs'] = config('queue.default') === 'database' ? DB::table('jobs')->count() : null;
        } catch (Throwable) {
            $metrics['jobs'] = null;
        }
        $failure = SystemSetting::get('mail_health_failure');
        $metrics['mail'] = filled($failure) ? 'failure recorded' : (SystemSetting::get('mail_health_last_success_at') ? 'success recorded' : 'unknown');
        $metrics['worker'] = $this->age('queue_last_heartbeat', HeartbeatHealth::QUEUE_STALE_MINUTES);
        $metrics['scheduler'] = $this->age('scheduler_last_heartbeat', HeartbeatHealth::SCHEDULER_STALE_MINUTES);
        $key = 'live-ops.samples.'.$time->toDateString();
        $rows = Cache::get($key, []);
        $slot = intdiv($time->hour * 60 + $time->minute, 5);
        $this->rememberCollectorStart($time, $rows, $slot);
        $rows[$slot] = $metrics + ['time' => $time->format('H:i')];
        Cache::put($key, $rows, $time->copy()->addDays(14));
    }

    public function history(Carbon $from, Carbon $to): array
    {
        $rowsByDate = [];
        $inferredStart = null;
        for ($d = $from->copy(); $d <= $to; $d->addDay()) {
            $date = $d->toDateString();
            try {
                $rowsByDate[$date] = Cache::get('live-ops.samples.'.$date, []);
            } catch (Throwable) {
                $rowsByDate[$date] = [];
            }
            $slots = array_filter(array_keys($rowsByDate[$date]), static fn ($slot) => is_numeric($slot));
            if ($slots !== []) {
                $candidate = Carbon::parse($date, 'Asia/Karachi')->startOfDay()->addMinutes(((int) min($slots)) * 5);
                $inferredStart = $inferredStart === null || $candidate->lt($inferredStart) ? $candidate : $inferredStart;
            }
        }

        $persistedStart = $this->collectorStart();
        $collectorStart = $persistedStart ?? $inferredStart;
        $days = [];
        $now = now('Asia/Karachi');
        for ($d = $from->copy(); $d <= $to; $d->addDay()) {
            $date = $d->toDateString();
            $rows = $rowsByDate[$date] ?? [];
            $finishedSlots = $date < $now->toDateString()
                ? 288
                : ($date === $now->toDateString() ? intdiv($now->hour * 60 + $now->minute, 5) : 0);
            $dayStart = Carbon::parse($date, 'Asia/Karachi')->startOfDay();
            $startSlot = 0;
            $retentionExpired = $dayStart->copy()->endOfDay()->lt($now->copy()->subDays(14));
            if ($retentionExpired || $collectorStart === null || $collectorStart->gte($dayStart->copy()->addDay())) {
                $startSlot = $finishedSlots;
            } elseif ($collectorStart->gt($dayStart)) {
                $startSlot = min($finishedSlots, intdiv($collectorStart->hour * 60 + $collectorStart->minute, 5));
            }
            $expected = max(0, $finishedSlots - $startSlot);
            $unavailable = max(0, min($finishedSlots, $startSlot));
            $missing = 0;
            $observed = 0;
            $events = [];
            $previous = null;
            // A restart can straddle midnight. Use the preceding day's last
            // retained uptime only as a baseline, even for a single-day report.
            $uptime = null;
            $prior = $dayStart->copy()->subDay();
            if ($expected > 0 && ($persistedStart === null || $persistedStart->lt($dayStart))
                && $prior->copy()->endOfDay()->gte($now->copy()->subDays(14))) {
                $priorDate = $prior->toDateString();
                try {
                    $priorRows = $rowsByDate[$priorDate] ?? Cache::get('live-ops.samples.'.$priorDate, []);
                } catch (Throwable) {
                    $priorRows = [];
                }
                $first = $persistedStart?->gt($prior)
                    ? intdiv($persistedStart->hour * 60 + $persistedStart->minute, 5) : 0;
                for ($slot = 287; $slot >= $first; $slot--) {
                    if (isset($priorRows[$slot]['uptime'])) {
                        $uptime = $priorRows[$slot]['uptime'];
                        break;
                    }
                }
            }
            $completedRows = [];
            for ($i = $startSlot; $i < $finishedSlots && $i < 288; $i++) {
                $row = $rows[$i] ?? null;
                if (! $row) {
                    $missing++;
                } else {
                    $observed++;
                    $completedRows[$i] = $row;
                }
                $state = $row ? "Worker {$row['worker']} · scheduler {$row['scheduler']} · mail {$row['mail']} · DB ".($row['ping'] === null ? 'unconfirmed' : 'responded') : 'No sample';
                $reset = isset($row['uptime'],$uptime) && $row['uptime'] < $uptime;
                if ($reset || $state !== $previous) {
                    $events[] = ($row['time'] ?? sprintf('%02d:%02d', intdiv($i, 12), ($i % 12) * 5)).' · '.$state.($reset ? ' · uptime decreased, check restart or host change' : '');
                }
                $previous = $state;
                $uptime = $row['uptime'] ?? $uptime;
            }
            $peaks = [];
            foreach (['load' => 'Load 1m', 'memory' => 'RAM %', 'disk' => 'Disk %', 'ping' => 'DB ms', 'jobs' => 'Queued rows'] as $field => $label) {
                $peak = collect($completedRows)->filter(fn ($row) => is_numeric($row[$field] ?? null))->sortByDesc($field)->first();
                $peaks[$label] = $peak ? $peak[$field].' at '.$peak['time'] : 'Unknown';
            }
            $last = collect($completedRows)->last();
            $coverageStatus = $expected === 0
                ? ($retentionExpired || $collectorStart === null ? 'No Data' : 'Not Applicable')
                : ($missing === 0 ? 'Healthy' : 'Attention');
            $days[] = compact('date', 'missing', 'expected', 'observed', 'unavailable', 'peaks') + [
                'coverage_status' => $coverageStatus,
                'collector_started_at' => optional($collectorStart)?->toIso8601String(),
                'retention_expired' => $retentionExpired,
                'last_verified_at' => $last
                    ? $date.' '.($last['time'] ?? '00:00').':00 Asia/Karachi'
                    : null,
                'events' => array_slice($events, -50),
                'omitted' => max(0, count($events) - 50),
            ];
        }

        return $days;
    }

    private function collectorStart(): ?Carbon
    {
        $raw = SystemSetting::get(self::COLLECTOR_STARTED_AT);
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw, 'Asia/Karachi')->timezone('Asia/Karachi');
        } catch (Throwable) {
            return null;
        }
    }

    private function rememberCollectorStart(Carbon $time, array $rows, int $currentSlot): void
    {
        if ($this->collectorStart() !== null) {
            return;
        }

        $startedAt = $time->copy()->startOfDay()->addMinutes($currentSlot * 5);
        for ($daysAgo = 13; $daysAgo >= 0; $daysAgo--) {
            $day = $time->copy()->subDays($daysAgo)->startOfDay();
            try {
                $dayRows = $daysAgo === 0 ? $rows : Cache::get('live-ops.samples.'.$day->toDateString(), []);
            } catch (Throwable) {
                $dayRows = [];
            }
            $slots = array_filter(array_keys($dayRows), static fn ($slot) => is_numeric($slot));
            if ($slots === []) {
                continue;
            }
            $candidate = $day->copy()->addMinutes(((int) min($slots)) * 5);
            if ($candidate->lt($startedAt)) {
                $startedAt = $candidate;
            }
        }
        try {
            SystemSetting::query()->firstOrCreate(
                ['key' => self::COLLECTOR_STARTED_AT],
                [
                    'value' => $startedAt->toIso8601String(),
                    'description' => 'First retained five-minute Live Ops collector slot; never reset by deployment.',
                ],
            );
        } catch (Throwable) {
            // A sample is still useful if the persistent marker cannot be written.
        }
    }
}
