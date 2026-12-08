<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Services\AndroidWebsiteRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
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

    private function plantApk(string $relative, string $version, string $package = 'pk.taxnest.callerid'): void
    {
        $path = public_path($relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        FakeApkBuilder::write($path, $version, package: $package);
        $this->planted[] = $path;
    }

    private function publishApk(string $app, string $apk, string $version, int $code): array
    {
        $stream = fopen($apk, 'rb');
        try {
            return app(AndroidWebsiteRelease::class)->publish($app, $stream, filesize($apk), hash_file('sha256', $apk), $version, $code);
        } finally {
            fclose($stream);
        }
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

    public function test_publication_updates_the_stable_download_and_app_version_without_a_downgrade(): void
    {
        $originalStorage = storage_path();
        $directory = sys_get_temp_dir().'/taxnest-android-release-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($directory);
        $this->app->useStoragePath($directory);
        $service = app(AndroidWebsiteRelease::class);

        try {
            SystemSetting::set('caller_app_latest_version', '1.1.0');
            $this->plantApk('downloads/taxnest-caller.apk', '1.1.0');
            $apk = FakeApkBuilder::write($directory.'/candidate.apk', '1.4.0', 40);
            $this->assertSame('published', $this->publishApk('caller', $apk, '1.4.0', 40)['status']);
            $this->assertSame('already_current', $this->publishApk('caller', $apk, '1.4.0', 40)['status']);

            $differentApk = $directory.'/different.apk';
            File::copy($apk, $differentApk);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($differentApk));
            $zip->setArchiveComment('Different bytes, same manifest.');
            $zip->close();
            try {
                $this->publishApk('caller', $differentApk, '1.4.0', 40);
                $this->fail('A different APK cannot replace the bytes at an existing version.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('different APK bytes', $exception->errors()['apk'][0]);
            }

            $olderApk = FakeApkBuilder::write($directory.'/older.apk', '1.3.0', 30);
            try {
                $this->publishApk('caller', $olderApk, '1.3.0', 30);
                $this->fail('An older signed release must not replace the current release.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('apk', $exception->errors());
            }

            $this->getJson('/api/app-version?app=caller')->assertOk()->assertJsonPath('latest', '1.4.0');
            $download = $this->get('/downloads/taxnest-caller.apk')->assertOk()
                ->assertDownload('taxnest-caller.apk')->assertHeader('X-APK-Version', '1.4.0');
            $this->assertSame($service->current('caller')['path'], $download->baseResponse->getFile()->getPathname());
            $this->assertSame(hash_file('sha256', $apk), hash_file('sha256', $download->baseResponse->getFile()->getPathname()));
        } finally {
            $this->app->useStoragePath($originalStorage);
            File::deleteDirectory($directory);
        }
    }

    public function test_download_page_shows_the_available_fbr_apk_version_and_no_missing_downloads(): void
    {
        $originalStorage = storage_path();
        $originalPublic = public_path();
        $directory = sys_get_temp_dir().'/taxnest-android-release-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($directory);
        $this->app->useStoragePath($directory)->usePublicPath($directory.'/public');
        $this->withoutVite();

        try {
            Cache::put('taxnest_agent_latest_release', ['available' => false], 60);
            SystemSetting::set('fbrpos_app_latest_version', '9.9.9');
            SystemSetting::set('pos_app_latest_version', '9.9.9');
            SystemSetting::set('rider_app_latest_version', '9.9.9');
            $this->get('/download')->assertOk()
                ->assertDontSee('/downloads/taxnest-fbr-pos.apk')
                ->assertDontSee('/downloads/taxnest-pos.apk')
                ->assertDontSee('/downloads/taxnest-rider.apk')
                ->assertDontSee('v9.9.9');

            $this->plantApk('downloads/taxnest-fbr-pos.apk', '1.4.0', 'pk.taxnest.fbrpos');
            $this->get('/download')->assertOk()
                ->assertSee('/downloads/taxnest-fbr-pos.apk')
                ->assertSee('v1.4.0')
                ->assertDontSee('v9.9.9');

            $apk = FakeApkBuilder::write($directory.'/fbr.apk', '1.4.1', 41, package: 'pk.taxnest.fbrpos');
            $this->assertSame('published', $this->publishApk('fbrpos', $apk, '1.4.1', 41)['status']);
            $this->get('/download')->assertOk()
                ->assertSeeInOrder(['>TaxNest FBR POS</h3>', 'v1.4.1', '/downloads/taxnest-fbr-pos.apk'], false)
                ->assertDontSee('v1.4.0');
            $this->get('/downloads/taxnest-fbr-pos.apk')->assertOk()->assertHeader('X-APK-Version', '1.4.1');
            $this->getJson('/api/app-version?app=fbrpos')->assertOk()->assertJsonPath('latest', '1.4.1');
        } finally {
            $this->app->useStoragePath($originalStorage)->usePublicPath($originalPublic);
            File::deleteDirectory($directory);
        }
    }

    public function test_publication_requires_a_github_workflow_token(): void
    {
        $this->putJson('/api/download-publication/v1/android/caller')->assertUnauthorized();
        $this->postJson('/api/download-publication/v1/agent')->assertUnauthorized();
    }
}
