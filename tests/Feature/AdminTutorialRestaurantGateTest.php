<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\TutorialVideo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminTutorialRestaurantGateTest extends TestCase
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

    public function test_existing_restaurant_alias_remains_gated_when_editing_family(): void
    {
        $v = TutorialVideo::create([
            'slug' => 'fictional-alias', 'title' => 'Fictional alias', 'product' => 'nestpos',
            'category' => 'restaurant', 'video_url' => '/videos/fictional-alias.mp4',
            'is_published' => false, 'show_public' => false, 'controls_applied' => true,
            'required_feature' => 'restaurant_enabled', 'min_role' => 'admin',
        ]);
        $path = '/admin/tutorial-videos/'.$v->id.'/gate';
        foreach (['support', 'admin'] as $role) {
            $actor = AdminUser::create(['name' => 'Fixture', 'email' => $role.'@example.invalid',
                'password' => 'unused', 'role' => $role]);
            $page = $this->actingAs($actor, 'admin')->get('/admin/tutorial-videos')->assertOk();
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xp = new \DOMXPath($doc);
            $row = '//tr[.//p[normalize-space(.)="Fictional alias"]]';
            self::assertSame(1, $xp->query($row)->length);
            $form = $row.'//form[@action="'.$path.'"]';
            if ($role === 'support') {
                self::assertSame(0, $xp->query($form)->length);
                self::assertStringContainsString('Restaurant module', $xp->evaluate('string('.$row.')'));
                $this->post($path, ['required_feature' => ''])->assertForbidden();
                self::assertSame('restaurant_enabled', $v->fresh()->required_feature);
                continue;
            }
            $options = $xp->query($form.'//select[@name="required_feature"]/option[@selected]');
            self::assertSame(1, $options->length);
            $value = $options->item(0)->getAttribute('value');
            self::assertSame('restaurant', $value);
            $this->post($path, ['required_feature' => $value, 'audience_family' => 'food_service'])->assertRedirect();
            $v->refresh();
            self::assertSame('restaurant', $v->required_feature);
            self::assertSame('food_service', $v->audience_family);
            self::assertSame('admin', $v->min_role);
            self::assertFalse($v->is_published);
            self::assertFalse($v->show_public);
        }
    }
}
