<?php

namespace Tests\Feature;

use App\Services\PosImsFee;
use App\Services\PosImsFeeDecisionPreview;
use Carbon\CarbonImmutable;
use App\Services\PosImsRegistrationEvidence as Evidence;
use DateTimeImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PosImsRegistrationEvidenceTest extends TestCase
{
    private const NO_FACTS = ['income_tax_reporting' => null, 'tier1_pos_fee' => null];
    private const IDENTITY = 'STRN:123456789';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->boolean('is_active')->default(true);
        });
        DB::table('branches')->insert([
            ['id' => 1, 'company_id' => 1],
            ['id' => 2, 'company_id' => 1],
            ['id' => 3, 'company_id' => 2],
        ]);
        $this->migration()->up();
    }

    public function test_fee_setup_status_needs_a_single_exact_reviewed_production_registration(): void
    {
        $this->enableRevocations();
        $this->travelTo(CarbonImmutable::parse('2026-12-04T00:00:00Z'));
        $binding = $this->binding();
        $this->record($binding, Evidence::TIER1_POS_FEE, false, ['effective_until_utc' => '2026-12-05 00:00:00']);
        $company = (new \App\Models\Company)->forceFill(['id' => 1, 'fbr_sales_tax_registration_number' => '123456789']);
        $profile = (new \App\Models\PosImsProfile)->forceFill([
            'company_id' => 1, 'enabled' => true, 'environment' => 'production',
            'production_confirmed_at' => now(), 'production_pos_id' => '203986',
        ]);
        $status = app(\App\Services\PosImsFeeSetupStatus::class);

        $this->assertSame('not_verified', $status->forCompany($company, $profile), 'An ambiguous outlet must not display a waiver.');
        DB::table('branches')->where('id', 2)->update(['is_active' => false]);
        $this->assertSame('off', $status->forCompany($company, $profile));
        $this->assertSame('not_verified', $status->forCompany($company, (clone $profile)->forceFill(['company_id' => 2])));
        $this->assertSame('not_verified', $status->forCompany($company, (clone $profile)->forceFill(['production_pos_id' => '203987'])));
        $this->assertSame('not_verified', $status->forCompany($company, (clone $profile)->forceFill(['environment' => 'sandbox'])));
        $this->record($binding, Evidence::TIER1_POS_FEE, true, [
            'effective_from_utc' => '2026-12-05 00:00:00', 'effective_until_utc' => '2026-12-06 00:00:00',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-05T00:00:00Z'));
        $this->assertSame('on', $status->forCompany($company, $profile));
        $this->travelTo(CarbonImmutable::parse('2026-12-06T00:00:00Z'));
        $this->assertSame('not_verified', $status->forCompany($company, $profile));
    }

    public function test_setup_and_checkout_preview_reject_impossible_fee_review_order(): void
    {
        $this->enableRevocations();
        $this->travelTo(CarbonImmutable::parse('2026-12-04T00:00:00Z'));
        DB::table('branches')->where('id', 2)->update(['is_active' => false]);
        $binding = $this->binding();
        $this->record($binding, Evidence::TIER1_POS_FEE, false, [
            'reviewed_at_utc' => '2026-12-01 08:59:59',
            'effective_until_utc' => '2026-12-05 00:00:00',
        ]);
        $company = (new \App\Models\Company)->forceFill(['id' => 1, 'fbr_sales_tax_registration_number' => '123456789']);
        $profile = (new \App\Models\PosImsProfile)->forceFill([
            'company_id' => 1, 'enabled' => true, 'environment' => 'production',
            'production_confirmed_at' => now(), 'production_pos_id' => '203986',
        ]);
        $status = app(\App\Services\PosImsFeeSetupStatus::class);

        $this->assertSame('not_verified', $status->forCompany($company, $profile));
        $this->assertNull($this->feePreview());
        $this->assertFalse($this->read()['tier1_pos_fee']);

        $facts = DB::table('pos_ims_registration_facts')->where('binding_id', $binding);
        $facts->update(['reviewed_at_utc' => '2026-12-03 01:00:00']);
        $this->assertSame('not_verified', $status->forCompany($company, $profile));
        $this->assertNull($this->feePreview());
        $this->assertFalse($this->read()['tier1_pos_fee']);

        $facts->update(['effective_from_utc' => '2026-12-03 01:00:00']);
        $this->assertSame('off', $status->forCompany($company, $profile));
        $this->assertSame(0, $this->feePreview()?->proposedRupees);
    }

    private function migration(): object
    {
        return require database_path('migrations/2027_01_02_140000_create_pos_ims_registration_evidence.php');
    }

    private function binding(int $branch = 1, string $pos = '203986'): int
    {
        return DB::table('pos_ims_registration_bindings')->insertGetId([
            'company_id' => 1,
            'branch_id' => $branch,
            'scope_hash' => Evidence::productionScopeHash(1, $branch, self::IDENTITY, $pos),
            'reviewed_by' => 100,
            'evidence_reference' => 'synthetic-binding-review',
            'reviewed_at_utc' => '2026-12-01 09:00:00',
        ]);
    }

    private function record(int $binding, string $fact, bool $applies, array $override = []): void
    {
        DB::table('pos_ims_registration_facts')->insert(array_replace([
            'binding_id' => $binding,
            'invoice_scope' => 'retail_bill',
            'fact' => $fact,
            'applicable' => $applies,
            'reviewed_by' => 101,
            'authority_reference' => 'synthetic-authority',
            'evidence_reference' => 'synthetic-independent-review',
            'reviewed_at_utc' => '2026-12-01 09:10:00',
            'effective_from_utc' => '2026-12-03 00:00:00',
            'effective_until_utc' => null,
        ], $override));
    }

    private function read(
        int $branch = 1,
        string $pos = '203986',
        string $at = '2026-12-04T00:00:00Z',
        int $company = 1,
        string $identity = self::IDENTITY,
        string $scope = 'retail_bill',
    ): array {
        return (new Evidence)->factsForReviewedRoute($company, $branch, $identity, $pos, $scope, new DateTimeImmutable($at));
    }

    public function test_dual_same_registration_and_mixed_outlets_use_independent_facts(): void
    {
        $first = $this->binding();
        $second = $this->binding(2, '203987');
        $this->record($first, Evidence::INCOME_TAX_REPORTING, true);
        $this->record($first, Evidence::TIER1_POS_FEE, true);
        $this->record($second, Evidence::INCOME_TAX_REPORTING, true);
        $this->record($second, Evidence::TIER1_POS_FEE, false);
        $this->assertSame(['income_tax_reporting' => true, 'tier1_pos_fee' => true], $this->read());
        $this->assertSame(['income_tax_reporting' => true, 'tier1_pos_fee' => false], $this->read(2, '203987'));
        $this->assertSame(self::NO_FACTS, $this->read(2));
        $this->assertSame(self::NO_FACTS, $this->read(company: 2));
        $this->assertSame(self::NO_FACTS, $this->read(identity: 'STRN:987654321'));
        $this->assertSame(self::NO_FACTS, $this->read(scope: 'services'));
        Http::assertNothingSent();
    }

    public function test_review_and_half_open_effective_dates_can_never_backfill_a_fact(): void
    {
        $binding = $this->binding();
        $this->record($binding, Evidence::TIER1_POS_FEE, true, [
            'reviewed_at_utc' => '2026-12-03 04:00:00',
            'effective_until_utc' => '2026-12-04 00:00:00',
        ]);
        $this->assertSame(self::NO_FACTS, $this->read(at: '2026-12-02T23:59:59Z'));
        $this->assertSame(self::NO_FACTS, $this->read(at: '2026-12-03T03:59:59Z'));
        $this->assertSame(['income_tax_reporting' => null, 'tier1_pos_fee' => true], $this->read(at: '2026-12-03T09:00:00+05:00'));
        $this->assertSame(self::NO_FACTS, $this->read());
    }

    public function test_overlapping_fee_facts_return_unknown_without_affecting_reporting_evidence(): void
    {
        $binding = $this->binding();
        $this->record($binding, Evidence::INCOME_TAX_REPORTING, true);
        $this->record($binding, Evidence::TIER1_POS_FEE, true);
        $this->record($binding, Evidence::TIER1_POS_FEE, false);
        $this->assertSame(['income_tax_reporting' => true, 'tier1_pos_fee' => null], $this->read());
    }

    public function test_empty_or_reviewed_evidence_never_reprices_existing_signed_or_legacy_amounts(): void
    {
        Schema::create('pos_transactions', function (Blueprint $table): void {
            $table->id();
            $table->decimal('fbr_service_charge', 12, 2)->default(0);
        });
        $this->assertSame(self::NO_FACTS, $this->read());
        $this->record($this->binding(), Evidence::TIER1_POS_FEE, false);
        $this->assertSame(['income_tax_reporting' => null, 'tier1_pos_fee' => false], $this->read());
        $signedOne = Request::create('/', 'POST', ['fbr_service_charge' => 0]);
        $signedZero = Request::create('/', 'POST', ['fbr_service_charge' => 1]);
        // Request fields and today's evidence must not override the original
        // signed amount, including snapshots from before the fee field existed.
        $this->assertSame(1.0, PosImsFee::forCheckout($signedOne, 1, true, ['fbr_service_charge' => 1]));
        $this->assertSame(0.0, PosImsFee::forCheckout($signedZero, 1, true, ['fbr_service_charge' => 0]));
        $this->assertSame(0.0, PosImsFee::forCheckout($signedZero, 1, true, []));
        $legacy = Request::create('/', 'POST', ['offline_queued_at' => '2026-11-30T00:00:00Z', 'fbr_service_charge' => 1]);
        $legacyWithoutFee = Request::create('/', 'POST', ['offline_queued_at' => '2026-11-30T00:00:00Z']);
        $this->assertSame(1.0, PosImsFee::forCheckout($legacy, 1, true));
        $this->assertSame(0.0, PosImsFee::forCheckout($legacyWithoutFee, 1, true));
    }

    private function feePreview(
        int $branch = 1,
        string $pos = '203986',
        string $at = '2026-12-04T00:00:00Z',
        int $company = 1,
        string $identity = self::IDENTITY,
        string $scope = 'retail_bill',
        string $saleHash = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ): ?PosImsFeeDecisionPreview {
        return (new Evidence)->proposedFinalizationSnapshotForVerifiedRoute(
            $company, $branch, $identity, $pos, $scope, $saleHash, new DateTimeImmutable($at),
        );
    }

    private function enableRevocations(): void
    {
        (require database_path('migrations/2027_01_02_140100_create_pos_ims_registration_fact_revocations.php'))->up();
        $this->travelTo(CarbonImmutable::parse('2026-12-05T00:00:00Z'));
    }

    public function test_fee_preview_binds_one_exact_review_revision_without_inheriting_other_routes(): void
    {
        $this->enableRevocations();
        Http::fake();
        $charged = $this->binding();
        $exemptOutlet = $this->binding(2, '203987');
        $exemptSecondRegistration = $this->binding(1, '203988');
        $window = ['effective_until_utc' => '2026-12-06 00:00:00'];

        $this->record($charged, Evidence::INCOME_TAX_REPORTING, false, $window);
        $this->record($charged, Evidence::TIER1_POS_FEE, true, $window);
        $this->record($exemptOutlet, Evidence::INCOME_TAX_REPORTING, true, $window);
        $this->record($exemptOutlet, Evidence::TIER1_POS_FEE, false, $window);
        $this->record($exemptSecondRegistration, Evidence::TIER1_POS_FEE, false, $window);

        $snapshot = $this->feePreview(at: '2026-12-04T05:00:00+05:00');
        $this->assertNotNull($snapshot);
        $this->assertSame(1, $snapshot->companyId);
        $this->assertSame(1, $snapshot->branchId);
        $this->assertSame('retail_bill', $snapshot->invoiceScope);
        $this->assertSame(str_repeat('a', 64), $snapshot->finalizedSaleHash);
        $this->assertSame('2026-12-04T00:00:00Z', $snapshot->finalizedAtUtc);
        $this->assertSame(Evidence::productionScopeHash(1, 1, self::IDENTITY, '203986'), $snapshot->registrationScopeHash);
        $this->assertSame($charged, $snapshot->bindingRevisionId);
        $this->assertSame('ims_tier1_evidence_v1', $snapshot->policyRevision);
        $this->assertSame((int) DB::table('pos_ims_registration_facts')->where('binding_id', $charged)
            ->where('fact', Evidence::TIER1_POS_FEE)->value('id'), $snapshot->factRevisionId);
        $this->assertSame(1, $snapshot->proposedRupees);
        $this->assertSame(0, $this->feePreview(2, '203987')?->proposedRupees);
        $this->assertSame(0, $this->feePreview(1, '203988')?->proposedRupees);
        $this->assertNull($this->feePreview(2));
        $this->assertNull($this->feePreview(3, company: 1));
        $this->assertNull($this->feePreview(company: 2));
        $this->assertNull($this->feePreview(identity: 'STRN:123456780'));
        $this->assertNull($this->feePreview(scope: 'services'));
        $this->assertNull($this->feePreview(saleHash: 'untrusted'));
        $this->assertSame(5, DB::table('pos_ims_registration_facts')->count());
        Http::assertNothingSent();
    }

    public function test_fee_preview_requires_bounded_unambiguous_nonwithdrawn_evidence_without_rewriting_old_decision(): void
    {
        $binding = $this->binding();
        $window = ['effective_until_utc' => '2026-12-05 00:00:00'];
        $this->record($binding, Evidence::INCOME_TAX_REPORTING, true, $window);
        $this->record($binding, Evidence::TIER1_POS_FEE, true, $window);
        $this->assertNull($this->feePreview()); // Incomplete schema must not confer authority.
        $this->enableRevocations();
        $snapshot = $this->feePreview();
        $this->assertSame(1, $snapshot?->proposedRupees);
        $this->assertNull($this->feePreview(at: '2026-12-02T23:59:59Z'));
        $this->assertNull($this->feePreview(at: '2026-12-05T00:00:00Z'));
        $this->assertNull($this->feePreview(at: '2026-12-06T00:00:00Z'));
        DB::table('pos_ims_registration_fact_revocations')->insert([
            'fact_id' => $snapshot->factRevisionId,
            'reviewed_by' => 101,
            'evidence_reference' => 'synthetic-withdrawal',
            'reviewed_at_utc' => '2026-12-04 07:30:00',
            'effective_at_utc' => '2026-12-04 08:00:00',
        ]);
        $this->assertNull($this->feePreview(at: '2026-12-04T08:00:00Z'));
        $this->assertSame($snapshot->factRevisionId, $this->feePreview()?->factRevisionId);
        $this->assertSame(1, $snapshot->proposedRupees);

        $this->record($binding, Evidence::TIER1_POS_FEE, false, $window);
        $this->assertNull($this->feePreview()); // Conflicting revisions must not waive a fee.
        $other = $this->binding(2, '203987');
        $this->record($other, Evidence::TIER1_POS_FEE, false);
        $this->assertNull($this->feePreview(2, '203987')); // Unbounded import is not current review authority.
    }

    public function test_fee_preview_rejects_a_misbound_scope_and_never_derives_fee_from_income_tax(): void
    {
        $this->enableRevocations();
        $window = ['effective_until_utc' => '2026-12-06 00:00:00'];
        // Even an internally consistent registration hash cannot make a
        // branch owned by another tenant available to the requested company.
        $misbound = $this->binding(3);
        $this->record($misbound, Evidence::TIER1_POS_FEE, false, $window);
        $this->assertNull($this->feePreview(3));
        $this->assertNull($this->feePreview(3, company: 2));

        $incomeOnly = $this->binding();
        $this->record($incomeOnly, Evidence::INCOME_TAX_REPORTING, true, $window);
        $this->assertSame(['income_tax_reporting' => true, 'tier1_pos_fee' => null], $this->read());
        $this->assertNull($this->feePreview());
        $this->assertNull($this->feePreview(pos: '0203986'));
    }

    public function test_new_preview_refuses_same_registration_across_outlets_but_preserves_history(): void
    {
        $this->enableRevocations();
        Http::fake();
        $window = ['effective_until_utc' => '2026-12-06 00:00:00'];
        $firstOutlet = $this->binding();
        $this->record($firstOutlet, Evidence::TIER1_POS_FEE, true, $window);
        $anchoredPreview = $this->feePreview();
        $this->assertSame(1, $anchoredPreview?->proposedRupees);

        // Simulate retained legacy evidence that predates the writer guard.
        $duplicate = $this->binding(2);
        $this->record($duplicate, Evidence::TIER1_POS_FEE, false, $window);
        $other = $this->binding(2, '203987');
        $this->record($other, Evidence::TIER1_POS_FEE, false, $window);

        $this->assertNull($this->feePreview());
        $this->assertNull($this->feePreview(2));
        $this->assertSame(0, $this->feePreview(2, '203987')?->proposedRupees);
        $this->assertTrue($this->read()[Evidence::TIER1_POS_FEE]);
        $this->assertSame(1, $anchoredPreview->proposedRupees);

        // Inactive outlets retain evidence; status is not a transfer signal.
        DB::table('branches')->where('id', 2)->update(['is_active' => false]);
        $this->assertNull($this->feePreview());
        $this->assertSame(3, DB::table('pos_ims_registration_facts')->count());
        $this->assertSame(0, DB::table('pos_ims_registration_fact_revocations')->count());
        Http::assertNothingSent();
    }

    public function test_fee_preview_requires_the_binding_before_review_and_a_prospective_window(): void
    {
        $this->enableRevocations();
        Http::fake();
        $window = ['effective_until_utc' => '2026-12-06 00:00:00'];
        $this->record($this->binding(), Evidence::TIER1_POS_FEE, false,
            ['reviewed_at_utc' => '2026-12-01 08:59:59'] + $window);
        $this->record($this->binding(1, '203987'), Evidence::TIER1_POS_FEE, true,
            ['reviewed_at_utc' => '2026-12-03 00:00:01'] + $window);
        $this->record($this->binding(1, '203988'), Evidence::TIER1_POS_FEE, false, [
            'reviewed_at_utc' => '2026-12-01 09:00:00',
            'effective_from_utc' => '2026-12-01 09:00:00',
        ] + $window);

        // Imported history remains readable even where a new proposal must be unknown.
        $this->assertFalse($this->read()[Evidence::TIER1_POS_FEE]);
        $this->assertTrue($this->read(pos: '203987')[Evidence::TIER1_POS_FEE]);
        $this->assertNull($this->feePreview());
        $this->assertNull($this->feePreview(pos: '203987'));
        $this->assertSame(0, $this->feePreview(pos: '203988', at: '2026-12-01T09:00:00Z')?->proposedRupees);
        $this->assertSame(3, DB::table('pos_ims_registration_facts')->count());
        Http::assertNothingSent();
    }

    public function test_rollback_refuses_to_remove_existing_review_evidence(): void
    {
        $this->binding();
        try {
            $this->migration()->down();
            $this->fail('Retained review evidence must prevent rollback.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Retain reviewed IMS registration evidence', $error->getMessage());
        }
        $this->assertSame(1, DB::table('pos_ims_registration_bindings')->count());
        $this->assertTrue(Schema::hasTable('pos_ims_registration_facts'));
    }
}
