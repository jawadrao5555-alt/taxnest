<?php

namespace App\Services\LiveOps;

use Illuminate\Support\Carbon;

final class DailySlowRequests
{
    // Host totals only. Never retain URLs, identities, log lines or arbitrary labels.
    public function read(Carbon $from, Carbon $to, string $directory): array
    {
        $remaining = 8 * 1024 * 1024;
        $deadline = microtime(true) + 0.5;
        $days = [];
        for ($date = $to->copy()->startOfDay(); $date->toDateString() >= $from->toDateString(); $date->subDay()) {
            $day = $date->toDateString();
            $base = $directory.'/slow-requests-'.$day.'.log';
            $groups = [];
            $partial = false;
            foreach ([$base, $base.'-'.$date->copy()->addDay()->format('Ymd').'.gz'] as $file) {
                if (! is_file($file)) {
                    continue;
                }
                if (is_link($file) || ! is_readable($file) || $remaining <= 0 || microtime(true) >= $deadline || ! function_exists('gzopen')) {
                    $partial = true;

                    continue;
                }
                $handle = @gzopen($file, 'rb');
                if (! $handle) {
                    $partial = true;

                    continue;
                }
                try {
                    while (! gzeof($handle)) {
                        if ($remaining <= 0 || microtime(true) >= $deadline) {
                            $partial = true;
                            break;
                        }
                        $line = @gzgets($handle, 16384);
                        if ($line === false) {
                            $partial = $partial || ! gzeof($handle);
                            break;
                        }
                        $remaining -= strlen($line);
                        if (! str_ends_with($line, "\n") || ! str_starts_with($line, '['.$day.' ') ||
                            ! preg_match('/slow_request (\\{.*\\})\\s*(?:\\[\\])?\\s*$/', $line, $match)) {
                            $partial = true;

                            continue;
                        }
                        $row = json_decode($match[1], true, 12);
                        if (! is_int($row['duration_ms'] ?? null) || ! is_int($row['status'] ?? null) || ! is_string($row['path'] ?? null)) {
                            $partial = true;

                            continue;
                        }
                        $key = ($row['method'] ?? null) === 'GET' && trim($row['path'], '/') === 'api/agent/print-jobs' ? 'Print polling' : 'Other requests';
                        $groups[$key] ??= ['count' => 0, 'max_ms' => 0, 'http_5xx' => 0];
                        $groups[$key]['count']++;
                        $groups[$key]['max_ms'] = max($groups[$key]['max_ms'], $row['duration_ms']);
                        $groups[$key]['http_5xx'] += (int) ($row['status'] >= 500 && $row['status'] < 600);
                    }
                } finally {
                    gzclose($handle);
                }
            }
            $days[] = ['day' => $day, 'coverage' => $partial ? 'Partial' : ($groups ? 'Recorded sample' : 'Unavailable'), 'groups' => $groups];
        }

        return $days;
    }
}
