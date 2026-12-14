<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Support\QrImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ConnectDeveloperOriginalReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_reads_only_one_saved_original_in_the_granted_active_branch_without_a_vendor_secret(): void
    {
        Http::fake();
        config(['connect-developer.preview' => true, 'taxnest-connect.enabled' => true, 'taxnest-connect.lab_ims_pilot' => false]);
        $company = Company::create(['name' => 'Synthetic developer lab', 'product_type' => 'erps', 'erps_vertical' => 'health',
            'health_org_type' => 'lab', 'ntn' => '9990526', 'status' => 'approved', 'company_status' => 'active']);
        $actor = User::create(['company_id' => $company->id, 'health_role' => 'health_owner', 'is_active' => true,
            'name' => 'QA', 'email' => 'qa-developer-original@example.test', 'password' => 'fictional']);
        $branches = [];
        foreach (['One', 'Two'] as $name) {
            $branches[] = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => $name, 'code' => $name, 'is_active' => true]);
        }
        [$one, $two] = $branches;
        $secret = str_repeat('e', 64);
        $grant = ['company_id' => $company->id, 'branch_id' => $one, 'environment' => 'sandbox',
            'service' => 'fbr_pos', 'generation' => 4, 'token_hash' => $secret];
        DB::table('connect_api_grants')->insert($grant);
        $id = 'SYNTHETIC-ORIGINAL-1';
        $store = fn (int $branch, string $service) => app(InvoiceInbox::class)->receive(
            new InvoiceIdentity($company->id, $branch, 'sandbox', $service, $id),
            ['external_invoice_id' => $id, 'excluded' => 'Private patient history'], false);
        $oneRow = $store($one, 'fbr_pos');
        $twoRow = $store($two, 'fbr_pos');
        $diRow = $store($one, 'fbr_di');
        $path = '/connect/developer/lab-sandbox/original';
        $form = ['selected_branch' => (string) $one, 'external_invoice_id' => $id];
        $this->actingAs($actor, 'health')->withSession([BranchContextService::SESSION_KEY => $one]);
        $this->get('/connect/developer/lab-sandbox')->assertOk()->assertSee('Look up saved result')->assertSee('Credential generation 4');
        $before = DB::table('connect_invoice_inbox')->orderBy('id')->get()->toJson();
        QrImage::fake();
        try {
            foreach ([1, 2] as $read) {
                $result = $this->post($path, $form)->assertOk()->assertSee($oneRow->reference)
                    ->assertSee('received for intake')->assertDontSee($twoRow->reference)->assertDontSee($diRow->reference)
                    ->assertDontSee($secret)->assertDontSee('Private patient history')->assertDontSee($id.'<')
                    ->assertDontSee('Saved sandbox fiscal QR')->assertDontSee('Sandbox fiscal number');
                self::assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
                self::assertSame('no-referrer', $result->headers->get('Referrer-Policy'));
            }
            self::assertSame([], QrImage::recorded());
        } finally {
            QrImage::resetFake();
        }
        $this->post($path, array_replace($form, ['external_invoice_id' => 'missing']))->assertNotFound();
        $this->post($path, array_replace($form, ['external_invoice_id' => []]))->assertUnprocessable();
        $this->post($path, array_replace($form, ['selected_branch' => (string) $two]))->assertConflict();
        config(['taxnest-connect.enabled' => false]);
        $this->post($path, $form)->assertNotFound();
        config(['taxnest-connect.enabled' => true]);
        $this->withSession([BranchContextService::SESSION_KEY => $two])->post($path, ['selected_branch' => (string)$two, 'external_invoice_id' => $id])->assertNotFound();
        $this->withSession([BranchContextService::SESSION_KEY => $one]);
        DB::table('connect_api_grants')->where('branch_id', $one)->update(['token_hash' => null]);
        $this->post($path, $form)->assertNotFound();
        DB::table('connect_api_grants')->where('branch_id', $one)->update(['token_hash' => $secret]);
        $consultant = User::factory()->create(['is_active' => true]);
        DB::table('consultant_profiles')->insert(['user_id' => $consultant->id, 'referral_code' => 'QA-525', 'status' => 'active']);
        DB::table('consultant_client_links')->insert(['consultant_user_id' => $consultant->id, 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($actor, 'web')->actingAs($actor, 'health')->withSession([ConsultantService::SESSION_KEY => [
            'consultant_user_id' => $consultant->id, 'client_user_id' => $actor->id, 'client_company_id' => $company->id,
        ]])->post($path, $form)->assertForbidden();
        session()->forget(ConsultantService::SESSION_KEY);
        $admin = AdminUser::create(['name' => 'QA admin', 'email' => 'qa-session-525@example.test', 'role' => 'super_admin', 'password' => 'fixture']);
        $this->actingAs($admin, 'admin')->actingAs($actor, 'health')->withSession(['impersonation' => [
            'admin_id' => $admin->id, 'guard' => 'health', 'company_id' => $company->id, 'readonly' => false,
        ]])->post($path, $form)->assertForbidden();
        session()->forget('impersonation');
        User::whereKey($actor->id)->update(['health_role' => 'health_lab_tech']);
        $this->post($path, $form)->assertForbidden();
        self::assertSame($before, DB::table('connect_invoice_inbox')->orderBy('id')->get()->toJson());
        $this->assertDatabaseHas('connect_api_grants', $grant);
        $this->assertDatabaseCount('connect_ims_links', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        Http::assertNothingSent();
    }
}
