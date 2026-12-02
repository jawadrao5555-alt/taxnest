<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ConnectBrandingPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_unavailable_by_default_and_not_open_to_non_super_admins(): void
    {
        $company = $this->company('9990096');
        $path = $this->path($company);
        $this->get($path)->assertRedirect('/admin/login');
        $this->actingAs($this->admin('super_admin'), 'admin');
        $this->get($path)->assertRedirect('/admin/dashboard');
        $this->getJson($path)->assertNotFound();

        config(['taxnest-connect-branding.preview_enabled' => true]);
        $this->actingAs($this->admin('admin'), 'admin');
        $this->get($path)->assertForbidden();
        $this->put($path, $this->settings())->assertForbidden();

        // A real impersonation grant is required; the web guard clears an orphaned flag.
        $actor = $this->admin('super_admin');
        $companyUser = User::factory()->create(['company_id' => $company->id, 'is_active' => true]);
        $this->actingAs($companyUser, 'web')->actingAs($actor, 'admin')->withSession(['impersonation' => [
            'guard' => 'web', 'admin_id' => $actor->id, 'company_id' => $company->id, 'readonly' => true,
        ]]);
        $this->put($path, $this->settings())->assertForbidden();
        $this->assertDatabaseCount('connect_brand_profiles', 0);
    }

    public function test_preview_changes_are_company_scoped_non_fiscal_and_audited(): void
    {
        $a = $this->company('9990097');
        $b = $this->company('9990098');
        $actor = $this->admin('super_admin');
        $this->actingAs($actor, 'admin');
        config(['taxnest-connect-branding.preview_enabled' => true]);

        $path = $this->path($a);
        $this->get($path)->assertOk()->assertSee('Not a fiscal receipt');
        $this->put($path, $this->settings())->assertRedirect($path);
        $this->put($path, $this->settings())->assertRedirect($path);
        $this->get($path)->assertOk()->assertSee('Synthetic Partner Brand')->assertSee('#f0f8ff');
        $this->get($this->path($b))->assertOk()->assertDontSee('Synthetic Partner Brand');
        $this->assertDatabaseCount('connect_brand_profiles', 1);
        $this->assertDatabaseHas('connect_brand_profiles', ['company_id' => $a->id, 'accent' => '#f0f8ff']);
        $this->assertSame(
            1,
            DB::table('admin_audit_logs')->where('admin_id', $actor->id)
                ->where('action', 'connect_branding_preview_updated')->where('target_id', $a->id)->count()
        );

        $this->put($path, $this->settings(['enabled' => false]))->assertRedirect($path);
        $this->get($path)->assertOk()->assertSee('TaxNest Connect branding preview');
        $this->assertDatabaseHas('connect_brand_profiles', ['company_id' => $a->id, 'enabled' => false]);
    }

    public function test_validation_rejects_html_and_css_values_without_writing(): void
    {
        $company = $this->company('9990099');
        $this->actingAs($this->admin('super_admin'), 'admin');
        config(['taxnest-connect-branding.preview_enabled' => true]);

        $this->putJson($this->path($company), $this->settings(['display_name' => '<b>Not accepted</b>', 'accent' => 'transparent']))
            ->assertUnprocessable()->assertJsonValidationErrors(['display_name', 'accent']);
        $this->assertDatabaseCount('connect_brand_profiles', 0);
    }

    public function test_printable_sample_uses_saved_brand_only_for_its_company_and_never_writes(): void
    {
        $a = $this->company('9990101');
        $b = $this->company('9990102');
        $path = $this->path($a);
        $sample = $path.'/sample-receipt';
        $this->actingAs($this->admin('super_admin'), 'admin');
        $this->get($sample)->assertRedirect('/admin/dashboard');
        $this->getJson($sample)->assertNotFound();
        config(['taxnest-connect-branding.preview_enabled' => true]);
        $this->put($path, $this->settings())->assertRedirect($path);

        $first = $this->get($sample)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Synthetic Partner Brand')->assertSee('DEMO-BRAND-001')
            ->assertSee('100.00')->assertSee('Not a fiscal receipt')->assertDontSee('data:image');
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));
        $this->get($sample)->assertOk();
        $this->get($this->path($b).'/sample-receipt')->assertOk()
            ->assertSee('TaxNest Connect')->assertDontSee('Synthetic Partner Brand');
        $this->assertDatabaseCount('connect_brand_profiles', 1);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'connect_branding_preview_updated')->count());

        $this->actingAs($this->admin('admin'), 'admin')->get($sample)->assertForbidden();
        $this->actingAs($this->admin('super_admin'), 'admin');
        $this->app->instance('env', 'production');
        try {
            $this->get($sample)->assertRedirect('/admin/dashboard');
            $this->getJson($sample)->assertNotFound();
            $this->assertDatabaseCount('connect_brand_profiles', 1);
            $this->assertDatabaseCount('fbr_pos_transactions', 0);
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_draft_try_on_renders_validated_values_without_storing_branding_or_fiscal_data(): void
    {
        $company = $this->company('9990103');
        $path = $this->path($company);
        $sample = $path.'/sample-receipt';
        $this->actingAs($this->admin('super_admin'), 'admin');
        $this->putJson($sample, $this->settings())->assertNotFound();
        config(['taxnest-connect-branding.preview_enabled' => true]);
        $this->put($path, $this->settings())->assertRedirect($path);
        $this->get($path)->assertOk()->assertSee('Try on sample without saving');

        $this->post($sample, $this->settings(['display_name' => 'Draft Identity', 'accent' => '#112233']) + ['_method' => 'PUT'])
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Draft Identity')->assertSee('#112233')->assertSee('Unsaved branding preview')
            ->assertSee('Not a fiscal receipt')->assertDontSee('Synthetic Partner Brand');
        $this->get($sample)->assertOk()->assertSee('Synthetic Partner Brand')->assertDontSee('Draft Identity');
        $this->putJson($sample, $this->settings(['display_name' => '<b>Invalid</b>', 'accent' => 'red']))
            ->assertUnprocessable()->assertJsonValidationErrors(['display_name', 'accent']);
        $this->assertDatabaseHas('connect_brand_profiles', ['company_id' => $company->id, 'display_name' => 'Synthetic Partner Brand']);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'connect_branding_preview_updated')->count());
        $this->actingAs($this->admin('admin'), 'admin')->putJson($sample, $this->settings())->assertForbidden();
    }

    public function test_reset_requires_confirmation_and_changes_only_the_selected_preview_once(): void
    {
        $a = $this->company('9990104');
        $b = $this->company('9990105');
        $actor = $this->admin('super_admin');
        $path = $this->path($a);
        $reset = $path.'/reset';
        $this->actingAs($actor, 'admin');
        config(['taxnest-connect-branding.preview_enabled' => true]);

        $this->post($reset, ['confirm_reset' => '1'])->assertRedirect($path);
        $this->assertDatabaseCount('connect_brand_profiles', 0);

        $this->put($path, $this->settings())->assertRedirect($path);
        $this->put($this->path($b), $this->settings(['display_name' => 'Other Tenant Brand']))->assertRedirect();
        $this->get($path)->assertOk()->assertSee('Reset saved preview');
        $this->postJson($reset)->assertUnprocessable()->assertJsonValidationErrors('confirm_reset');
        $this->assertDatabaseHas('connect_brand_profiles', ['company_id' => $a->id, 'display_name' => 'Synthetic Partner Brand']);

        $this->actingAs($this->admin('admin'), 'admin');
        $this->postJson($reset, ['confirm_reset' => '1'])->assertForbidden();
        $this->actingAs($actor, 'admin');
        $this->post($reset, ['confirm_reset' => '1'])->assertRedirect($path);
        $this->post($reset, ['confirm_reset' => '1'])->assertRedirect($path);
        $this->get($path.'/sample-receipt')->assertOk()->assertSee('TaxNest Connect')->assertDontSee('Synthetic Partner Brand');
        $this->get($this->path($b).'/sample-receipt')->assertOk()->assertSee('Other Tenant Brand');
        $this->assertDatabaseHas('connect_brand_profiles', [
            'company_id' => $a->id, 'display_name' => 'TaxNest Connect', 'accent' => '#1d4ed8', 'enabled' => false,
        ]);
        $this->assertDatabaseCount('connect_brand_profiles', 2);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('admin_id', $actor->id)
            ->where('action', 'connect_branding_preview_reset')->where('target_id', $a->id)->count());
    }

    private function company(string $ntn): Company
    {
        return Company::create([
            'name' => 'Fictional Connect ' . $ntn, 'ntn' => $ntn, 'product_type' => 'erps',
            'company_status' => 'active', 'status' => 'approved',
        ]);
    }

    private function admin(string $role): AdminUser
    {
        return AdminUser::create([
            'name' => 'Fictional Test Admin',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'synthetic-only',
            'role' => $role,
        ]);
    }

    private function path(Company $company): string
    {
        return '/admin/taxnest-connect/branding/' . $company->id;
    }

    private function settings(array $overrides = []): array
    {
        return $overrides + ['enabled' => true, 'display_name' => 'Synthetic Partner Brand', 'accent' => '#F0F8FF'];
    }
}
