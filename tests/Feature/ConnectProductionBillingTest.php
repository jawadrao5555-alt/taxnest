<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\PaidInvoiceUsage;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ConnectProductionBillingTest extends TestCase
{
    use RefreshDatabase;

    public static function services(): array
    {
        return [
            ['web', 'di', 'fbr_di', 'fbr_di', ['product_type' => 'di', 'fbr_environment' => 'production'], []],
            ['health', 'health', 'fbr_pos_ims', 'fbr_pos', ['product_type' => 'erps', 'erps_vertical' => 'health',
                'health_org_type' => 'lab', 'fbr_pos_environment' => 'production'], ['health_role' => 'health_owner']],
            ['pos', 'pos', 'pra_eims', 'pra_eims', ['product_type' => 'pos', 'pra_environment' => 'production'], ['pos_role' => 'pos_admin']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('services')]
    public function test_scoped_offer_owner_transfer_review_activation_and_no_charge_for_intake(
        string $guard, string $prefix, string $module, string $service, array $settings, array $roles,
    ): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');
        $admin = AdminUser::create(['name' => 'Reviewer', 'email' => 'billing@example.test', 'password' => 'fixture', 'role' => 'super_admin']);
        $company = Company::create($settings + ['name' => 'Synthetic company', 'ntn' => '9990148',
            'status' => 'approved', 'company_status' => 'active', 'onboarding_completed' => true]);
        $owner = User::factory()->create($roles + ['role' => 'company_admin', 'company_id' => $company->id, 'is_active' => true]);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Fixture branch', 'is_active' => true]);
        $api = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id, 'branch_id' => $branch, 'service' => $service,
            'environment' => 'production', 'generation' => 1, 'token_hash' => hash('sha256', 'fixture')]);
        $this->app->instance('env', 'production');
        try {
            $token = Str::random(40);
            $this->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token)->actingAs($admin, 'admin');
            $url = '/admin/connect/billing/companies/'.$company->id.'/quotes';
            $offer = ['request_id' => (string) Str::uuid(), 'service' => $module, 'term_months' => 1,
                'subtotal_minor' => 12345, 'discount_minor' => 0, 'invoice_allowance' => 1,
                'overage_unit_minor' => 250, 'expires_on' => today()->addDays(4)->toDateString()];
            config(['taxnest-connect-billing.production_purchase_enabled' => true,
                'taxnest-connect-billing.production_purchase_company_ids' => (string) ($company->id + 1)]);
            $this->postJson($url, $offer)->assertNotFound();
            config(['taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id]);
            $this->postJson($url, ['service' => $module === 'pra_eims' ? 'fbr_di' : 'pra_eims'] + $offer)->assertForbidden();
            $quote = $this->postJson($url, $offer)->assertCreated()->assertJsonPath('activation', 'review_required')->json('reference');
            $this->postJson($url, $offer)->assertOk()->assertJsonPath('reference', $quote);
            $stored = DB::table('connect_billing_quotes')->where('reference', $quote)->sole();
            $snapshot = \App\Services\TaxNestConnect\BillingQuoteSnapshot::verified($stored);
            self::assertSame('production', $snapshot['environment']);
            // A validly hashed rehearsal snapshot cannot be used for a production service.
            unset($snapshot['environment']);
            $snapshot['version'] = 1;
            $stored->snapshot = json_encode($snapshot, JSON_THROW_ON_ERROR);
            $stored->snapshot_hash = hash('sha256', $stored->snapshot);
            self::assertNull(\App\Services\TaxNestConnect\BillingQuoteSnapshot::verified($stored));
            $ownerUrl = '/'.$prefix.'/connect/billing/quotes/'.$quote;
            $this->withSession([\App\Services\BranchContextService::SESSION_KEY => $branch]);
            $this->actingAs($owner, $guard)->get($ownerUrl)->assertOk()->assertSee('Submit proof');
            $bank = fn () => ['amount_minor' => 12345, 'bank_reference' => 'BANK-001', 'payment_date' => today()->toDateString(),
                'proof' => UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF")];
            $this->post($ownerUrl.'/proof', $bank(), ['Accept' => 'application/json'])->assertCreated();
            $this->post($ownerUrl.'/proof', $bank(), ['Accept' => 'application/json'])->assertOk();
            $this->assertDatabaseCount('scoped_product_entitlements', 0);
            $review = $url.'/'.$quote.'/review';
            $decision = ['decision' => 'approve', 'verified_bank_reference' => 'BANK-001', 'verified_amount_minor' => 12345];
            $this->actingAs($admin, 'admin')->postJson($review, ['verified_amount_minor' => 1] + $decision)->assertConflict();
            $this->postJson($review, $decision)->assertOk()->assertJsonPath('payment_status', 'verified');
            $this->postJson($review, $decision)->assertOk();
            foreach (['subscription_invoices', 'subscription_payments', 'scoped_product_entitlements', 'connect_bank_claims'] as $table) {
                $this->assertDatabaseCount($table, 1);
            }
            $this->assertDatabaseCount('subscriptions', 0);
            $identity = new InvoiceIdentity($company->id, $branch, 'production', $service, 'SYN-001');
            $usage = app(PaidInvoiceUsage::class);
            try {
                $usage->admit($identity, ['external_invoice_id' => 'SYN-001'], $api, 1);
                self::fail('Activation alone cannot enable new invoices.');
            } catch (DomainException) {
                $this->assertDatabaseCount('connect_invoice_admissions', 0);
            }
            config(['taxnest-connect-billing.production_usage_enabled' => true]);
            $usage->admit($identity, ['external_invoice_id' => 'SYN-001'], $api, 1);
            self::assertNull($service === 'fbr_di' ? $usage->recordAcceptedDi($identity) : $usage->recordAcceptedPos($identity));
            $this->assertDatabaseCount('connect_accepted_usage', 0);
            $this->actingAs($owner, $guard)->getJson($ownerUrl)->assertOk()->assertJsonPath('term_status', 'active')
                ->assertJsonPath('usage.accepted_count', 0)->assertJsonPath('usage.accrued_minor', 0);
            $this->get($ownerUrl)->assertOk()->assertSee('Download receipt PDF')->assertDontSee('Staging rehearsal');
        } finally {
            $this->app->instance('env', 'testing');
        }
    }
}
