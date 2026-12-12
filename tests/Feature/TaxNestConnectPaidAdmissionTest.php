<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Services\ScopedProductEntitlementService;
use App\Services\TaxNestConnect\ActivatePaidTerm;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\PaidAdmission;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaxNestConnectPaidAdmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admission_returns_exact_immutable_purchase_binding_only_once_the_term_starts(): void
    {
        [$identity, $apiGrant, $term, $quote, $proof, $start] = $this->fixture();
        $this->travelTo($start->subSecond());
        $this->rejected($identity, $apiGrant, 1, 'No unambiguous active Connect paid term.');

        $this->travelTo($start);
        $expected = [
            'entitlement_id' => $term->id,
            'purchase_document_id' => (int) DB::table('subscription_invoices')->where('payment_proof_id', $proof->id)->value('id'),
            'quote_reference' => $quote->reference,
            'quote_hash' => $quote->snapshot_hash,
            'starts_at_epoch' => $start->timestamp,
            'ends_at_epoch' => CarbonImmutable::parse('2026-02-28T10:15:30+00:00')->timestamp,
            'invoice_allowance' => 32,
            'overage_unit_minor' => 145,
        ];
        self::assertSame($expected, $this->resolve($identity, $apiGrant));
        $this->travelTo($start->addMonthsNoOverflow(1)->subSecond());
        self::assertSame($expected, $this->resolve($identity, $apiGrant));
        $this->travelTo($start->addMonthsNoOverflow(1));
        $this->rejected($identity, $apiGrant, 1, 'No unambiguous active Connect paid term.');

        $this->assertDatabaseCount('subscription_invoices', 1);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
    }

    public function test_sandbox_and_default_off_do_not_admit_or_meter(): void
    {
        [$identity, $apiGrant] = $this->fixture();
        $sandbox = new InvoiceIdentity($identity->companyId, $identity->branchId, 'sandbox', 'fbr_pos', 'fixture');
        $this->rejected($sandbox, $apiGrant, 1, 'Connect commercial admission is disabled.');
        config(['taxnest-connect-billing.admission_enabled' => false]);
        $this->rejected($identity, $apiGrant, 1, 'Connect commercial admission is disabled.');
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('subscription_payments', 1);
    }

    public function test_foreign_scope_other_route_rotated_and_revoked_grants_are_separate_from_term_expiry(): void
    {
        [$identity, $apiGrant, $term] = $this->fixture();
        $otherBranch = $this->branch($identity->companyId, 'ADM2');
        $otherCompany = Company::create(['name' => 'Fictional other installation', 'ntn' => '9990622',
            'product_type' => 'erps', 'status' => 'approved', 'company_status' => 'active']);
        $otherTenantBranch = $this->branch($otherCompany->id, 'ADM3');
        foreach ([
            new InvoiceIdentity($identity->companyId, $otherBranch, 'production', 'fbr_pos', 'fixture'),
            new InvoiceIdentity($otherCompany->id, $otherTenantBranch, 'production', 'fbr_pos', 'fixture'),
            new InvoiceIdentity($identity->companyId, $otherTenantBranch, 'production', 'fbr_pos', 'fixture'),
            new InvoiceIdentity($identity->companyId, $identity->branchId, 'production', 'pra_eims', 'fixture'),
            new InvoiceIdentity($identity->companyId, $identity->branchId, 'production', 'fbr_di', 'fixture'),
        ] as $foreign) {
            $this->rejected($foreign, $apiGrant, 1, 'Connect credential scope is unavailable.');
        }
        DB::table('connect_api_grants')->where('id', $apiGrant)->update(['generation' => 2]);
        $this->rejected($identity, $apiGrant, 1, 'Connect credential scope is unavailable.');
        self::assertSame($term->id, $this->resolve($identity, $apiGrant, 2)['entitlement_id']);
        DB::table('connect_api_grants')->where('id', $apiGrant)->update(['token_hash' => null, 'generation' => 3]);
        $this->rejected($identity, $apiGrant, 3, 'Connect credential scope is unavailable.');
        $this->assertDatabaseCount('subscription_payments', 1);
    }

    public function test_a_generic_plan_or_an_ambiguous_connect_grant_cannot_replace_the_paid_term(): void
    {
        [$identity, $apiGrant, $term, , , $start, $company] = $this->fixture();
        $entitlements = app(ScopedProductEntitlementService::class);
        $entitlements->grant($company, 'taxnest_connect', 'fbr_pos_ims', 'unreviewed-generic', $start, $start->addMonthNoOverflow());
        $this->rejected($identity, $apiGrant, 1, 'No unambiguous active Connect paid term.');
        $entitlements->revoke($company, $term->id);
        $entitlements->grant($company, 'fbr_pos', 'fbr_pos_ims', 'native-pos', $start, $start->addMonthNoOverflow());
        $this->rejected($identity, $apiGrant, 1, 'No unambiguous active Connect paid term.');
        $this->assertDatabaseCount('subscription_payments', 1);
    }

    public function test_scope_and_snapshot_cannot_be_replaced_and_payment_is_not_reapplied(): void
    {
        [$identity, $apiGrant, , $quote, $proof] = $this->fixture();
        $query = DB::table('connect_billing_quotes')->where('id', $quote->id);
        $query->update(['snapshot_hash' => str_repeat('a', 64)]);
        $this->rejected($identity, $apiGrant, 1, 'Invalid Connect purchase evidence.');
        $query->update(['snapshot_hash' => $quote->snapshot_hash]);
        $payment = DB::table('subscription_payments')->sole();
        $snapshot = json_decode($payment->receipt_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $snapshot['company']['id'] += 100;
        // Bypass the normal model guard solely to exercise evidence corruption.
        DB::table('subscription_payments')->where('id', $payment->id)
            ->update(['receipt_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        $this->rejected($identity, $apiGrant, 1, 'Invalid Connect purchase evidence.');
        $this->assertDatabaseHas('payment_proofs', ['id' => $proof->id, 'status' => 'verified']);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
    }

    private function resolve(InvoiceIdentity $identity, int $grant, int $generation = 1): array
    {
        return DB::transaction(fn () => app(PaidAdmission::class)->resolve($identity, $grant, $generation));
    }

    private function rejected(InvoiceIdentity $identity, int $grant, int $generation, string $message): void
    {
        try {
            $this->resolve($identity, $grant, $generation);
            self::fail('Unexpected commercial admission.');
        } catch (DomainException $error) {
            self::assertSame($message, $error->getMessage());
        }
    }

    private function fixture(): array
    {
        $start = CarbonImmutable::parse('2026-01-31T10:15:30+00:00');
        $this->travelTo($start);
        config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.activation_enabled' => true,
            'taxnest-connect-billing.admission_enabled' => true]);
        $reviewer = AdminUser::create(['name' => 'Fictional reviewer', 'email' => 'connect-admission@example.test',
            'password' => 'fictional-only', 'role' => 'super_admin']);
        $this->actingAs($reviewer, 'admin');
        $company = Company::create(['name' => 'Fictional paid installation', 'ntn' => '9990621',
            'product_type' => 'erps', 'status' => 'approved', 'company_status' => 'active']);
        $branch = $this->branch($company->id, 'ADM1');
        $reference = $this->postJson('/admin/connect/billing/companies/'.$company->id.'/quotes', [
            'request_id' => Str::uuid()->toString(), 'service' => 'fbr_pos_ims', 'term_months' => 1,
            'subtotal_minor' => 9000, 'discount_minor' => 0, 'invoice_allowance' => 32,
            'overage_unit_minor' => 145, 'expires_on' => today()->addDay()->toDateString(),
        ])->assertCreated()->json('reference');
        $quote = DB::table('connect_billing_quotes')->where('reference', $reference)->sole();
        $proof = new PaymentProof(['company_id' => $company->id, 'amount' => '90.00', 'payment_method' => 'bank',
            'reference' => 'SYN-'.Str::uuid(), 'proof_path' => 'fictional.txt', 'status' => 'verified',
            'request_type' => PaymentProof::CONNECT_PURCHASE, 'verified_by' => $reviewer->id, 'verified_at' => now()]);
        $proof->forceFill(['connect_quote_id' => $quote->id])->save();
        /** @var ScopedProductEntitlement $term */
        $term = app(ActivatePaidTerm::class)->activate($company->id, $proof->id);
        // Production credentials are not issuable. This is only an isolated fixture.
        $grant = DB::table('connect_api_grants')->insertGetId([
            'company_id' => $company->id, 'branch_id' => $branch, 'service' => 'fbr_pos',
            'environment' => 'production', 'token_hash' => hash('sha256', 'synthetic-fixture'), 'generation' => 1,
        ]);

        return [new InvoiceIdentity($company->id, $branch, 'production', 'fbr_pos', 'fixture'), $grant,
            $term, $quote, $proof, $start, $company];
    }

    private function branch(int $companyId, string $code): int
    {
        return DB::table('branches')->insertGetId([
            'company_id' => $companyId, 'name' => 'Fictional branch '.$code, 'code' => $code, 'is_active' => true,
        ]);
    }
}
