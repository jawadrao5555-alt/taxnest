<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Services\LiveOps\ConnectInboxDiagnostics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ConnectInboxDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_evidence_is_branch_route_and_environment_scoped_and_never_exposes_payload_or_false_acceptance(): void
    {
        $company = Company::create(['name' => 'Fictional DI', 'ntn' => '4000191', 'product_type' => 'di']);
        $other = Company::create(['name' => 'Fictional POS', 'ntn' => '4000192', 'product_type' => 'pos']);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Primary', 'code' => 'CXOPS1', 'is_active' => true]);
        $sibling = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Sibling', 'code' => 'CXOPS2', 'is_active' => true]);
        $foreign = DB::table('branches')->insertGetId(['company_id' => $other->id, 'name' => 'Foreign', 'code' => 'CXOPS3', 'is_active' => true]);

        $add = static function ($tenant, $branchId, $service, $env, $status, $when): void {
            DB::table('connect_invoice_inbox')->insert([
                'company_id' => $tenant,
                'branch_id' => $branchId,
                'service' => $service,
                'environment' => $env,
                'status' => $status,
                'reference' => (string) Str::uuid(),
                'identity_hash' => hash('sha256', (string) Str::uuid()),
                'payload_hash' => hash('sha256', 'fixture'),
                'payload_encrypted' => 'fixture-never-display',
                'created_at' => $when,
                'updated_at' => $when,
            ]);
        };
        $add($company->id, $branch, 'fbr_di', 'production', 'queued', '2026-12-12 12:00:00');
        $add($company->id, $branch, 'fbr_di', 'production', 'accepted', '2026-12-12 13:00:00');
        $add($company->id, $branch, 'fbr_di', 'sandbox', 'received', '2026-12-12 14:00:00');
        $add($company->id, $branch, 'pra_eims', 'production', 'received', '2026-12-12 14:00:00');
        $add($company->id, $sibling, 'fbr_di', 'production', 'queued', '2026-12-12 14:00:00');
        $add($other->id, $foreign, 'fbr_di', 'production', 'queued', '2026-12-12 14:00:00');
        $add($company->id, $branch, 'fbr_di', 'production', 'queued', '2026-12-11 12:00:00');
        $add($company->id, $branch, 'fbr_pos', 'sandbox', 'queued', '2026-12-11 11:00:00');
        Http::fake();
        $day = CarbonImmutable::parse('2026-12-12', 'Asia/Karachi');
        $service = app(ConnectInboxDiagnostics::class);
        $result = $service->read($company->id, $branch, $day, $day);
        $byRoute = collect($result['routes'])->keyBy(fn ($r) => $r['service'].'/'.$r['environment']);
        self::assertSame('sampled', $result['state']);
        self::assertCount(6, $byRoute);
        self::assertSame(['received' => 0, 'queued' => 1, 'other_unverified' => 1], $byRoute['FBR DI/production']['counts']);
        self::assertSame('2026-12-12 12:00:00', $byRoute['FBR DI/production']['oldest_sampled_queue_entry_at']);
        self::assertSame(['received' => 1, 'queued' => 0, 'other_unverified' => 0], $byRoute['FBR DI/sandbox']['counts']);
        self::assertSame(['received' => 1, 'queued' => 0, 'other_unverified' => 0], $byRoute['PRA EIMS/production']['counts']);
        self::assertSame(['state' => 'unavailable', 'routes' => []], $service->read($company->id, $foreign, $day, $day));
        self::assertStringNotContainsString('fixture-never-display', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame(['checked' => 2, 'outside_visible_sample' => 1, 'before_period' => 1], $byRoute['FBR DI/production']['backlog_sample']);
        self::assertSame(['local_accepted' => 0, 'local_rejected' => 0, 'unverified' => 1], $byRoute['IMS/sandbox']['connect_lab_proof']);
        self::assertNull($byRoute['IMS/production']['connect_lab_proof']);
        $this->assertDatabaseCount('connect_invoice_inbox', 8);

        for ($i = 0; $i < 101; $i++) {
            $add($company->id, $branch, 'fbr_di', 'production', 'received', '2026-12-12 15:00:00');
        }
        $capped = collect($service->read($company->id, $branch, $day, $day)['routes'])->keyBy(fn ($r) => $r['service'].'/'.$r['environment']);
        self::assertTrue($capped['FBR DI/production']['truncated']);
        self::assertSame(['checked' => 2, 'outside_visible_sample' => 2, 'before_period' => 1], $capped['FBR DI/production']['backlog_sample']);

        $this->withoutVite();
        $url = route('saas.admin.live-ops.product-company', ['id' => $company->id]);
        $scope = ['product' => 'di', 'date_from' => '2026-12-12', 'date_to' => '2026-12-12'];
        $support = AdminUser::create(['name' => 'Synthetic support', 'email' => 'support@example.test', 'password' => 'fixture', 'role' => 'admin']);
        $admin = AdminUser::create(['name' => 'Synthetic admin', 'email' => 'admin@example.test', 'password' => 'fixture', 'role' => 'super_admin']);
        $primaryUrl = $url.'?'.http_build_query($scope + ['branch_id' => $branch]);
        $siblingUrl = $url.'?'.http_build_query($scope + ['branch_id' => $sibling]);
        $this->actingAs($support, 'admin')->get($primaryUrl)->assertForbidden();
        $this->actingAs($admin, 'admin')->get($url.'?'.http_build_query($scope))->assertOk()->assertDontSee('Connect invoice intake evidence');
        $this->get($primaryUrl)->assertOk()->assertSee('Connect invoice intake evidence')
            ->assertSee('2 did not appear in the date/capped sample')
            ->assertSee('Sandbox IMS queue markers checked for Lab proof (1):')
            ->assertSee('0 locally accepted · 0 locally rejected · 1 unverified. Central acceptance: Unknown.')
            ->assertDontSee('fixture-never-display');
        $this->get($siblingUrl)->assertOk()
            ->assertSee('Received 0 · Queued 1 · Other unverified 0.')
            ->assertSee('Sandbox IMS: No retained queued arrivals sampled. Central acceptance: Unknown.');
        $this->getJson($url.'?'.http_build_query($scope + ['branch_id' => $foreign]))->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $panel = \App\Models\User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs($panel, 'web')->actingAs($admin, 'admin')->withSession(['impersonation' => [
            'guard' => 'web', 'admin_id' => $admin->id, 'company_id' => $company->id, 'readonly' => true,
        ]])->get($primaryUrl)->assertOk()->assertDontSee('Connect invoice intake evidence');
        $this->assertDatabaseCount('connect_invoice_inbox', 109);
        Http::assertNothingSent();
    }
}
