<?php

namespace Tests\Feature;

use App\Models\AppUpdate;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $this->getJson('/whats-new/history?bell=live', [
            'X-Notice-Context' => "di:{$user->id}:{$company}:1",
        ])->assertOk()->assertJsonPath('unread', [$di->id])->assertJsonPath('popup', $di->id);
        $this->assertSame(0, DB::table('app_update_seens')->count());
        $history = $this->get('/whats-new/history');
        $history->assertOk()->assertSee('data-tn-auto-popup="'.$di->id.'"', false)->assertDontSee('New POS fixture');
        $this->postJson('/whats-new/seen', ['update_id' => $pos->id])->assertNotFound();
        $this->postJson('/whats-new/seen', ['update_id' => $di->id])->assertOk();
        $this->assertDatabaseHas('app_update_seens', ['user_id' => $user->id, 'app_update_id' => $di->id]);
        $this->assertSame(1, DB::table('app_update_seens')->count());
        $this->get('/whats-new/history')->assertOk()->assertSee($di->title)->assertDontSee('data-tn-auto-popup=', false);
    }

    public function test_di_popup_waits_until_the_owner_can_acknowledge_it(): void
    {
        $this->withoutVite();
        Http::fake([
            'https://api.github.com/repos/jawadrao5555-alt/taxnest/releases/tags/pra-legacy-channel' => Http::response([], 404),
        ]);
        $this->travelOutsideAnnouncementWindow();
        $company = Company::create(['name' => 'DI onboarding fixture', 'ntn' => 'TEST-DI-SETUP',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => false, 'is_internal_account' => false]);
        $owner = User::factory()->create(['is_active' => true, 'role' => 'company_admin', 'company_id' => $company->id]);
        $notice = AppUpdate::create(['title' => 'DI onboarding fixture notice', 'points' => ['Synthetic DI note.'],
            'is_published' => true, 'audience' => 'di', 'audience_family' => 'all']);
        $seen = ['user_id' => $owner->id, 'app_update_id' => $notice->id];
        $marker = 'data-tn-auto-popup="'.$notice->id.'"';
        $this->actingAs($owner, 'web');

        $this->get('/profile')->assertOk()->assertSee($notice->title)
            ->assertSee('data-tn-seen-endpoint=""', false)->assertDontSee($marker, false);
        $this->postJson('/whats-new/seen', ['update_id' => $notice->id])->assertRedirect('/onboarding');
        $this->assertDatabaseMissing('app_update_seens', $seen);

        $company->update(['onboarding_completed' => true]);
        $admin = \App\Models\AdminUser::create(['name' => 'Fictional SaaS owner', 'email' => 'notice-admin@example.test',
            'password' => 'test-only-notice-password', 'role' => 'super_admin']);
        $this->actingAs($admin, 'admin')->actingAs($owner, 'web')
            ->withSession(['impersonation' => ['guard' => 'web', 'admin_id' => $admin->id,
                'company_id' => $company->id, 'readonly' => true]]);
        $this->get('/profile')->assertOk()->assertSee($notice->title)
            ->assertSee('data-tn-seen-endpoint=""', false)->assertDontSee($marker, false);
        $this->postJson('/whats-new/seen', ['update_id' => $notice->id])->assertForbidden();
        $this->assertDatabaseMissing('app_update_seens', $seen);

        $this->withSession(['impersonation' => null]);
        $this->get('/profile')->assertOk()->assertSee($marker, false);
        $this->assertDatabaseMissing('app_update_seens', $seen);
        $this->postJson('/whats-new/seen', ['update_id' => $notice->id])->assertOk();
        $this->assertDatabaseHas('app_update_seens', $seen);
        $this->assertSame(1, DB::table('app_update_seens')->count());
        $this->get('/profile')->assertOk()->assertSee($notice->title)->assertDontSee($marker, false);
    }
}
