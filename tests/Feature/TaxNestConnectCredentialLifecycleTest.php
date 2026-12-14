<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\HealthAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class TaxNestConnectCredentialLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/connect/v1';
    private const READINESS = '/connect/developer/lab-sandbox';
    private const EXTERNAL_ID = 'DEMO-CONNECT-LIFECYCLE-001';

    public function test_admin_credential_lifecycle_and_owner_readiness_use_the_same_scoped_intake(): void
    {
        Http::preventStrayRequests();
        $this->withoutVite();
        config([
            'taxnest-connect.enabled' => true,
            'taxnest-connect.lab_ims_pilot' => false,
            'connect-developer.preview' => true,
            'lab-ims.sandbox_enabled' => false,
            'lab-ims-vendor.fiscal.sandbox_enabled' => false,
        ]);

        $company = Company::create([
            'name' => 'Synthetic Connect Lab', 'ntn' => '9991501', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'company_status' => 'active',
        ]);
        $owner = User::create([
            'company_id' => $company->id, 'name' => 'Synthetic Lab Owner',
            'email' => 'qa-connect-owner@example.test', 'password' => 'fictional-only',
            'health_role' => HealthAccessService::ROLE_OWNER, 'is_active' => true,
        ]);
        $admin = AdminUser::create([
            'name' => 'Synthetic Platform Admin', 'email' => 'qa-connect-admin@example.test',
            'password' => 'fictional-only', 'role' => 'super_admin',
        ]);

        $branch = $this->branch($company, 'Synthetic intake branch', 'CQL1');
        $other = $this->branch($company, 'Synthetic separate branch', 'CQL2');
        $credential = "/admin/companies/{$company->id}/branches/{$branch}/connect/sandbox/credential/";
        $otherCredential = "/admin/companies/{$company->id}/branches/{$other}/connect/sandbox/credential/";
        $this->actingAs($owner, 'health')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->get(self::READINESS)->assertOk()->assertSee('Sandbox intake not configured for this branch.');
        $this->actingAs($admin, 'admin');
        $overview = "/admin/taxnest-connect?company={$company->id}&branch={$branch}";
        $this->assertPrivateResponse($this->get($overview)->assertOk()
            ->assertSee($credential.'issue')->assertDontSee($credential.'rotate'));
        $issued = $this->postJson($credential.'issue')->assertOk()->assertJsonPath('status', 'issued');
        $this->assertPrivateResponse($issued);
        $token = $issued->json('token');
        $this->assertTrue(is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token) === 1);
        $this->assertDatabaseHas('connect_api_grants', [
            'company_id' => $company->id, 'branch_id' => $branch, 'token_hash' => hash('sha256', $token),
        ]);
        $this->assertDatabaseMissing('connect_api_grants', ['token_hash' => $token]);
        $activeOverview = $this->get($overview)->assertOk()
            ->assertSee($credential.'rotate')->assertSee($credential.'revoke')->assertDontSee($credential.'issue');
        $this->assertTrue(! str_contains($activeOverview->getContent(), $token), 'Admin overview must not expose a saved credential.');

        $this->actingAs($owner, 'health')->withSession([BranchContextService::SESSION_KEY => $branch]);
        $ready = $this->get(self::READINESS)->assertOk()->assertSee('Sandbox API credential active for this branch.')
            ->assertSee('Fiscal dispatch is OFF.')->assertDontSee('Synthetic separate branch');
        $this->assertPrivateResponse($ready);
        $this->assertTrue(! str_contains($ready->getContent(), $token), 'Readiness must not expose an API credential.');

        $headers = $this->vendorHeaders($token);
        $this->getJson(self::API.'/capabilities', $headers)->assertOk()
            ->assertJsonPath('fiscal_dispatch', 'off')->assertJsonPath('intake_only_ready', true)
            ->assertJsonPath('production_supported', false)
            ->assertJsonPath('receipt_status_contract.uncertain_result.recovery_method', 'GET');
        $body = [
            'external_invoice_id' => self::EXTERNAL_ID, 'issued_at' => now()->toIso8601String(), 'currency' => 'PKR',
            'lines' => [['service_code' => 'SYNTHETIC-QA', 'quantity' => '1.000', 'unit_price' => '100.00',
                'discount_amount' => '0.00', 'tax_amount' => '0.00', 'line_total' => '100.00']],
            'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00',
            'invoice_total' => '100.00', 'received_amount' => '100.00', 'payment_method' => 'cash',
        ];
        $submitted = $this->postJson(self::API.'/invoices', $body, $headers)->assertAccepted();
        $reference = $submitted->json('reference');
        $this->assertIsString($reference);
        $expected = [
            'reference' => $reference, 'environment' => 'sandbox', 'service' => 'fbr_pos',
            'status' => 'received', 'fiscal_number' => null, 'qr_payload' => null,
            'central_verification' => 'unknown', 'reported' => false,
        ];
        $this->assertPrivateResponse($submitted->assertExactJson($expected));
        $this->postJson(self::API.'/invoices', $body, $headers)->assertAccepted()->assertExactJson($expected);
        $this->postJson(self::API.'/invoices', [...$body, 'payment_method' => 'card'], $headers)->assertConflict();
        $recovery = self::API.'/invoices/recovery';
        $this->assertPrivateResponse($this->getJson($recovery, $headers)->assertOk()->assertExactJson($expected));

        $this->actingAs($admin, 'admin');
        $otherToken = $this->postJson($otherCredential.'issue')->assertOk()->json('token');
        $this->getJson(self::API.'/invoices/'.$reference, $this->vendorHeaders($otherToken))->assertNotFound();
        $this->getJson($recovery, $this->vendorHeaders($otherToken))->assertNotFound()
            ->assertExactJson(['error' => 'Resource not found.']);
        $rotated = $this->postJson($credential.'rotate')->assertOk()->json('token');
        $this->assertTrue(is_string($rotated) && $token !== $rotated, 'Rotation must produce a different token.');
        $this->getJson($recovery, $headers)->assertUnauthorized();
        $this->postJson(self::API.'/invoices', $body, $headers)->assertUnauthorized();
        $newHeaders = $this->vendorHeaders($rotated);
        $this->getJson($recovery, $newHeaders)->assertOk()->assertExactJson($expected);
        $this->postJson(self::API.'/invoices', $body, $newHeaders)->assertAccepted()->assertExactJson($expected);

        $this->postJson($credential.'revoke')->assertOk()->assertExactJson(['status' => 'revoked', 'token' => null]);
        $this->getJson($recovery, $newHeaders)->assertUnauthorized();
        $this->getJson(self::API.'/capabilities', $newHeaders)->assertUnauthorized();
        $this->get($overview)->assertOk()->assertSee($credential.'issue')->assertDontSee($credential.'rotate');
        $this->actingAs($owner, 'health')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->get(self::READINESS)->assertOk()->assertSee('Sandbox intake not configured for this branch.');

        $this->assertDatabaseCount('connect_invoice_inbox', 1);
        $this->assertDatabaseHas('connect_invoice_inbox', [
            'company_id' => $company->id, 'branch_id' => $branch, 'reference' => $reference,
            'environment' => 'sandbox', 'service' => 'fbr_pos', 'dispatch_intended' => false,
        ]);
        foreach (['connect_ims_links', 'lab_ims_dispatch_links', 'fbr_pos_transactions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }

    private function branch(Company $company, string $name, string $code): int
    {
        return DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => $name, 'code' => $code, 'is_active' => true,
        ]);
    }

    private function vendorHeaders(string $token): array
    {
        return [
            'Authorization' => 'Bearer '.$token, 'X-Connect-Mode' => 'intake-only',
            'X-Connect-External-Invoice-Id' => self::EXTERNAL_ID,
        ];
    }

    private function assertPrivateResponse(TestResponse $response): void
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
