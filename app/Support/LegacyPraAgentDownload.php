<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class LegacyPraAgentDownload
{
    private const REPOSITORY = 'jawadrao5555-alt/taxnest';

    private const TAG = 'pra-legacy-channel';

    public static function current(): ?array
    {
        return Cache::remember('pra_legacy_download_v1', 60, function () {
            try {
                $release = Http::acceptJson()->timeout(2)
                    ->get('https://api.github.com/repos/'.self::REPOSITORY.'/releases/tags/'.self::TAG);
                if (!$release->successful() || $release->json('tag_name') !== self::TAG
                    || $release->json('draft') !== false || $release->json('prerelease') !== true
                    || !preg_match('/\ATaxNest PRA Legacy (\d+\.\d+\.\d+)\z/', (string) $release->json('name'), $match)) {
                    return null;
                }

                $version = $match[1];
                $base = 'https://github.com/'.self::REPOSITORY.'/releases/download/'.self::TAG.'/';
                $assets = collect($release->json('assets', []))->keyBy('name');
                $filename = "TaxNest-PRA-Agent-Legacy-x86-{$version}-Setup.exe";
                $setup = $assets->get($filename);
                $feed = $assets->get('legacy.yml');
                if (($setup['browser_download_url'] ?? null) !== $base.$filename
                    || ($feed['browser_download_url'] ?? null) !== $base.'legacy.yml'
                    || !preg_match('/\Asha256:([0-9a-f]{64})\z/', (string) ($setup['digest'] ?? ''), $digest)) {
                    return null;
                }

                return ['version' => $version, 'url' => $base.$filename, 'sha256' => $digest[1]];
            } catch (\Illuminate\Http\Client\ConnectionException) {
                return null;
            }
        });
    }
}
