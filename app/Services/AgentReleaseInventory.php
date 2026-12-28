<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Verified modern Windows downloads. The Win7 x86 prerelease channel is independent. */
final class AgentReleaseInventory
{
    private const BUILD_REPO = 'jawadrao5555-alt/taxnest';
    private const CACHE_KEY = 'taxnest_agent_latest_release';
    private const TTL = 600;

    /**
     * GitHub repo (owner/name) that hosts agent release assets.
     * Aug 2026: moving to a public releases-only repo (nestpos-releases) so
     * the main source repo can go private. Overridable via SystemSetting
     * 'agent_release_repo' without a deploy.
     */
    public static function releaseRepo(): string
    {
        try {
            $repo = trim((string) \App\Models\SystemSetting::get('agent_release_repo', ''));
        } catch (\Throwable $e) {
            $repo = '';
        }
        // Basic owner/name sanity guard — anything else falls back to default.
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            return 'jawadrao5555-alt/nestpos-releases';
        }
        return $repo;
    }

    private static function repositories(): array
    {
        return array_unique([self::releaseRepo(), self::BUILD_REPO]);
    }

    private static function cacheKey(): string
    {
        $key = self::CACHE_KEY;
        $generation = Cache::get($key.':generation');

        return is_string($generation) && preg_match('/^[a-f0-9]{32}$/D', $generation)
            ? $key.':'.$generation : $key;
    }

    public static function current(): array
    {
        return Cache::remember(self::cacheKey(), self::TTL, fn () => self::readReleaseInfo());
    }

    /**
     * Only the background scheduler probes public release changes. No callback,
     * credentials, per-request network checks or dependency on which version
     * is in the deployed package.json. Cold reads use the normal latest path.
     */
    public static function refresh(): void
    {
        $key = self::cacheKey();
        $before = Cache::get($key);
        if (!is_array($before) || !Cache::add(self::CACHE_KEY.':probe', true, 50)) {
            return;
        }

        $current = AgentReleaseManifest::versionFromTag((string) ($before['tag'] ?? ''));
        $best = null;
        $targets = [];
        foreach (self::repositories() as $repo) {
            $tag = self::publishedTag($repo);
            $version = AgentReleaseManifest::versionFromTag($tag);
            if ($version === null || ($current !== null && version_compare($version, $current, '<'))
                || ($version === $current && ($before['available'] ?? false))) {
                continue;
            }
            if ($best === null || version_compare($version, $best, '>')) {
                $best = $version;
                $targets = [];
            }
            if ($version === $best) {
                $targets[$repo] = $tag;
            }
        }

        // Bound API retries for an incomplete upload; never evict, extend or
        // modify the shared cache on a failed probe or failed validation.
        if (!$targets || !Cache::add(self::CACHE_KEY.':attempt:'.$best, true, self::TTL)) {
            return;
        }
        $release = self::readReleaseInfo($targets);
        if (!($release['available'] ?? false) || $release['version'] !== $best) {
            return;
        }

        // No network under the lock. A newer refresh, expiration or normal
        // cache refill while the HTTP calls ran makes our observation stale.
        Cache::lock(self::CACHE_KEY.':refresh', 10)->get(static function () use ($key, $before, $release): void {
            if ($key !== self::cacheKey() || Cache::get($key) !== $before) {
                return;
            }

            // Publish the new generation only after the complete value is
            // present. Delayed reads can only fill their old generation.
            $generation = bin2hex(random_bytes(16));
            if (Cache::put(self::CACHE_KEY.':'.$generation, $release, self::TTL)) {
                Cache::forever(self::CACHE_KEY.':generation', $generation);
            }
        });
    }

    private static function publishedTag(string $repo): string
    {
        // GitHub's latest link is a hint only. Never follow this redirect
        // or ask the API about a URL supplied in a response header.
        $root = "https://github.com/{$repo}/releases/";
        try {
            $response = Http::withoutRedirecting()->connectTimeout(2)->timeout(4)
                ->withHeaders(['User-Agent' => 'TaxNest', 'Cache-Control' => 'no-cache'])
                ->head($root.'latest');
            $location = (string) $response->header('Location');
            $prefix = $root.'tag/';

            return $response->redirect() && str_starts_with($location, $prefix)
                ? substr($location, strlen($prefix)) : '';
        } catch (ConnectionException) {
            return '';
        }
    }

    private static function readReleaseInfo(array $targets = []): array
    {
        $candidates = [];

        // Release assets historically lived in both the public
        // releases-only repository and this repository. A release API
        // listing is only an inventory, not integrity provenance: every
        // candidate must carry a validated canonical manifest. Do not
        // fall back to a smaller/older release if the newest is malformed;
        // a shop needs an explicit unavailable result, not a fake update.
        $repos = $targets ? array_keys($targets) : self::repositories();
        foreach ($repos as $repo) {
            try {
                $exact = $targets[$repo] ?? null;
                $endpoint = $exact === null ? 'latest' : 'tags/'.rawurlencode($exact);
                $resp = Http::withoutRedirecting()->connectTimeout(2)->timeout(6)
                    ->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'TaxNest'])
                    ->get("https://api.github.com/repos/{$repo}/releases/{$endpoint}");
                $tag = (string) $resp->json('tag_name', '');
                $version = AgentReleaseManifest::versionFromTag($tag);
                if (!$resp->successful() || $version === null || $resp->json('draft') || $resp->json('prerelease')) {
                    continue;
                }
                if ($exact !== null && ($tag !== $exact || $resp->json('draft') !== false || $resp->json('prerelease') !== false)) {
                    continue;
                }
                // Preserve a known version if fetching its manifest throws. Otherwise
                // a validated older mirror could become the newest candidate.
                $slot = count($candidates);
                $candidates[] = [
                    'repo' => $repo, 'tag' => $tag, 'version' => $version,
                    'validated' => null, 'reason' => 'manifest_unreadable',
                ];
                $assets = collect($resp->json('assets', []))->map(fn($a) => [
                    'name' => $a['name'] ?? null,
                    'url' => $a['browser_download_url'] ?? null,
                    'size' => isset($a['size']) ? (int) $a['size'] : -1,
                    'digest' => $a['digest'] ?? null,
                ])->values()->all();
                $manifestAssets = array_values(array_filter($assets, fn ($asset) => ($asset['name'] ?? null) === AgentReleaseManifest::ASSET_NAME));
                $manifest = null;
                $reason = count($manifestAssets) === 1 ? 'manifest_invalid' : 'manifest_missing_or_ambiguous';
                $manifestUrl = 'https://github.com/'.$repo.'/releases/download/'.rawurlencode($tag).'/'.AgentReleaseManifest::ASSET_NAME;
                if (count($manifestAssets) === 1 && ($manifestAssets[0]['url'] ?? null) === $manifestUrl) {
                    $manifestResponse = Http::connectTimeout(2)->timeout(6)
                        ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'TaxNest'])
                        ->get($manifestAssets[0]['url']);
                    if ($manifestResponse->successful() && is_array($manifestResponse->json())) {
                        $manifest = $manifestResponse->json();
                    } else {
                        $reason = 'manifest_unreadable';
                    }
                }
                $validated = is_array($manifest)
                    ? AgentReleaseManifest::validate($manifest, $tag, $repo, $assets)
                    : null;
                // Historical releases may target a branch. Whenever the build
                // repository names an actual commit, enforce it on cold reads
                // too. Keep the invalid candidate so an older mirror cannot win.
                $target = $resp->json('target_commitish');
                $hasSha = is_string($target) && preg_match('/^[a-f0-9]{40}$/iD', $target);
                if ($validated && $repo === self::BUILD_REPO && ($exact !== null || $hasSha)
                    && (!$hasSha || strtolower($target) !== $validated['source_sha'])) {
                    $validated = null;
                    $reason = 'manifest_source_mismatch';
                }
                $candidates[$slot]['validated'] = $validated;
                $candidates[$slot]['reason'] = $validated ? null : $reason;
            } catch (\Throwable) {
                // Never advertise an unchecked mirror when the release
                // host/API is unavailable.
            }
        }

        if ($candidates === []) {
            return ['tag' => null, 'assets' => [], 'available' => false, 'reason' => 'release_unavailable'];
        }
        usort($candidates, fn ($a, $b) => version_compare($b['version'], $a['version']));
        $newestVersion = $candidates[0]['version'];
        $newest = array_values(array_filter($candidates, fn ($candidate) => $candidate['version'] === $newestVersion));
        $valid = array_values(array_filter($newest, fn ($candidate) => is_array($candidate['validated'])));
        if ($valid === []) {
            return [
                'tag' => $newest[0]['tag'],
                'assets' => [],
                'available' => false,
                'reason' => $newest[0]['reason'] ?? 'manifest_invalid',
            ];
        }

        $release = $valid[0]['validated'];
        // Retain a validated matching legacy mirror only. Agent <1.7.0
        // pins this hostname, so an unchecked URL rewrite would bypass
        // the manifest control exactly where backward compatibility is
        // most fragile.
        $legacy = collect($valid)->first(fn ($candidate) => $candidate['repo'] === self::BUILD_REPO);
        if ($legacy && $legacy['validated']['source_sha'] === $release['source_sha']
            && $legacy['validated']['zip']['sha256'] === $release['zip']['sha256']) {
            $release['legacy_zip'] = $legacy['validated']['zip'];
        }
        $release['available'] = true;
        $release['reason'] = null;
        return $release;
    }
}
