<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Services\ScopedProductEntitlementService;
use App\Services\TaxNestConnect\ActivatePaidTerm;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

final class TaxNestConnectPaidTermTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_term_is_idempotent_and_never_revived_after_revocation_or_expiry(): void
    {
        [$company, $reviewer, $start] = $this->fixture();
        $proof = $this->reviewedProof($company, $reviewer);
        $other = Company::create(['name' => 'Fictional other Lab', 'ntn' => '9990612',
            'product_type' => 'erps', 'status' => 'approved', 'company_status' => 'active']);
        $service = app(ActivatePaidTerm::class);
        $grant = $service->activate($company->id, $proof->id);
        $end = CarbonImmutable::parse('2026-02-28T10:15:30+00:00');
        $this->assertSame($start->timestamp, $grant->starts_at_epoch);
        $this->assertSame($end->timestamp, $grant->ends_at_epoch);
        $this->assertSame('fbr_pos_ims', $grant->module_key);
        $this->assertSame('company_installation', $grant->scope_type);
        $this->assertSame($company->id, $grant->scope_id);
        $this->assertDatabaseHas('subscription_invoices', [
            'company_id' => $company->id, 'payment_proof_id' => $proof->id, 'subscription_id' => null,
        ]);
        $entitlements = app(ScopedProductEntitlementService::class);
        $this->assertTrue($entitlements->allows($company, 'taxnest_connect', 'fbr_pos_ims', $start));
        $this->assertFalse($entitlements->allows($company, 'taxnest_connect', 'fbr_pos_ims', $end));
        $this->assertFalse($entitlements->allows($company, 'taxnest_connect', 'fbr_di', $start));
        $this->assertFalse($entitlements->allows($other, 'taxnest_connect', 'fbr_pos_ims', $start));
        $this->travelTo($start->addDay());
        $entitlements->revoke($company, $grant->id);
        $this->travelTo($end->addDay());
        $replayed = $service->activate($company->id, $proof->id);
        $this->assertSame($grant->id, $replayed->id);
        $this->assertSame($end->timestamp, $replayed->ends_at_epoch);
        $this->assertSame($start->addDay()->timestamp, $replayed->revoked_at_epoch);
        $this->assertDatabaseCount('scoped_product_entitlements', 1);
        $this->assertDatabaseCount('subscription_invoices', 1);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_rejects_overlapping_purchase_and_rolls_back_attempted_documents(): void
    {
        [$company, $reviewer] = $this->fixture();
        $service = app(ActivatePaidTerm::class);
        $prior = $this->reviewedProof($company, $reviewer);
        $service->activate($company->id, $prior->id);
        $proof = $this->reviewedProof($company, $reviewer);
        try {
            $service->activate($company->id, $proof->id);
            $this->fail('Expected overlap to be rejected.');
        } catch (LogicException $error) {
            $this->assertStringContainsString('separate renewal review', $error->getMessage());
        }
        $this->assertDatabaseMissing('subscription_invoices', ['payment_proof_id' => $proof->id]);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('scoped_product_entitlements', 1);
        $this->assertDatabaseHas('payment_proofs', ['id' => $proof->id, 'status' => 'verified']);
    }

    public function test_default_off_gate_declines_without_writing_any_document_or_entitlement(): void
    {
        [$company, $reviewer] = $this->fixture();
        $proof = $this->reviewedProof($company, $reviewer);
        config(['taxnest-connect-billing.activation_enabled' => false]);
        try {
            app(ActivatePaidTerm::class)->activate($company->id, $proof->id);
            $this->fail('Expected default-off activation to be rejected.');
        } catch (LogicException $error) {
            $this->assertSame('Connect paid term activation is unavailable.', $error->getMessage());
        }
        $this->assertDatabaseCount('subscription_invoices', 0);
        $this->assertDatabaseCount('subscription_payments', 0);
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
    }

    private function fixture(): array
    {
        $start = CarbonImmutable::parse('2026-01-31T10:15:30+00:00');
        $this->travelTo($start);
        config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.activation_enabled' => true]);
        $reviewer = AdminUser::create(['name' => 'Fictional billing reviewer',
            'email' => 'connect-term@example.test', 'password' => 'fictional-only', 'role' => 'super_admin']);
        $this->actingAs($reviewer, 'admin');
        $company = Company::create(['name' => 'Fictional term Lab', 'ntn' => '9990611',
            'product_type' => 'erps', 'status' => 'approved', 'company_status' => 'active']);

        return [$company, $reviewer, $start];
    }

    private function reviewedProof(Company $company, AdminUser $reviewer): PaymentProof
    {
        $reference = $this->postJson('/admin/connect/billing/companies/'.$company->id.'/quotes', [
            'request_id' => Str::uuid()->toString(), 'service' => 'fbr_pos_ims', 'term_months' => 1,
            'subtotal_minor' => 9000, 'discount_minor' => 0, 'invoice_allowance' => 10,
            'overage_unit_minor' => 0, 'expires_on' => today()->addDay()->toDateString(),
        ])->assertCreated()->json('reference');
        $quote = DB::table('connect_billing_quotes')->where('reference', $reference)->first();
        $proof = new PaymentProof(['company_id' => $company->id, 'amount' => '90.00',
            'payment_method' => 'bank', 'reference' => 'SYN-'.Str::uuid(), 'proof_path' => 'fictional.txt',
            'status' => 'verified', 'request_type' => PaymentProof::CONNECT_PURCHASE,
            'verified_by' => $reviewer->id, 'verified_at' => now()]);
        $proof->forceFill(['connect_quote_id' => $quote->id])->save();

        return $proof;
    }
}
