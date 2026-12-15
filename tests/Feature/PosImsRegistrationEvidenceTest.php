<?php

namespace Tests\Feature;

use App\Services\PosImsFee;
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
        $checkout = Request::create('/', 'POST');
        $this->assertSame(1.0, PosImsFee::forCheckout($checkout, 1, true, ['fbr_service_charge' => 1]));
        $this->assertSame(0.0, PosImsFee::forCheckout($checkout, 1, true, ['fbr_service_charge' => 0]));
        $legacy = Request::create('/', 'POST', ['offline_queued_at' => '2026-11-30T00:00:00Z', 'fbr_service_charge' => 1]);
        $this->assertSame(1.0, PosImsFee::forCheckout($legacy, 1, true));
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
