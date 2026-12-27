<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\TutorialVideo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TutorialMetadataRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_rejected_editor_recovers_then_support_cannot_see_or_submit_controls(): void
    {
        $actor = AdminUser::create([
            'name' => 'Example', 'email' => 'editor@example.test',
            'role' => 'admin', 'password' => 'SyntheticOnly!829',
        ]);
        $this->actingAs($actor, 'admin');
        foreach (['first', 'second'] as $key) {
            $videos[$key] = TutorialVideo::create([
                'slug' => 'fixture-'.$key, 'title' => 'Fixture '.$key,
                'product' => 'nestpos', 'category' => 'General', 'sort' => 1,
                'video_url' => '/videos/fixture-'.$key.'.mp4',
                'controls_applied' => true, 'is_published' => false, 'show_public' => false,
                'transcript' => 'Stored '.$key, 'superseded' => true, 'release_version' => 'Old',
            ]);
        }
        $video = $videos['second'];
        $index = route('admin.tutorial-videos');
        $post = route('admin.tutorial-videos.metadata', $video->id);
        $draft = [
            '_tutorial_metadata_id' => (string) $videos['first']->id,
            'caption_path' => '', 'caption_language' => 'ur',
            'transcript' => 'Draft <example>', 'release_version' => '',
            'reviewed_on' => now()->addDay()->toDateString(), 'superseded' => '0',
        ];
        $this->from($index)->post($post, $draft)
            ->assertRedirect($index)->assertSessionHasErrors('reviewed_on');
        $page = $this->get($index)->assertOk()->assertSee('Stored first')
            ->assertDontSee('Stored second')->assertDontSee('Draft <example>', false);
        $html = $page->getContent();
        $this->assertSame(1, substr_count($html, 'Draft &lt;example&gt;'));
        $this->assertSame(1, preg_match_all('~<details open>(.*?)</details>~s', $html, $matches));
        $editor = $matches[1][0];
        $this->assertStringContainsString($post, $editor);
        $this->assertStringContainsString('Draft &lt;example&gt;', $editor);
        $this->assertStringContainsString('name="release_version" value=""', $editor);
        $this->assertStringContainsString('value="ur" selected', $editor);
        $this->assertStringContainsString($draft['reviewed_on'], $editor);
        $this->assertDoesNotMatchRegularExpression('~type="checkbox"[^>]*checked~', $editor);
        $this->assertSame('Stored second', $video->fresh()->transcript);
        $this->assertTrue($video->fresh()->superseded);

        $draft['reviewed_on'] = '';
        $draft['caption_path'] = '/videos/fixture-missing-a19.vtt';
        $this->from($index)->post($post, $draft)->assertSessionHasErrors('caption_path');
        AdminUser::whereKey($actor->id)->update(['role' => 'support']);
        $readOnly = $this->get($index)->assertOk()->assertSee('Tutorial release controls are read-only')
            ->assertDontSee('Draft &lt;example&gt;', false);
        foreach (['metadata', 'gate', 'role', 'toggle-public', 'toggle-published'] as $suffix) {
            $readOnly->assertDontSee('/tutorial-videos/'.$video->id.'/'.$suffix, false);
        }
        $this->post($post, $draft)->assertForbidden();
        $this->assertSame('Stored second', $video->fresh()->transcript);
    }
}
