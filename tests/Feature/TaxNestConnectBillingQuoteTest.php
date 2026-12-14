<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\User;
use App\Services\ScopedProductEntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaxNestConnectBillingQuoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_reviewed_connect_documents_replay_without_joining_package_billing(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $admin = $this->administrator('super_admin');
        $this->actingAs($admin, 'admin');
        $company = Company::create(['name' => 'Synthetic Document Lab', 'ntn' => '9990610',
            'product_type' => 'erps', 'status' => 'approved', 'company_status' => 'active']);
        $reference = $this->postJson($this->routeFor($company->id), $this->offer())->assertCreated()->json('reference');
        $quote = DB::table('connect_billing_quotes')->where('reference', $reference)->first();

        $proof = new PaymentProof(['company_id' => $company->id, 'amount' => '90.00',
            'payment_method' => 'bank', 'reference' => 'SYNTHETIC-001', 'proof_path' => 'qa-only.txt',
            'status' => 'verified', 'request_type' => PaymentProof::CONNECT_PURCHASE,
            'verified_by' => $admin->id, 'verified_at' => now()]);
        $proof->forceFill(['connect_quote_id' => $quote->id])->save();
        $create = fn () => DB::transaction(fn () => \App\Services\VerifiedSubscriptionDocuments::recordConnectPurchase(
            $company->id, $proof->id));
        $document = $create();
        $receipt = $document->payments()->sole();
        $binding = ['reference' => $reference, 'snapshot_hash' => $quote->snapshot_hash];

        $this->assertNull($document->subscription_id);
        $this->assertStringStartsWith('CON-', $document->document_number);
        $this->assertSame($binding, $document->document_snapshot['connect_quote']);
        $this->assertSame($binding, $receipt->receipt_snapshot['connect_quote']);
        $this->assertSame($document->id, $create()->id);
        $this->assertSame($receipt->id, $document->payments()->sole()->id);
        $this->assertSame(0, DB::table('scoped_product_entitlements')->count());
        $this->assertSame(0, DB::table('subscriptions')->where('company_id', $company->id)->count());

        $makeCharge = fn ($kind) => \App\Models\SubscriptionInvoice::create([
            'company_id' => $company->id, 'amount' => 20, 'status' => 'unpaid', 'due_date' => today(),
            'document_snapshot' => $kind === null ? null : ['kind' => $kind],
        ]);
        $past = $makeCharge(null);
        $package = $makeCharge('subscription');
        foreach (PaymentProof::ADDON_KINDS as $kind) {
            $makeCharge($kind);
        }
        $this->assertSame([$past->id, $package->id], \App\Models\SubscriptionInvoice::packageCharge()
            ->where('company_id', $company->id)->orderBy('id')->pluck('id')->all());

        // A transaction that cannot finish must not leave an extra invoice or receipt.
        $badReference = $this->postJson($this->routeFor($company->id), $this->offer())->assertCreated()->json('reference');
        $badId = DB::table('connect_billing_quotes')->where('reference', $badReference)->value('id');
        try {
            DB::transaction(function () use ($proof, $company, $badId) {
                $candidate = $proof->replicate();
                $candidate->forceFill(['connect_quote_id' => $badId])->save();
                \App\Services\VerifiedSubscriptionDocuments::recordConnectPurchase($company->id, $candidate->id);
                throw new \RuntimeException('fixture abort');
            });
            $this->fail('Expected transaction abort.');
        } catch (\RuntimeException $error) {
            $this->assertSame('fixture abort', $error->getMessage());
        }
        $this->assertDatabaseMissing('payment_proofs', ['connect_quote_id' => $badId]);
        $this->assertSame(1, \App\Models\SubscriptionInvoice::where('company_id', $company->id)
            ->where('document_snapshot->kind', PaymentProof::CONNECT_PURCHASE)->count());

        // A mutated persisted proof does not get an apparently successful replay.
        DB::table('payment_proofs')->where('id', $proof->id)->update(['amount' => '89.99']);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not match the authorized quote and amount');
        $create();
    }

    public function test_gate_and_existing_admin_permission_are_enforced(): void
    {
        $manager = $this->administrator('super_admin');
        $company = Company::create(['name' => 'Synthetic Quote Scope', 'ntn' => '9990514',
            'product_type' => 'erps', 'health_org_type' => 'lab', 'erps_vertical' => 'health',
            'status' => 'approved', 'company_status' => 'active']);
        $path = $this->routeFor($company->id);
        $this->actingAs($manager, 'admin')->getJson($path)->assertNotFound();

        config(['taxnest-connect-billing.enabled' => true]);
        $this->actingAs($this->administrator('support'), 'admin')
            ->postJson($path, $this->offer())->assertForbidden();
        $this->actingAs($manager, 'admin')->getJson($path)->assertOk();

        // The production middleware drops orphaned flags. Set up an actual
        // active company identity bound to this administrator and tenant.
        $operator = User::factory()->create(['company_id' => $company->id, 'is_active' => true]);
        $this->actingAs($operator, 'web')->actingAs($manager, 'admin')->withSession(['impersonation' => [
            'guard' => 'web', 'admin_id' => $manager->id, 'company_id' => $company->id, 'readonly' => true,
        ]]);
        $this->getJson($path)->assertForbidden();
        $this->postJson($path, $this->offer())->assertForbidden();
        $this->assertDatabaseCount('connect_billing_quotes', 0);
    }

    public function test_tenant_scoped_retries_preserve_price_and_do_not_activate_billing(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $actor = $this->administrator('super_admin');
        $this->actingAs($actor, 'admin');
        $firstCompany = Company::create(['name' => 'Synthetic Connect East', 'ntn' => '9990511', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved', 'company_status' => 'active'])->id;
        $secondCompany = Company::create(['name' => 'Synthetic Connect West', 'ntn' => '9990512', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved', 'company_status' => 'active'])->id;
        $plan = \App\Models\PricingPlan::create([
            'name' => 'Synthetic existing plan', 'product_type' => 'erps', 'price' => 500,
            'invoice_limit' => 50, 'user_limit' => 1, 'branch_limit' => 1, 'is_trial' => false,
        ]);
        \App\Models\Subscription::create([
            'company_id' => $firstCompany, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
            'purchase_snapshot' => ['version' => 'fixture', 'price' => 500],
        ]);
        $existingSubscriptions = DB::table('subscriptions')->orderBy('id')->get()->toArray();

        $offer = $this->offer();
        $path = $this->routeFor($firstCompany);
        $issued = $this->postJson($path, $offer)->assertCreated()
            ->assertJsonPath('terms.quoted_total_minor', 9000)
            ->assertJsonPath('activation', 'not_available');
        $reference = $issued->json('reference');
        $this->postJson($path, $offer)->assertOk()->assertJsonPath('reference', $reference);
        $this->getJson($path.'/'.$reference.'/preflight')->assertOk()
            ->assertJsonPath('billing_cycle', 'quarterly')
            ->assertJsonPath('existing_product_subscription.phase', 'active')
            ->assertJsonPath('existing_product_subscription.changed', false)
            ->assertJsonPath('connect_entitlement.status', 'not_active')
            ->assertJsonPath('quote_state', 'valid')
            ->assertJsonPath('activation.status', 'blocked');
        $this->getJson($this->routeFor($secondCompany).'/'.$reference.'/preflight')->assertNotFound();
        $this->travel(31)->days();
        $this->getJson($path.'/'.$reference.'/preflight')->assertOk()->assertJsonPath('quote_state', 'expired')
            ->assertJsonPath('activation.status', 'blocked');
        $this->postJson($path, $offer)->assertOk()->assertJsonPath('reference', $reference);
        $this->travelBack();

        $this->postJson($path, array_replace($offer, ['discount_minor' => 999]))->assertConflict();
        $this->getJson($this->routeFor($secondCompany))->assertOk()->assertJsonCount(0, 'quotes');
        $second = $this->postJson($this->routeFor($secondCompany), $offer)->assertCreated();
        $this->assertNotSame($reference, $second->json('reference'));
        $this->assertDatabaseCount('connect_billing_quotes', 2);
        $this->assertDatabaseHas('connect_billing_quotes', [
            'company_id' => $firstCompany, 'created_by_admin_id' => $actor->id, 'reference' => $reference,
        ]);
        $this->assertEquals($existingSubscriptions, DB::table('subscriptions')->orderBy('id')->get()->toArray());
    }

    public function test_preflight_only_reports_current_connect_entitlements_for_the_quoted_company_and_service(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $this->actingAs($this->administrator('super_admin'), 'admin');
        $company = Company::create(['name' => 'Synthetic Connect Grant East', 'ntn' => '9990515',
            'product_type' => 'erps', 'health_org_type' => 'lab', 'erps_vertical' => 'health',
            'status' => 'approved', 'company_status' => 'active']);
        $other = Company::create(['name' => 'Synthetic Connect Grant West', 'ntn' => '9990516',
            'product_type' => 'erps', 'health_org_type' => 'lab', 'erps_vertical' => 'health',
            'status' => 'approved', 'company_status' => 'active']);
        $path = $this->routeFor($company->id);
        $reference = $this->postJson($path, $this->offer())->assertCreated()->json('reference');
        $preflight = $path.'/'.$reference.'/preflight';
        $now = now()->toImmutable();
        $start = $now->subDay();
        $end = $now->addDay();
        $entitlements = app(ScopedProductEntitlementService::class);
        $entitlements->grant($other, 'taxnest_connect', 'fbr_pos_ims', 'fixture:other', $start, $end);
        $entitlements->grant($company, 'taxnest_connect', 'fbr_di', 'fixture:di', $start, $end);
        $entitlements->grant($company, 'existing_pos', 'fbr_pos_ims', 'fixture:legacy', $start, $end);
        $entitlements->grant($company, 'taxnest_connect', 'fbr_pos_ims', 'fixture:expired', $start, $now);
        $this->getJson($preflight)->assertOk()
            ->assertJsonPath('connect_entitlement.status', 'not_active');
        $this->getJson($this->routeFor($other->id).'/'.$reference.'/preflight')->assertNotFound();

        $grant = $entitlements->grant($company, 'taxnest_connect', 'fbr_pos_ims', 'fixture:current', $start, $end);
        $tables = ['connect_billing_quotes', 'scoped_product_entitlements', 'subscriptions', 'admin_audit_logs'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->all(), $tables);
        $before = $snapshot();
        $this->getJson($preflight)->assertOk()
            ->assertJsonPath('connect_entitlement', ['service' => 'fbr_pos_ims', 'status' => 'active'])
            ->assertJsonPath('existing_product_subscription.changed', false)
            ->assertJsonPath('activation.status', 'blocked')
            ->assertJsonPath('activation.requires', ['approved_connect_purchase_workflow', 'durable_accepted_invoice_contract']);
        $this->assertEquals($before, $snapshot());

        $entitlements->revoke($company, $grant->id);
        $before = $snapshot();
        $this->getJson($preflight)->assertOk()
            ->assertJsonPath('connect_entitlement.status', 'not_active')
            ->assertJsonPath('activation.status', 'blocked');
        $this->assertEquals($before, $snapshot());
        $this->actingAs($this->administrator('support'), 'admin')
            ->getJson($preflight)->assertForbidden()->assertJsonMissingPath('connect_entitlement');
    }

    public function test_stored_quote_integrity_is_checked_after_database_json_normalization(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $this->actingAs($this->administrator('super_admin'), 'admin');
        $company = Company::create(['name' => 'Synthetic Quote Integrity', 'ntn' => '9990513',
            'product_type' => 'erps', 'health_org_type' => 'lab', 'erps_vertical' => 'health',
            'status' => 'approved', 'company_status' => 'active']);
        $path = $this->routeFor($company->id);
        $offer = $this->offer();
        $reference = $this->postJson($path, $offer)->assertCreated()->json('reference');
        $quote = fn () => DB::table('connect_billing_quotes')->where('reference', $reference);
        $original = $quote()->first(['snapshot', 'snapshot_hash']);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $original->snapshot_hash);
        $terms = json_decode($original->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $quote()->update(['snapshot' => json_encode(array_reverse($terms, true), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)]);
        $this->getJson($path.'/'.$reference.'/preflight')->assertOk()->assertJsonPath('quote.terms.quoted_total_minor', 9000);
        $this->postJson($path, $offer)->assertOk()->assertJsonPath('reference', $reference);

        $terms['quoted_total_minor'] = 1;
        $quote()->update(['snapshot' => json_encode($terms, JSON_THROW_ON_ERROR)]);
        $this->getJson($path)->assertStatus(503)->assertJsonMissingPath('quotes');
        $this->getJson($path.'/'.$reference.'/preflight')->assertStatus(503)->assertJsonMissingPath('quote');
        $this->postJson($path, $offer)->assertStatus(503)->assertJsonMissingPath('terms');
        $this->assertDatabaseHas('connect_billing_quotes', [
            'reference' => $reference, 'snapshot_hash' => $original->snapshot_hash,
        ]);
        $this->assertDatabaseCount('connect_billing_quotes', 1);
    }


    public function test_reserved_connect_proof_never_enters_generic_renewal_or_changes_paid_terms(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $this->actingAs($this->administrator('super_admin'), 'admin');
        $company = Company::create(['name' => 'Synthetic Connect Billing Isolation', 'ntn' => '9990518',
            'product_type' => 'erps', 'health_org_type' => 'lab', 'erps_vertical' => 'health',
            'status' => 'approved', 'company_status' => 'active']);
        $basePlan = \App\Models\PricingPlan::create([
            'name' => 'Synthetic paid Lab base', 'product_type' => 'erps', 'price' => 500,
            'invoice_limit' => 50, 'user_limit' => 1, 'branch_limit' => 1, 'is_trial' => false,
        ]);
        \App\Models\Subscription::create([
            'company_id' => $company->id, 'pricing_plan_id' => $basePlan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
            'purchase_snapshot' => ['version' => 'fixture', 'price' => 500],
        ]);
        $path = $this->routeFor($company->id);
        $offer = $this->offer();
        $reference = $this->postJson($path, $offer)->assertCreated()->json('reference');
        $subscription = DB::table('subscriptions')->where('company_id', $company->id)->get()->toArray();
        $quote = DB::table('connect_billing_quotes')->where('reference', $reference)->first();

        $proof = fn (string $kind) => PaymentProof::create([
            'company_id' => $company->id, 'proof_path' => 'synthetic/connect-proof.png',
            'status' => 'pending', 'request_type' => $kind,
            'pricing_plan_id' => $basePlan->id, 'billing_cycle' => 'annual',
        ]);

        $connect = $proof(PaymentProof::CONNECT_PURCHASE);
        $legacy = [$proof('subscription'), $proof('historic_legacy')];
        $addon = $proof('extra_branch');
        $this->assertSame(PaymentProof::CONNECT_PURCHASE, $connect->kind());
        $this->assertSame('subscription', $legacy[1]->kind());
        $this->assertSame('extra_branch', $addon->kind());
        $this->assertSame(array_map(fn (PaymentProof $row) => $row->id, $legacy), PaymentProof::subscriptionKind()
            ->where('company_id', $company->id)->orderBy('id')->pluck('id')->all());

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson(route('saas.admin.payment-proofs.approve', ['id' => $connect->id]), [
                'pricing_plan_id' => $basePlan->id, 'billing_cycle' => 'annual',
                'verified_received_amount' => '500.00',
            ])->assertNotFound();
            $this->postJson(route('saas.admin.payment-proofs.reject', ['id' => $connect->id]))->assertNotFound();
            $this->getJson(route('saas.admin.payment-proofs.download', ['id' => $connect->id]))->assertNotFound();
        }

        $this->assertSame('pending', $connect->fresh()->status);
        $this->assertEquals($subscription, DB::table('subscriptions')->where('company_id', $company->id)->get()->toArray());
        $this->assertEquals($quote, DB::table('connect_billing_quotes')->where('reference', $reference)->first());
        $this->postJson($path, $offer)->assertOk()->assertJsonPath('reference', $reference);
    }

    public function test_review_filter_reads_the_query_schema_before_and_after_migration(): void
    {
        // An in-memory connection lets the same application thread see both
        // schemas even when the main test suite uses a fully migrated database.
        $connection = 'connect_proof_schema_probe';
        config(["database.connections.$connection" => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);

        try {
            $db = DB::connection($connection);
            $schema = $db->getSchemaBuilder();
            $schema->create('payment_proofs', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->id();
            });
            $legacyId = $db->table('payment_proofs')->insertGetId(['id' => 1]);
            $legacy = PaymentProof::on($connection)->withoutConnectPurchase()->firstOrFail();
            $this->assertSame($legacyId, $legacy->id);
            $this->assertSame('subscription', $legacy->kind());

            $schema->table('payment_proofs', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->string('request_type')->nullable();
            });
            $connectId = $db->table('payment_proofs')->insertGetId(['request_type' => PaymentProof::CONNECT_PURCHASE]);
            $this->assertSame([$legacyId], PaymentProof::on($connection)->withoutConnectPurchase()
                ->orderBy('id')->pluck('id')->all());
            $legacy = PaymentProof::on($connection)->findOrFail($legacyId);
            $this->assertNull($legacy->request_type);
            $this->assertSame('subscription', $legacy->kind());
            $this->assertSame(PaymentProof::CONNECT_PURCHASE, PaymentProof::on($connection)->findOrFail($connectId)->kind());
        } finally {
            DB::purge($connection);
            config(["database.connections.$connection" => null]);
        }
    }

    private function administrator(string $role): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Synthetic billing tester',
            'email' => $role.'-billing@example.test',
            'password' => 'fictional-password-for-local-test',
            'role' => $role,
        ]);
    }

    private function routeFor(int $company): string
    {
        return '/admin/connect/billing/companies/'.$company.'/quotes';
    }

    public function test_new_bank_quote_must_have_a_positive_total(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $this->actingAs($this->administrator('super_admin'), 'admin');
        $company = Company::create(['name' => 'Synthetic payable quotes', 'ntn' => '9990631', 'product_type' => 'di']);
        $path = $this->routeFor($company->id);
        $offer = $this->offer();
        $zero = array_replace($offer, ['discount_minor' => $offer['subtotal_minor']]);

        $this->postJson($path, $zero)->assertUnprocessable()->assertJsonValidationErrors('discount_minor');
        $save = route('admin.connect.billing.quotes.save-form', [$company->id]);
        $form = $offer + ['subtotal_pkr' => '100.00', 'discount_pkr' => '100.00', 'overage_unit_pkr' => '0.50'];
        $this->postJson($save, $form)->assertUnprocessable()->assertJsonValidationErrors('discount_pkr');
        $this->assertDatabaseCount('connect_billing_quotes', 0);

        $onePaisa = array_replace($offer, ['discount_minor' => $offer['subtotal_minor'] - 1]);
        $reference = $this->postJson($path, $onePaisa)->assertCreated()
            ->assertJsonPath('terms.quoted_total_minor', 1)->json('reference');
        $this->postJson($path, $onePaisa)->assertOk()->assertJsonPath('reference', $reference);
        $this->postJson($path, $zero)->assertConflict();
        $this->assertDatabaseCount('payment_proofs', 0);
    }

    public function test_legacy_zero_quote_is_preserved_but_cannot_be_presented_for_payment(): void
    {
        config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.purchase_enabled' => true,
            'taxnest-connect-billing.activation_enabled' => true]);
        $this->actingAs($this->administrator('super_admin'), 'admin');
        $company = Company::create(['name' => 'Synthetic archived quote', 'ntn' => '9990632', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active', 'onboarding_completed' => true]);
        $path = $this->routeFor($company->id);
        $offer = $this->offer();
        $reference = $this->postJson($path, $offer)->assertCreated()->json('reference');
        $record = fn () => DB::table('connect_billing_quotes')->where('reference', $reference);
        $terms = json_decode($record()->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        $terms['quoted_total_minor'] = 0;
        $terms['discount_minor'] = $offer['subtotal_minor'];
        $snapshot = json_encode($terms, JSON_THROW_ON_ERROR);
        $record()->update(['snapshot' => $snapshot, 'snapshot_hash' => hash('sha256', $snapshot)]);

        $legacyOffer = array_replace($offer, ['discount_minor' => $terms['discount_minor']]);
        $this->postJson($path, $legacyOffer)->assertOk()
            ->assertJsonPath('reference', $reference)->assertJsonPath('activation', 'not_available');
        $this->getJson($path.'/'.$reference.'/preflight')->assertOk()
            ->assertJsonPath('quote.terms.quoted_total_minor', 0)
            ->assertJsonPath('activation.status', 'blocked')->assertJsonMissingPath('activation.review_url');
        $reviewUrl = route('admin.connect.billing.proof.show', [$company->id, $reference]);
        $this->get(route('admin.connect.billing.quotes.manage', [$company->id]))->assertOk()
            ->assertSee($reference)->assertDontSee($reviewUrl);

        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs($owner, 'web')->getJson('/di/connect/billing/quotes')
            ->assertOk()->assertJsonCount(0, 'quotes');
        $this->assertSame($snapshot, $record()->value('snapshot'));
        $this->assertDatabaseCount('subscription_invoices', 0);
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
    }

    public function test_admin_can_prepare_a_negotiated_pkr_quote_in_browser_without_charging_or_activating(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $company = Company::create(['name' => 'Synthetic Quote Console', 'ntn' => '9990630', 'product_type' => 'di']);
        $this->actingAs($this->administrator('super_admin'), 'admin');
        $url = route('admin.connect.billing.quotes.manage', [$company->id]);
        $save = route('admin.connect.billing.quotes.save-form', [$company->id]);
        $p = $this->offer() + ['subtotal_pkr' => '123.45', 'discount_pkr' => '1.26', 'overage_unit_pkr' => '0.05'];
        $this->get($url)->assertOk()->assertSee('Negotiated quotes')->assertSee('Save reviewed quote');
        $this->post($save, $p)->assertRedirect($url);
        $this->post($save, $p)->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('122.19');
        $this->postJson($save, array_replace($p, ['subtotal_pkr' => '1e5']))->assertUnprocessable();
        $this->postJson($save, array_replace($p, ['subtotal_pkr' => '123.456']))->assertUnprocessable();
        $this->postJson($save, array_replace($p, ['subtotal_pkr' => '123.46']))->assertConflict();
        $this->assertDatabaseCount('connect_billing_quotes', 1);
        $this->assertDatabaseCount('connect_invoice_admissions', 0);
        $this->assertDatabaseCount('payment_proofs', 0);
    }

    private function offer(): array
    {
        return [
            'request_id' => Str::uuid()->toString(), 'service' => 'fbr_pos_ims',
            'term_months' => 3, 'subtotal_minor' => 10000, 'discount_minor' => 1000,
            'invoice_allowance' => 100, 'overage_unit_minor' => 50,
            'expires_on' => today()->addDays(30)->toDateString(),
        ];
    }
}
