<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Survey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminSurveySchedulePrecisionTest extends TestCase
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

    public function test_unpublished_survey_title_edit_preserves_seconds_and_role_guard(): void
    {
        $actor = AdminUser::create(['name' => 'Fixture', 'email' => 'fixture@example.invalid',
            'role' => 'admin', 'password' => 'unused']);
        $input = [
            'title' => 'Synthetic precision fixture', 'audience' => 'pos_all',
            'questions_json' => json_encode([['key' => 'q1', 'type' => 'text', 'text' => 'Example?']]),
            'starts_at' => '2030-04-17T11:05:01', 'expires_at' => '2030-04-17T11:05:59',
        ];
        $this->actingAs($actor, 'admin')->post(route('admin.surveys.store'), $input)
            ->assertRedirect(route('admin.surveys'))->assertSessionHasNoErrors();
        $row = Survey::where('title', $input['title'])->sole();
        $original = [$row->starts_at->timestamp, $row->expires_at->timestamp];
        self::assertSame(58, $original[1] - $original[0]);
        $html = $this->get(route('admin.surveys'))->assertOk()->getContent();
        $form = explode('</form>', explode('id="editSurveyForm"', $html, 2)[1], 2)[0];
        self::assertSame(2, substr_count($form, 'type="datetime-local" step="1"'));
        self::assertSame(1, preg_match('/openEditModal\(\s*'.$row->id.',[^)]*?(\{"starts_at":.*?\})\s*\)/s', $html, $match));
        $pub = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        foreach (['starts_at', 'expires_at'] as $field) {
            self::assertSame($input[$field], $pub[$field]);
            $input[$field] = $pub[$field];
        }
        $input['title'] = 'Renamed fixture';
        $url = route('admin.surveys.update', $row->id);
        $this->post($url, $input)->assertRedirect(route('admin.surveys'))->assertSessionHasNoErrors();
        $row->refresh();
        self::assertSame($original, [$row->starts_at->timestamp, $row->expires_at->timestamp]);
        self::assertSame($input['title'], $row->title);
        self::assertFalse($row->is_published);
        DB::table('admin_users')->where('id', $actor->id)->update(['role' => 'support']);
        $this->actingAs($actor, 'admin')->post($url, ['title' => 'Denied'] + $input)->assertForbidden();
        self::assertSame('Renamed fixture', $row->fresh()->title);
    }
}
