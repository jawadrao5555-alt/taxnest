<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Services\AndroidWebsiteRelease;
use App\Services\GitHubActionsOidcVerifier;
use App\Support\TaxNestDownloads;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeApkBuilder;
use Tests\TestCase;

final class AtomicAndroidWebsitePublicationTest extends TestCase
{
    use RefreshDatabase;

    private AndroidWebsiteRelease $releases;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $public = Storage::disk('local')->path('legacy-web-root');
        File::ensureDirectoryExists($public.'/downloads');
        app()->usePublicPath($public);
        $this->releases = app(AndroidWebsiteRelease::class);
    }

    private function fleet(string $version, int $code, string $variant = ''): array
    {
        $fleet = [];
        foreach (TaxNestDownloads::ANDROID as $app => [, , $package]) {
            $path = Storage::disk('local')->path('synthetic-'.$app.'-'.$code.$variant.'.apk');
            FakeApkBuilder::write($path, $version, $code, $package);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path));
            $zip->addFromString('synthetic-test-variant.txt', $app.$variant);
            $zip->close();
            $fleet[$app] = ['path' => $path, 'version' => $version, 'code' => $code,
                'sha256' => hash_file('sha256', $path), 'size' => filesize($path)];
        }

        return $fleet;
    }

    private function upload(string $app, array $entry): string
    {
        $input = fopen($entry['path'], 'rb');
        try {
            return $this->releases->stage($app, $input, $entry)['status'];
        } finally {
            fclose($input);
        }
    }

    public function test_interrupted_batch_does_not_expose_mixed_versions_and_retry_activates_once(): void
    {
        $first = $this->fleet('1.1.0', 11);
        foreach ($first as $app => $entry) $this->assertSame('staged', $this->upload($app, $entry));
        $old = $this->releases->activate(str_repeat('a', 40), 1001, $first);
        $this->assertSame('published', $old['status']);
        $second = $this->fleet('1.2.0', 12);
        foreach (array_slice($second, 0, 6, true) as $app => $entry) $this->upload($app, $entry);
        $interrupted = fopen('php://temp', 'w+b');
        fwrite($interrupted, substr(file_get_contents($second['caller_plus']['path']), 0, 25));
        rewind($interrupted);
        try {
            $this->releases->stage('caller_plus', $interrupted, $second['caller_plus']);
            $this->fail('A truncated upload must not produce an immutable APK.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('Incomplete', $error->errors()['release'][0]);
        } finally {
            fclose($interrupted);
        }
        try {
            $this->releases->activate(str_repeat('b', 40), 1002, $second);
            $this->fail('An incomplete fleet must not activate.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('release', $error->errors());
        }
        $this->assertSame($old['batch'], $this->releases->snapshot()['batch']);
        foreach (TaxNestDownloads::ANDROID as $app => [, $file]) {
            $this->getJson('/api/app-version?app='.$app)->assertOk()->assertJsonPath('latest', '1.1.0');
            $this->get('/downloads/'.$file)->assertOk()->assertHeader('X-APK-SHA256', $first[$app]['sha256']);
        }
        foreach ($second as $app => $entry) {
            $this->assertSame($app === 'caller_plus' ? 'staged' : 'already_staged', $this->upload($app, $entry));
        }
        $new = $this->releases->activate(str_repeat('b', 40), 1002, $second);
        $this->assertSame('published', $new['status']);
        $this->assertNotSame($old['batch'], $new['batch']);
        $this->assertSame('already_current', $this->releases->activate(str_repeat('b', 40), 1002, $second)['status']);
        foreach (TaxNestDownloads::ANDROID as $app => [, $file]) {
            // Use the public origin for this in-process request so the real host policy runs.
            $info = $this->getJson('https://taxnest.pk/api/app-version?app='.$app)
                ->assertOk()->assertJsonPath('latest', '1.2.0');
            $this->assertSame('https://taxnest.pk/downloads/'.$file.'?batch='.$new['batch'], $info->json('apk_url'));
            $download = $this->get('/downloads/'.$file)->assertOk()
                ->assertHeader('X-Android-Batch', $new['batch'])->assertHeader('X-APK-SHA256', $second[$app]['sha256']);
            $this->assertSame($second[$app]['sha256'], hash_file('sha256', $download->baseResponse->getFile()->getPathname()));
            $this->get('/downloads/'.$file.'?batch='.$old['batch'])->assertOk()
                ->assertHeader('X-Android-Batch', $old['batch'])->assertHeader('X-APK-SHA256', $first[$app]['sha256']);
        }
        $this->getJson('/api/caller-app/v1/version?build=sim')->assertOk()->assertJsonPath('latest', '1.2.0');
        $this->getJson('/api/rider-app/v1/version')->assertOk()->assertJsonPath('latest', '1.2.0');
        $this->get('/downloads/taxnest-pos.apk?batch='.str_repeat('f', 64))->assertNotFound();

        try {
            $this->releases->activate(str_repeat('a', 40), 1001, $first);
            $this->fail('Late replay of a previous signed batch must not downgrade the site.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('release', $error->errors());
        }
        $this->assertSame($new['batch'], $this->releases->snapshot()['batch']);
    }

    public function test_protected_http_upload_retries_absent_tail_then_serves_one_complete_fleet(): void
    {
        config(['android_website.publication_enabled' => true]);
        $this->mock(GitHubActionsOidcVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')
                ->withArgs(fn ($request, $workflow) => $workflow === 'publish-android-website.yml')
                ->andReturn(['sub' => 'repo:'.config('deployment_approval.repository').':environment:android-website-publish']);
        });
        $fleet = $this->fleet('1.2.0', 12);
        $prefix = '/api/download-publication/v2/android';
        $manifest = [
            'source_sha' => str_repeat('b', 40),
            'build_run_id' => 1002,
            'apps' => array_map(fn ($entry) => \Illuminate\Support\Arr::except($entry, 'path'), $fleet),
        ];
        $stage = function (string $app, ?int $truncate = null) use ($fleet, $prefix) {
            $apk = $fleet[$app];
            $bytes = file_get_contents($apk['path']);

            return $this->call('PUT', "$prefix/stage/$app", [], [], [], [
                'CONTENT_TYPE' => 'application/vnd.android.package-archive',
                'CONTENT_LENGTH' => (string) $apk['size'],
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_APK_SHA256' => $apk['sha256'],
                'HTTP_X_APK_VERSION' => $apk['version'],
                'HTTP_X_APK_VERSION_CODE' => (string) $apk['code'],
            ], $truncate === null ? $bytes : substr($bytes, 0, $truncate));
        };

        foreach (array_slice(array_keys($fleet), 0, 6) as $app) {
            $stage($app)->assertOk()->assertJsonPath('status', 'staged');
        }
        $tail = array_key_last($fleet);
        $stage($tail, 25)->assertUnprocessable();
        $this->postJson("$prefix/activate", $manifest)->assertUnprocessable();
        $this->assertNull($this->releases->snapshot());

        foreach (array_keys($fleet) as $app) {
            $stage($app)->assertOk()->assertJsonPath('status', $app === $tail ? 'staged' : 'already_staged');
        }
        $batch = $this->postJson("$prefix/activate", $manifest)
            ->assertOk()->assertJsonPath('status', 'published')->json('batch');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $batch);
        $this->postJson("$prefix/activate", $manifest)
            ->assertOk()->assertJsonPath('status', 'already_current')->assertJsonPath('batch', $batch);
        foreach (TaxNestDownloads::ANDROID as $app => [, $file]) {
            $download = $this->get('/downloads/'.$file.'?batch='.$batch)->assertOk()
                ->assertHeader('X-Android-Batch', $batch)->assertHeader('X-APK-SHA256', $fleet[$app]['sha256']);
            $this->assertSame($fleet[$app]['sha256'], hash_file('sha256', $download->baseResponse->getFile()->getPathname()));
        }
    }

    public function test_immutable_republished_version_is_not_replaced_even_with_a_complete_staged_fleet(): void
    {
        $first = $this->fleet('1.1.0', 11);
        foreach ($first as $app => $entry) $this->upload($app, $entry);
        $old = $this->releases->activate(str_repeat('a', 40), 1001, $first);
        $changed = $this->fleet('1.1.0', 11, 'different');
        foreach ($changed as $app => $entry) $this->upload($app, $entry);
        try {
            $this->releases->activate(str_repeat('c', 40), 1003, $changed);
            $this->fail('A version cannot be reused with different bytes.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('immutable', $error->errors()['release'][0]);
        }
        $this->assertSame($old['batch'], $this->releases->snapshot()['batch']);
        $this->get('/downloads/taxnest-waiter.apk')->assertOk()->assertHeader('X-APK-SHA256', $first['waiter']['sha256']);
    }

    public function test_legacy_download_is_preserved_and_unapproved_publisher_cannot_write(): void
    {
        $path = public_path('downloads/taxnest-pos.apk');
        FakeApkBuilder::write($path, '1.0.0', 10, 'pk.taxnest.pos');
        \App\Models\SystemSetting::set('pos_app_latest_version', '1.0.0');
        $this->getJson('/api/app-version?app=pos')->assertOk()->assertJsonPath('latest', '1.0.0');
        $public = $this->get('/downloads/taxnest-pos.apk')->assertOk()->assertHeader('X-APK-Version', '1.0.0');
        $this->assertSame(hash_file('sha256', $path), hash_file('sha256', $public->baseResponse->getFile()->getPathname()));
        $this->postJson('/api/download-publication/v2/android/activate', [])->assertNotFound();
        config(['android_website.publication_enabled' => true]);
        $this->postJson('/api/download-publication/v2/android/activate', [])->assertUnauthorized();
        $this->mock(GitHubActionsOidcVerifier::class, fn ($mock) => $mock->shouldReceive('verify')->once()
            ->withArgs(fn ($request, $workflow) => $workflow === 'publish-android-website.yml')
            ->andReturn(['sub' => 'repo:jawadrao5555-alt/taxnest:ref:refs/heads/main']));
        $this->postJson('/api/download-publication/v2/android/activate', [])->assertForbidden();
        $this->assertNull($this->releases->snapshot());
    }

    public function test_download_headings_keep_icons_and_phone_names_scoped_to_the_offered_build(): void
    {
        $this->withoutVite();
        Http::fake(['*' => Http::response([], 404)]);
        cache()->forget('taxnest_agent_latest_release:generation');
        cache()->put('taxnest_agent_latest_release', [
            'available' => true, 'tag' => 'v1.13.74', 'version' => '1.13.74',
            'exe' => ['size' => 2097152], 'zip' => ['size' => 1048576],
        ], 60);
        $versions = ['pos' => '1.2.0', 'di' => '1.0.3', 'caller' => '1.7.1', 'caller_plus' => '1.7.1'];
        foreach (TaxNestDownloads::ANDROID as $app => [$key, $name, $package]) {
            $version = $versions[$app] ?? '1.0.1';
            FakeApkBuilder::write(public_path('downloads/'.$name), $version, 10, $package);
            SystemSetting::set($key, $version);
        }
        $page = $this->get('https://taxnest.pk/download')->assertOk()
            ->assertSee('Choose one version per phone.')
            ->assertSee('Caller handles SIM calls only.')
            ->assertSee('WhatsApp call detection requires Android notification access.')
            ->assertSee('ٹیکس نیسٹ ویٹر');
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($doc);
        $modern = "//h3[@data-download-app='windows']/../..";
        $this->assertSame('Windows 10 / 11 · 64-bit (x64) · v1.13.74', $xpath->evaluate("normalize-space($modern/p[1])"));
        foreach (['exe' => 'Download 64-bit EXE (2.0 MB)', 'zip' => '64-bit ZIP (1.0 MB)'] as $type => $label) {
            $href = route('public.agent.download', ['type' => $type]);
            $this->assertSame($label, $xpath->evaluate("normalize-space($modern//a[@href='$href'])"));
        }
        foreach (['windows', ...array_keys(TaxNestDownloads::ANDROID)] as $app) {
            $heading = "//*[self::h3 or self::h4][@data-download-app='$app']";
            $this->assertSame(1, $xpath->query($heading)->length, $app);
            $this->assertSame(1, $xpath->query($heading."/svg[@aria-hidden='true' and @focusable='false']/path[1]")->length, $app);
        }
        foreach (['pos' => 'TaxNest POS', 'di' => 'TaxNest DI', 'caller' => 'TaxNest Caller ID', 'caller_plus' => 'TaxNest Caller ID'] as $app => $label) {
            $this->assertSame($label, $xpath->evaluate("normalize-space(//*[@data-download-app='$app']/../span[@data-phone-name]/strong)"));
        }
    }

    public function test_cards_match_updater_before_and_after_atomic_activation(): void
    {
        require_once base_path('scripts/verify-android-cards.php');
        $this->withoutVite();
        Http::fake(['*' => Http::response([], 404)]);
        cache()->put('taxnest_agent_latest_release', ['available' => false], 60);
        $legacy = [];
        $next = [];
        foreach (TaxNestDownloads::ANDROID as $app => [$key, $name, $package]) {
            SystemSetting::set($key, '9.9.9');
            $legacy[] = ['name' => $name, 'version' => '1.0.1'];
            $next[] = ['name' => $name, 'version' => '1.1.0'];
        }
        $empty = $this->get('https://taxnest.pk/download')->assertOk();
        foreach ($legacy as $card) {
            $empty->assertDontSee('/downloads/'.$card['name'], false);
        }
        foreach (TaxNestDownloads::ANDROID as [$key, $name, $package]) {
            FakeApkBuilder::write(public_path('downloads/'.$name), '1.0.1', 10, $package);
        }
        SystemSetting::set('caller_app_plus_latest_version', '');
        $this->get('https://taxnest.pk/download')->assertOk()
            ->assertSee('downloads/taxnest-caller.apk', false)
            ->assertDontSee('downloads/taxnest-caller-plus.apk', false);
        SystemSetting::set('caller_app_plus_latest_version', '9.9.9');
        $page = $this->get('https://taxnest.pk/download')->assertOk()->assertDontSee('v9.9.9');
        verifyAndroidCards($page->getContent(), ['artifacts' => $legacy]);
        $this->getJson('https://taxnest.pk/api/app-version?app=caller_plus')->assertOk()
            ->assertJsonPath('latest', '1.0.1');

        $fleet = $this->fleet('1.1.0', 11);
        foreach ($fleet as $app => $entry) $this->upload($app, $entry);
        $batch = $this->releases->activate(str_repeat('b', 40), 1002, $fleet)['batch'];
        $published = $this->get('https://taxnest.pk/download')->assertOk()->assertDontSee('v1.0.1')
            ->assertDontSee('On your phone:');
        verifyAndroidCards($published->getContent(), ['artifacts' => $next, 'batch' => $batch]);
        $this->getJson('https://taxnest.pk/api/app-version?app=caller_plus')->assertOk()
            ->assertJsonPath('apk_url', 'https://taxnest.pk/downloads/taxnest-caller-plus.apk?batch='.$batch);
    }
}
