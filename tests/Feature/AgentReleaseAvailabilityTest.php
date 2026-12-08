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
        Cache::forget('taxnest_agent_latest_release:1.13.23');
        Cache::forget('taxnest_agent_published_version');
        Http::clearResolvedInstance('http');
        parent::tearDown();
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

    public function test_a_published_release_replaces_cached_downloads_without_waiting_for_latest_endpoint(): void
    {
        $version = '1.13.23';
        $tag = 'v'.$version;
        $repo = 'jawadrao5555-alt/taxnest';
        $prefix = "https://github.com/$repo/releases/download/$tag/";
        $zip = ['name' => 'TaxNest-PRA-Agent-Windows.zip', 'size' => 1024, 'sha256' => str_repeat('a', 64)];
        $exe = ['name' => "TaxNest-Agent-Setup-$version.exe", 'size' => 2048, 'sha256' => str_repeat('b', 64)];
        $manifest = [
            'schema_version' => 1, 'product' => 'taxnest-pra-agent', 'version' => $version,
            'source_sha' => str_repeat('c', 40), 'build_sha' => str_repeat('c', 40),
            'compatibility' => ['min_agent_version' => '1.3.0', 'max_agent_version' => '2.99.99'],
            'assets' => [$zip, $exe],
        ];
        $assets = array_map(fn ($asset) => [
            'name' => $asset['name'], 'browser_download_url' => $prefix.$asset['name'], 'size' => $asset['size'],
        ], [$zip, $exe, ['name' => 'release-manifest.json', 'size' => 300]]);
        Http::fake([
            "https://api.github.com/repos/$repo/releases/latest" => Http::response(['tag_name' => 'v1.13.22']),
            "https://api.github.com/repos/$repo/releases/tags/$tag" => Http::response(['tag_name' => $tag, 'assets' => $assets]),
            $prefix.'release-manifest.json' => Http::response($manifest),
            '*' => Http::response([], 404),
        ]);
        Cache::put('taxnest_agent_latest_release', ['tag' => 'v1.13.22', 'available' => true], 600);

        $this->assertSame($version, AgentManagementController::refreshPublishedRelease($version)['version']);
        $this->assertSame($version, AgentManagementController::refreshPublishedRelease('1.13.22')['version']);
        $response = $this->get(route('public.agent.download', ['type' => 'exe']));
        $response->assertRedirect($prefix.$exe['name'])->assertHeader('X-Agent-Version', $version);
    }

}
