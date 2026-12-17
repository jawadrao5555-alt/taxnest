<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentManagementController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentReleaseAvailabilityTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::forget('taxnest_agent_latest_release');
        Cache::forget('taxnest_agent_latest_release:generation');
        Http::clearResolvedInstance('http');
        parent::tearDown();
    }

    public function test_refresh_is_default_off_and_rejects_unauthenticated_calls(): void
    {
        Http::fake();
        $uri = '/api/download-publication/v1/agent';
        $this->postJson($uri)->assertNotFound();
        config(['agent_download_refresh.enabled' => true]);
        $this->postJson($uri)->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_refresh_promotes_only_the_exact_verified_release_without_old_cache_race(): void
    {
        config(['agent_download_refresh.enabled' => true]);
        $this->mock(\App\Services\GitHubActionsOidcVerifier::class, function ($mock) {
            $mock->shouldReceive('verifyAgentDownloadRefresh')->times(4)->andReturn([]);
        });
        $version = '1.13.23';
        $source = str_repeat('a', 40);
        $exe = "TaxNest-Agent-Setup-{$version}.exe";
        $zip = 'TaxNest-PRA-Agent-Windows.zip';
        $repo = 'jawadrao5555-alt/taxnest';
        $prefix = "https://github.com/{$repo}/releases/download/v{$version}/";
        $assets = [
            ['name' => $exe, 'size' => 10, 'sha256' => str_repeat('b', 64)],
            ['name' => $zip, 'size' => 20, 'sha256' => str_repeat('c', 64)],
        ];
        $meta = array_map(static fn ($item) => [
            'name' => $item['name'], 'size' => $item['size'], 'digest' => 'sha256:'.$item['sha256'],
            'browser_download_url' => $prefix.$item['name'],
        ], $assets);
        $meta[] = ['name' => 'release-manifest.json', 'browser_download_url' => $prefix.'release-manifest.json', 'size' => 100];
        Http::fake([
            "https://api.github.com/repos/{$repo}/releases/latest" => Http::response(['tag_name' => 'v'.$version, 'assets' => $meta]),
            $prefix.'release-manifest.json' => Http::response([
                'schema_version' => 1, 'product' => 'taxnest-pra-agent', 'version' => $version,
                'source_sha' => $source, 'build_sha' => $source, 'assets' => $assets,
                'compatibility' => ['min_agent_version' => '1.3.0', 'max_agent_version' => '2.99.99'],
            ]),
            '*' => Http::response([], 404),
        ]);
        $old = ['tag' => 'v1.13.22', 'version' => '1.13.22', 'source_sha' => str_repeat('e', 40), 'available' => true];
        Cache::put('taxnest_agent_latest_release', $old, 600);
        $uri = '/api/download-publication/v1/agent';
        $this->postJson($uri, ['version' => $version, 'source_sha' => str_repeat('d', 40)])
            ->assertStatus(503)->assertJsonPath('refreshed', false);
        $this->assertSame($old, AgentManagementController::latestReleaseInfo());

        $this->postJson($uri, ['version' => $version, 'source_sha' => $source])->assertOk();
        Cache::put('taxnest_agent_latest_release', $old, 600); // delayed old-generation cache fill
        foreach (['exe' => $assets[0], 'zip' => $assets[1]] as $type => $asset) {
            $this->get(route('public.agent.download', ['type' => $type]))
                ->assertRedirect($prefix.$asset['name'])
                ->assertHeader('X-Agent-Version', $version)->assertHeader('X-Agent-SHA256', $asset['sha256']);
        }

        $requests = Http::recorded()->count();
        $this->postJson($uri, ['version' => $version, 'source_sha' => $source])->assertOk();
        $this->travel(601)->seconds();
        $this->postJson($uri, ['version' => '1.13.22', 'source_sha' => $old['source_sha']])->assertStatus(503);
        Http::assertSentCount($requests); // Exact replay and expired-cache downgrade do not re-query.
    }

    public function test_current_release_without_manifest_is_not_advertised_as_an_update(): void
    {
        Cache::forget('taxnest_agent_latest_release');
        Http::fake([
            'https://api.github.com/repos/jawadrao5555-alt/nestpos-releases/releases/latest' => Http::response([
                'tag_name' => 'v1.13.5',
                'assets' => [[
                    'name' => 'TaxNest-PRA-Agent-Windows.zip',
                    'browser_download_url' => 'https://github.com/jawadrao5555-alt/nestpos-releases/releases/download/v1.13.5/TaxNest-PRA-Agent-Windows.zip',
                    'size' => 1024,
                ]],
            ]),
            '*' => Http::response([], 404),
        ]);

        $release = AgentManagementController::latestReleaseInfo();

        $this->assertFalse($release['available']);
        $this->assertSame('v1.13.5', $release['tag']);
        $this->assertSame('manifest_missing_or_ambiguous', $release['reason']);
        $this->assertSame([], $release['assets']);
    }

    public function test_missing_manifest_returns_an_honest_download_error_for_old_and_new_clients(): void
    {
        Cache::put('taxnest_agent_latest_release', [
            'tag' => 'v1.13.5',
            'assets' => [],
            'available' => false,
            'reason' => 'manifest_missing_or_ambiguous',
        ], 600);

        $response = $this->get(route('public.agent.download', ['type' => 'exe']));

        $response->assertStatus(503)
            ->assertJsonPath('reason', 'manifest_missing_or_ambiguous')
            ->assertJsonPath('error', 'Agent release is temporarily unavailable because its canonical manifest could not be verified.');
    }

    public function test_existing_download_and_admin_status_surfaces_explain_verification_pause_and_health_dimensions(): void
    {
        $downloads = (string) file_get_contents(resource_path('views/downloads.blade.php'));
        $admin = (string) file_get_contents(resource_path('views/saas-admin/companies/show.blade.php'));

        $this->assertStringContainsString('data-agent-release-unavailable', $downloads);
        $this->assertStringContainsString('Existing agents remain supported and will not self-update', $downloads);
        $this->assertStringContainsString('data-agent-release-unavailable', $admin);
        $this->assertStringContainsString('Printer Health', $admin);
        $this->assertStringContainsString('Fiscal Connectivity', $admin);
        $this->assertStringContainsString('Callback Queue', $admin);
    }
    public function test_download_redirect_is_not_browser_cached_and_exposes_verified_identity(): void
    {
        $hash = str_repeat('a', 64);
        Cache::put('taxnest_agent_latest_release', [
            'tag' => 'v1.13.22', 'version' => '1.13.22', 'available' => true,
            'exe' => ['url' => 'https://github.com/fictional/release/releases/download/v1.13.22/setup.exe', 'sha256' => $hash],
            'zip' => ['url' => 'https://github.com/fictional/release/releases/download/v1.13.22/windows.zip', 'sha256' => $hash],
        ], 600);
        foreach (['exe', 'zip'] as $type) {
            $response = $this->get(route('public.agent.download', ['type' => $type]));
            $response->assertRedirect()->assertHeader('X-Agent-Version', '1.13.22')->assertHeader('X-Agent-SHA256', $hash);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_unverified_new_release_does_not_reuse_expired_cached_download(): void
    {
        Cache::put('taxnest_agent_latest_release', ['tag' => 'v1.13.21', 'available' => true,
            'exe' => ['url' => 'https://github.com/fictional/old.exe', 'sha256' => str_repeat('a', 64)]], 600);
        $this->travel(601)->seconds();
        Http::fake([
            'https://api.github.com/repos/jawadrao5555-alt/taxnest/releases/latest' => Http::response([
                'tag_name' => 'v1.13.22', 'assets' => [],
            ]),
            '*' => Http::response([], 404),
        ]);
        $this->get(route('public.agent.download'))->assertStatus(503)->assertJsonPath('reason', 'manifest_missing_or_ambiguous');
    }

}