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
        // A failed read must still propagate. Only discard a known malformed day.
        if (! is_array($rows)) {
            $rows = [];
        }
        $rows[intdiv($time->hour * 60 + $time->minute, 5)] = $metrics + ['time' => $time->format('H:i')];
        Cache::put($key, $rows, $time->copy()->addDays(14));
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

    public function history(Carbon $from, Carbon $to): array
    {
        $days = [];
        $now = now('Asia/Karachi');
        for ($d = $from->copy(); $d <= $to; $d->addDay()) {
            $date = $d->toDateString();
            try {
                $rows = Cache::get('live-ops.samples.'.$date, []);
            } catch (Throwable) {
                $rows = [];
            }
            $expected = $date < $now->toDateString() ? 288 : ($date === $now->toDateString() ? intdiv($now->hour * 60 + $now->minute, 5) : 0);
            $missing = 0;
            $events = [];
            $validRows = [];
            $previous = null;
            $uptime = null;
            for ($i = 0; $i <= $expected && $i < 288; $i++) {
                $row = is_array($rows) ? $this->sampleAt($rows, $i) : null;
                if ($row !== null) {
                    $validRows[] = $row;
                }
                if (! $row && $i === $expected) {
                    break;
                }
                if (! $row) {
                    $missing++;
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
                $peak = collect($validRows)->filter(fn ($row) => is_numeric($row[$field] ?? null))->sortByDesc($field)->first();
                $peaks[$label] = $peak ? $peak[$field].' at '.$peak['time'] : 'Unknown';
            }
            $days[] = compact('date', 'missing', 'expected', 'peaks') + ['events' => array_slice($events, -50), 'omitted' => max(0, count($events) - 50)];
        }

        return $days;
    }
}
