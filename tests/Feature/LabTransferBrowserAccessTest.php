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

    public function test_patient_preview_reports_company_mrn_collisions_without_linking_records(): void
    {
        [$owner, $branch] = $this->workspace('Synthetic Lab One');
        [$other, $foreignBranch] = $this->workspace('Synthetic Lab Two');
        $siblingBranch = DB::table('branches')->insertGetId([
            'name' => 'QA sibling branch', 'company_id' => $owner->company_id, 'is_active' => true,
        ]);
        DB::table('health_patients')->insert([
            ['company_id' => $owner->company_id, 'branch_id' => $siblingBranch, 'mrn' => 'QA-0007', 'name' => 'Fictional Archived Patient', 'is_active' => false],
            ['company_id' => $other->company_id, 'branch_id' => $foreignBranch, 'mrn' => 'QA-7', 'name' => 'Fictional Foreign Patient', 'is_active' => true],
        ]);
        $oversizedMrn = str_repeat('Q', 33);
        $fields = [
            'branch' => $branch, 'source' => 'synthetic-legacy', 'authorization' => 'QA-1',
            'dataset' => 'patients', 'expected_records' => 3, 'delimiter' => 'comma',
            'paste' => "source_id,source_date,source_revision,mrn,name\n"
                ."SYN-1,2026-11-29,1,qa-0007,Fictional Source Patient\n"
                ."SYN-2,2026-11-29,1,QA-7,Fictional Source Patient\n"
                ."SYN-3,2026-11-29,1,$oversizedMrn,Fictional Source Patient\n",
        ];
        config(['switch.lab_rehearsal_browser' => true]);
        $this->actingAs($owner, 'health')->post(route('health.lab.transfer.submit'), $fields + ['action' => 'preview'])
            ->assertOk()
            ->assertSee('Record 2: MRN already used in this company')
            ->assertDontSee('Record 3:')
            ->assertSee('Record 4: MRN exceeds the ERP length limit')
            ->assertDontSee('qa-0007')->assertDontSee('QA-7')->assertDontSee($oversizedMrn)
            ->assertDontSee('Fictional Source Patient')->assertDontSee('Fictional Archived Patient')->assertDontSee('Fictional Foreign Patient');
        $this->assertDatabaseCount('switch_lab_records', 0);

        $this->post(route('health.lab.transfer.submit'), $fields + ['action' => 'apply', 'approved' => '1'])
            ->assertOk()->assertSee('Batch staged in QA')->assertDontSee('Patient MRNs to review');
        $this->assertDatabaseCount('switch_lab_records', 3);
        $this->assertDatabaseCount('health_patients', 2);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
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

    public function test_confirmation_rechecks_persisted_owner_and_capability_after_approval(): void
    {
        [$owner, $branch] = $this->workspace('Synthetic Revocation');
        $this->actingAs($owner, 'health');
        config(['switch.lab_rehearsal_browser' => true]);
        $fields = [
            'branch' => $branch, 'source' => 'synthetic-vendor', 'authorization' => 'QA-2',
            'dataset' => 'tests', 'expected_records' => 1, 'delimiter' => 'comma',
            'paste' => "source_id,source_date,source_revision,test_code,name,amount_paisa\nT2,2026-11-29,1,FAKE02,Fictional,12345\n",
        ];
        $route = route('health.lab.transfer.submit');
        $target = route('health.lab.transfer.catalogue');
        $this->post($route, $fields + ['action' => 'preview'])->assertOk();
        $result = $this->post($route, $fields + ['action' => 'apply', 'approved' => '1'])
            ->assertOk()->viewData('result');
        $data = ['intent' => $result['intent'], 'confirm_inactive' => '1'];

        // Keep the guard's already-loaded principal, simulating a revocation
        // after authentication but before the native catalogue write.
        $account = DB::table('users')->where('id', $owner->id);
        $account->update(['health_role' => 'health_admin']);
        $this->post($target, $data)->assertForbidden();
        $account->update(['health_role' => HealthAccessService::ROLE_OWNER, 'is_active' => false]);
        $this->post($target, $data)->assertForbidden();
        $account->update(['is_active' => true]);
        DB::table('companies')->where('id', $owner->company_id)->update(['health_modules' => '[]']);
        try {
            $this->post($target, $data)->assertForbidden();
        } finally {
            \App\Services\HealthModuleService::forget($owner->company_id);
        }

        $this->assertDatabaseCount('health_lab_tests', 0);
        $this->assertDatabaseCount('switch_catalogue_receipts', 0);
        $this->assertDatabaseCount('switch_lab_batches', 1);
    }

    public function test_single_reference_rehearsal_requires_exact_owner_intent_and_never_activates_or_overwrites(): void
    {
        [$owner, $branch] = $this->workspace('Synthetic Catalogue');
        $this->actingAs($owner, 'health');
        config(['switch.lab_rehearsal_browser' => true]);
        $fields = [
            'branch' => $branch, 'source' => 'synthetic-vendor', 'authorization' => 'QA-1',
            'dataset' => 'tests', 'expected_records' => 1, 'delimiter' => 'comma',
            'paste' => "source_id,source_date,source_revision,test_code,name,amount_paisa\nT1,2026-11-29,1,FAKE01,Private-Fiction,12345\n",
        ];
        $route = route('health.lab.transfer.submit');
        $target = route('health.lab.transfer.catalogue');
        $this->post($route, $fields + ['action' => 'preview'])->assertOk();
        $response = $this->post($route, $fields + ['action' => 'apply', 'approved' => '1'])
            ->assertOk()->assertSee('Create one inactive test')->assertDontSee('Private-Fiction');
        $intent = $response->viewData('result')['intent'];
        $data = ['intent' => $intent, 'confirm_inactive' => '1'];
        $this->post($target, ['intent' => $intent])->assertForbidden();
        $this->post($target, ['intent' => 'stale'] + $data)->assertForbidden();
        $this->assertDatabaseCount('health_lab_tests', 0);
        $this->post($target, $data)->assertOk()->assertSee('One inactive catalogue test');
        $this->post($target, $data)->assertOk()->assertSee('Original inactive test verified');
        $this->assertDatabaseHas('health_lab_tests', ['company_id' => $owner->company_id, 'code' => 'FAKE01',
            'is_active' => false, 'price_paisa' => 12345]);
        DB::table('health_lab_tests')->where('company_id', $owner->company_id)->update(['price_paisa' => 23456]);
        $this->post($target, $data)->assertUnprocessable();
        $this->assertDatabaseHas('health_lab_tests', ['price_paisa' => 23456]);
        $this->assertDatabaseCount('switch_catalogue_receipts', 1);
        $this->assertDatabaseCount('health_lab_tests', 1);
        $this->assertDatabaseCount('health_lab_orders', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
    }
}
