<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeApkBuilder;
use Tests\TestCase;

/**
 * Task 1413 — the in-app update banner must be backed by the hosted file.
 *
 * The phone offers a download purely from the admin *_latest_version setting.
 * If that setting is flipped before (or without) the APK upload, every phone is
 * told an update exists, downloads the OLD file, installs the same versionName
 * it already runs, and is prompted again next launch — a nag that never
 * applies, with no error to explain it. Both public update endpoints
 * (/api/app-version and the Caller ID /api/caller-app/v1/version) now refuse to
 * advertise a version the hosted APK does not contain.
 */
class AppVersionApkBackedTest extends TestCase
{
    use RefreshDatabase;

    /** APKs we dropped into public/downloads and must remove afterwards. */
    private array $planted = [];

    protected function tearDown(): void
    {
        foreach ($this->planted as $p) {
            @unlink($p);
        }
        parent::tearDown();
    }

    private function plantApk(string $relative, string $version): void
    {
        $path = public_path($relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        FakeApkBuilder::write($path, $version);
        $this->planted[] = $path;
    }

    public function test_matching_hosted_apk_is_advertised_as_today(): void
    {
        SystemSetting::set('caller_app_latest_version', '1.4.0');
        $this->plantApk('downloads/taxnest-caller.apk', '1.4.0');

        $res = $this->getJson('/api/app-version?app=caller')->assertOk()->json();
        $this->assertSame('1.4.0', $res['latest']);
    }

    public function test_setting_ahead_of_hosted_apk_falls_back_to_the_hosted_version(): void
    {
        // Flip-before-upload: setting says 1.4.0, the file on disk is still 1.1.0.
        SystemSetting::set('caller_app_latest_version', '1.4.0');
        $this->plantApk('downloads/taxnest-caller.apk', '1.1.0');

        $res = $this->getJson('/api/app-version?app=caller')->assertOk()->json();
        $this->assertSame('1.1.0', $res['latest'],
            'A phone must never be offered a version the hosted APK does not contain.');
    }

    public function test_missing_apk_fails_open_and_trusts_the_setting(): void
    {
        // No file on disk (dev/CI) — behave exactly as before the guard.
        SystemSetting::set('waiter_app_latest_version', '9.9.9');

        $res = $this->getJson('/api/app-version?app=waiter')->assertOk()->json();
        $this->assertSame('9.9.9', $res['latest']);
    }

    public function test_caller_app_version_endpoint_is_apk_backed(): void
    {
        SystemSetting::set('caller_app_latest_version', '1.4.0');
        SystemSetting::set('caller_app_plus_latest_version', '1.4.0');
        $this->plantApk('downloads/taxnest-caller.apk', '1.1.0');       // sim: stale
        $this->plantApk('downloads/taxnest-caller-plus.apk', '1.4.0');  // plus: correct

        $sim = $this->getJson('/api/caller-app/v1/version?build=sim')->assertOk()->json();
        $this->assertSame('1.1.0', $sim['latest'], 'sim build falls back to the stale hosted version');

        $plus = $this->getJson('/api/caller-app/v1/version?build=plus')->assertOk()->json();
        $this->assertSame('1.4.0', $plus['latest'], 'plus build advertises the matching hosted version');
    }

    public function test_downloads_display_each_hosted_android_version_and_keep_caller_tracks_independent(): void
    {
        $this->withoutVite();
        Cache::put('taxnest_agent_latest_release', ['available' => false], 600);
        $public = app()->publicPath();
        $fixture = storage_path('framework/testing/downloads-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($fixture.'/downloads');
        app()->usePublicPath($fixture);

        try {
            SystemSetting::set('fbrpos_app_latest_version', '1.1.1');
            SystemSetting::set('caller_app_plus_latest_version', '1.7.0');
            SystemSetting::set('pos_app_latest_version', '1.0.0');
            SystemSetting::set('rider_app_latest_version', '1.0.0');
            SystemSetting::set('di_app_latest_version', '1.0.0');
            SystemSetting::set('waiter_app_latest_version', '1.0.0');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-caller.apk', '1.7.1');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-caller-plus.apk', '1.7.2');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-pos.apk', '1.8.1');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-rider.apk', '1.8.2');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-di.apk', '1.8.3');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-waiter.apk', '1.8.4');

            $this->get('/download')->assertOk()
                ->assertSee('/downloads/taxnest-caller-plus.apk', false)
                ->assertSee('v1.7.2')
                ->assertSee('v1.8.1')
                ->assertSee('v1.8.2')
                ->assertSee('v1.8.3')
                ->assertSee('v1.8.4')
                ->assertDontSee('v1.0.0')
                ->assertDontSee('v1.7.0')
                ->assertSee('If Play Protect blocks the installation, keep it on')
                ->assertDontSee('/downloads/taxnest-caller.apk', false)
                ->assertDontSee('/downloads/taxnest-fbr-pos.apk', false);

            SystemSetting::set('caller_app_latest_version', '1.7.0');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-fbr-pos.apk', '1.2.0');

            $this->get('/download')->assertOk()
                ->assertSee('/downloads/taxnest-caller.apk', false)
                ->assertSee('v1.7.1')
                ->assertSee('/downloads/taxnest-caller-plus.apk', false)
                ->assertSee('/downloads/taxnest-fbr-pos.apk', false)
                ->assertSee('v1.2.0')
                ->assertDontSee('v1.1.1');

            SystemSetting::set('caller_app_plus_latest_version', '');
            $standardApk = $fixture.'/downloads/taxnest-caller.apk';
            File::put($standardApk, 'unreadable manifest fixture');
            clearstatcache(true, $standardApk);

            $this->get('/download')->assertOk()
                ->assertSee('/downloads/taxnest-caller.apk', false)
                ->assertSee('v1.7.0')
                ->assertDontSee('/downloads/taxnest-caller-plus.apk', false);
        } finally {
            app()->usePublicPath($public);
            File::deleteDirectory($fixture);
        }
    }

    public function test_downloads_withhold_only_the_missing_pos_or_rider_apk(): void
    {
        $this->withoutVite();
        Cache::put('taxnest_agent_latest_release', ['available' => false], 600);
        $public = app()->publicPath();
        $fixture = storage_path('framework/testing/downloads-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($fixture.'/downloads');
        app()->usePublicPath($fixture);

        try {
            SystemSetting::set('pos_app_latest_version', '8.9.1');
            SystemSetting::set('rider_app_latest_version', '8.9.2');
            $riderPath = FakeApkBuilder::write($fixture.'/downloads/taxnest-rider.apk', '8.9.3');

            $this->get('/download')->assertOk()
                ->assertSeeText('POS download is temporarily unavailable.')
                ->assertDontSee('/downloads/taxnest-pos.apk', false)
                ->assertDontSee('v8.9.1')
                ->assertSee('/downloads/taxnest-rider.apk', false)
                ->assertSee('v8.9.3')
                ->assertDontSeeText('Rider download is temporarily unavailable.');

            File::delete($riderPath);
            clearstatcache(true, $riderPath);
            SystemSetting::set('pos_app_latest_version', '');
            FakeApkBuilder::write($fixture.'/downloads/taxnest-pos.apk', '8.9.4');

            $this->get('/download')->assertOk()
                ->assertSeeText('Rider download is temporarily unavailable.')
                ->assertDontSee('/downloads/taxnest-rider.apk', false)
                ->assertDontSee('v8.9.2')
                ->assertSee('/downloads/taxnest-pos.apk', false)
                ->assertDontSee('v8.9.4')
                ->assertDontSeeText('POS download is temporarily unavailable.');
        } finally {
            app()->usePublicPath($public);
            File::deleteDirectory($fixture);
        }
    }
}
