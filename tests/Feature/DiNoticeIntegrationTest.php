<?php

namespace Tests\Feature;

use App\Models\AppUpdate;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ControlsSharedServiceNotice;
use Tests\TestCase;

class DiNoticeIntegrationTest extends TestCase
{
    use ControlsSharedServiceNotice, RefreshDatabase;

    protected function tearDown(): void
    {
        $this->releaseAnnouncementWindow();
        parent::tearDown();
    }

    public function test_di_company_uses_its_web_identity_to_acknowledge_only_its_own_live_notice(): void
    {
        $this->withoutVite();
        $this->travelInsideAnnouncementWindow();
        $company = Company::create(['name' => 'DI fixture', 'ntn' => 'TEST-DI',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved', 'onboarding_completed' => true])->id;
        $user = User::factory()->create(['name' => 'DI fixture admin', 'is_active' => true, 'role' => 'company_admin', 'company_id' => $company]);
        $di = AppUpdate::create(['title' => 'New DI fixture', 'points' => ['Synthetic DI note.'],
            'is_published' => true, 'audience' => 'di', 'audience_family' => 'all']);
        $pos = AppUpdate::create(['title' => 'New POS fixture', 'points' => ['Synthetic POS note.'],
            'is_published' => true, 'audience' => 'all', 'audience_family' => 'all']);
        $pra = Company::create(['name' => 'PRA fixture', 'ntn' => 'TEST-PRA', 'product_type' => 'pos']);
        $this->actingAs(User::factory()->create(['company_id' => $pra->id, 'role' => 'company_admin']), 'pos');
        $this->actingAs($user, 'web');

        $this->get('/whats-new/history')->assertOk()->assertSee('id="tn-domain-move-notice"', false)
            ->assertSee($di->title)->assertDontSee('data-tn-auto-popup=', false)->assertDontSee($pos->title);
        $this->assertDatabaseMissing('app_update_seens', ['user_id' => $user->id, 'app_update_id' => $di->id]);

        $this->travelOutsideAnnouncementWindow();
        $history = $this->get('/whats-new/history');
        $history->assertOk()->assertSee('data-tn-auto-popup="'.$di->id.'"', false)->assertDontSee('New POS fixture');
        $this->postJson('/whats-new/seen', ['update_id' => $pos->id])->assertNotFound();
        $this->postJson('/whats-new/seen', ['update_id' => $di->id])->assertOk();
        $this->assertDatabaseHas('app_update_seens', ['user_id' => $user->id, 'app_update_id' => $di->id]);
        $this->assertSame(1, DB::table('app_update_seens')->count());
        $this->get('/whats-new/history')->assertOk()->assertSee($di->title)->assertDontSee('data-tn-auto-popup=', false);
    }
}
