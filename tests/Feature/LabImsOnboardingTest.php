<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\LabImsOnboarding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LabImsOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function lab(string $name, string $type = 'lab'): Company
    {
        return Company::create([
            'name' => $name, 'ntn' => fake()->unique()->numerify('#######'),
            'product_type' => 'erps', 'erps_vertical' => 'health', 'health_org_type' => $type,
            'fbr_reporting_enabled' => false,
        ]);
    }

    private function branch(Company $company, bool $active = true): int
    {
        return DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => $company->name.' test branch',
            'code' => 'QA-'.fake()->unique()->numerify('####'), 'is_active' => $active,
        ]);
    }

    private function administrator(string $role = 'super_admin'): void
    {
        $this->actingAs(AdminUser::create([
            'name' => 'Synthetic SaaS Admin', 'email' => fake()->unique()->safeEmail(),
            'password' => 'synthetic-only-password', 'role' => $role,
        ]), 'admin');
    }

    public function test_sandbox_setup_is_idempotent_and_cannot_enable_dispatch_or_erp(): void
    {
        $lab = $this->lab('Synthetic Lab');
        $branch = $this->branch($lab);
        $other = $this->lab('Other Lab');
        $this->branch($other);
        $this->administrator();
        $url = route('saas.admin.lab-ims-onboarding', $lab);

        $this->get($url)->assertOk()->assertSee('Fiscal OFF')->assertSee('Synthetic Lab test branch')
            ->assertDontSee('Other Lab test branch');
        $cache = $this->getJson($url)->assertOk()->baseResponse->headers;
        $this->assertTrue($cache->hasCacheControlDirective('private'));
        $this->assertTrue($cache->hasCacheControlDirective('no-store'));
        $salesBefore = DB::table('fbr_pos_transactions')->count();
        $subscriptionsBefore = DB::table('subscriptions')->count();

        $payload = ['branch_id' => $branch, 'setup_case' => 'LAB-100', 'enabled' => true, 'environment' => 'production'];
        $this->post($url, $payload)->assertRedirect($url);
        $this->post($url, $payload)->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('LAB-100')->assertSee('Fiscal OFF');
        $this->assertDatabaseCount('lab_ims_onboarding_requests', 1);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'Lab IMS sandbox onboarding intent recorded')->count());
        $this->assertDatabaseCount('fbr_pos_transactions', $salesBefore);
        $this->assertDatabaseCount('subscriptions', $subscriptionsBefore);
        $this->assertFalse((bool) $lab->fresh()->fbr_reporting_enabled);
        $this->assertFalse(LabImsOnboarding::canDispatch($lab->id, $branch, 'sandbox'));
        $this->assertFalse(LabImsOnboarding::canDispatch($lab->id, $branch, 'production'));
    }

    public function test_roles_company_boundary_active_branches_and_case_format_are_enforced(): void
    {
        $lab = $this->lab('Target Lab');
        $branch = $this->branch($lab);
        $inactive = $this->branch($lab, false);
        $foreign = $this->branch($this->lab('Foreign Lab'));
        $hospital = $this->lab('Target Hospital', 'hospital');
        $url = route('saas.admin.lab-ims-onboarding', $lab);
        $payload = ['branch_id' => $branch, 'setup_case' => 'LAB-200'];
        $this->actingAs(User::factory()->create(['company_id' => $lab->id]), 'web');
        $this->post($url, $payload)->assertRedirect('/admin/login');
        $this->administrator('admin');
        $this->get($url)->assertForbidden();
        $this->post($url, $payload)->assertForbidden();
        $this->administrator();
        $this->getJson(route('saas.admin.lab-ims-onboarding', $hospital))->assertNotFound();
        $this->postJson($url, array_replace($payload, ['branch_id' => $foreign]))->assertNotFound();
        $this->postJson($url, array_replace($payload, ['branch_id' => $inactive]))->assertNotFound();
        $this->postJson($url, array_replace($payload, ['setup_case' => 'not an internal case']))->assertUnprocessable();
        $admin = auth('admin')->user();
        $panelUser = User::factory()->create(['company_id' => $lab->id, 'is_active' => true]);
        $this->actingAs($panelUser, 'health');
        $this->withSession(['impersonation' => [
            'readonly' => true, 'guard' => 'health', 'admin_id' => $admin->id, 'company_id' => $lab->id,
        ]])->postJson($url, $payload)->assertForbidden();
        session()->forget('impersonation');
        $this->assertDatabaseCount('lab_ims_onboarding_requests', 0);
    }
}
