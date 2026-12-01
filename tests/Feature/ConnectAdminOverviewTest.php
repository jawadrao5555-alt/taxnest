<?php

namespace Tests\Feature;

use App\Http\Middleware\ReadOnlyImpersonation;
use App\Models\AdminUser;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ConnectAdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/taxnest-connect';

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
        $this->actingAs($this->admin('super_admin'), 'admin')->get(self::URL)->assertNotFound();
        config(['taxnest-connect.enabled' => true]);
        $this->post(self::URL)->assertStatus(405);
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
