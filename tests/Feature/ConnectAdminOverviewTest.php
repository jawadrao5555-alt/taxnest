<?php

namespace Tests\Feature;

use App\Http\Middleware\ReadOnlyImpersonation;
use App\Models\AdminUser;
use App\Models\Company;
use App\Services\PosTaxIntegrationEndpoints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class ConnectAdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/taxnest-connect';

    public function test_di_readiness_shows_only_saved_company_scope_without_send_or_credential_disclosure(): void
    {
        $company = Company::create([
            'name' => 'Fictional DI setup', 'ntn' => '4000090', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $other = Company::create(['name' => 'Other company', 'ntn' => '4000091', 'product_type' => 'pos']);
        $company->forceFill([
            'fbr_environment' => 'production',
            'fbr_production_token' => 'synthetic-credential-must-not-render',
            'fbr_production_url' => 'https://example.test/private-endpoint',
            'token_expiry_date' => now('Asia/Karachi')->subDay()->toDateString(),
        ])->save();
        foreach ([[$company, 'Active DI branch', true], [$company, 'Inactive DI branch', false], [$other, 'Foreign branch', true]] as [$owner, $name, $active]) {
            DB::table('branches')->insert(['company_id' => $owner->id, 'name' => $name, 'is_active' => $active]);
        }

        \Illuminate\Support\Facades\Http::fake();
        $url = route('saas.admin.connect-di-readiness', $company);
        $this->get($url)->assertRedirect();
        $this->actingAs($this->admin('admin'), 'admin')->get($url)->assertForbidden();
        $this->actingAs($this->admin('super_admin'), 'admin')->get($url)->assertOk()
            ->assertViewHas('checks', [
                'Approved and active DI company' => true,
                'Active branch available' => true,
                'Native DI environment set to production' => true,
                'Official FBR production endpoint' => false,
                'FBR production credential on file' => true,
                'Saved token expiry has not passed' => false,
            ])
            ->assertSee('Active DI branch')->assertDontSee('Inactive DI branch')->assertDontSee('Foreign branch')
            ->assertDontSee('synthetic-credential-must-not-render')->assertDontSee('private-endpoint')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->getJson(route('saas.admin.connect-di-readiness', $other))->assertNotFound();
        $this->postJson($url)->assertStatus(405);
        foreach ([null, PosTaxIntegrationEndpoints::url('di', 'production'), PosTaxIntegrationEndpoints::url('di', 'sandbox')] as $endpoint) {
            $company->forceFill(['fbr_production_url' => $endpoint])->save();
            $this->get($url)->assertOk()->assertViewHas('checks', fn (array $checks): bool =>
                $checks['Official FBR production endpoint'] === ($endpoint !== PosTaxIntegrationEndpoints::url('di', 'sandbox')));
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_di_readiness_reports_only_the_selected_company_purchase_scope(): void
    {
        $company = Company::create([
            'name' => 'Eligible fictional DI installation', 'ntn' => '4000092', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $other = Company::create([
            'name' => 'Ineligible fictional DI installation', 'ntn' => '4000093', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $this->app->instance('env', 'production');
        $url = route('saas.admin.connect-di-readiness', $company);
        $admin = $this->admin('super_admin');
        \Illuminate\Support\Facades\Http::fake();
        config([
            'taxnest-connect-billing.production_purchase_enabled' => false,
            'taxnest-connect-billing.production_purchase_company_ids' => $company->id.',987654321012',
        ]);

        $this->actingAs($admin, 'admin')->get($url)->assertOk()
            ->assertViewHas('purchaseScopeEligible', false);
        config(['taxnest-connect-billing.production_purchase_enabled' => true]);
        $this->get($url)->assertOk()->assertViewHas('purchaseScopeEligible', true)
            ->assertSee('Eligible for controlled purchase rollout')
            ->assertSee('Production purchases, subscription activation and invoice submission are not enabled here.')
            ->assertDontSee('987654321012')->assertDontSee($other->name);
        $this->get(route('saas.admin.connect-di-readiness', $other))->assertOk()
            ->assertViewHas('purchaseScopeEligible', false);
        $this->postJson($url)->assertStatus(405);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
        $this->assertDatabaseCount('payment_proofs', 0);
    }

    public function test_di_readiness_checks_only_an_explicitly_reviewed_mapping_for_each_active_branch(): void
    {
        $company = Company::create([
            'name' => 'Fictional DI seller', 'ntn' => '4010000', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active', 'province' => 'Punjab', 'address' => 'Synthetic address',
        ]);
        $other = Company::create(['name' => 'Other fictional seller', 'ntn' => '4010001', 'product_type' => 'di']);
        $branches = [];
        foreach (['Reviewed', 'Missing', 'Wrong seller', 'Wrong rate', 'No review', 'Foreign'] as $name) {
            $branches[$name] = DB::table('branches')->insertGetId([
                'company_id' => $name === 'Foreign' ? $other->id : $company->id, 'name' => $name, 'is_active' => true, 'province' => 'Sindh',
            ]);
        }
        $profile = [
            'review_reference' => 'INTERNAL-REVIEW-EXAMPLE',
            'seller_tax_id' => '4010000', 'seller_name' => 'Fictional DI seller', 'seller_address' => 'Synthetic address', 'seller_province' => 'Sindh',
            'items' => ['CODE' => ['hs_code' => '2523.2900', 'description' => 'Confidential test item',
                'default_uom' => 'Numbers, pieces, units', 'schedule_type' => 'standard', 'tax_rate' => '18.00']],
        ];
        $wrongRate = $profile;
        $wrongRate['items']['CODE']['tax_rate'] = '17.00';
        config(['taxnest-connect.di_production_profiles' => [
            $company->id => [
                $branches['Reviewed'] => $profile,
                $branches['Wrong seller'] => array_replace($profile, ['seller_province' => 'Punjab']),
                $branches['Wrong rate'] => $wrongRate,
                $branches['No review'] => array_replace($profile, ['review_reference' => null]),
                $branches['Foreign'] => $profile,
            ],
            $other->id => [$branches['Missing'] => $profile],
        ]]);
        \Illuminate\Support\Facades\Http::fake();
        $url = route('saas.admin.connect-di-readiness', $company);
        $this->actingAs($this->admin('super_admin'), 'admin')->get($url)->assertOk()
            ->assertViewHas('profileReady', [
                $branches['Missing'] => false,
                $branches['No review'] => false,
                $branches['Reviewed'] => true,
                $branches['Wrong rate'] => false,
                $branches['Wrong seller'] => false,
            ])
            ->assertDontSee('INTERNAL-REVIEW-EXAMPLE')->assertDontSee('Confidential test item')->assertDontSee('Foreign');
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_only_the_super_admin_guard_can_use_the_connect_overview(): void
    {
        $this->get(self::URL)->assertRedirect();
        config(['taxnest-connect.enabled' => true]);
        $this->actingAs($this->admin('admin'), 'admin')->get(self::URL)->assertForbidden();
        // Exercise the controller's additional guard directly; the global guard
        // ordinarily removes this deliberately synthetic impersonation session.
        $this->withoutMiddleware(ReadOnlyImpersonation::class);
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->withSession(['impersonation' => ['readonly' => true]])->get(self::URL)->assertForbidden();
        $this->withSession(['impersonation' => ['readonly' => false]])->get(self::URL)->assertForbidden();
    }

    public function test_overview_is_default_off_even_for_super_admin_and_cannot_mutate(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        $this->get(self::URL)->assertRedirect('/admin/dashboard');
        $this->getJson(self::URL)->assertNotFound();
        config(['taxnest-connect.enabled' => true]);
        $this->postJson(self::URL)->assertStatus(405);
    }

    public function test_overview_handles_missing_foundation_without_leaking_data(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        config(['taxnest-connect.enabled' => true]);
        $expectedMessage = Schema::hasTable('connect_api_grants') && Schema::hasTable('connect_invoice_inbox')
            ? 'Invoice inbox'
            : 'Connect foundation migrations are not available.';
        $response = $this->get(self::URL)->assertOk()->assertSee($expectedMessage)
            ->assertSee('Sandbox records only.')
            ->assertDontSee('token_hash')->assertDontSee('payload_encrypted')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $headers = $response->baseResponse->headers;
        $this->assertTrue($headers->hasCacheControlDirective('private'));
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($headers->hasCacheControlDirective('no-cache'));
        $this->assertTrue($headers->hasCacheControlDirective('must-revalidate'));
        $this->getJson(self::URL.'?branch=7')->assertUnprocessable()->assertJsonValidationErrors('company');
    }

    public function test_overview_excludes_production_and_mismatched_scopes_and_redacts_payloads(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        config(['taxnest-connect.enabled' => true]);

        // The module may be tested before #501 merges. Supply the narrow
        // read contract only when the real foundation migrations are absent.
        $this->fixtureTables();
        $a = Company::create(['name' => 'Synthetic A', 'ntn' => '4000001', 'product_type' => 'erps'])->id;
        $b = Company::create(['name' => 'Synthetic B', 'ntn' => '4000002', 'product_type' => 'erps'])->id;
        $branchA = DB::table('branches')->insertGetId(['company_id' => $a, 'name' => 'Synthetic A branch', 'code' => 'QA-A', 'is_active' => true]);
        $branchB = DB::table('branches')->insertGetId(['company_id' => $b, 'name' => 'Synthetic B branch', 'code' => 'QA-B', 'is_active' => true]);

        foreach ([
            [$a, $branchA, 'sandbox', 'fbr_pos', 'received'],
            [$b, $branchB, 'sandbox', 'pra_eims', 'received'],
            [$a, $branchB, 'sandbox', 'wrong_scope', 'received'],
            [$a, $branchA, 'production', 'prod_only', 'received'],
        ] as [$company, $branch, $environment, $service, $status]) {
            $scope = ['company_id' => $company, 'branch_id' => $branch, 'environment' => $environment, 'service' => $service];
            DB::table('connect_api_grants')->insert($scope + ['token_hash' => hash('sha256', $service)]);
            DB::table('connect_invoice_inbox')->insert($scope + [
                'reference' => (string) \Illuminate\Support\Str::uuid(),
                'identity_hash' => hash('sha256', 'identity-'.$service),
                'payload_hash' => hash('sha256', 'payload-'.$service),
                'payload_encrypted' => 'Synthetic private payload',
                'status' => $status,
            ]);
        }

        $this->get(self::URL)->assertOk()
            ->assertSee('fbr_pos / received: 1')->assertSee('pra_eims / received: 1')
            ->assertDontSee('wrong_scope')->assertDontSee('prod_only')
            ->assertDontSee(hash('sha256', 'fbr_pos'))->assertDontSee('Synthetic private payload');
        $this->get(self::URL.'?company='.$a.'&branch='.$branchA)->assertOk()
            ->assertSee('fbr_pos: 1 with a current key / 1 recorded grants')
            ->assertSee('fbr_pos / received: 1')->assertDontSee('pra_eims');
        $this->get(self::URL.'?company='.$a.'&branch='.$branchB)->assertOk()
            ->assertSee('No sandbox credentials in this scope.')
            ->assertSee('No sandbox invoices in this scope.');
        $this->assertDatabaseCount('connect_invoice_inbox', 4);
        $this->assertDatabaseCount('connect_api_grants', 4);
    }

    public function test_key_controls_follow_canonical_route_and_branch_eligibility(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        config(['taxnest-connect.enabled' => true]);
        $this->fixtureTables();

        $company = Company::create([
            'name' => 'Synthetic Connect Lab', 'ntn' => '4000003', 'product_type' => 'erps',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic Key Branch', 'code' => 'QA-KEY', 'is_active' => true,
        ]);
        $scopeUrl = self::URL.'?company='.$company->id.'&branch='.$branch;
        $canonical = Route::has('connect.admin.credential');
        if (!$canonical) {
            $this->get($scopeUrl)->assertOk()->assertDontSee('Issue sandbox key');
            // Validate UI binding without implementing a second key engine.
            Route::post('/fixture/connect/{company}/{branch}/{action}', fn () => abort(501))
                ->name('connect.admin.credential');
            Route::getRoutes()->refreshNameLookups();
        }

        $params = ['company' => $company->id, 'branch' => $branch];
        $this->get($scopeUrl)->assertOk()->assertSee('Issue sandbox key')->assertDontSee('Rotate sandbox key')
            ->assertSee(route('connect.admin.credential', $params + ['action' => 'issue']));
        $this->assertDatabaseCount('connect_api_grants', 0);
        if ($canonical) {
            $issued = $this->postJson(route('connect.admin.credential', $params + ['action' => 'issue']))
                ->assertOk()->assertJsonPath('status', 'issued');
            $this->assertTrue($issued->baseResponse->headers->hasCacheControlDirective('no-store'));
            $hash = hash('sha256', $issued->json('token'));
            $this->assertDatabaseHas('connect_api_grants', ['token_hash' => $hash, 'generation' => 1]);
        } else {
            $hash = hash('sha256', 'synthetic-not-a-real-key');
            DB::table('connect_api_grants')->insert([
                'company_id' => $company->id, 'branch_id' => $branch, 'environment' => 'sandbox',
                'service' => 'fbr_pos', 'token_hash' => $hash,
            ]);
        }
        $this->get($scopeUrl)->assertOk()->assertSee('Rotate sandbox key')->assertSee('Revoke sandbox key')
            ->assertDontSee('Issue sandbox key')->assertDontSee($hash)
            ->assertSee(route('connect.admin.credential', $params + ['action' => 'rotate']))
            ->assertSee(route('connect.admin.credential', $params + ['action' => 'revoke']));
        if ($canonical) {
            $rotated = $this->postJson(route('connect.admin.credential', $params + ['action' => 'rotate']))
                ->assertOk()->assertJsonPath('status', 'issued');
            $this->assertTrue($rotated->baseResponse->headers->hasCacheControlDirective('no-store'));
            $this->assertDatabaseMissing('connect_api_grants', ['token_hash' => $hash]);
            $hash = hash('sha256', $rotated->json('token'));
            $this->assertDatabaseHas('connect_api_grants', ['token_hash' => $hash, 'generation' => 2]);
        }
        DB::table('branches')->where('id', $branch)->update(['is_active' => false]);
        $this->get($scopeUrl)->assertOk()->assertSee('Revoke sandbox key')->assertDontSee('Rotate sandbox key');
        $this->get(self::URL.'?company=99999999&branch='.$branch)->assertOk()->assertDontSee('Revoke sandbox key');
        $this->assertDatabaseHas('connect_api_grants', ['token_hash' => $hash]);
        if ($canonical) {
            $this->postJson(route('connect.admin.credential', $params + ['action' => 'revoke']))
                ->assertOk()->assertJson(['status' => 'revoked', 'token' => null]);
            $this->assertDatabaseHas('connect_api_grants', ['token_hash' => null, 'generation' => 3]);
        }
    }

    public function test_lab_pilot_check_is_read_only_and_requires_a_matching_branch(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        config(['taxnest-connect.enabled' => true, 'taxnest-connect.lab_ims_pilot' => false]);
        $this->fixtureTables();
        $lab = Company::create([
            'name' => 'Fictional Lab IMS', 'ntn' => '4000004', 'product_type' => 'erps',
            'erps_vertical' => 'health', 'health_org_type' => 'lab',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $other = Company::create(['name' => 'Fictional Other', 'ntn' => '4000005', 'product_type' => 'erps']);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $lab->id, 'name' => 'Sandbox Lab Branch', 'code' => 'QA-IMS', 'is_active' => true,
        ]);
        $foreignBranch = DB::table('branches')->insertGetId([
            'company_id' => $other->id, 'name' => 'Foreign Branch', 'code' => 'QA-FGN', 'is_active' => true,
        ]);
        $scope = self::URL.'?company='.$lab->id.'&branch=';
        $this->get($scope.$branch)->assertOk()->assertSee('Connect Lab IMS pilot is OFF.');
        config(['taxnest-connect.lab_ims_pilot' => true]);
        $this->get($scope.$branch)->assertOk()->assertSee('No reviewed Lab IMS sandbox transport for this branch.')
            ->assertDontSee('Reviewed sandbox transport found.');
        config(['lab-ims.sandbox_enabled' => true]);
        $this->get($scope.$branch)->assertOk()->assertSee('No enabled Desktop Agent is paired for this Lab company.');
        $lab->forceFill(['agent_enabled' => true, 'agent_api_key' => 'fictional-lab-key'])->save();
        $this->get($scope.$branch)->assertOk()
            ->assertSee('Check the sandbox POS ID, branch route and reviewed device proof.')
            ->assertDontSee('fictional-lab-key');
        $this->get($scope.$foreignBranch)->assertOk()->assertDontSee('Lab IMS setup check')->assertDontSee('Foreign Branch');
        $this->assertDatabaseCount('connect_api_grants', 0);
        $device = 'synthetic-reviewed-lab-agent';
        $lab->forceFill([
            'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => true,
            'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => 'sandbox',
        ])->save();
        DB::table('lab_ims_onboarding_requests')->insert([
            'company_id' => $lab->id, 'branch_id' => $branch, 'setup_case' => 'SYNTHETIC-PREFLIGHT',
            'authorized_environment' => 'sandbox',
        ]);
        DB::table('pos_agent_devices')->insert(['company_id' => $lab->id, 'device_uid' => $device]);
        DB::table('fbr_pos_identities')->insert([
            'company_id' => $lab->id, 'branch_id' => $branch, 'terminal_id' => 0,
            'pos_id' => '991729', 'device_uid' => $device,
        ]);
        DB::table('reviewed_device_proofs')->insert([
            'company_id' => $lab->id, 'device_uid' => $device, 'pos_id' => '991729',
            'environment' => 'sandbox', 'action' => 'approve', 'actor_id' => auth('admin')->id(),
            'evidence_reference' => 'Synthetic review only', 'evidence_sha256' => str_repeat('a', 64),
            'review_note' => 'Fictional setup', 'created_at' => now(),
        ]);
        config(['lab-ims-vendor.fiscal.sandbox_enabled' => true]);
        $this->get($scope.$branch)->assertOk()->assertSee('needs an exclusive Lab vendor sandbox route');
        config(['lab-ims-vendor.fiscal.sandbox_enabled' => false]);
        $this->get($scope.$branch)->assertOk()->assertSee('No approved service mapping');
        config(['taxnest-connect.lab_service_maps' => [$lab->id => [$branch => [
            'QA-SVC' => ['pct' => '99172901', 'rate' => '0.00', 'name' => 'Fictional test service'],
        ]]]]);
        $this->get($scope.$branch)->assertOk()->assertSee('Issue a scoped Connect sandbox key');
        $secret = $this->postJson(route('connect.admin.credential', [
            'company' => $lab->id, 'branch' => $branch, 'action' => 'issue',
        ]))->assertOk()->json('token');
        $this->get($scope.$branch)->assertOk()->assertSee('This does not authorize Connect dispatch or prove fiscal acceptance.')
            ->assertDontSee($device)->assertDontSee($secret)->assertDontSee('99172901');
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
    }

    public function test_workspace_navigation_follows_runtime_flags_and_matching_company_branch(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        config(['taxnest-connect.enabled' => true]);
        $company = Company::create(['name' => 'Navigation fixture', 'ntn' => '4000010', 'product_type' => 'erps',
            'status' => 'approved', 'company_status' => 'active']);
        $other = Company::create(['name' => 'Independent fixture', 'ntn' => '4000011', 'product_type' => 'erps']);
        $id = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'A', 'code' => 'NV1', 'is_active' => true]);
        $foreign = DB::table('branches')->insertGetId(['company_id' => $other->id, 'name' => 'B', 'code' => 'NV2', 'is_active' => true]);
        $url = self::URL.'?company='.$company->id.'&branch=';
        $this->get($url.$id)->assertOk()->assertDontSee('aria-label="Connect workspaces"', false);
        config(['taxnest-connect-billing.enabled' => true, 'connect-developer.sandbox_management' => true,
            'taxnest-connect-domains.enabled' => true, 'taxnest-connect-partner.enabled' => true,
            'taxnest-connect-partner.reseller_sandbox' => true, 'taxnest-connect-branding.receipts_enabled' => true]);
        $this->get($url.$id)->assertOk()->assertSee(route('admin.connect.billing.quotes.manage', $company->id))
            ->assertSee(route('admin.connect.domains.index', [$company->id, $id]))
            ->assertSee(route('connect.developer.workspace.admin.index'))->assertSee(route('connect.reseller.admin'))
            ->assertDontSee('Review receipt logos');
        $this->get($url.$foreign)->assertOk()->assertDontSee('Negotiated quotes and purchase review')->assertDontSee('Custom domain enrollment');
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->get($url.$id)->assertOk()->assertDontSee('aria-label="Connect workspaces"', false);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    private function fixtureTables(): void
    {
        $scope = static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('environment');
            $table->string('service');
        };

        if (!Schema::hasTable('connect_api_grants')) {
            Schema::create('connect_api_grants', function (Blueprint $table) use ($scope): void {
                $scope($table);
                $table->string('token_hash')->nullable();
            });
        }
        if (!Schema::hasTable('connect_invoice_inbox')) {
            Schema::create('connect_invoice_inbox', function (Blueprint $table) use ($scope): void {
                $scope($table);
                $table->uuid('reference');
                $table->string('identity_hash');
                $table->string('payload_hash');
                $table->text('payload_encrypted');
                $table->string('status');
            });
        }
    }

    private function admin(string $role): AdminUser
    {
        return AdminUser::create([
            'name' => 'Fictional Connect operator',
            'email' => $role.'-connect-overview@example.test',
            'password' => 'synthetic-only-password',
            'role' => $role,
        ]);
    }
}
