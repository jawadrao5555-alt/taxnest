<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\HealthAccessService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ConnectDeveloperReadinessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/connect/developer/lab-sandbox';

    public function test_default_off_before_health_login(): void
    {
        $this->getJson(self::URL)->assertNotFound();
    }

    public function test_pilot_checks_existing_grant_for_only_the_active_branch_and_has_no_secret_output(): void
    {
        config(['connect-developer.preview' => true, 'taxnest-connect.enabled' => true,
            'taxnest-connect.lab_ims_pilot' => null]);
        $company = $this->lab('9990506');
        $foreignCompany = $this->lab('9991506');
        $branch = $this->branch($company, 'Synthetic current branch', 'CD1');
        $otherBranch = $this->branch($company, 'Synthetic other branch', 'CD2');
        $foreignBranch = $this->branch($foreignCompany, 'Synthetic foreign branch', 'CD3');
        $this->withSession([BranchContextService::SESSION_KEY => $branch])
            ->actingAs($this->operator($company, HealthAccessService::ROLE_OWNER), 'health');

        // This draft has no schema of its own; without #501, the preview stays unconfigured.
        $this->get(self::URL)->assertOk()->assertSee('Synthetic current branch')
            ->assertSee('Sandbox intake not configured for this branch.');
        $this->fixtureTables();
        $this->grant($company->id, $otherBranch, 'sandbox', str_repeat('a', 64));
        $this->grant($foreignCompany->id, $foreignBranch, 'sandbox', str_repeat('b', 64));
        $this->grant($company->id, $branch, 'production', str_repeat('c', 64));

        $this->get(self::URL)->assertOk()->assertSee('Sandbox intake not configured for this branch.')
            ->assertDontSee('Synthetic foreign branch')
            ->assertDontSee('Synthetic other branch');

        $secret = str_repeat('d', 64);
        $this->grant($company->id, $branch, 'sandbox', $secret);
        $response = $this->get(self::URL)->assertOk()
            ->assertSee('Sandbox API credential active for this branch.')
            ->assertSee('Intake-only demo unavailable: fiscal dispatch is not confirmed OFF.')
            ->assertDontSee($secret)->assertDontSee('Synthetic foreign branch');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertDatabaseCount('connect_api_grants', 4);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);

        config(['taxnest-connect.lab_ims_pilot' => true]);
        $this->get(self::URL)->assertOk()->assertSee('Do not send a demo invoice.')
            ->assertDontSee('Fiscal dispatch is OFF.');

        config(['taxnest-connect.lab_ims_pilot' => false]);
        $this->get(self::URL)->assertOk()->assertSee('Fiscal dispatch is OFF.')
            ->assertSee('Confirm the authenticated capabilities response')
            ->assertDontSee('Do not send a demo invoice.');
        $this->assertDatabaseCount('connect_invoice_inbox', 0);

        DB::table('connect_api_grants')->where('token_hash', $secret)->update(['token_hash' => null]);
        $this->get(self::URL)->assertOk()->assertSee('Sandbox intake not configured for this branch.');
    }

    public function test_denies_non_owner_and_impersonated_owner(): void
    {
        config(['connect-developer.preview' => true, 'taxnest-connect.enabled' => true]);
        $company = $this->lab('9992506');
        $this->branch($company, 'Synthetic Lab', 'CD4');

        $this->actingAs($this->operator($company, 'health_lab_tech'), 'health')
            ->get(self::URL)->assertForbidden();
        $actor = AdminUser::create([
            'name' => 'Synthetic platform admin', 'email' => Str::uuid().'@example.test',
            'password' => 'fictional-only', 'role' => 'super_admin',
        ]);
        $this->actingAs($actor, 'admin')
            ->actingAs($this->operator($company, HealthAccessService::ROLE_OWNER), 'health')
            ->withSession(['impersonation' => [
                'guard' => 'health', 'admin_id' => $actor->id, 'company_id' => $company->id, 'readonly' => true,
            ]])->get(self::URL)->assertForbidden();
    }

    private function lab(string $ntn): Company
    {
        return Company::create([
            'name' => 'Synthetic Lab', 'ntn' => $ntn, 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'company_status' => 'active',
        ]);
    }

    private function branch(Company $company, string $name, string $code): int
    {
        return DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => $name, 'code' => $code, 'is_active' => true,
        ]);
    }

    private function operator(Company $company, string $role): User
    {
        return User::create([
            'company_id' => $company->id, 'name' => 'Synthetic developer',
            'email' => Str::uuid().'@example.test', 'password' => 'fictional-only',
            'health_role' => $role, 'is_active' => true,
        ]);
    }

    private function fixtureTables(): void
    {
        if (! Schema::hasTable('connect_invoice_inbox')) {
            Schema::create('connect_invoice_inbox', function (Blueprint $table): void {
                $table->id();
            });
        }

        if (! Schema::hasTable('connect_api_grants')) {
            Schema::create('connect_api_grants', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->string('environment');
                $table->string('service');
                $table->string('token_hash')->nullable();
            });
        }
    }

    private function grant(int $company, int $branch, string $environment, string $hash): void
    {
        DB::table('connect_api_grants')->insert([
            'company_id' => $company, 'branch_id' => $branch, 'environment' => $environment,
            'service' => 'fbr_pos', 'token_hash' => $hash,
        ]);
    }
}
