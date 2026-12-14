<?php

namespace Tests\Feature;

use App\Models\AppUpdate;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ControlsSharedServiceNotice;
use Tests\TestCase;

class FbrPosModalA11yContractTest extends TestCase
{
    use ControlsSharedServiceNotice, RefreshDatabase;

    public function test_shared_helper_preserves_stack_focus_dynamic_controls_and_restoration(): void
    {
        $helper = file_get_contents(resource_path('views/partials/modal-a11y-support.blade.php'));

        $this->assertStringContainsString('window.TnModalA11y = window.TnModalA11y ||', $helper);
        $this->assertStringContainsString('stack: []', $helper);
        $this->assertStringContainsString('data-tn-modal-owner', $helper);
        $this->assertStringContainsString('this.controls(root)', $helper);
        $this->assertStringContainsString('document.addEventListener(\'focusin\'', $helper);
        $this->assertStringContainsString('previous.isConnected', $helper);
        $this->assertStringContainsString('active.contains(previous)', $helper);
        $this->assertStringContainsString('root.getAttribute(\'data-tn-dismissible\')', $helper);
    }

    public function test_fbr_decision_supports_safe_escape_and_explicit_mandatory_state(): void
    {
        $view = file_get_contents(resource_path('views/fbr-pos/partials/integration-decision-card.blade.php'));

        $this->assertStringContainsString('$fdcDismissible = (bool) ($fbrDecisionDismissible ?? true);', $view);
        $this->assertStringContainsString('data-tn-dismissible="{{ $fdcDismissible ? \'true\' : \'false\' }}"', $view);
        $this->assertStringContainsString('TnModalA11y.escape($event, $refs.fdDialog, () => fdChoose(\'later\'))', $view);
        $this->assertStringContainsString('if (choice === \'later\')', $view);
        $this->assertMatchesRegularExpression(
            '/if \\(choice === \'later\'\\) \\{\\s*this\\.fdOpen = true;\\s*this\\.\\$nextTick\\(\\(\\) => window\\.TnModalA11y\\.open\\(dialog\\)\\);/s',
            $view
        );
        $this->assertStringContainsString('@unless($fdcDismissible)', $view);
        $this->assertStringContainsString('fbr_decision_required_hint', $view);
        $this->assertStringNotContainsString("Escape') fdChoose('connect", $view);
        $this->assertStringNotContainsString("Escape') fdChoose('without_fbr", $view);
    }

    public static function popupStyles(): array
    {
        return ['ordinary' => [false], 'featured' => [true]];
    }

    #[DataProvider('popupStyles')]
    public function test_server_renders_only_one_initial_fbr_announcement_overlay(bool $featured): void
    {
        $this->withoutVite();
        $this->travelOutsideAnnouncementWindow();
        try {
            $company = Company::create([
                'name' => 'Decision test shop', 'ntn' => 'TEST-FBR', 'product_type' => 'fbrpos',
                'company_status' => 'active', 'status' => 'approved', 'pos_setup_completed' => true,
                'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => false,
            ]);
            $admin = User::factory()->create([
                'company_id' => $company->id, 'role' => 'company_admin', 'pos_role' => 'pos_admin', 'is_active' => true,
            ]);
            $notice = AppUpdate::create([
                'title' => 'Targeted FBR notice', 'points' => ['Visible in bell while the decision is pending.'],
                'is_published' => true, 'is_featured' => $featured, 'audience' => 'fbr_pos',
            ]);
            $decision = 'data-fbr-decision-card="1"';
            $hero = 'data-wn-featured="1"';
            $detail = 'data-tn-auto-popup="'.$notice->id.'"';

            $this->actingAs($admin, 'fbrpos')->get('/fbr-pos/dashboard')->assertOk()
                ->assertSee($decision, false)->assertSee($notice->title)
                ->assertDontSee($hero, false)->assertDontSee('data-tn-auto-popup=', false);
            $this->assertDatabaseMissing('app_update_seens', ['user_id' => $admin->id, 'app_update_id' => $notice->id]);

            $this->postJson('/fbr-pos/integration/decision', ['choice' => 'later'])->assertOk();
            $this->get('/fbr-pos/dashboard')->assertOk()->assertDontSee($decision, false)
                ->assertSee($featured ? $hero : $detail, false)->assertDontSee($featured ? $detail : $hero, false);

            $this->postJson('/fbr-pos/whats-new/seen', ['update_id' => $notice->id])->assertOk();
            $this->get('/fbr-pos/dashboard')->assertOk()->assertSee($notice->title)
                ->assertDontSee($hero, false)->assertDontSee('data-tn-auto-popup=', false);
        } finally {
            $this->releaseAnnouncementWindow();
        }
    }
}
