<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentManagementController;
use App\Services\AgentReleaseInventory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PublishedAgentDownloadRefreshTest extends TestCase
{
    private const KEY = 'taxnest_agent_latest_release';
    private const OLD = ['tag' => 'v1.13.22', 'version' => '1.13.22', 'available' => true];
    private const SOURCE = 'jawadrao5555-alt/taxnest';
    private const BASE = 'https://github.com/'.self::SOURCE.'/releases/';
    private const API = 'https://api.github.com/repos/'.self::SOURCE.'/releases/tags/v1.13.23';
    private const ASSETS = self::BASE.'download/v1.13.23/';

    private array $manifestTimeoutAttempts = [];

    private function fakeBuild(string $scenario = 'ok'): void
    {
        $sha = str_repeat('a', 40);
        $files = [
            ['name' => 'TaxNest-Agent-Setup-1.13.23.exe', 'size' => 10, 'sha256' => str_repeat('b', 64)],
            ['name' => 'TaxNest-PRA-Agent-Windows.zip', 'size' => 20, 'sha256' => str_repeat('c', 64)],
        ];
        $apiFiles = array_map(static fn ($asset) => [
            'name' => $asset['name'], 'size' => $asset['size'], 'digest' => 'sha256:'.$asset['sha256'],
            'browser_download_url' => self::ASSETS.$asset['name'],
        ], $files);
        $apiFiles[] = ['name' => 'release-manifest.json', 'size' => 300, 'browser_download_url' =>
            $scenario === 'foreign' ? 'https://untrusted.example/manifest' : self::ASSETS.'release-manifest.json'];
        $release = [
            'tag_name' => $scenario === 'wrong-tag' ? 'v1.13.99' : 'v1.13.23',
            'target_commitish' => match ($scenario) {
                'wrong-build' => str_repeat('d', 40),
                'branch' => 'main',
                default => $sha,
            },
            'draft' => $scenario === 'draft', 'prerelease' => $scenario === 'preview', 'assets' => $apiFiles,
        ];
        if ($scenario === 'digest') {
            $files[0]['sha256'] = str_repeat('e', 64);
        }
        $manifest = [
            'schema_version' => 1, 'product' => 'taxnest-pra-agent', 'version' => '1.13.23',
            'source_sha' => $sha, 'build_sha' => $sha, 'assets' => $files,
            'compatibility' => ['min_agent_version' => '1.3.0', 'max_agent_version' => '2.99.99'],
        ];
        Http::fake(function (Request $request) use ($scenario, $release, $manifest) {
            if ($request->url() === self::BASE.'latest' && $request->method() === 'HEAD') {
                $location = match ($scenario) {
                    'old' => self::BASE.'tag/v1.13.21',
                    'same' => self::BASE.'tag/v1.13.22',
                    'x86' => self::BASE.'tag/pra-legacy-channel',
                    'foreign-redirect' => 'https://untrusted.example/tag/v1.13.23',
                    default => self::BASE.'tag/v1.13.23',
                };

                return Http::response('', 302, ['Location' => $location]);
            }
            if (in_array($scenario, ['wrong-build', 'manifest-timeout'], true)) {
                // A valid older public mirror cannot rescue a conflicting newer build.
                $mirror = 'jawadrao5555-alt/nestpos-releases';
                $older = static fn ($body) => json_decode(str_replace(
                    [self::SOURCE, '1.13.23'], [$mirror, '1.13.22'],
                    json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                ), true, 512, JSON_THROW_ON_ERROR);
                if ($request->url() === "https://api.github.com/repos/{$mirror}/releases/latest") {
                    return Http::response($older($release));
                }
                if ($request->url() === "https://github.com/{$mirror}/releases/download/v1.13.22/release-manifest.json") {
                    return Http::response($older($manifest));
                }
            }
            if ($request->url() === self::API || $request->url() === 'https://api.github.com/repos/'.self::SOURCE.'/releases/latest') {
                if ($scenario === 'metadata-outage' && !Cache::has('fixture:metadata-restored')) {
                    return Http::response([], 503);
                }
                return Http::response($release, $scenario === 'timeout' ? 503 : 200);
            }
            if ($request->url() === self::ASSETS.'release-manifest.json') {
                if ($scenario === 'manifest-timeout') {
                    // A synchronous throw happens before Laravel records a response pair.
                    $this->manifestTimeoutAttempts[] = [$request->method(), $request->url()];
                    throw new \Illuminate\Http\Client\ConnectionException('Fictional manifest timeout');
                }
                if ($scenario === 'raced') {
                    Cache::put(self::KEY, ['tag' => 'v1.13.24', 'version' => '1.13.24', 'available' => true], 600);
                }

                return Http::response($manifest);
            }

            return Http::response([], 404);
        });
    }

    public function test_scheduler_promotes_the_exact_release_even_when_latest_api_and_old_readers_lag(): void
    {
        $this->fakeBuild();
        Cache::put(self::KEY, self::OLD, 600);
        $this->assertSame(self::OLD, AgentManagementController::latestReleaseInfo());
        Http::assertNothingSent();

        $this->artisan('agent:refresh-download')->assertSuccessful();
        Cache::put(self::KEY, self::OLD, 600); // A delayed fill can only write its original generation.
        $this->assertSame(str_repeat('a', 40), AgentManagementController::latestReleaseInfo()['source_sha']);
        foreach (['exe' => 'TaxNest-Agent-Setup-1.13.23.exe', 'zip' => 'TaxNest-PRA-Agent-Windows.zip'] as $type => $file) {
            $this->get(route('public.agent.download', ['type' => $type]))
                ->assertRedirect(self::ASSETS.$file)
                ->assertHeader('X-Agent-Version', '1.13.23')
                ->assertHeader('X-Agent-SHA256', str_repeat($type === 'exe' ? 'b' : 'c', 64));
        }
        $count = Http::recorded()->count();
        AgentReleaseInventory::refresh();
        Http::assertSentCount($count);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/latest'));
    }

    public function test_background_check_does_not_probe_an_idle_inventory(): void
    {
        Http::fake();
        AgentReleaseInventory::refresh();
        Http::assertNothingSent();
    }

    public function test_delayed_refresh_cannot_downgrade_an_intervening_release(): void
    {
        $this->fakeBuild('raced');
        Cache::put(self::KEY, self::OLD, 600);
        AgentReleaseInventory::refresh();
        $this->assertSame('1.13.24', AgentManagementController::latestReleaseInfo()['version']);
    }

    public function test_expired_cache_rejects_newest_mismatched_build_even_with_a_valid_older_mirror(): void
    {
        $this->fakeBuild('wrong-build');
        Cache::put(self::KEY, self::OLD, 600);
        AgentReleaseInventory::refresh();
        $this->assertSame(self::OLD, AgentManagementController::latestReleaseInfo());
        $this->travel(601)->seconds();

        $release = AgentManagementController::latestReleaseInfo();
        $this->assertFalse($release['available']);
        $this->assertSame('v1.13.23', $release['tag']);
        $this->assertSame('manifest_source_mismatch', $release['reason']);
        $this->assertSame([], $release['assets']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/nestpos-releases/releases/download/v1.13.22/'));
    }

    public function test_historical_named_branch_still_uses_normal_manifest_validation_on_cold_read(): void
    {
        $this->fakeBuild('branch');
        $release = AgentManagementController::latestReleaseInfo();
        $this->assertTrue($release['available']);
        $this->assertSame('1.13.23', $release['version']);
    }

    public function test_incomplete_build_does_not_poll_the_api_again_each_minute(): void
    {
        $this->fakeBuild('timeout');
        Cache::put(self::KEY, self::OLD, 600);
        AgentReleaseInventory::refresh();
        $this->travel(301)->seconds();
        AgentReleaseInventory::refresh();
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::API));
        $this->assertSame(self::OLD, AgentManagementController::latestReleaseInfo());
    }

    public function test_manifest_connection_failure_does_not_advertise_an_older_mirror(): void
    {
        $this->fakeBuild('manifest-timeout');
        $url = route('public.agent.download', ['type' => 'exe']);
        $this->get($url)->assertStatus(503)->assertJsonPath('reason', 'manifest_unreadable');
        $info = AgentReleaseInventory::current();
        $this->assertSame('v1.13.23', $info['tag']);
        $this->assertFalse($info['available']);
        $this->assertSame([], $info['assets']);
        $this->assertSame([['GET', self::ASSETS.'release-manifest.json']], $this->manifestTimeoutAttempts);
        $this->assertArrayNotHasKey('exe', $info);
        $this->assertArrayNotHasKey('zip', $info);
        $this->assertArrayNotHasKey('legacy_zip', $info);
        $this->get(route('public.agent.download', ['type' => 'zip']))
            ->assertStatus(503)->assertJsonPath('reason', 'manifest_unreadable');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/nestpos-releases/releases/download/v1.13.22/'));
    }

    public function test_empty_candidate_cache_can_outlive_upstream_outage_then_revalidate_on_expiry(): void
    {
        $this->fakeBuild('metadata-outage');
        $url = route('public.agent.download', ['type' => 'zip']);
        $this->get($url)->assertStatus(503)->assertJsonPath('reason', 'release_unavailable');
        $count = Http::recorded()->count();
        Cache::put('fixture:metadata-restored', true, 900);
        $this->travel(120)->seconds();
        $this->get($url)->assertStatus(503)->assertJsonPath('reason', 'release_unavailable');
        Http::assertSentCount($count);
        $this->travel(481)->seconds();
        $this->get($url)->assertRedirect(self::ASSETS.'TaxNest-PRA-Agent-Windows.zip')
            ->assertHeader('X-Agent-SHA256', str_repeat('c', 64));
    }

    public function test_refresh_can_recover_a_cached_outage_only_after_full_validation(): void
    {
        $this->fakeBuild('metadata-outage');
        $url = route('public.agent.download', ['type' => 'exe']);
        $this->get($url)->assertStatus(503)->assertJsonPath('reason', 'release_unavailable');
        Cache::put('fixture:metadata-restored', true, 900);
        AgentReleaseInventory::refresh();
        $this->get($url)->assertRedirect(self::ASSETS.'TaxNest-Agent-Setup-1.13.23.exe')
            ->assertHeader('X-Agent-SHA256', str_repeat('b', 64));
    }

    public static function rejectedReleases(): array
    {
        return array_map(static fn ($case) => [$case], [
            'old', 'same', 'x86', 'foreign-redirect', 'wrong-tag', 'wrong-build',
            'draft', 'preview', 'timeout', 'foreign', 'digest',
        ]);
    }

    #[DataProvider('rejectedReleases')]
    public function test_bad_or_unchanged_release_does_not_replace_or_extend_verified_cache(string $case): void
    {
        $this->fakeBuild($case);
        Cache::put(self::KEY, self::OLD, 600);
        $this->travel(590)->seconds();
        AgentReleaseInventory::refresh();
        $this->assertSame(self::OLD, AgentManagementController::latestReleaseInfo());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'untrusted.example'));
        if (in_array($case, ['old', 'same', 'x86', 'foreign-redirect'], true)) {
            Http::assertNotSent(fn (Request $r) => $r->method() !== 'HEAD');
        }
        $this->travel(11)->seconds();
        $this->assertFalse(Cache::has(self::KEY));
        $this->assertFalse(Cache::has(self::KEY.':generation'));
    }
}
