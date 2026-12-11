<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Task #443 — public /api/app-version endpoint powering the Play-Store-style
 * in-app update check inside the Android shells (pos/fbrpos/waiter/rider/di,
 * plus the Caller ID companion app added by Task 1333).
 */
class AppVersionEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_download_aliases_use_temporary_fixed_destination_and_keep_query(): void
    {
        foreach (['taxnest.com.pk', 'www.taxnest.com.pk', 'www.taxnest.pk'] as $host) {
            $this->get("https://{$host}/download?ref=a%2Fb&next=other.example")
                ->assertStatus(302)
                ->assertRedirect('https://taxnest.pk/download?ref=a%2Fb&next=other.example');
            $this->assertNull(\App\Support\TaxNestDownloads::pageTarget(true));
        }
    }

    public function test_downloads_do_not_redirect_the_primary_or_independent_hosts(): void
    {
        foreach (['taxnest.pk', 'staging.example.test', 'taxnest.pk.example.test'] as $host) {
            $this->getJson("https://{$host}/api/app-version?app=caller")->assertOk();
            $this->assertNull(\App\Support\TaxNestDownloads::pageTarget(false));
        }
    }

    public function test_signed_in_pos_download_keeps_the_local_plan_check(): void
    {
        $this->withoutVite();
        $releaseUrl = 'https://github.com/jawadrao5555-alt/taxnest/releases/download/pra-legacy-channel/';
        $installer = 'TaxNest-PRA-Agent-Legacy-x86-7.0.0-Setup.exe';
        Http::fake([
            'https://api.github.com/repos/jawadrao5555-alt/taxnest/releases/tags/pra-legacy-channel' => Http::response([
                'tag_name' => 'pra-legacy-channel',
                'draft' => false,
                'prerelease' => true,
                'name' => 'TaxNest PRA Legacy 7.0.0',
                'assets' => [
                    ['name' => $installer, 'browser_download_url' => $releaseUrl.$installer, 'digest' => 'sha256:'.str_repeat('a', 64)],
                    ['name' => 'legacy.yml', 'browser_download_url' => $releaseUrl.'legacy.yml'],
                ],
            ]),
        ]);
        cache()->put('taxnest_agent_latest_release', [
            'available' => true, 'tag' => 'test',
            'exe' => ['size' => 1024], 'zip' => ['size' => 1024],
        ], 60);
        $this->actingAs(\App\Models\User::forceCreate([
            'name' => 'Download test', 'email' => 'download@example.test',
            'password' => bcrypt('test-only'),
        ]), 'pos')
            ->get('https://taxnest.com.pk/download')
            ->assertOk()
            ->assertSee('https://taxnest.com.pk/download/agent?type=exe', false)
            ->assertSee('https://taxnest.com.pk/download/agent?type=zip', false)
            ->assertSee('https://taxnest.com.pk/download/agent?type=legacy-x86', false)
            ->assertDontSee('https://taxnest.com.pk/downloads/taxnest-', false);
    }

    public function test_public_auth_navigation_moves_from_taxnest_aliases(): void
    {
        $headers = ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];

        foreach (['taxnest.com.pk', 'www.taxnest.com.pk', 'www.taxnest.pk'] as $host) {
            foreach (['/login', '/register', '/admin/login', '/pos/login', '/pos/register', '/fbr-pos/login', '/fbr-pos/register'] as $path) {
                $this->get("https://{$host}{$path}", $headers)
                    ->assertStatus(302)
                    ->assertRedirect('https://taxnest.pk'.$path);
            }
        }
    }

    public function test_existing_login_clients_and_parameterized_links_keep_their_origin(): void
    {
        $this->withoutVite();
        $url = 'https://taxnest.com.pk/pos/login';
        $headers = ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];

        $this->get($url)->assertOk();
        $this->get($url, $headers + ['User-Agent' => 'NestPOSDesktop'])->assertOk();
        $this->get($url, $headers + ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; wv)'])->assertOk();
        $this->get($url.'?signature=test', $headers)->assertOk();
        $this->get('https://taxnest.pk/pos/login', $headers)->assertOk();
        $this->get('https://staging.example.test/pos/login', $headers)->assertOk();

        $this->get('https://taxnest.com.pk/fbr-pos/login', $headers + [
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 14; wv)',
        ])->assertOk();
        $this->post($url, [], $headers)->assertSessionHasErrors(['login', 'password']);
    }

    public function test_unknown_app_is_404(): void
    {
        $this->getJson('/api/app-version?app=bogus')->assertStatus(404)->assertJson(['ok' => false]);
        $this->getJson('/api/app-version')->assertStatus(404);
    }

    public function test_each_app_returns_latest_and_first_party_apk_url(): void
    {
        $expect = [
            'pos'    => ['pos_app_latest_version', 'downloads/taxnest-pos.apk'],
            'fbrpos' => ['fbrpos_app_latest_version', 'downloads/taxnest-fbr-pos.apk'],
            'waiter' => ['waiter_app_latest_version', 'downloads/taxnest-waiter.apk'],
            'rider'  => ['rider_app_latest_version', 'downloads/taxnest-rider.apk'],
            'di'     => ['di_app_latest_version', 'downloads/taxnest-di.apk'],
            'caller' => ['caller_app_latest_version', 'downloads/taxnest-caller.apk'],
            // Task 1345 — Caller ID ships as TWO builds (clean = default,
            // plus = SIM + WhatsApp). Separate record so a plus phone is never
            // offered the clean APK.
            'caller_plus' => ['caller_app_plus_latest_version', 'downloads/taxnest-caller-plus.apk'],
        ];
        foreach ($expect as $app => [$key, $path]) {
            SystemSetting::set($key, '9.9.9');
            $res = $this->getJson('/api/app-version?app=' . $app)->assertOk()->json();
            $this->assertTrue($res['ok']);
            $this->assertSame('9.9.9', $res['latest'], $app);
            $this->assertStringEndsWith($path, $res['apk_url'], $app);
        }
    }

    public function test_update_links_move_only_taxnest_hosts_and_preserve_build_selection(): void
    {
        $hosts = [
            'taxnest.com.pk' => 'taxnest.pk',
            'www.taxnest.com.pk' => 'taxnest.pk',
            'www.taxnest.pk' => 'taxnest.pk',
            'taxnest.pk' => 'taxnest.pk',
            'staging.example.test' => 'staging.example.test',
        ];
        $files = ['pos' => 'pos', 'fbrpos' => 'fbr-pos', 'waiter' => 'waiter',
            'di' => 'di', 'rider' => 'rider', 'caller' => 'caller', 'caller_plus' => 'caller-plus'];
        foreach ($hosts as $origin => $target) {
            foreach ($files as $app => $file) {
                $this->getJson("https://{$origin}/api/app-version?app={$app}")
                    ->assertOk()
                    ->assertJsonPath('apk_url', "https://{$target}/downloads/taxnest-{$file}.apk");
            }
        }
    }

    public function test_empty_setting_means_empty_latest_no_error(): void
    {
        $res = $this->getJson('/api/app-version?app=waiter')->assertOk()->json();
        $this->assertSame('', $res['latest']);
    }

    public function test_rider_app_v1_version_prefers_system_setting(): void
    {
        SystemSetting::set('rider_app_latest_version', '9.8.7');
        $this->getJson('/api/rider-app/v1/version')->assertOk()->assertJson(['ok' => true, 'latest' => '9.8.7']);
    }
}
