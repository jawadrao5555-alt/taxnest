<?php

namespace Tests\Feature;

use App\Models\TutorialVideo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TutorialAccessibilityMetadataTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_offline_guidance_links_only_a_visible_available_lan_tutorial(): void
    {
        $video = TutorialVideo::where('slug', 'lan-mode')->sole();
        $video->update(['controls_applied'=>true, 'is_published'=>true, 'show_public'=>true, 'superseded'=>false]);
        $page = $this->get('/tutorials')->assertOk();
        $page->assertSee('bijli chahiye')->assertSee('sync queue aur PRA status')
            ->assertDontSee('bijli ya internet band')->assertDontSee('Is ki video jald')
            ->assertSee('href="#lan-mode-tutorial"', false)->assertSee('id="lan-mode-tutorial"', false);
        foreach (['en'=>['enrolled', 'powered on', 'cash', 'PRA status'],
            'rur'=>['register', 'bijli', 'cash', 'PRA status'], 'ur'=>['رجسٹرڈ', 'بجلی', 'نقد', 'PRA کی حالت']] as $locale=>$terms) {
            $copy = trans('pos.tutorials_pub_offline', [], $locale, false);
            foreach ($terms as $term) $this->assertStringContainsString($term, $copy);
            $this->assertNotSame('pos.tutorials_pub_lan_link', trans('pos.tutorials_pub_lan_link', [], $locale, false));
        }
        $this->get('/tutorials?q=nonmatching-synthetic-458')->assertOk()->assertDontSee('#lan-mode-tutorial');
        foreach ([['show_public'=>false], ['superseded'=>true], ['is_published'=>false],
            ['video_url'=>'/videos/tutorials/unavailable-458.mp4']] as $change) {
            $video->update($change + ['show_public'=>true, 'superseded'=>false, 'is_published'=>true]);
            $this->get('/tutorials')->assertOk()->assertSee('bijli chahiye')
                ->assertDontSee('#lan-mode-tutorial')->assertDontSee('id="lan-mode-tutorial"', false);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(public_path('videos/synthetic-accessibility-test.mp4'), 'synthetic fixture, not a real video');
    }

    protected function tearDown(): void
    {
        @unlink(public_path('videos/synthetic-accessibility-test.mp4'));
        @unlink(public_path('videos/synthetic-accessibility-test.vtt'));
        parent::tearDown();
    }

    public function test_public_search_never_reveals_private_or_superseded_tutorials(): void
    {
        foreach (['public', 'private', 'superseded'] as $kind) {
            TutorialVideo::create(['slug' => 'synthetic-'.$kind, 'title' => 'SYN FIND '.$kind, 'product' => 'nestpos', 'category' => 'billing', 'video_url' => '/videos/synthetic-accessibility-test.mp4', 'is_published' => true, 'show_public' => $kind !== 'private', 'superseded' => $kind === 'superseded', 'controls_applied' => true]);
        }
        $this->get('/tutorials?q=SYN%20FIND')->assertOk()->assertSee('SYN FIND public')->assertDontSee('SYN FIND private')->assertDontSee('SYN FIND superseded')->assertSee('aria-label="SYN FIND public"', false)->assertSee('tutorial-search')->assertSee('Captions abhi faraham nahin kiye gaye.');
        $this->get('/tutorials?q=unmatched-synthetic-zz')->assertOk()->assertDontSee('SYN FIND public');
    }

    public function test_release_admin_metadata_keeps_publication_and_audience_unchanged(): void
    {
        $admin = \App\Models\AdminUser::create(['name' => 'Synthetic release owner', 'email' => 'synthetic-release@example.test', 'password' => 'unused', 'role' => 'super_admin']);
        $v = TutorialVideo::create(['slug' => 'synthetic-admin-metadata', 'title' => 'Synthetic private tutorial', 'product' => 'nestpos', 'category' => 'billing', 'video_url' => '/videos/synthetic-accessibility-test.mp4', 'is_published' => false, 'show_public' => false, 'min_role' => 'admin', 'controls_applied' => true]);
        $this->actingAs($admin, 'admin')->post('/admin/tutorial-videos/'.$v->id.'/metadata', ['transcript' => 'Synthetic transcript', 'release_version' => 'test-only', 'superseded' => true])->assertRedirect();
        $v->refresh();
        $this->assertSame('Synthetic transcript', $v->transcript);
        $this->assertFalse($v->is_published);
        $this->assertFalse($v->show_public);
        $this->assertSame('admin', $v->min_role);
        $this->actingAs($admin, 'admin')->postJson('/admin/tutorial-videos/'.$v->id.'/metadata', ['caption_path' => 'https://external.example/video.vtt', 'superseded' => false])->assertUnprocessable();

        $captionPath = '/videos/synthetic-accessibility-test.vtt';
        file_put_contents(public_path(ltrim($captionPath, '/')), 'not a WebVTT track');
        $this->actingAs($admin, 'admin')->postJson('/admin/tutorial-videos/'.$v->id.'/metadata', [
            'caption_path' => $captionPath, 'caption_language' => 'ur', 'superseded' => false,
        ])->assertUnprocessable();
        $this->assertNull($v->fresh()->caption_path);
    }

    public function test_metadata_view_escapes_transcript_and_preserves_missing_caption_truth(): void
    {
        $v = new TutorialVideo(['title' => 'Synthetic', 'transcript' => '<script>never run</script>', 'release_version' => 'test-build', 'reviewed_on' => '2026-01-01']);
        $html = view('tutorials._metadata', compact('v'))->render();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('test-build', $html);
        $this->assertStringContainsString('Captions pending',$html);
    }

    public function test_captions_scan_past_long_notes_without_treating_comments_as_cues(): void
    {
        $path = '/videos/synthetic-accessibility-test.vtt';
        $file = public_path(ltrim($path, '/'));
        $video = new TutorialVideo(['caption_path' => $path, 'caption_language' => 'ur']);
        $timing = '00:00.000 --> 00:02.000';
        $prefix = "WEBVTT\n\nNOTE ".str_repeat('x', 8400)."\n\n";
        foreach ([
            [$prefix.$timing."\nExample", true],
            [$prefix.$timing."\n\n", false],
            ["WEBVTT\n\nNOTE comment\n".$timing."\nExample\n", false],
            ["WEBVTT\r\ridentifier\r".$timing."\rExample", true],
            ["WEBVTT\n\n".$timing."\n".str_repeat(' ', 70000).'Example', true],
            ["WEBVTT\n\n".$timing."\n".str_repeat(' ', 70000), false],
            ["WEBVTT\n\nREGION\n".$timing."\nExample", false],
            ["WEBVTT\n\nSTYLE\n".$timing."\nExample", false],
            ["WEBVTT\n\nSTYLE example identifier\n".$timing."\nExample", true],
            ["WEBVTT\n\n00:00.000".str_repeat(' ', 70000)."--> 00:02.000 position:50%\nExample", true],
            ["WEBVTT\n\n".$timing."\n".str_repeat('x', 70000)." --> invalid", false],
            // The first CRLF straddles a read boundary.
            ['WEBVTT '.str_repeat('x', 8184)."\r\n\r\n".$timing."\r\nExample", true],
        ] as [$contents, $expected]) {
            file_put_contents($file, $contents);
            $this->assertSame($expected, $video->hasAvailableCaptions());
        }
    }

    public function test_public_tutorial_reports_captions_pending_if_a_saved_track_file_disappears(): void
    {
        $captionPath = '/videos/synthetic-accessibility-test.vtt';
        $file = public_path(ltrim($captionPath, '/'));
        file_put_contents($file, "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nSynthetic caption\n");
        TutorialVideo::create([
            'slug' => 'synthetic-caption-availability',
            'title' => 'Synthetic Caption Availability',
            'product' => 'nestpos',
            'category' => 'billing',
            'video_url' => '/videos/synthetic-accessibility-test.mp4',
            'caption_path' => $captionPath,
            'caption_language' => 'ur',
            'transcript' => 'Synthetic transcript stays available.',
            'is_published' => true,
            'show_public' => true,
            'controls_applied' => true,
        ]);

        $url = '/tutorials?q=Synthetic%20Caption%20Availability';
        $pending = 'Captions abhi faraham nahin kiye gaye.';
        $this->get($url)->assertOk()
            ->assertSee('<track kind="captions" src="'.$captionPath.'" srclang="ur"', false)
            ->assertDontSee($pending);

        file_put_contents($file, "WEBVTT\n\n");
        $this->get($url)->assertOk()->assertSee($pending)->assertDontSee($captionPath);
        file_put_contents($file, "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\n\n");
        $this->get($url)->assertOk()->assertSee($pending)->assertDontSee($captionPath);
        file_put_contents($file, '');
        $this->get($url)->assertOk()->assertSee($pending)->assertDontSee($captionPath);
        file_put_contents($file, 'not a WebVTT track');
        $this->get($url)->assertOk()->assertSee($pending)->assertDontSee($captionPath);

        foreach ([
            '00:00:59.000 --> 00:00:99.000',
            '00:59:59.000 --> 00:60:00.000',
            '00:00:02.000 --> 00:00:01.000',
            '00:00:01.000 --> 00:00:01.000',
            '100000000000000000000:00:00.000 --> 99999999999999999999:59:59.999',
        ] as $timing) {
            file_put_contents($file, "WEBVTT\n\n{$timing}\nSynthetic caption\n");
            $this->get($url)->assertOk()->assertSee($pending)->assertDontSee($captionPath);
        }

        file_put_contents($file, "WEBVTT\n\n99999999999999999999:59:59.999 --> 100000000000000000000:00:00.000\nSynthetic caption\n");
        $this->get($url)->assertOk()
            ->assertSee('<track kind="captions" src="'.$captionPath.'" srclang="ur"', false)
            ->assertDontSee($pending);

        file_put_contents($file, "WEBVTT\n\n00:02.000 --> 00:01.000\nReversed cue\n\n00:59.999 --> 000:01:00.000 position:50%\nValid cue\n");
        $this->get($url)->assertOk()
            ->assertSee('<track kind="captions" src="'.$captionPath.'" srclang="ur"', false)
            ->assertDontSee($pending);

        unlink($file);
        $this->get($url)->assertOk()
            ->assertSee('Synthetic Caption Availability')
            ->assertSee('Synthetic transcript stays available.')
            ->assertSee($pending)
            ->assertDontSee($captionPath);
    }
}
