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
        $heartbeat = $this->fixedTime(SystemSetting::get($key));
        if ($heartbeat === null) {
            return 'unknown';
        }
        $seconds = now()->timestamp - $heartbeat->timestamp;

        return $seconds < 0 ? 'unknown' : ($seconds > $threshold * 60 ? 'stale' : 'current');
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
        // Let read failures propagate so a transient outage cannot erase valid history.
        // A malformed day has no usable slots. Resume without backfilling lost evidence.
        $rows = Cache::get($key, []);
        if (! is_array($rows)) {
            $rows = [];
        }
        $slot = intdiv($time->hour * 60 + $time->minute, 5);
        $this->rememberCollectorStart($time, $rows, $slot);
        $rows[$slot] = $metrics + ['time' => $time->format('H:i')];
        Cache::put($key, $rows, $time->copy()->addDays(14));
    }

    public function history(Carbon $from, Carbon $to): array
    {
        $rowsByDate = [];
        for ($d = $from->copy(); $d <= $to; $d->addDay()) {
            $date = $d->toDateString();
            $rowsByDate[$date] = $this->dayRows($date);
        }

        $now = now('Asia/Karachi');
        $persistedStart = $this->collectorStart();
        // Clock skew can leave a future marker. Fall back to retained evidence
        // without rewriting the original start or claiming unobserved coverage.
        if ($persistedStart?->gt($now)) {
            $persistedStart = null;
        }
        // A missing marker must not hide gaps when the operator narrows the report.
        $collectorStart = $persistedStart ?? $this->firstRetainedSlot($now, $rowsByDate);
        $days = [];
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
                $priorRows = $rowsByDate[$priorDate] ?? $this->dayRows($priorDate);
                $first = $persistedStart?->gt($prior)
                    ? intdiv($persistedStart->hour * 60 + $persistedStart->minute, 5) : 0;
                for ($slot = 287; $slot >= $first; $slot--) {
                    $baseline = $this->sampleAt($priorRows, $slot);
                    if (isset($baseline['uptime'])) {
                        $uptime = $baseline['uptime'];
                        break;
                    }
                }
            }
            $completedRows = [];
            for ($i = $startSlot; $i < $finishedSlots && $i < 288; $i++) {
                $row = $this->sampleAt($rows, $i);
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
        return $this->fixedTime(SystemSetting::get(self::COLLECTOR_STARTED_AT), 'Asia/Karachi')
            ?->timezone('Asia/Karachi');
    }

    private function fixedTime(mixed $raw, ?string $timezone = null): ?Carbon
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            // Both settings must be fixed instants. PHP can silently roll an
            // impossible date forward or resolve relative text on every read.
            $parts = date_parse($raw);
            if ($parts['warning_count'] || $parts['error_count'] || isset($parts['relative'])
                || in_array(false, [$parts['year'], $parts['month'], $parts['day'], $parts['hour'], $parts['minute']], true)) {
                return null;
            }

            return Carbon::parse($raw, $timezone);
        } catch (Throwable) {
            return null;
        }
    }

    // A damaged cache entry must not count as verified coverage or supply report text.
    private function sampleAt(array $rows, int $slot): ?array
    {
        $row = $rows[$slot] ?? null;
        $states = ['current', 'stale', 'unknown'];
        if (! is_array($row) || ! is_string($row['time'] ?? null)
            || ! preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/', $row['time'], $parts)
            || intdiv((int) $parts[1] * 60 + (int) $parts[2], 5) !== $slot
            || ! in_array($row['worker'] ?? null, $states, true)
            || ! in_array($row['scheduler'] ?? null, $states, true)
            || ! in_array($row['mail'] ?? null, ['failure recorded', 'success recorded', 'unknown'], true)
            || ! array_key_exists('ping', $row)) {
            return null;
        }
        foreach (['ping', 'load', 'memory', 'disk', 'jobs', 'uptime'] as $field) {
            $value = $row[$field] ?? null;
            if ($value !== null && (! is_numeric($value) || ! is_finite((float) $value) || $value < 0
                || (in_array($field, ['memory', 'disk'], true) && $value > 100)
                || (in_array($field, ['jobs', 'uptime'], true) && floor((float) $value) !== (float) $value))) {
                if ($field === 'ping') {
                    return null;
                }
                $row[$field] = null;
            }
        }

        return $row;
    }

    private function dayRows(string $date): array
    {
        try {
            $rows = Cache::get('live-ops.samples.'.$date, []);
            return is_array($rows) ? $rows : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function firstRetainedSlot(Carbon $now, array $knownDays): ?Carbon
    {
        // The boundary day can still be cached until its last write expires.
        for ($offset = 14; $offset >= 0; $offset--) {
            $day = $now->copy()->subDays($offset)->startOfDay();
            $date = $day->toDateString();
            $rows = $knownDays[$date] ?? $this->dayRows($date);
            $last = $offset === 0 ? intdiv($now->hour * 60 + $now->minute, 5) : 287;
            for ($slot = 0; $slot <= $last; $slot++) {
                if ($this->sampleAt($rows, $slot) !== null) {
                    return $day->addMinutes($slot * 5);
                }
            }
        }

        return null;
    }

    private function rememberCollectorStart(Carbon $time, array $rows, int $currentSlot): void
    {
        if ($this->collectorStart() !== null) {
            return;
        }

        $startedAt = $this->firstRetainedSlot($time, [$time->toDateString() => $rows])
            ?? $time->copy()->startOfDay()->addMinutes($currentSlot * 5);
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
