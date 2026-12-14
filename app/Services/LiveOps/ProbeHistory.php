<?php

namespace App\Services\LiveOps;

use Illuminate\Support\Carbon;

final class ProbeHistory
{
    private const KINDS = ['OK', 'ORIGIN-UNVERIFIED', 'ORIGIN-DOWN', 'ORIGIN-TLS-INVALID', 'CLOUDFLARE-ORIGIN-LINK', 'PUBLIC-PATH-FAILURE'];

    public function read(Carbon $from, Carbon $to, string $dir): array
    {
        $files = [$dir.'/uptime-watch.log'];
        $days = [];
        for ($d = $from->copy()->startOfDay(); $d <= $to; $d->addDay()) {
            $days[$d->toDateString()] = [];
            foreach ([0, 1] as $offset) {
                $files[] = $dir.'/uptime-watch.log-'.$d->copy()->addDays($offset)->format('Ymd').'.gz';
            }
        }
        $partial = false;
        $bytes = 8 * 1024 * 1024;
        $deadline = microtime(true) + 0.75;
        foreach (array_unique($files) as $file) {
            if (! is_file($file)) {
                continue;
            }
            if (is_link($file) || ! function_exists('gzopen') || ! ($h = @gzopen($file, 'rb'))) {
                $partial = true;

                continue;
            }
            try {
                $discard = false;
                while (! gzeof($h)) {
                    if ($bytes <= 0 || microtime(true) > $deadline) {
                        $partial = true;
                        break 2;
                    }
                    $line = @gzgets($h, 4096);
                    if ($line === false) {
                        $partial = $partial || ! gzeof($h);
                        break;
                    }
                    $bytes -= strlen($line);
                    // A chunk inside an oversized record must never count as a new probe.
                    $continued = strlen($line) === 4095 && ! str_ends_with($line, "\n");
                    if ($discard || $continued) {
                        $partial = true;
                        $discard = $continued;

                        continue;
                    }
                    $day = substr($line, 0, 10);
                    if (! isset($days[$day])) {
                        continue;
                    }
                    $parts = explode(' | ', trim($line));
                    $kind = end($parts);
                    if (count($parts) !== 4 || ! preg_match('/^\d{4}-\d\d-\d\d ([01]\d|2[0-3]):([0-5]\d):[0-5]\d$/D', $parts[0], $m) || ! in_array($kind, self::KINDS, true)) {
                        $partial = true;

                        continue;
                    }
                    $slot = (int) $m[1] * 30 + intdiv((int) $m[2], 2);
                    $days[$day][$slot][$parts[0].$kind] = $kind;
                }
            } finally {
                gzclose($h);
            }
        }
        $now = now('Asia/Karachi');
        $out = [];
        foreach ($days as $day => $slots) {
            $end = $day < $now->toDateString() ? 720 : ($day === $now->toDateString() ? intdiv($now->hour * 60 + $now->minute, 2) : 0);
            $ok = $failed = $missing = 0;
            $events = [];
            $previous = null;
            for ($i = 0; $i < $end; $i++) {
                $samples = $slots[$i] ?? [];
                $bad = array_filter($samples, fn ($v) => $v !== 'OK');
                $ok += count($samples) - count($bad);
                $failed += count($bad);
                if (! $samples) {
                    $missing++;
                }
                // Rotation can reverse sample order without changing the observed failures.
                $kinds = array_unique($bad);
                sort($kinds, SORT_STRING);
                $state = ! $samples ? 'No observation' : ($bad ? implode(', ', $kinds) : 'OK');
                $time = sprintf('%02d:%02d', intdiv($i, 30), ($i % 30) * 2);
                if ($state !== $previous) {
                    $events[] = ['at' => $time, 'state' => $state];
                }
                $previous = $state;
            }
            $out[] = compact('day', 'ok', 'failed', 'missing', 'end') + ['changes' => array_slice($events, -40), 'omitted' => max(0, count($events) - 40)];
        }

        return ['partial' => $partial, 'days' => $out];
    }
}
