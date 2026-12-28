<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminTutorialVideoLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_local_video_retains_slug_without_link(): void
    {
        $path = '/admin/tutorial-videos';
        $this->get($path)->assertRedirect('/admin/login');
        $urls = [
            'fixture-missing' => '/videos/fixture-absent-882.mp4',
            'fixture-empty' => '',
            'fixture-local' => '/videos/fbrpos-promo.mp4',
            'fixture-external' => 'https://example.invalid/demo.mp4?a=1&b=2',
        ];
        $this->assertFileExists(public_path('videos/fbrpos-promo.mp4'));
        $this->assertFileDoesNotExist(public_path('videos/fixture-absent-882.mp4'));
        $ids = [];
        foreach ($urls as $slug => $url) {
            $ids[$slug] = DB::table('tutorial_videos')->insertGetId([
                'slug' => $slug, 'title' => 'Synthetic <'.$slug.'>', 'video_url' => $url,
                'controls_applied' => true, 'product' => 'pos', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $snapshot = fn () => DB::table('tutorial_videos')->whereIn('id', array_values($ids))->orderBy('id')->get()->toJson();
        $before = $snapshot();
        foreach (['viewer', 'admin'] as $role) {
            $actor = AdminUser::create(['name' => 'Fixture', 'role' => $role,
                'email' => $role.'@example.invalid', 'password' => bcrypt('fictional-only')]);
            $page = $this->actingAs($actor, 'admin')->get($path)->assertOk();
            foreach ($urls as $slug => $url) {
                $page->assertSee('Synthetic <'.$slug.'>')->assertDontSee('Synthetic <'.$slug.'>', false);
                if (in_array($slug, ['fixture-missing', 'fixture-empty'], true)) {
                    $page->assertSee('<span>'.$slug.' · Video unavailable</span>', false);
                    $this->assertDoesNotMatchRegularExpression('~<a\b[^>]*>\s*'.$slug.'\s*</a>~i', $page->getContent());
                } else {
                    $page->assertSee('href="'.e($url).'" target="_blank" class="hover:underline">'.$slug.'</a>', false);
                }
                $gate = 'action="/admin/tutorial-videos/'.$ids[$slug].'/gate"';
                if ($role === 'admin') {
                    $page->assertSee($gate, false);
                } else {
                    $page->assertDontSee($gate, false);
                }
            }
            $this->assertSame($before, $snapshot());
        }
    }
}
