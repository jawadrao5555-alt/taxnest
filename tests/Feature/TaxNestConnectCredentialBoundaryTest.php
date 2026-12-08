<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaxNestConnectCredentialBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_scoped_agent_and_connect_bearer_credentials_are_not_interchangeable(): void
    {
        Http::fake();
        config([
            'taxnest-connect.enabled' => true,
            'taxnest-connect.lab_ims_pilot' => false,
            'lab-ims.sandbox_enabled' => false,
            'lab-ims-vendor.fiscal.sandbox_enabled' => false,
        ]);

        $agentToken = 'synthetic-agent-'.Str::random(48);
        $device = (string) Str::uuid();
        $company = Company::create([
            'name' => 'Synthetic Credential Boundary Lab', 'ntn' => '9990716',
            'product_type' => 'erps', 'health_org_type' => 'lab', 'erps_vertical' => 'health',
            'status' => 'approved', 'company_status' => 'active', 'agent_enabled' => true,
            'fbr_reporting_enabled' => false,
        ]);
        DB::table('companies')->where('id', $company->id)->update([
            'agent_api_key' => $agentToken,
            'agent_api_key_hash' => hash('sha256', $agentToken),
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic Branch',
            'code' => 'QB1', 'is_active' => true,
        ]);
        $admin = AdminUser::create([
            'name' => 'Synthetic Credential Reviewer', 'email' => 'qa-connect-boundary@example.test',
            'password' => 'fictional-only', 'role' => 'super_admin',
        ]);
        $connectToken = $this->actingAs($admin, 'admin')
            ->postJson("/admin/companies/{$company->id}/branches/{$branch}/connect/sandbox/credential/issue")
            ->assertOk()->json('token');
        $this->assertIsString($connectToken);
        auth('admin')->forgetUser();

        $bearer = static fn (string $token) => ['Authorization' => 'Bearer '.$token];
        $connect = '/api/connect/v1/capabilities';
        $agent = '/api/agent/pending-invoices?device_uid='.$device;

        // Positive controls: both valid credentials work in their own lane.
        $this->getJson($connect, $bearer($connectToken))->assertOk()
            ->assertJsonPath('fiscal_dispatch', 'off')
            ->assertJsonPath('receipt_status_contract.sandbox_commercial_metering_eligible', false);
        $this->getJson($agent, $bearer($agentToken))->assertOk()->assertJsonPath('count', 0);

        // A valid credential for the same company must not cross to the other lane.
        $this->getJson($agent, $bearer($connectToken))->assertUnauthorized();
        $this->getJson($connect, $bearer($agentToken))->assertUnauthorized();
        $this->postJson('/api/connect/v1/invoices', [], $bearer($agentToken))->assertUnauthorized();

        // Fail closed even if a Connect credential is accidentally copied into
        // the Agent key columns: the reserved namespace must never authenticate
        // on /api/agent through either supported header.
        DB::table('companies')->where('id', $company->id)->update([
            'agent_api_key' => $connectToken,
            'agent_api_key_hash' => hash('sha256', $connectToken),
        ]);
        $this->getJson($agent, $bearer($connectToken))->assertUnauthorized();
        $this->getJson($agent, ['X-Agent-Key' => $connectToken])->assertUnauthorized();
        $this->getJson($connect, $bearer($connectToken))->assertOk();

        $this->app->instance('env', 'production');
        try {
            $this->getJson($connect, $bearer($connectToken))->assertOk()
                ->assertJsonPath('intake_only_supported', false)->assertJsonPath('intake_only_ready', false)
                ->assertJsonPath('ims_preview_supported', false)->assertJsonPath('ims_submission_supported', false)
                ->assertJsonPath('external_invoice_recovery_supported', true);
            $this->postJson('/api/connect/v1/invoices', [], $bearer($connectToken) + ['X-Connect-Mode' => 'ims-preview'])->assertNotFound();
        } finally {
            $this->app->instance('env', 'testing');
        }
        $row = DB::table('connect_api_grants')->where('token_hash', hash('sha256', $connectToken));
        $row->update(['generation' => 0]);
        $this->getJson($connect, $bearer($connectToken))->assertUnauthorized();
        $row->update(['generation' => 1]);
        DB::table('branches')->where('id', $branch)->update(['is_active' => false]);
        $this->getJson($connect, $bearer($connectToken))->assertUnauthorized();
        $this->actingAs($admin, 'admin')
            ->postJson("/admin/companies/{$company->id}/branches/{$branch}/connect/sandbox/credential/rotate")->assertForbidden();
        self::assertSame(1, (int) $row->value('generation'));
        foreach (['connect_invoice_inbox', 'connect_ims_links', 'lab_ims_dispatch_links', 'fbr_pos_transactions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }
}
