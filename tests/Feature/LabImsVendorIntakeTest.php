<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LabImsVendorIntakeTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICES = '/api/lab-ims/vendor/v1/invoices';

    public function test_intake_is_off_by_default_and_never_available_in_production(): void
    {
        config(['lab-ims-vendor.synthetic_intake_enabled' => false]);
        $this->postJson(self::INVOICES, $this->invoice())->assertNotFound();
        config(['lab-ims-vendor.synthetic_intake_enabled' => true]);
        $this->app->instance('env', 'production');
        try {
            $this->postJson(self::INVOICES, $this->invoice())->assertNotFound();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_only_saas_super_admin_manages_branch_scoped_credentials_and_audits_actions(): void
    {
        config(['lab-ims-vendor.synthetic_intake_enabled' => true]);
        [$company, $branch] = $this->scope();
        [, $foreignBranch] = $this->scope();
        $owner = $this->admin('super_admin');
        $admin = $this->admin('admin');

        $this->postJson($this->credentialUrl($company, $branch, 'issue'))->assertRedirect('/admin/login');
        $this->actingAs($admin, 'admin')->postJson($this->credentialUrl($company, $branch, 'issue'))->assertForbidden();
        $this->actingAs($owner, 'admin')->postJson($this->credentialUrl($company, $foreignBranch, 'issue'))->assertNotFound();

        $initial = $this->issue($company, $branch);
        $this->assertMatchesRegularExpression('/\Alabqa_[a-f0-9]{64}\z/', $initial);
        $this->assertDatabaseHas('lab_ims_vendor_grants', ['token_hash' => hash('sha256', $initial)]);
        $this->assertDatabaseMissing('lab_ims_vendor_grants', ['token_hash' => $initial]);
        $this->postJson($this->credentialUrl($company, $branch, 'issue'))->assertConflict();

        $new = $this->postJson($this->credentialUrl($company, $branch, 'rotate'))->assertOk()->json('token');
        $this->assertNotSame($initial, $new);
        $this->postInvoice($initial)->assertUnauthorized();
        $this->postInvoice($new)->assertCreated();
        $this->postJson($this->credentialUrl($company, $branch, 'revoke'))->assertOk()->assertJsonMissingPath('token');
        $this->postInvoice($new)->assertUnauthorized();
        $this->assertSame(['issue', 'rotate', 'revoke'], DB::table('lab_ims_vendor_audit')->where('admin_actor_id', $owner->id)->orderBy('id')->pluck('event')->all());
    }

    public function test_idempotency_status_isolation_and_encrypted_intake_without_fiscal_dispatch(): void
    {
        Http::fake();
        config(['lab-ims-vendor.synthetic_intake_enabled' => true]);
        $this->actingAs($this->admin('super_admin'), 'admin');
        [$company, $branch] = $this->scope();
        [$foreignCompany, $foreignBranch] = $this->scope();
        $sibling = Branch::create(['company_id' => $company->id, 'name' => 'Second', 'code' => 'QA-SECOND', 'is_active' => true]);
        $token = $this->issue($company, $branch);
        $foreignToken = $this->issue($foreignCompany, $foreignBranch);
        $siblingToken = $this->issue($company, $sibling);
        $payload = $this->invoice();
        $this->postJson(self::INVOICES, $payload)->assertUnauthorized();

        $reference = $this->postInvoice($token)->assertCreated()
            ->assertJsonPath('status', 'received_unverified')
            ->assertJsonPath('fiscal_number', null)->assertJsonPath('qr_payload', null)->assertJsonPath('acknowledgement', null)
            ->assertHeader('Cache-Control', 'no-store, private')->json('reference');
        // Retry an unacknowledged request and do not depend on current token generation.
        $this->postInvoice($token, array_reverse($payload, true))->assertOk()->assertJsonPath('reference', $reference);
        $rotated = $this->postJson($this->credentialUrl($company, $branch, 'rotate'))->assertOk()->json('token');
        $this->postInvoice($rotated)->assertOk()->assertJsonPath('reference', $reference);
        $changed = $payload;
        $changed['received_amount'] = '15.01';
        $this->postInvoice($rotated, $changed)->assertConflict();
        $this->getJson(self::INVOICES.'/'.$reference, $this->bearer($rotated))->assertOk()->assertJsonPath('reference', $reference);
        $this->getJson(self::INVOICES.'/'.$reference, $this->bearer($foreignToken))->assertNotFound();
        $this->getJson(self::INVOICES.'/'.$reference, $this->bearer($siblingToken))->assertNotFound();
        $this->assertDatabaseCount('lab_ims_vendor_invoices', 1);
        $this->assertSame(1, DB::table('lab_ims_vendor_audit')->where('event', 'intake_recorded')->count());
        $stored = DB::table('lab_ims_vendor_invoices')->first();
        $this->assertStringNotContainsString('SYNTHETIC-001', $stored->payload_encrypted);
        $this->assertSame($payload, json_decode(Crypt::decryptString($stored->payload_encrypted), true));
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();

        $other = $this->postInvoice($siblingToken)->assertCreated()->json('reference');
        $this->assertNotSame($reference, $other);
        $branch->update(['is_active' => false]);
        $this->postInvoice($rotated)->assertUnauthorized();
    }

    public function test_incompatible_payload_and_unexpected_sensitive_fields_are_rejected_before_storage(): void
    {
        config(['lab-ims-vendor.synthetic_intake_enabled' => true]);
        $this->actingAs($this->admin('super_admin'), 'admin');
        [$company, $branch] = $this->scope();
        $token = $this->issue($company, $branch);

        $this->postInvoice($token, $this->invoice() + ['patient_name' => 'Synthetic'])->assertUnprocessable();
        $unbalanced = [...$this->invoice(), 'invoice_total' => '15.42'];
        $this->postInvoice($token, $unbalanced)->assertUnprocessable();
        $invalid = [...$this->invoice(), 'received_amount' => 15.42];
        $this->postInvoice($token, $invalid)->assertUnprocessable();
        $this->assertDatabaseCount('lab_ims_vendor_invoices', 0);
    }

    private function scope(): array
    {
        $company = Company::create([
            'name' => 'Synthetic lab', 'ntn' => fake()->unique()->numerify('#########'),
            'email' => fake()->unique()->safeEmail(), 'status' => 'approved', 'company_status' => 'active', 'is_internal_account' => true,
        ]);
        config(['lab-ims-vendor.synthetic_company_ids' => [
            ...config('lab-ims-vendor.synthetic_company_ids', []), (string) $company->id,
        ]]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Test branch', 'code' => 'QA', 'is_active' => true]);

        return [$company, $branch];
    }

    private function admin(string $role): AdminUser
    {
        return AdminUser::create(['name' => 'Test Admin', 'email' => fake()->unique()->safeEmail(), 'password' => 'synthetic-only', 'role' => $role]);
    }

    private function invoice(): array
    {
        return [
            'external_invoice_id' => 'SYNTHETIC-001',
            'issued_at' => '2026-11-30T18:00:00+05:00',
            'currency' => 'PKR',
            'lines' => [
                ['service_code' => 'QA-LAB-SERVICE', 'quantity' => '1.000', 'unit_price' => '25.00',
                    'discount_amount' => '2.00', 'tax_amount' => '1.00', 'line_total' => '24.00'],
                ['service_code' => 'QA-SUPPLY', 'quantity' => '1.500', 'unit_price' => '10.01',
                    'discount_amount' => '0.00', 'tax_amount' => '0.00', 'line_total' => '15.02'],
            ],
            'subtotal' => '40.02',
            'discount_amount' => '2.00',
            'tax_amount' => '1.00',
            'invoice_total' => '39.02',
            'received_amount' => '15.00',
            'payment_method' => 'cash',
        ];
    }

    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function postInvoice(string $token, ?array $payload = null): TestResponse
    {
        return $this->postJson(self::INVOICES, $payload ?? $this->invoice(), $this->bearer($token));
    }

    private function credentialUrl(Company $company, Branch $branch, string $action): string
    {
        return "/admin/companies/{$company->id}/branches/{$branch->id}/lab-ims-vendor-credential/{$action}";
    }

    private function issue(Company $company, Branch $branch): string
    {
        return $this->postJson($this->credentialUrl($company, $branch, 'issue'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('token');
    }
}
