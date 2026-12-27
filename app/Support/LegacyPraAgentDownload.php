<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class LegacyPraAgentDownload
{
    private const REPOSITORY = 'jawadrao5555-alt/taxnest';
    private const TAG = 'pra-legacy-channel';
    private const KEY = 'pra_legacy_download_v2';
    private const FRESH = 60;
    private const MAX_AGE = 600;
    private const RETRY = 10;
    private const MAX_RETRY = 3600;
    private const RETRY_KEY = self::KEY.':retry-not-before';

    public static function current(): ?array
    {
        $cached = self::cached();
        if (self::deferRefresh($cached)) {
            return $cached['download'] ?? null;
        }

        try {
            // Serialize refresh so a slow failure cannot resurrect a withdrawn listing.
            return Cache::lock(self::KEY.':refresh', 10)->block(3, static function () {
                $cached = self::cached();
                if (self::deferRefresh($cached)) {
                    return $cached['download'] ?? null;
                }

                try {
                    $response = Http::acceptJson()->withoutRedirecting()->timeout(2)
                        ->get('https://api.github.com/repos/'.self::REPOSITORY.'/releases/tags/'.self::TAG);
                } catch (ConnectionException) {
                    return self::transientFailure();
                }

                if ($response->serverError() || in_array($response->status(), [408, 429], true)
                    || ($response->status() === 403 && $response->header('X-RateLimit-Remaining') === '0')) {
                    return self::transientFailure($response);
                }

                Cache::forget(self::RETRY_KEY);
                $release = $response->ok() ? $response->json() : null;
                $download = self::validateRelease($release);
                if (!$download) {
                    Cache::forget(self::KEY);

                    return null;
                }

                Cache::put(self::KEY, [
                    'download' => $download,
                    'verified_at' => now()->timestamp,
                ], self::MAX_AGE);

                return $download;
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    private static function deferRefresh(?array $cached): bool
    {
        $now = now()->timestamp;
        if ($cached && $cached['verified_at'] + self::FRESH > $now) {
            return true;
        }

        $retryAt = Cache::get(self::RETRY_KEY);

        return is_int($retryAt) && $retryAt > $now && $retryAt <= $now + self::MAX_RETRY;
    }

    private static function transientFailure(?Response $response = null): ?array
    {
        $now = now()->timestamp;
        $delay = self::RETRY;
        $after = trim((string) $response?->header('Retry-After'));
        if (ctype_digit($after)) {
            $delay = max($delay, (int) $after);
        } elseif (strlen($after) === 29) {
            $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $after, new \DateTimeZone('UTC'));
            if ($date && $date->format(DATE_RFC7231) === $after) {
                $delay = max($delay, $date->getTimestamp() - $now);
            }
        }

        // GitHub also sends reset on ordinary responses with quota remaining.
        $reset = trim((string) $response?->header('X-RateLimit-Reset'));
        $remaining = $response?->header('X-RateLimit-Remaining');
        if (ctype_digit($reset) && ($remaining === '0' || ($response->status() === 429 && !$remaining))) {
            $delay = max($delay, (int) $reset - $now);
        }

        // A cold or expired listing shares the cooldown but never gains a new lease.
        $delay = min(self::MAX_RETRY, $delay);
        Cache::put(self::RETRY_KEY, $now + $delay, $delay);

        return self::cached()['download'] ?? null;
    }

    private static function cached(): ?array
    {
        $entry = Cache::get(self::KEY);
        $download = $entry['download'] ?? null;
        if (!is_array($entry) || !is_array($download) || !is_int($entry['verified_at'] ?? null)
            || $entry['verified_at'] > now()->timestamp
            || $entry['verified_at'] + self::MAX_AGE <= now()->timestamp
            || !is_string($download['version'] ?? null)
            || !preg_match('/\A\d+\.\d+\.\d+\z/', $download['version'])
            || !is_string($download['sha256'] ?? null)
            || !preg_match('/\A[0-9a-f]{64}\z/', $download['sha256'])
            || ($download['url'] ?? null) !== self::base().self::installer($download['version'])) {
            return null;
        }

        return $entry;
    }

    private static function validateRelease(mixed $release): ?array
    {
        if (!is_array($release) || ($release['tag_name'] ?? null) !== self::TAG
            || ($release['draft'] ?? null) !== false || ($release['prerelease'] ?? null) !== true
            || !is_string($release['name'] ?? null)
            || !preg_match('/\ATaxNest PRA Legacy (\d+\.\d+\.\d+)\z/', $release['name'], $match)
            || !is_array($release['assets'] ?? null) || !array_is_list($release['assets'])) {
            return null;
        }

        $filename = self::installer($match[1]);
        $assets = [];
        foreach ($release['assets'] as $asset) {
            $name = $asset['name'] ?? null;
            if (!is_string($name) || isset($assets[$name])) {
                return null;
            }
            $assets[$name] = $asset;
        }
        $setup = $assets[$filename] ?? [];
        if (($setup['browser_download_url'] ?? null) !== self::base().$filename
            || ($assets['legacy.yml']['browser_download_url'] ?? null) !== self::base().'legacy.yml'
            || !is_string($setup['digest'] ?? null)
            || !preg_match('/\Asha256:([0-9a-f]{64})\z/', $setup['digest'], $digest)) {
            return null;
        }

        return ['version' => $match[1], 'url' => self::base().$filename, 'sha256' => $digest[1]];
    }

    private static function base(): string
    {
        return 'https://github.com/'.self::REPOSITORY.'/releases/download/'.self::TAG.'/';
    }

    private static function installer(string $version): string
    {
        return "TaxNest-PRA-Agent-Legacy-x86-{$version}-Setup.exe";
    }
}
