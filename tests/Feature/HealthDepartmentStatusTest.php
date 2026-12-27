<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\HealthDepartment;
use App\Models\User;
use App\Services\HealthAccessService;
use App\Support\HealthPanel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthDepartmentStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_department_details_preserves_status_until_explicit_reactivation(): void
    {
        $company = Company::create([
            'name' => 'Synthetic hospital', 'ntn' => 'DEPT-TEST',
            'product_type' => HealthPanel::PRODUCT_TYPE, 'health_org_type' => 'hospital',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $owner = User::factory()->create([
            'company_id' => $company->id, 'role' => 'user',
            'health_role' => HealthAccessService::ROLE_OWNER, 'is_active' => true,
        ]);
        $this->actingAs($owner, HealthPanel::GUARD);
        $department = HealthDepartment::create([
            'company_id' => $company->id, 'name' => 'Archived', 'code' => 'DESK',
            'type' => 'admin', 'is_active' => false,
        ]);
        $url = route('health.departments.update', $department->id);
        $fields = ['name' => 'Updated', 'code' => 'DESK', 'type' => 'admin'];
        foreach ([['is_active' => '1'], []] as $posted) {
            $this->put($url, $fields + $posted)->assertRedirect(route('health.departments'));
            $this->assertSame('Updated', $department->refresh()->name);
            $this->assertFalse($department->is_active);
        }
        $this->post(route('health.departments.reactivate', $department->id))->assertRedirect();
        $this->assertTrue($department->refresh()->is_active);
        $this->put($url, $fields + ['is_active' => '0'])->assertRedirect();
        $this->assertTrue($department->refresh()->is_active);
    }
}
