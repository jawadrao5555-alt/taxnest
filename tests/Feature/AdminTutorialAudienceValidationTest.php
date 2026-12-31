<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\TutorialVideo;
use App\Support\PosVocabulary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminTutorialAudienceValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        self::assertSame('testing', config('app.env'));
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
        self::assertEmpty(config('database.connections.sqlite.url'));
        self::assertSame('', DB::selectOne('PRAGMA database_list')->file);
    }

    public function test_both_tutorial_editors_accept_accommodation_only_for_release_admins(): void
    {
        self::assertArrayHasKey('accommodation', PosVocabulary::audienceOptions());
        foreach (['role' => ['min_role' => 'cashier'], 'gate' => ['required_feature' => 'restaurant']] as $action => $fields) {
            $v = TutorialVideo::create([
                'title' => 'Synthetic '.$action, 'slug' => 'fixture-family-'.$action, 'product' => 'nestpos',
                'category' => 'restaurant', 'video_url' => '/videos/fictional.mp4', 'controls_applied' => true,
                'is_published' => false, 'show_public' => false, 'min_role' => 'admin',
                'required_feature' => 'barcode', 'audience_family' => 'pharmacy',
            ]);
            $url = '/admin/tutorial-videos/'.$v->id.'/'.$action;
            $payload = $fields + ['audience_family' => 'accommodation'];
            $actor = AdminUser::create(['name' => 'Fixture', 'email' => $action.'@example.invalid',
                'role' => 'admin', 'password' => 'unused']);
            $this->actingAs($actor, 'admin')->postJson($url, $fields + ['audience_family' => 'hotel'])
                ->assertUnprocessable()->assertJsonValidationErrors('audience_family');
            self::assertSame('pharmacy', $v->fresh()->audience_family);
            $this->post($url, $payload)->assertRedirect('/admin/tutorial-videos')->assertSessionHasNoErrors();
            $v->refresh();
            self::assertSame('accommodation', $v->getRawOriginal('audience_family'));
            self::assertSame($fields['min_role'] ?? 'admin', $v->min_role);
            self::assertSame($fields['required_feature'] ?? 'barcode', $v->required_feature);
            self::assertFalse($v->is_published);
            self::assertFalse($v->show_public);
            $this->post($url, $fields)->assertRedirect()->assertSessionHasNoErrors();
            self::assertSame('accommodation', $v->fresh()->audience_family);
            DB::table('admin_users')->where('id', $actor->id)->update(['role' => 'support']);
            $this->actingAs($actor, 'admin')->post($url, $fields + ['audience_family' => 'all'])->assertForbidden();
            self::assertSame('accommodation', $v->fresh()->audience_family);
        }
    }
}
