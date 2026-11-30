<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\HealthAccessService;
use App\Support\NestErps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LabTransferBrowserAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_rehearses_explicitly_approved_paste_and_keeps_data_out_of_the_view(): void
    {
        [$owner, $branch] = $this->workspace('Synthetic Lab Transfer');
        $this->actingAs($owner, 'health');
        $this->getJson(route('health.lab.transfer'))->assertNotFound();
        config(['switch.lab_rehearsal_browser' => true]);

        $this->get(route('health.lab'))->assertOk()->assertSee('Historical transfer rehearsal');
        $this->get(route('health.lab.transfer'))->assertOk()->assertSee('Upload one UTF-8 file')->assertSee('QA transfer branch');
        $fields = [
            'branch' => $branch, 'source' => 'synthetic-legacy', 'authorization' => 'QA-1',
            'dataset' => 'patients', 'expected_records' => 1, 'delimiter' => 'tab',
            'paste' => "source_id\tsource_date\tsource_revision\tmrn\tname\nSYN-1\t2026-11-29\t1\tSYN-MRN\tFictional Private Name\n",
        ];
        $this->post(route('health.lab.transfer.submit'), $fields + ['action' => 'apply', 'approved' => '1'])
            ->assertUnprocessable()->assertSee('Preview and explicitly approve');
        $this->post(route('health.lab.transfer.submit'), $fields + ['action' => 'preview'])
            ->assertOk()->assertSee('Preview ready for review')->assertDontSee('Fictional Private Name')->assertDontSee('SYN-MRN');
        $this->assertDatabaseCount('switch_lab_records', 0);
        $this->post(route('health.lab.transfer.submit'), $fields + ['action' => 'apply'])
            ->assertUnprocessable()->assertSee('Preview and explicitly approve');
        $edited = array_replace($fields, ['paste' => str_replace('SYN-MRN', 'CHANGED', $fields['paste'])]);
        $this->post(route('health.lab.transfer.submit'), $edited + ['action' => 'apply', 'approved' => '1'])
            ->assertUnprocessable()->assertSee('does not match')->assertDontSee('Fictional Private Name');
        $this->assertDatabaseCount('switch_lab_records', 0);

        $this->post(route('health.lab.transfer.submit'), $fields + ['action' => 'apply', 'approved' => '1'])
            ->assertOk()->assertSee('Batch staged in QA')->assertDontSee('Fictional Private Name');
        $this->assertDatabaseCount('switch_lab_records', 1);
        $this->assertDatabaseCount('health_patients', 0);
        $this->assertSame($owner->id, json_decode(DB::table('switch_lab_batches')->value('summary'), true)['authorized_actor_user_id']);

        $this->post(route('health.lab.transfer.submit'), ['branch' => $branch, 'source' => 'synthetic-legacy', 'action' => 'reconcile'])
            ->assertOk()->assertSee('Invoice balances do not yet reconcile')->assertSee('Reconciliation does not approve cutover');
    }

    public function test_non_owner_and_cross_company_branch_are_rejected(): void
    {
        [$owner] = $this->workspace('Synthetic Lab One');
        [$other, $foreignBranch] = $this->workspace('Synthetic Lab Two');
        $tech = User::create([
            'company_id' => $other->company_id, 'health_role' => 'health_lab_tech',
            'name' => 'Synthetic Technician', 'email' => Str::uuid().'@example.test',
            'password' => 'only-fictional', 'is_active' => true,
        ]);
        config(['switch.lab_rehearsal_browser' => true]);
        $this->actingAs($tech, 'health')->get(route('health.lab.transfer'))->assertForbidden();
        $this->actingAs($owner, 'health')->post(route('health.lab.transfer.submit'), [
            'branch' => $foreignBranch, 'source' => 'synthetic-legacy', 'action' => 'reconcile',
        ])->assertForbidden();
    }

    private function workspace(string $name): array
    {
        $company = Company::create([
            'name' => $name, 'ntn' => $name, 'product_type' => NestErps::PRODUCT_TYPE,
            NestErps::VERTICAL_COLUMN => NestErps::HEALTH, 'status' => 'approved',
            'company_status' => 'active', 'health_org_type' => 'lab', 'health_modules' => json_encode(['lab']),
        ]);
        $plan = PricingPlan::create([
            'name' => 'Synthetic plan '.$name, 'product_type' => NestErps::PRODUCT_TYPE,
            NestErps::VERTICAL_COLUMN => NestErps::HEALTH, 'price' => 50000, 'invoice_limit' => -1,
            'health_modules' => json_encode(['lab']),
        ]);
        Subscription::create([
            'company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $owner = User::create([
            'company_id' => $company->id, 'health_role' => HealthAccessService::ROLE_OWNER,
            'name' => 'Synthetic Owner', 'email' => Str::uuid().'@example.test',
            'password' => 'only-fictional', 'is_active' => true, 'language' => 'en',
        ]);
        $branch = DB::table('branches')->insertGetId(['name' => 'QA transfer branch', 'company_id' => $company->id, 'is_active' => true]);

        return [$owner, $branch];
    }
}
