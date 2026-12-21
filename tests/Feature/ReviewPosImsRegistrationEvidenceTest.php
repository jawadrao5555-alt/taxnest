<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\PosImsRegistrationEvidence as Evidence;
use App\Services\ReviewPosImsRegistrationEvidence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReviewPosImsRegistrationEvidenceTest extends TestCase
{
    private const COMPANY = 10;
    private const BRANCH = 21;
    private const POS = '203986';
    private const TAXPAYER = 'STRN:123456789';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        Schema::create('admin_users', function (Blueprint $table): void {
            $table->id();
            $table->string('role');
        });
        DB::table('admin_users')->insert([['id' => 1, 'role' => 'super_admin'], ['id' => 2, 'role' => 'admin']]);
        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->string('action');
            $table->string('target_type');
            $table->unsignedBigInteger('target_id');
            $table->text('metadata');
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->softDeletes();
            foreach (['status', 'company_status', 'product_type', 'fbr_sales_tax_registration_number'] as $name) {
                $table->string($name);
            }
        });
        DB::table('companies')->insert(['id' => self::COMPANY, 'status' => 'approved',
            'company_status' => 'active', 'product_type' => 'pos', 'fbr_sales_tax_registration_number' => '123456789']);
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->boolean('is_active')->default(true);
        });
        DB::table('branches')->insert([['id' => self::BRANCH, 'company_id' => self::COMPANY], ['id' => 22, 'company_id' => 11]]);
        Schema::create('pos_ims_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->unique();
            $table->boolean('enabled')->default(true);
            $table->string('environment');
            $table->string('production_pos_id');
            $table->dateTime('production_confirmed_at')->nullable();
        });
        DB::table('pos_ims_profiles')->insert(['company_id' => self::COMPANY, 'environment' => 'production',
            'production_pos_id' => self::POS, 'production_confirmed_at' => '2026-12-02 00:00:00']);
        (require database_path('migrations/2027_01_02_140000_create_pos_ims_registration_evidence.php'))->up();
        (require database_path('migrations/2027_01_02_140100_create_pos_ims_registration_fact_revocations.php'))->up();
        $this->travelTo(Carbon::parse('2026-12-03T00:00:00Z'));
    }

    public function test_review_scope_diagnostics_are_direct_super_admin_only_and_company_scoped(): void
    {
        $this->withoutVite();
        $page = route('saas.admin.companies.ims-fee-review', self::COMPANY);
        $this->actingAs(AdminUser::findOrFail(2), 'admin')->get($page)->assertForbidden()->assertDontSee('data-fee-scope');
        // The middleware drops orphaned impersonation flags. Supply a real session pair.
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->boolean('is_active');
            $t->softDeletes();
        });
        DB::table('users')->insert(['id' => 1, 'company_id' => self::COMPANY, 'is_active' => true]);
        $this->actingAs(\App\Models\User::findOrFail(1), 'pos')
            ->actingAs(AdminUser::findOrFail(1), 'admin')->withSession(['impersonation' => [
                'readonly' => true, 'mode' => 'view', 'guard' => 'pos', 'admin_id' => 1, 'company_id' => self::COMPANY,
            ]])->get($page)->assertForbidden()->assertDontSee('data-fee-scope');
        session()->forget('impersonation');
        DB::table('companies')->insert(['id' => 11, 'product_type' => 'pos', 'status' => 'pending',
            'company_status' => 'inactive', 'fbr_sales_tax_registration_number' => 'foreign-secret']);
        $this->get(route('saas.admin.companies.ims-fee-review', 11))->assertOk()
            ->assertSee('data-check="approved">Fail', false)->assertSee('data-check="active">Fail', false)
            ->assertSee('data-check="unique_profile">Fail', false)->assertSee('data-check="enabled">Unknown', false)
            ->assertSee('data-check="confirmed">Unknown', false)->assertSee('data-check="pos_format">Unknown', false)
            ->assertDontSee('foreign-secret')->assertDontSee('expected_scope_hash');
        $this->get($page)->assertOk()->assertSee('data-check="approved">Pass', false)
            ->assertSee('data-check="active">Pass', false)->assertSee('data-check="unique_profile">Pass', false)
            ->assertSee('expected_scope_hash')->assertDontSee('foreign-secret');
        DB::table('companies')->where('id', 11)->update(['product_type' => 'other']);
        $foreignProduct = route('saas.admin.companies.ims-fee-review', 11);
        $this->get($foreignProduct)->assertRedirect('/admin/dashboard')->assertDontSee('data-fee-scope');
        $this->getJson($foreignProduct)->assertNotFound()->assertDontSee('data-fee-scope');
        Http::assertNothingSent();
    }

    public function test_review_scope_distinguishes_confirmation_and_identifier_failures_without_disclosing_inputs(): void
    {
        $this->withoutVite();
        $this->actingAs(AdminUser::findOrFail(1), 'admin');
        $page = route('saas.admin.companies.ims-fee-review', self::COMPANY);
        Schema::table('companies', fn (Blueprint $t) => $t->string('ntn')->nullable());
        Schema::table('pos_ims_profiles', fn (Blueprint $t) => $t->text('production_token')->nullable());
        DB::table('branches')->where('company_id', self::COMPANY)->delete();
        $company = fn () => DB::table('companies')->where('id', self::COMPANY);
        $profile = fn () => DB::table('pos_ims_profiles')->where('company_id', self::COMPANY);
        $company()->update(['ntn' => '765432198', 'fbr_sales_tax_registration_number' => 'bad-strn']);
        $profile()->update(['production_token' => 'fixture-private-token', 'production_pos_id' => '987654321']);
        $this->get($page)->assertOk()->assertSee('Selected taxpayer field · STRN')
            ->assertSee('data-check="outlet">Pass', false)->assertSee('data-check="confirmed">Pass', false)
            ->assertSee('data-check="taxpayer_format">Fail', false)->assertSee('data-check="pos_format">Pass', false)
            ->assertDontSee('expected_scope_hash')->assertDontSee('bad-strn')->assertDontSee('765432198')
            ->assertDontSee('987654321')->assertDontSee('fixture-private-token');
        $company()->update(['fbr_sales_tax_registration_number' => '']);
        $profile()->update(['production_confirmed_at' => null]);
        $this->get($page)->assertOk()->assertSee('Selected taxpayer field · NTN')
            ->assertSee('data-check="taxpayer_format">Pass', false)->assertSee('data-check="confirmed">Fail', false)
            ->assertDontSee('expected_scope_hash')->assertDontSee('765432198')->assertDontSee('987654321');
        $profile()->update(['production_confirmed_at' => '2026-12-02 00:00:00', 'production_pos_id' => 'bad-pos']);
        $this->get($page)->assertOk()->assertSee('data-check="pos_format">Fail', false)
            ->assertDontSee('bad-pos')->assertDontSee('expected_scope_hash');
        $profile()->update(['production_pos_id' => '987654321', 'enabled' => false, 'environment' => 'sandbox']);
        $this->get($page)->assertOk()->assertSee('data-check="enabled">Fail', false)
            ->assertSee('data-check="production">Fail', false)->assertDontSee('expected_scope_hash');
        $profile()->update(['enabled' => true, 'environment' => 'production']);
        $before = $profile()->first();
        $response = $this->get($page)->assertOk()->assertSee('expected_scope_hash')
            ->assertSee('Record an On/Off decision')->assertDontSee('Activate reviewed Rs 0')
            ->assertDontSee('765432198')->assertDontSee('fixture-private-token');
        $this->assertSame(1, preg_match('/data-fee-scope>(.*?)<\/section>/s', $response->getContent(), $panel));
        $this->assertStringNotContainsString('987654321', $panel[1]);
        $this->assertStringNotContainsString('<input', $panel[1]);
        $this->assertEquals($before, $profile()->first());
        DB::table('branches')->insert(['company_id' => self::COMPANY, 'is_active' => false]);
        $this->get($page)->assertOk()->assertSee('data-check="outlet">Fail', false)->assertDontSee('expected_scope_hash');
        $this->assertDatabaseCount('pos_ims_registration_bindings', 0);
        $this->assertDatabaseCount('pos_ims_registration_facts', 0);
        $this->assertDatabaseCount('admin_audit_logs', 0);
        Http::assertNothingSent();
    }

    public function test_admin_review_http_rejects_an_unverified_or_foreign_outlet_and_records_only_a_fee_fact(): void
    {
        $url = fn (int $outlet) => route('saas.admin.companies.ims-fee-review.record', [self::COMPANY, $outlet]);
        $data = $this->fact(Evidence::INCOME_TAX_REPORTING, 'not_applicable');
        $this->actingAs(AdminUser::findOrFail(2), 'admin')->post($url(self::BRANCH), $data)->assertForbidden();
        $this->actingAs(AdminUser::findOrFail(1), 'admin')->post($url(22), $data)->assertConflict();
        $this->postJson($url(self::BRANCH), array_replace($data, ['finding' => 'unknown']))->assertUnprocessable();
        $this->assertDatabaseCount('pos_ims_registration_bindings', 0);
        $this->assertDatabaseCount('pos_ims_registration_facts', 0);
        $this->post($url(self::BRANCH), $data)->assertRedirect(route('saas.admin.companies.ims-fee-review', self::COMPANY));
        $this->assertDatabaseHas('pos_ims_registration_facts', ['fact' => Evidence::TIER1_POS_FEE, 'applicable' => false]);
        $this->assertDatabaseCount('pos_ims_registration_facts', 1);
        Http::assertNothingSent();
    }

    public function test_admin_can_withdraw_future_fee_finding_after_the_route_changes(): void
    {
        $this->withoutVite();
        $page = route('saas.admin.companies.ims-fee-review', self::COMPANY);
        $data = $this->fact(Evidence::TIER1_POS_FEE, 'not_applicable');
        $this->actingAs(AdminUser::findOrFail(1), 'admin')
            ->post(route('saas.admin.companies.ims-fee-review.record', [self::COMPANY, self::BRANCH]), $data)
            ->assertRedirect($page);
        $binding = DB::table('pos_ims_registration_bindings')->first();
        $factId = DB::table('pos_ims_registration_facts')->value('id');
        $withdraw = route('saas.admin.companies.ims-fee-review.withdraw',
            [self::COMPANY, self::BRANCH, $binding->id, $factId]);

        $this->get($page)->assertOk()->assertSee('Not verified')
            ->assertSee('Withdraw scheduled finding')->assertSee($withdraw);
        DB::table('pos_ims_profiles')->where('company_id', self::COMPANY)->update(['production_pos_id' => '203987']);
        $this->get($page)->assertOk()->assertSee('Retained registration')->assertSee($withdraw);
        $this->post($withdraw, $this->packet(['effective_at_utc' => '2026-12-03T12:00:00Z']))
            ->assertRedirect($page);

        DB::table('pos_ims_profiles')->where('company_id', self::COMPANY)->update(['production_pos_id' => self::POS]);
        $this->travelTo(Carbon::parse('2026-12-04T00:00:00Z'));
        $this->get($page)->assertOk()->assertSee('Not verified')->assertDontSee($withdraw);
        $this->assertDatabaseCount('pos_ims_registration_facts', 1);
        $this->assertDatabaseHas('pos_ims_registration_fact_revocations', ['fact_id' => $factId]);
        Http::assertNothingSent();
    }

    public function test_company_default_review_needs_zero_saved_rows_and_cannot_follow_a_new_branch(): void
    {
        $this->withoutVite();
        $this->actingAs(AdminUser::findOrFail(1), 'admin');
        $page = route('saas.admin.companies.ims-fee-review', self::COMPANY);
        $record = route('saas.admin.companies.ims-fee-review.record', [self::COMPANY, 0]);
        $scope = Evidence::productionScopeHash(self::COMPANY, 0, self::TAXPAYER, self::POS);
        $packet = $this->fact(Evidence::TIER1_POS_FEE, 'not_applicable', ['expected_scope_hash' => $scope]);
        $this->assertNotSame($scope, $this->packet()['expected_scope_hash']);
        $this->post($record, $packet)->assertConflict();
        DB::table('branches')->where('id', self::BRANCH)->update(['is_active' => false]);
        $this->post($record, $packet)->assertConflict();
        Schema::table('branches', fn (Blueprint $t) => $t->softDeletes());
        DB::table('branches')->where('id', self::BRANCH)->update(['is_active' => true, 'deleted_at' => now()]);
        $this->post($record, $packet)->assertConflict();
        DB::table('branches')->where('id', self::BRANCH)->delete();
        $this->get($page)->assertOk()->assertSee('Company default (head office)')
            ->assertSee('Operating outlets: 1')->assertSee('Additional branches: 0');
        $this->post($record, array_replace($packet, ['independent_evidence_reviewed' => false]))
            ->assertSessionHasErrors('independent_evidence_reviewed');
        $this->post($record, $packet)->assertRedirect($page);
        $this->assertDatabaseMissing('branches', ['company_id' => self::COMPANY]);
        $this->travelTo(Carbon::parse('2026-12-04T01:00:00Z'));
        $read = fn (int $branch) => (new Evidence)->currentFeeFinding(self::COMPANY, $branch,
            self::TAXPAYER, self::POS, 'retail_bill', now());
        $this->assertFalse($read(0)['applicable']);
        DB::table('branches')->insert(['id' => 24, 'company_id' => self::COMPANY]);
        $this->assertNull($read(0));
        $this->assertNull($read(24));
        $this->post(route('saas.admin.companies.ims-fee-review.record', [self::COMPANY, 24]),
            array_replace($packet, ['expected_scope_hash' => Evidence::productionScopeHash(self::COMPANY, 24, self::TAXPAYER, self::POS)]))
            ->assertConflict();
        Http::assertNothingSent();
    }

    public function test_outlet_activation_is_explicit_audited_and_requires_a_current_verified_negative_finding(): void
    {
        $this->withoutVite();
        config(['pra_di_sandbox.reviewed_online_fee' => false]);
        (require database_path('migrations/2027_01_05_120000_create_pos_ims_checkout_decisions.php'))->up();
        (require database_path('migrations/2027_01_06_120000_create_pos_ims_fee_activations.php'))->up();
        DB::table('branches')->where('company_id', self::COMPANY)->delete();
        $scope = Evidence::productionScopeHash(self::COMPANY, 0, self::TAXPAYER, self::POS);
        $page = route('saas.admin.companies.ims-fee-review', self::COMPANY);
        $url = fn (int $id) => route('saas.admin.companies.ims-fee-review.activation', [self::COMPANY, 0, $id]);
        $input = ['expected_scope_hash' => $scope, 'production_pos_id' => self::POS, 'confirm_outlet' => 'yes', 'action' => 'activate'];
        $this->actingAs(AdminUser::findOrFail(2), 'admin')->post($url(1), $input)->assertForbidden();
        $this->actingAs(AdminUser::findOrFail(1), 'admin')->post($url(1), $input)->assertConflict();
        $this->get(route('saas.admin.companies.ims-fee-review.select', ['company_id' => self::COMPANY]))
            ->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Select company')->assertDontSee('Activate reviewed Rs 0');
        $this->post(route('saas.admin.companies.ims-fee-review.record', [self::COMPANY, 0]),
            $this->fact(Evidence::TIER1_POS_FEE, 'not_applicable', ['expected_scope_hash' => $scope]))->assertRedirect($page);
        $id = (int) DB::table('pos_ims_registration_facts')->value('id');
        $this->post($url($id), $input)->assertConflict();
        $this->travelTo(Carbon::parse('2026-12-04T01:00:00Z'));
        $this->get($page)->assertOk()->assertSee('Activate reviewed Rs 0');
        $this->post($url($id + 1), $input)->assertConflict();
        $this->post($url($id), array_replace($input, ['production_pos_id' => '99999']))->assertConflict();
        $this->post($url($id), array_diff_key($input, ['production_pos_id' => true]))->assertSessionHasErrors('production_pos_id');
        DB::table('branches')->insert(['company_id' => self::COMPANY]);
        $this->post($url($id), $input)->assertConflict();
        DB::table('branches')->where('company_id', self::COMPANY)->delete();
        $this->post($url($id), array_replace($input, ['expected_scope_hash' => str_repeat('a', 64)]))->assertConflict();
        $this->post($url($id), array_replace($input, ['confirm_outlet' => false]))->assertSessionHasErrors('confirm_outlet');
        $this->assertDatabaseCount('pos_ims_fee_activations', 0);
        $this->post($url($id), $input)->assertRedirect($page);
        $this->assertDatabaseHas('pos_ims_fee_activations', ['company_id' => self::COMPANY, 'branch_id' => 0,
            'production_pos_id' => self::POS, 'scope_hash' => $scope, 'fact_id' => $id, 'activated_by' => 1]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'ims_fee_outlet_activated']);
        DB::table('pos_ims_profiles')->update(['production_pos_id' => '54321']);
        $this->get($page)->assertOk()->assertSee('Inactive for this route');
        $this->post($url($id), array_replace($input, ['action' => 'stop']))->assertRedirect($page);
        $this->assertDatabaseCount('pos_ims_fee_activations', 0);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'ims_fee_outlet_stopped']);
        $this->assertFalse(config('pra_di_sandbox.reviewed_online_fee'));
        Http::assertNothingSent();
    }

    private function packet(array $overrides = []): array
    {
        return array_replace([
            'expected_scope_hash' => Evidence::productionScopeHash(self::COMPANY, self::BRANCH, self::TAXPAYER, self::POS),
            'evidence_reference' => 'vault:synthetic-reviewed-document',
            'evidence_sha256' => hash('sha256', 'synthetic-document'),
            'review_note' => 'Synthetic independent evidence review.',
            'independent_evidence_reviewed' => true,
        ], $overrides);
    }

    private function fact(string $type, string $finding, array $overrides = []): array
    {
        return $this->packet($overrides + [
            'invoice_scope' => 'retail_bill', 'fact' => $type, 'finding' => $finding,
            'authority_reference' => 'policy:synthetic',
            'effective_from_utc' => '2026-12-04T00:00:00Z',
            'effective_until_utc' => '2026-12-05T00:00:00Z',
        ]);
    }

    private function rejects(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail('An unauthorized or conflicting operation succeeded.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    public function test_only_direct_superadmin_may_append_review_evidence(): void
    {
        $work = new ReviewPosImsRegistrationEvidence;
        $this->actingAs(AdminUser::findOrFail(2), 'admin');
        $this->rejects(403, fn () => $work->recordBinding(self::COMPANY, self::BRANCH, $this->packet()));
        $this->actingAs(AdminUser::findOrFail(1), 'admin')->withSession(['impersonation' => ['readonly' => true]]);
        $this->rejects(403, fn () => $work->recordBinding(self::COMPANY, self::BRANCH, $this->packet()));
        $this->assertSame(0, DB::table('pos_ims_registration_bindings')->count());
        $this->assertSame(0, DB::table('admin_audit_logs')->count());
    }

    public function test_audits_distinct_prospective_facts_and_refuses_overlap_or_foreign_outlet(): void
    {
        $work = new ReviewPosImsRegistrationEvidence;
        $this->actingAs(AdminUser::findOrFail(1), 'admin');
        $this->rejects(409, fn () => $work->recordBinding(self::COMPANY, 22, $this->packet()));
        $id = $work->recordBinding(self::COMPANY, self::BRANCH, $this->packet());
        $this->rejects(409, fn () => $work->recordBinding(self::COMPANY, self::BRANCH, $this->packet()));
        $this->rejects(422, fn () => $work->recordFact(self::COMPANY, self::BRANCH, $id,
            $this->fact(Evidence::TIER1_POS_FEE, 'applicable', ['effective_from_utc' => '2026-12-02T00:00:00Z'])));
        $work->recordFact(self::COMPANY, self::BRANCH, $id, $this->fact(Evidence::INCOME_TAX_REPORTING, 'applicable'));
        $work->recordFact(self::COMPANY, self::BRANCH, $id, $this->fact(Evidence::TIER1_POS_FEE, 'not_applicable'));
        $this->rejects(409, fn () => $work->recordFact(self::COMPANY, self::BRANCH, $id, $this->fact(Evidence::TIER1_POS_FEE, 'applicable')));
        $this->assertSame(3, DB::table('admin_audit_logs')->count());
        $this->assertSame(['income_tax_reporting' => true, 'tier1_pos_fee' => false], (new Evidence)->factsForReviewedRoute(
            self::COMPANY, self::BRANCH, self::TAXPAYER, self::POS, 'retail_bill', new \DateTimeImmutable('2026-12-04T00:00:00Z')
        ));
        DB::table('pos_ims_profiles')->where('company_id', self::COMPANY)->update(['production_pos_id' => '203987']);
        $this->rejects(409, fn () => $work->recordFact(self::COMPANY, self::BRANCH, $id, $this->fact(Evidence::TIER1_POS_FEE, 'applicable')));
        $this->assertSame(2, DB::table('pos_ims_registration_facts')->count());
        Http::assertNothingSent();
    }

    public function test_company_profile_cannot_authorize_new_reviews_for_sibling_outlets(): void
    {
        $work = new ReviewPosImsRegistrationEvidence;
        $this->actingAs(AdminUser::findOrFail(1), 'admin');
        $binding = $work->recordBinding(self::COMPANY, self::BRANCH, $this->packet());
        $old = $work->recordFact(self::COMPANY, self::BRANCH, $binding, $this->fact(Evidence::TIER1_POS_FEE, 'applicable'));
        DB::table('branches')->insert(['id' => 23, 'company_id' => self::COMPANY]);

        $siblingPacket = $this->packet([
            'expected_scope_hash' => Evidence::productionScopeHash(self::COMPANY, 23, self::TAXPAYER, self::POS),
        ]);
        $this->rejects(409, fn () => $work->recordBinding(self::COMPANY, 23, $siblingPacket));
        $this->rejects(409, fn () => $work->recordFact(self::COMPANY, self::BRANCH, $binding,
            $this->fact(Evidence::INCOME_TAX_REPORTING, 'not_applicable')));
        $this->assertSame(1, DB::table('pos_ims_registration_bindings')->count());
        $this->assertSame(1, DB::table('pos_ims_registration_facts')->count());
        $this->assertSame(2, DB::table('admin_audit_logs')->count());

        $read = fn (string $at) => (new Evidence)->factsForReviewedRoute(
            self::COMPANY, self::BRANCH, self::TAXPAYER, self::POS, 'retail_bill', new \DateTimeImmutable($at)
        )[Evidence::TIER1_POS_FEE];
        $this->assertTrue($read('2026-12-04T00:00:00Z'));
        $work->revokeFact(self::COMPANY, self::BRANCH, $binding, $old,
            $this->packet(['effective_at_utc' => '2026-12-04T12:00:00Z']));
        $this->assertTrue($read('2026-12-04T11:59:59Z'));
        $this->assertNull($read('2026-12-04T12:00:00Z'));
        $this->assertSame(1, DB::table('pos_ims_registration_facts')->count());
        $this->assertSame(3, DB::table('admin_audit_logs')->count());
    }

    public function test_outlet_status_rotation_cannot_transfer_retained_registration_evidence(): void
    {
        $work = new ReviewPosImsRegistrationEvidence;
        $this->actingAs(AdminUser::findOrFail(1), 'admin');
        $outletA = self::BRANCH;
        $outletB = 23;
        $otherPos = '203987';
        $packetFor = fn (int $branch, string $pos) => [
            'expected_scope_hash' => Evidence::productionScopeHash(self::COMPANY, $branch, self::TAXPAYER, $pos),
        ];
        $original = $work->recordBinding(self::COMPANY, $outletA, $this->packet());
        $work->recordFact(self::COMPANY, $outletA, $original, $this->fact(Evidence::TIER1_POS_FEE, 'applicable'));

        DB::table('branches')->insert(['id' => $outletB, 'company_id' => self::COMPANY]);
        DB::table('branches')->where('id', $outletA)->update(['is_active' => false]);
        $this->rejects(409, fn () => $work->recordBinding(self::COMPANY, $outletB,
            $this->packet($packetFor($outletB, self::POS))));
        $this->assertSame(1, DB::table('pos_ims_registration_bindings')->count());
        $this->assertSame(2, DB::table('admin_audit_logs')->count());

        // Distinct canonical registration on B is not an inferred transfer.
        DB::table('pos_ims_profiles')->where('company_id', self::COMPANY)->update(['production_pos_id' => $otherPos]);
        $second = $work->recordBinding(self::COMPANY, $outletB, $this->packet($packetFor($outletB, $otherPos)));
        $work->recordFact(self::COMPANY, $outletB, $second,
            $this->fact(Evidence::TIER1_POS_FEE, 'not_applicable', $packetFor($outletB, $otherPos)));

        DB::table('branches')->where('id', $outletB)->update(['is_active' => false]);
        DB::table('branches')->where('id', $outletA)->update(['is_active' => true]);
        $this->rejects(409, fn () => $work->recordBinding(self::COMPANY, $outletA,
            $this->packet($packetFor($outletA, $otherPos))));
        DB::table('pos_ims_profiles')->where('company_id', self::COMPANY)->update(['production_pos_id' => self::POS]);
        $work->recordFact(self::COMPANY, $outletA, $original, $this->fact(Evidence::INCOME_TAX_REPORTING, 'applicable'));
        $asOf = new \DateTimeImmutable('2026-12-04T00:00:00Z');
        $this->assertSame(['income_tax_reporting' => true, 'tier1_pos_fee' => true],
            (new Evidence)->factsForReviewedRoute(self::COMPANY, $outletA, self::TAXPAYER, self::POS, 'retail_bill', $asOf));
        $this->assertNull((new Evidence)->factsForReviewedRoute(
            self::COMPANY, $outletA, self::TAXPAYER, $otherPos, 'retail_bill', $asOf)[Evidence::TIER1_POS_FEE]);
        $this->assertSame(2, DB::table('pos_ims_registration_bindings')->count());
        $this->assertSame(3, DB::table('pos_ims_registration_facts')->count());
        $this->assertSame(5, DB::table('admin_audit_logs')->count());
    }

    public function test_withdrawal_and_replacement_are_audited_without_rewriting_past_facts(): void
    {
        $work = new ReviewPosImsRegistrationEvidence;
        $this->actingAs(AdminUser::findOrFail(1), 'admin');
        $binding = $work->recordBinding(self::COMPANY, self::BRANCH, $this->packet());
        $original = $work->recordFact(self::COMPANY, self::BRANCH, $binding, $this->fact(Evidence::TIER1_POS_FEE, 'applicable'));
        $this->travelTo(Carbon::parse('2026-12-04T11:00:00Z'));
        $this->rejects(422, fn () => $work->revokeFact(self::COMPANY, self::BRANCH, $binding, $original,
            $this->packet(['effective_at_utc' => '2026-12-04T10:59:59Z'])));
        $packet = $this->packet(['effective_at_utc' => '2026-12-04T12:00:00Z']);
        $this->rejects(409, fn () => $work->revokeFact(self::COMPANY, 22, $binding, $original, $packet));
        $work->revokeFact(self::COMPANY, self::BRANCH, $binding, $original, $packet);
        $this->rejects(409, fn () => $work->revokeFact(self::COMPANY, self::BRANCH, $binding, $original, $packet));
        $read = fn ($at) => (new Evidence)->factsForReviewedRoute(
            self::COMPANY, self::BRANCH, self::TAXPAYER, self::POS, 'retail_bill', new \DateTimeImmutable($at)
        )[Evidence::TIER1_POS_FEE];
        $this->assertTrue($read('2026-12-04T11:59:59Z'));
        $this->assertNull($read('2026-12-04T12:00:00Z'));
        $this->rejects(409, fn () => $work->recordFact(self::COMPANY, self::BRANCH, $binding,
            $this->fact(Evidence::TIER1_POS_FEE, 'not_applicable', ['effective_from_utc' => '2026-12-04T11:59:59Z'])));
        $work->recordFact(self::COMPANY, self::BRANCH, $binding,
            $this->fact(Evidence::TIER1_POS_FEE, 'not_applicable', ['effective_from_utc' => '2026-12-04T12:00:00Z']));
        $this->assertTrue($read('2026-12-04T11:59:59Z'));
        $this->assertFalse($read('2026-12-04T12:00:00Z'));
        $this->assertSame(2, DB::table('pos_ims_registration_facts')->count());
        $this->assertSame(1, DB::table('pos_ims_registration_fact_revocations')->count());
        $this->assertSame(4, DB::table('admin_audit_logs')->count());
        Http::assertNothingSent();
    }
}
