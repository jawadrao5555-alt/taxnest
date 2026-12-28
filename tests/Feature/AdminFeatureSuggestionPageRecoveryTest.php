<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminFeatureSuggestionPageRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function suggestions(int $pending): void
    {
        $reader = AdminUser::create(['name' => 'Fixture reader', 'email' => 'reader@example.invalid',
            'role' => 'viewer', 'password' => bcrypt('fictional-only')]);
        $this->actingAs($reader, 'admin');
        for ($i = 0; $i <= $pending; $i++) {
            DB::table('feature_suggestions')->insert([
                'company_id' => 901, 'user_id' => 902, 'product' => 'pos',
                'title' => $i ? "Synthetic pending <$i>" : 'Synthetic planned',
                'status' => $i ? 'pending' : 'planned',
                'created_at' => now()->subMinutes($i), 'updated_at' => now(),
            ]);
        }
    }

    public function test_stale_pending_page_recovers_same_status_without_foreign_query(): void
    {
        $first = route('admin.feature-suggestions', ['status' => 'pending']);
        $this->get($first)->assertRedirect('/admin/login');
        $this->suggestions(25);
        $page = $this->get($first.'&page=2&return=unrelated')->assertOk()
            ->assertSeeText('No suggestions on this page.')->assertDontSeeText('No suggestions yet.')
            ->assertSee('href="'.e($first).'">View first page</a>', false);
        $this->assertSame(25, $page->viewData('suggestions')->total());
        $back = $this->get($first)->assertOk()->assertSeeText('read-only for this account.')
            ->assertDontSee('name="admin_note"', false)->assertDontSeeText('View first page');
        $this->assertCount(25, $back->viewData('suggestions')->items());
        $table = explode('</tbody>', explode('<tbody', $back->getContent())[1])[0];
        $this->assertStringNotContainsString('Synthetic planned', $table);
        for ($i = 1; $i <= 25; $i++) {
            $this->assertStringContainsString(e("Synthetic pending <$i>"), $table);
        }
    }

    public function test_true_empty_valid_second_page_and_malformed_filter(): void
    {
        $this->suggestions(26);
        $url = route('admin.feature-suggestions');
        $this->get($url.'?status=completed&page=2')->assertOk()
            ->assertSeeText('No suggestions yet.')->assertDontSeeText('View first page');
        $valid = $this->get($url.'?status=pending&page=2')->assertOk()
            ->assertSee('Synthetic pending <26>')->assertDontSeeText('View first page');
        $this->assertCount(1, $valid->viewData('suggestions')->items());
        $this->get($url.'?status%5B%5D=pending&page=3')->assertOk()
            ->assertSee('href="'.e($url).'">View first page</a>', false);
        $this->assertSame(27, $this->get($url)->assertOk()->viewData('suggestions')->total());
    }
}
