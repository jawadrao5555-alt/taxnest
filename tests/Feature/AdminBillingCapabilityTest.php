<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\ConsultantCommission;
use App\Models\ConsultantProfile;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminBillingCapabilityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $role): AdminUser
    {
        return AdminUser::create(['name' => 'Fictional '.$role, 'email' => uniqid('billing').'@example.invalid',
            'password' => 'Synthetic123!', 'role' => $role]);
    }

    public function test_consultant_destinations_require_current_billing_access_even_after_a_cached_downgrade(): void
    {
        $company = Company::create(['name' => 'Synthetic affiliate', 'ntn' => 'TEST-PAYOUT', 'product_type' => 'di']);
        $user = User::create(['company_id' => $company->id, 'name' => 'Test consultant',
            'email' => 'affiliate@example.test', 'password' => 'synthetic', 'role' => 'company_admin']);
        ConsultantProfile::create(['user_id' => $user->id, 'referral_code' => 'TESTABC', 'status' => 'active',
            'commission_rate' => 10, 'payout_method' => 'bank', 'payout_bank_name' => 'SYNTHETIC-BANK',
            'payout_account_number' => 'SYNTHETIC-ACCOUNT', 'payout_account_title' => 'SYNTHETIC-TITLE']);
        ConsultantCommission::create(['consultant_user_id' => $user->id, 'company_name' => 'Fictional payer',
            'base_amount' => 100, 'rate_percent' => 10, 'amount' => 10, 'status' => 'pending']);

        foreach (['admin', 'super_admin'] as $role) {
            $actor = $this->admin($role);
            $this->actingAs($actor, 'admin')->get('/admin/consultants')->assertOk()
                ->assertSee('SYNTHETIC-BANK')->assertSee('SYNTHETIC-ACCOUNT')->assertSee('SYNTHETIC-TITLE');

            DB::table('admin_users')->where('id', $actor->id)->update(['role' => 'support']);
            $page = $this->get('/admin/consultants')->assertOk()->assertSee('Fictional payer')
                ->assertSee('Restricted to billing administrators')->assertSee('payout history is read-only')
                ->assertDontSee('SYNTHETIC-BANK')->assertDontSee('SYNTHETIC-ACCOUNT')->assertDontSee('SYNTHETIC-TITLE');
            $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
            $profile = $page->viewData('profilesByUser')->get($user->id);
            foreach (['payout_method', 'payout_account_title', 'payout_account_number', 'payout_bank_name', 'payout_notes'] as $column) {
                $this->assertArrayNotHasKey($column, $profile->getAttributes());
            }
        }
    }

    private function paid(): Subscription
    {
        $company = Company::create(['name' => 'Fictional capability company', 'ntn' => uniqid('CAP'), 'product_type' => 'di']);
        $plan = PricingPlan::firstOrCreate(['name' => 'Business', 'product_type' => 'di', 'is_trial' => false], ['price' => 12000, 'invoice_limit' => 100]);

        return Subscription::create(['company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now(), 'end_date' => now()->addYear(), 'final_price' => 12000]);
    }

    private function actionablePricingProduct(Subscription $sub): Product
    {
        $product = Product::create([
            'company_id' => $sub->company_id,
            'name' => 'Fictional actionable pricing '.uniqid(),
            'default_price' => 100,
            'is_active' => true,
        ]);
        $transactionId = DB::table('fbr_pos_transactions')->insertGetId([
            'company_id' => $sub->company_id,
            'invoice_number' => 'PRICE-'.uniqid(),
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('fbr_pos_transaction_items')->insert([
            ['transaction_id' => $transactionId, 'product_id' => $product->id, 'item_name' => $product->name, 'quantity' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['transaction_id' => $transactionId, 'product_id' => null, 'item_name' => 'Fictional comparison item', 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        return $product;
    }

    public function test_read_only_support_and_unknown_roles_cannot_change_billing(): void
    {
        Mail::fake();
        $sub = $this->paid();
        $invoice = Invoice::create([
            'company_id' => $sub->company_id,
            'invoice_number' => 'CAPABILITY-REFUSAL-ONLY',
            'buyer_name' => 'Fictional buyer',
            'status' => 'failed',
            'fbr_status' => 'failed',
            'total_amount' => 1,
        ]);
        $product = Product::create([
            'company_id' => $sub->company_id,
            'name' => 'Fictional retained product',
            'default_price' => 10,
            'is_active' => true,
        ]);
        $before = $sub->fresh()->getAttributes();
        $companyBefore = Company::findOrFail($sub->company_id)->getAttributes();
        $invoiceBefore = $invoice->fresh()->getAttributes();
        $plans = DB::table('pricing_plans')->orderBy('id')->get()->toJson();
        $usersBefore = User::count();
        $companiesBefore = Company::count();
        $aiLedgerBefore = DB::table('ai_page_ledgers')->count();
        foreach (['viewer', 'support', 'unknown_role'] as $role) {
            $this->actingAs($this->admin($role), 'admin');
            foreach ([
                ['POST', '/admin/subscriptions/'.$sub->id.'/toggle', []],
                ['POST', '/admin/subscriptions/assign', ['company_id' => $sub->company_id, 'pricing_plan_id' => $sub->pricing_plan_id, 'billing_cycle' => 'annual']],
                ['POST', '/admin/payment-proofs/999999/approve', []], ['POST', '/admin/payment-proofs/999999/reject', []],
                ['POST', '/admin/companies', []],
                ['PUT', '/admin/companies/'.$sub->company_id, []],
                ['POST', '/admin/di-companies/store', []],
                ['POST', '/admin/all-users', []],
                ['POST', '/admin/companies/'.$sub->company_id.'/approve', []],
                ['POST', '/admin/companies/'.$sub->company_id.'/limits', ['extra_branch_slots' => 10]],
                ['POST', '/admin/companies/'.$sub->company_id.'/billing/adjustments', []],
                ['POST', '/admin/companies/'.$sub->company_id.'/ai-pages', ['pages' => 100]],
                ['POST', '/admin/companies/'.$sub->company_id.'/change-type', ['product_type' => 'pos']],
                ['POST', '/admin/companies/'.$sub->company_id.'/clone-product', ['products' => ['pos']]],
                ['POST', '/admin/companies/'.$sub->company_id.'/reveal-access-code', []],
                ['POST', '/admin/companies/'.$sub->company_id.'/reset-password', ['new_password' => 'SyntheticNew123!']],
                ['POST', '/admin/companies/'.$sub->company_id.'/impersonate', ['mode' => 'full']],
                ['POST', '/admin/companies/'.$sub->company_id.'/override/lifetime', []],
                ['POST', '/admin/companies/'.$sub->company_id.'/override/temporary', []],
                ['DELETE', '/admin/companies/'.$sub->company_id.'/override', []],
                ['POST', '/admin/company/'.$sub->company_id.'/approve', []],
                ['POST', '/admin/company/'.$sub->company_id.'/suspend', []],
                ['POST', '/admin/company/'.$sub->company_id.'/reject', []],
                ['POST', '/admin/company/'.$sub->company_id.'/toggle-watermark', []],
                ['POST', '/admin/company/'.$sub->company_id.'/change-plan', ['pricing_plan_id' => $sub->pricing_plan_id]],
                ['POST', '/admin/company/'.$sub->company_id.'/toggle-internal', []],
                ['POST', '/admin/company/'.$sub->company_id.'/toggle-inventory', []],
                ['POST', '/admin/company/'.$sub->company_id.'/pos-features/extras', []],
                ['POST', '/admin/company/'.$sub->company_id.'/pos-features/extras/inventory/revoke', []],
                ['PUT', '/admin/company/'.$sub->company_id.'/pos-features', []],
                ['POST', '/admin/company/'.$sub->company_id.'/toggle-fbr-pos', []],
                ['POST', '/admin/company/'.$sub->company_id.'/update-limits', ['invoice_limit_override' => -1]],
                ['POST', '/admin/company/'.$sub->company_id.'/reset-limits', []],
                ['POST', '/admin/risk-settings', []],
                ['POST', '/admin/madadgar-settings', []],
                ['POST', '/admin/invoice-override/'.$invoice->id, ['action' => 'lock']],
                ['POST', '/admin/fbr/retry/'.$invoice->id, []],
                ['POST', '/admin/pricing/apply/'.$product->id, []],
                ['POST', '/admin/consultants/999999/toggle', []],
                ['POST', '/admin/consultants/999999/rate', []],
                ['POST', '/admin/consultant-links/999999/revoke', []],
                ['POST', '/admin/consultant-commissions/999999/paid', []],
                ['POST', '/admin/consultants/min-payout', []],
                ['POST', '/admin/groups/resync', []],
                ['PUT', '/admin/groups/999999', []],
                ['POST', '/admin/groups/999999/link', []],
                ['POST', '/admin/groups/999999/detach/'.$sub->company_id, []],
                ['POST', '/admin/plans', []], ['POST', '/admin/plans/addons', []], ['PUT', '/admin/plans/'.$sub->pricing_plan_id, []],
            ] as [$method,$url,$input]) {
                $this->call($method, $url, $input)->assertForbidden();
            }
        }
        $this->assertSame($before, $sub->fresh()->getAttributes());
        $this->assertSame($companyBefore, Company::findOrFail($sub->company_id)->getAttributes());
        $this->assertSame($invoiceBefore, $invoice->fresh()->getAttributes());
        $this->assertSame($plans, DB::table('pricing_plans')->orderBy('id')->get()->toJson());
        $this->assertSame($usersBefore, User::count());
        $this->assertSame($companiesBefore, Company::count());
        $this->assertSame($aiLedgerBefore, DB::table('ai_page_ledgers')->count());
        $this->assertSame(1, Subscription::where('company_id', $sub->company_id)->count());
        Mail::assertNothingSent();
    }

    public function test_persisted_role_downgrade_revokes_a_cached_billing_session(): void
    {
        $sub = $this->paid();
        $admin = $this->admin('admin');
        $this->actingAs($admin, 'admin');
        AdminUser::whereKey($admin->id)->update(['role' => 'viewer']);
        $this->post('/admin/subscriptions/'.$sub->id.'/toggle')->assertForbidden();
        $this->post('/admin/companies/'.$sub->company_id.'/billing/adjustments', [])->assertForbidden();
        $this->assertTrue((bool) $sub->fresh()->active);
    }

    public function test_read_only_billing_pages_keep_history_but_do_not_offer_write_forms(): void
    {
        $sub = $this->paid();
        $pricingProduct = $this->actionablePricingProduct($sub);
        User::create([
            'company_id' => $sub->company_id,
            'name' => 'Fictional retained user history',
            'email' => 'fictional-retained-history@example.test',
            'password' => 'SyntheticOnly123!',
            'role' => 'viewer',
        ]);
        $this->actingAs($this->admin('viewer'), 'admin');
        $this->get('/admin/companies/create')->assertForbidden();
        $this->get('/admin/companies/'.$sub->company_id.'/edit')->assertForbidden();
        $this->get('/admin/di-companies/create')->assertForbidden();
        $this->get('/admin/subscriptions')->assertOk()->assertSee('Fictional capability company')
            ->assertDontSee('action="'.route('saas.admin.subscriptions.assign').'"', false)
            ->assertDontSee('action="'.route('saas.admin.subscriptions.toggle', $sub->id).'"', false);
        $this->get('/admin/plans')->assertOk()
            ->assertDontSee('action="'.route('saas.admin.plans.store').'"', false)
            ->assertDontSee('action="'.route('saas.admin.plans.addons.update').'"', false)
            ->assertDontSee('action="'.route('saas.admin.plans.update', $sub->pricing_plan_id).'"', false);
        $this->get('/admin/all-users')->assertOk()
            ->assertSee('Fictional retained user history')
            ->assertSee('User and company assignments are read-only for this account.')
            ->assertDontSee('+ Add User')
            ->assertDontSee('id="addUserModal"', false)
            ->assertDontSee('action="/admin/all-users"', false);
        $this->get('/admin/sales')->assertOk()
            ->assertSee('Sale history is read-only for this account.')
            ->assertDontSee('action="'.route('saas.admin.sales.store').'"', false);
        $this->get('/admin/consultants')->assertOk()
            ->assertSee('Consultant, link and payout history is read-only for this account.')
            ->assertDontSee('action="'.route('saas.admin.consultants.min-payout').'"', false);
        $this->get('/admin/groups')->assertOk()
            ->assertSee('Business-group membership and notes are read-only for this account.')
            ->assertDontSee('action="'.route('saas.admin.groups.resync').'"', false);
        $this->get('/admin/pricing/suggestions')->assertOk()
            ->assertSee($pricingProduct->name)
            ->assertSee('Pricing evidence and suggestions are read-only for this account.')
            ->assertDontSee('action="/admin/pricing/apply/'.$pricingProduct->id.'"', false);
        $this->get('/admin/company/'.$sub->company_id)->assertOk()
            ->assertSee('Legacy company history is read-only for this account.')
            ->assertSee('Fictional capability company')
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/approve"', false)
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/suspend"', false)
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/change-plan"', false)
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/update-limits"', false)
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/toggle-internal"', false)
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/toggle-inventory"', false)
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/toggle-fbr-pos"', false);
        $this->get('/admin/company/'.$sub->company_id.'/pos-features')->assertOk()
            ->assertSee('POS feature configuration is read-only for this account.')
            ->assertSee('Current module state')
            ->assertDontSee('action="/admin/company/'.$sub->company_id.'/pos-features"', false)
            ->assertDontSee('/pos-features/extras', false)
            ->assertDontSee('Save Override');
    }

    public function test_settings_pos_entry_describes_existing_role_scope(): void
    {
        $ids = [$this->paid()->company_id, $this->paid()->company_id];
        $this->assertNotEquals($ids[0], $ids[1]);

        $check = function (string $role) use ($ids): void {
            $manage = in_array($role, ['admin', 'super_admin'], true);
            $owner = $role === 'super_admin';
            $label = $manage ? 'Open Override Panel' : 'View POS Features';
            foreach ($ids as $id) {
                $company = '/admin/company/'.$id;
                $path = route('admin.company.pos-features', ['company' => $id], false);
                $this->assertSame($company.'/pos-features', $path);
                $page = $this->get($company)->assertOk()->assertViewIs('admin.company-show')
                    ->assertViewHas('canManageBilling', fn ($flag) => $flag === $manage)
                    ->assertDontSeeText('switch industry preset')
                    ->assertSeeText($manage ? 'Manage POS Features for this Company' : 'View POS Features for this Company')
                    ->assertDontSeeText($manage ? 'View POS Features for this Company' : 'Manage POS Features for this Company');
                // The extras badge has the same URL. Match the actual action by its own text.
                $doc = new \DOMDocument();
                $this->assertTrue($doc->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
                $links = (new \DOMXPath($doc))->query(
                    '//a[normalize-space(.)="Open Override Panel" or normalize-space(.)="View POS Features"]'
                );
                $this->assertSame(1, $links->length);
                $link = $links->item(0);
                $this->assertSame($label, trim($link->textContent));
                $this->assertSame($path, $link->getAttribute('href'));
                $panel = $this->get($link->getAttribute('href'))->assertOk()
                    ->assertViewIs('admin.company-pos-features')
                    ->assertViewHas('company', fn ($row) => (string) $row->id === (string) $id)
                    ->assertViewHas('canManageBilling', fn ($flag) => $flag === $manage)
                    ->assertViewHas('isSuperAdmin', fn ($flag) => $flag === $owner);
                if ($manage) {
                    $page->assertSeeText('Manage modules and UI density. Only super admins can change the industry preset.')
                        ->assertDontSeeText('This panel is read-only for your account.');
                    $panel->assertSee('action="'.$path.'"', false)->assertSee('Save Override')
                        ->assertDontSeeText('POS feature configuration is read-only for this account.');
                } else {
                    $page->assertSeeText('Review the industry preset, modules and extras. This panel is read-only for your account.')
                        ->assertDontSeeText('Manage modules and UI density.')
                        ->assertDontSee('action="'.$company.'/change-plan"', false)
                        ->assertDontSee('action="'.$company.'/update-limits"', false);
                    $panel->assertSeeText('POS feature configuration is read-only for this account.')
                        ->assertSeeText('Current module state')->assertDontSee('Save Override')
                        ->assertDontSee('action="'.$path, false)
                        ->assertDontSee('name="pos_ui_density"', false);
                }
                if ($owner) {
                    $panel->assertSee('name="business_category"', false);
                } else {
                    $panel->assertDontSee('name="business_category"', false);
                    if ($manage) {
                        $panel->assertSeeText('Only a super admin can change the industry preset.');
                    }
                }
            }
        };

        foreach (['viewer', 'support', 'unknown_role', 'admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin');
            $check($role);
        }

        $actor = $this->admin('super_admin');
        $this->actingAs($actor, 'admin');
        $check('super_admin');
        // Retain the cached owner object and session while the persisted role changes.
        foreach (['admin', 'support'] as $downgrade) {
            DB::table('admin_users')->where('id', $actor->id)->update(['role' => $downgrade]);
            $check($downgrade);
            $this->assertAuthenticatedAs($actor, 'admin');
        }
    }

    public function test_existing_admin_and_owner_billing_authority_is_preserved(): void
    {
        foreach (['admin', 'super_admin'] as $role) {
            $sub = $this->paid();
            $pricingProduct = $this->actionablePricingProduct($sub);
            $this->actingAs($this->admin($role), 'admin');
            $this->post('/admin/subscriptions/'.$sub->id.'/toggle')->assertRedirect();
            $this->assertFalse((bool) $sub->fresh()->active);
            $this->get('/admin/company/'.$sub->company_id)->assertOk()
                ->assertDontSee('Legacy company history is read-only for this account.')
                ->assertSee('/admin/company/'.$sub->company_id.'/change-plan', false);
            $this->get('/admin/company/'.$sub->company_id.'/pos-features')->assertOk()
                ->assertDontSee('POS feature configuration is read-only for this account.')
                ->assertSee('/admin/company/'.$sub->company_id.'/pos-features', false)
                ->assertSee('Save Override');
            $this->get('/admin/sales')->assertOk()
                ->assertDontSee('Sale history is read-only for this account.')
                ->assertSee('action="'.route('saas.admin.sales.store').'"', false);
            $this->get('/admin/consultants')->assertOk()
                ->assertDontSee('Consultant, link and payout history is read-only for this account.')
                ->assertSee('action="'.route('saas.admin.consultants.min-payout').'"', false);
            $this->get('/admin/pricing/suggestions')->assertOk()
                ->assertDontSee('Pricing evidence and suggestions are read-only for this account.')
                ->assertSee('action="/admin/pricing/apply/'.$pricingProduct->id.'"', false);
        }
    }

    public function test_read_only_company_detail_redacts_machine_keys_and_all_write_controls(): void
    {
        $sub = $this->paid();
        $company = Company::findOrFail($sub->company_id);
        $machineKey = 'tnk_synthetic_secret_machine_key';
        $company->forceFill([
            'product_type' => 'fbrpos',
            'agent_api_key' => $machineKey,
            'agent_enabled' => true,
            'fbr_access_code' => \Illuminate\Support\Facades\Crypt::encryptString('SYNTHETIC-ACCESS-CODE'),
        ])->saveQuietly();

        $this->actingAs($this->admin('viewer'), 'admin')
            ->get('/admin/companies/'.$company->id)->assertOk()
            ->assertSee('Restricted to super administrator')
            ->assertDontSee($machineKey)
            ->assertDontSee('>Reveal<', false)
            ->assertDontSee('action="'.route('saas.admin.companies.impersonate', $company->id).'"', false)
            ->assertDontSee('action="'.route('saas.admin.companies.aiPages', $company->id).'"', false)
            ->assertDontSee('action="'.route('saas.admin.companies.cloneProduct', $company->id).'"', false)
            ->assertDontSee('action="'.route('saas.admin.companies.resetPassword', $company->id).'"', false);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->postJson('/admin/companies/'.$company->id.'/reveal-access-code')
            ->assertOk()->assertJson(['code' => 'SYNTHETIC-ACCESS-CODE']);
    }

    public function test_existing_administrator_can_create_a_fictional_company_user(): void
    {
        $sub = $this->paid();
        $this->actingAs($this->admin('admin'), 'admin')
            ->post('/admin/all-users', [
                'name' => 'Fictional retained viewer',
                'email' => 'fictional-retained-viewer@example.test',
                'password' => 'SyntheticOnly123!',
                'role' => 'viewer',
                'company_id' => $sub->company_id,
            ])->assertRedirect('/admin/all-users');

        $this->assertDatabaseHas('users', [
            'company_id' => $sub->company_id,
            'email' => 'fictional-retained-viewer@example.test',
            'role' => 'viewer',
        ]);
    }
}
