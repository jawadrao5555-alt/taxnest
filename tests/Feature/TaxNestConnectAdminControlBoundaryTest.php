<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\TaxNestConnect\CustomDomainTxt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaxNestConnectAdminControlBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signed_in_super_admin_cannot_open_or_mutate_connect_controls_in_an_unapproved_runtime(): void
    {
        $this->exercise('production');
        $this->exercise('preproduction');
    }

    public function test_real_read_only_impersonation_denies_control_writes_with_all_flags_enabled(): void
    {
        $this->exercise('testing', impersonate: true);
    }

    private function exercise(string $environment, bool $impersonate = false): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        $this->app->bind(CustomDomainTxt::class, fn () => new class extends CustomDomainTxt {
            public function records(string $absoluteName): array
            {
                throw new \LogicException('A denied operation must not perform DNS verification.');
            }
        });
        $company = Company::create(['name' => 'QA control scope', 'ntn' => match ($environment) { 'production' => '9090411', 'preproduction' => '9090412', default => '9090413' },
            'status' => 'approved', 'company_status' => 'active', 'product_type' => 'di']);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'QA branch', 'code' => 'BOUNDARY', 'is_active' => true]);
        $admin = AdminUser::create(['name' => 'QA reviewer', 'email' => Str::uuid().'@example.test', 'password' => 'fixture', 'role' => 'super_admin']);
        $scope = ['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'qa-boundary',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp];
        DB::table('scoped_product_entitlements')->insert($scope);
        $session = ['_token' => Str::random(40)];
        if ($impersonate) {
            $this->actingAs(User::factory()->create(['company_id' => $company->id, 'is_active' => true]), 'web');
            $session['impersonation'] = ['guard' => 'web', 'admin_id' => $admin->id, 'company_id' => $company->id, 'readonly' => true];
        }
        $this->actingAs($admin, 'admin')->withSession($session);
        config(['connect-developer.sandbox_management' => true, 'taxnest-connect.enabled' => true,
            'taxnest-connect-partner.enabled' => true, 'taxnest-connect-partner.reseller_sandbox' => true,
            'taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.activation_enabled' => true,
            'taxnest-connect-billing.purchase_enabled' => true, 'taxnest-connect-billing.finance_enabled' => true,
            'taxnest-connect-branding.receipts_enabled' => true, 'taxnest-connect-domains.enabled' => true]);
        $this->app->detectEnvironment(fn () => $environment);
        $id = $company->id;
        $ref = (string) Str::uuid();
        $quotes = "/admin/connect/billing/companies/$id/quotes";
        $brand = "/admin/companies/$id/branches/$branch/connect/receipt-branding";
        $domains = "/admin/taxnest-connect/companies/$id/branches/$branch/domains";
        $developer = '/admin/connect/developer-requests';
        $reseller = '/admin/connect/resellers';
        $status = $impersonate ? 403 : 404;
        foreach ([$developer, $reseller, $quotes, $brand, $domains] as $url) {
            $this->getJson($url)->assertStatus($status);
        }
        foreach (["$developer/$ref/approve", "$reseller/1/profile/invite", $quotes,
            "$brand/$ref/approve", "$domains/1/verify"] as $url) {
            $this->postJson($url, ['_token' => $session['_token']])->assertStatus($status);
        }
        foreach (['connect_developer_requests', 'connect_reseller_events', 'connect_billing_quotes',
            'connect_usage_statements', 'connect_receipt_brand_versions', 'connect_custom_domains', 'connect_api_grants', 'connect_accepted_usage'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseHas('scoped_product_entitlements', $scope);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }
}
