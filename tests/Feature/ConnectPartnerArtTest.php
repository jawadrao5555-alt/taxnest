<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Franchise;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Services\TaxNestConnect\PartnerArt;
use App\Services\TaxNestConnect\PartnerBranchConsent;
use App\Services\TaxNestConnect\ReceiptBrand;
use App\Services\TaxNestConnect\ResellerAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ConnectPartnerArtTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    private Company $company;

    private User $owner;

    private Franchise $a;

    private Franchise $b;

    private Branch $branch;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-branding.receipts_enabled' => true,
            'taxnest-connect-partner.enabled' => true, 'taxnest-connect-partner.reseller_sandbox' => true]);
        foreach (['a', 'b'] as $key) {
            $this->$key = Franchise::create(['name' => 'Fixture '.$key, 'email' => $key.'@example.test', 'password' => 'fixture', 'status' => 'active', 'commission_rate' => 0]);
        }
        $this->admin = AdminUser::create(['name' => 'Reviewer', 'email' => 'review@example.test', 'password' => 'fixture', 'role' => 'super_admin']);
        $this->company = new Company;
        $this->company->forceFill(['name' => 'Synthetic Company', 'ntn' => '9632587', 'product_type' => 'fbrpos', 'fbr_pos_enabled' => true,
            'franchise_id' => $this->a->id, 'status' => 'approved', 'company_status' => 'active', 'email' => 'private-company@example.test'])->save();
        $this->branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Authorized showroom', 'code' => 'PRIVATE', 'address' => 'Hidden address', 'is_active' => true]);
        $this->owner = User::create(['company_id' => $this->company->id, 'name' => 'Account owner', 'email' => 'private-owner@example.test',
            'product_type' => 'fbrpos', 'role' => 'company_admin', 'is_active' => true, 'password' => 'fixture']);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $this->company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'partner-ref',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
        $reseller = app(ResellerAccess::class);
        $this->actingAs($this->admin, 'admin');
        $reseller->transition($this->a->id, 'invite', 0);
        $this->actingAs($this->a, 'franchise');
        $reseller->transition($this->a->id, 'accept', 1);
        $this->actingAs($this->admin, 'admin');
        $reseller->transition($this->a->id, 'approve', 1);
        $reseller->assign($this->a->id, $this->company->id, 1);
        $this->key = $reseller->assignmentKey($this->company);
    }

    private function flag(bool $on = true): void
    {
        config(['taxnest-connect-partner.artwork_sandbox' => $on]);
    }

    private function readConsent(): void
    {
        app(PartnerBranchConsent::class)->change($this->owner, $this->branch->id, $this->a->id, $this->key);
    }

    private function ownerSession()
    {
        return $this->actingAs($this->owner, 'fbrpos')->withSession([BranchContextService::SESSION_KEY => $this->branch->id]);
    }

    private function grant(): string
    {
        $n = DB::table('connect_partner_branch_grants')->value('art_consent_nonce');
        $this->ownerSession()->post(route('connect.receipt-brand.partner-change', 'grant'), [
            'selected_branch' => (string) $this->branch->id, 'consent_nonce' => $n, 'assignment' => $this->key,
        ])->assertRedirect();

        return DB::table(PartnerArt::TABLE)->where('consent_nonce', $n)->whereNull('revoked_at')->value('id');
    }

    private function artwork(): array
    {
        return ['display_name' => 'Reviewed art', 'accent' => '#123abc', 'logo' => UploadedFile::fake()->createWithContent('private-image-name.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKAQMAAACOm+ylAAAAA1BMVEU4esm6amKaAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12NgIA4AAAAoAAHkd23bAAAAAElFTkSuQmCC').'private-image-comment')];
    }

    private function propose(string $d): string
    {
        $this->actingAs($this->a, 'franchise')->post(route('connect.reseller.art.submit', $d), $this->artwork())->assertRedirect();

        return DB::table(ReceiptBrand::TABLE)->where('partner_delegation_id', $d)->where('state', 'staged')->value('id');
    }

    private function review(string $v)
    {
        return $this->actingAs($this->admin, 'admin')->postJson(route('connect.receipt-brand.admin.decide',
            [$this->company->id, $this->branch->id, $v, 'approve']));
    }

    private function original(string $id): object
    {
        $identity = new InvoiceIdentity($this->company->id, $this->branch->id, 'sandbox', 'fbr_pos', $id);

        return app(InvoiceInbox::class)->receive($identity, ['external_invoice_id' => $id], true);
    }

    public function test_explicit_proposal_review_and_reprints_remain_scoped_after_revoke(): void
    {
        $list = route('connect.reseller.art.index');
        $this->actingAs($this->a, 'franchise')->getJson($list)->assertNotFound();
        $this->flag();
        $this->get($list)->assertOk()->assertDontSee($this->branch->name);
        $this->readConsent();
        $this->get($list)->assertOk()->assertDontSee($this->branch->name);
        $d = $this->grant();
        $this->actingAs($this->b, 'franchise')->getJson(route('connect.reseller.art.form', $d))->assertNotFound();
        $foreignUrl = route('connect.reseller.art.submit', $d);
        $missingUrl = route('connect.reseller.art.submit', '7ad83599-4ecf-4ef3-ad86-df48bbcbf66b');
        // The native HTML not-found renderer redirects, while API clients receive 404.
        // Both representations must make the foreign record indistinguishable from an unknown UUID.
        $foreign = $this->post($foreignUrl, $this->artwork())->assertStatus(302)->assertDontSee($this->branch->name);
        $missing = $this->post($missingUrl, $this->artwork())->assertStatus(302);
        self::assertSame($missing->headers->get('Location'), $foreign->headers->get('Location'));
        foreach ([$foreignUrl, $missingUrl] as $url) {
            $this->post($url, $this->artwork(), ['Accept' => 'application/json'])
                ->assertNotFound()->assertExactJson(['error' => 'Resource not found.']);
        }
        $this->assertDatabaseCount('connect_receipt_brand_versions', 0);
        $this->assertDatabaseMissing('connect_reseller_events', ['event' => 'branch_art_proposed']);
        $this->get($list)->assertOk()->assertDontSee($this->branch->name);
        $this->actingAs($this->a, 'franchise')->get($list)->assertOk()->assertSee($this->branch->name)
            ->assertDontSee('private-company@example.test')->assertDontSee('private-owner@example.test')->assertDontSee('Hidden address')
            ->assertDontSee($this->key)->assertDontSee('partner-ref')->assertDontSee('DNS')->assertDontSee('invoice');
        $form = route('connect.reseller.art.form', $d);
        $this->get($form)->assertOk()->assertSee('Send artwork for review')->assertDontSee('Approve artwork');
        $this->post($form, ['company_id' => $this->company->id] + $this->artwork())->assertUnprocessable();
        $v = $this->propose($d);
        $row = DB::table(ReceiptBrand::TABLE)->where('id', $v)->first();
        self::assertSame('staged', $row->state);
        self::assertNull($row->staged_by);
        self::assertSame((int) $this->a->id, (int) $row->staged_by_franchise);
        self::assertStringNotContainsString('private-image-comment', base64_decode($row->logo_base64));
        self::assertNull($this->original('BEFORE')->receipt_brand_snapshot);
        $this->review($v)->assertRedirect();
        $original = $this->original('AFTER');
        $frozen = ReceiptBrand::frozen($original);
        self::assertSame('Reviewed art', $frozen['name']);
        $this->ownerSession()->post(route('connect.receipt-brand.partner-change', 'revoke'), ['selected_branch' => (string) $this->branch->id, 'delegation' => $d])->assertRedirect();
        $this->actingAs($this->a, 'franchise')->getJson($form)->assertNotFound();
        $this->get($list)->assertOk()->assertDontSee($this->branch->name);
        self::assertNull($this->original('NEW')->receipt_brand_snapshot);
        self::assertSame($frozen, ReceiptBrand::frozen($original));
        $this->assertDatabaseHas('audit_logs', ['action' => 'connect_partner_art_revoked', 'user_id' => $this->owner->id]);
        $this->assertDatabaseHas('connect_reseller_events', ['event' => 'branch_art_proposed', 'franchise_id' => $this->a->id]);
        Http::assertNothingSent();
    }

    public function test_stale_proposal_cannot_be_approved_after_same_branch_reconsent_or_reassignment_round_trip(): void
    {
        $this->flag();
        $this->readConsent();
        $d = $this->grant();
        $v = $this->propose($d);
        app(PartnerBranchConsent::class)->change($this->owner, $this->branch->id, null);
        $this->readConsent();
        $this->review($v)->assertConflict();
        $fresh = $this->grant();
        self::assertNotSame($d, $fresh);
        $this->actingAs($this->a, 'franchise')->getJson(route('connect.reseller.art.form', $d))->assertNotFound();
        $this->review($v)->assertConflict();
        $v2 = $this->propose($fresh);
        DB::table('companies')->where('id', $this->company->id)->update(['franchise_id' => $this->b->id]);
        DB::table('companies')->where('id', $this->company->id)->update(['franchise_id' => $this->a->id]);
        app(ResellerAccess::class)->assign($this->a->id, $this->company->id, 1);
        $newKey = app(ResellerAccess::class)->assignmentKey($this->company);
        self::assertNotSame($this->key, $newKey);
        $this->key = $newKey;
        $this->readConsent();
        $this->grant();
        $this->review($v2)->assertConflict();
        $this->actingAs($this->a, 'franchise')->getJson(route('connect.reseller.art.form', $fresh))->assertNotFound();
        self::assertSame(0, DB::table(ReceiptBrand::TABLE)->where('state', 'approved')->count());
    }

    public function test_switches_expiry_and_owner_submission_are_independent_of_partner_art(): void
    {
        $this->flag();
        $this->readConsent();
        $d = $this->grant();
        $v = $this->propose($d);
        $this->travel(2)->days();
        $this->review($v)->assertForbidden();
        $this->actingAs($this->a, 'franchise')->getJson(route('connect.reseller.art.form', $d))->assertNotFound();
        $this->travelBack();
        $this->flag(false);
        $this->review($v)->assertConflict();
        $this->flag();
        $this->ownerSession()->post(route('connect.receipt-brand.fbrpos.stage'), ['selected_branch' => (string) $this->branch->id] + $this->artwork())->assertRedirect();
        $this->actingAs($this->a, 'franchise')->post(route('connect.reseller.art.submit', $d), $this->artwork())->assertConflict();
        $this->actingAs($this->a, 'franchise')->withSession(['impersonation' => ['readonly' => true]])->getJson(route('connect.reseller.art.form', $d))->assertForbidden();
        session()->forget('impersonation');
        $this->app->detectEnvironment(fn () => 'production');
        $this->getJson(route('connect.reseller.art.index'))->assertNotFound();
        $this->app->detectEnvironment(fn () => 'testing');
        $this->flag(false);
        $this->ownerSession()->post(route('connect.receipt-brand.partner-change', 'revoke'), ['selected_branch' => (string) $this->branch->id, 'delegation' => $d])->assertRedirect();
        $m = require database_path('migrations/2027_01_01_000153_create_connect_partner_art_delegations.php');
        $this->expectException(\RuntimeException::class);
        $m->down();
    }

    public function test_owner_demotion_blocks_new_proposals_and_owner_art_review_requires_current_access(): void
    {
        $this->flag();
        $this->readConsent();
        $this->ownerSession()->get(route('connect.receipt-brand.partner-owner'))->assertSee($this->a->name);
        $d = $this->grant();
        $v = $this->propose($d);
        $this->owner->forceFill(['pos_role' => 'pos_cashier'])->save();
        $this->review($v)->assertConflict();
        $this->actingAs($this->a, 'franchise')->getJson(route('connect.reseller.art.form', $d))->assertNotFound();
        $this->get(route('connect.reseller.art.index'))->assertOk()->assertDontSee($this->branch->name);
        $this->ownerSession()->getJson(route('connect.receipt-brand.partner-owner'))->assertForbidden();
    }

    public function test_reseller_profile_revocation_blocks_pending_art_and_new_branding_but_retains_original_reprint(): void
    {
        $this->flag();
        $this->readConsent();
        $d = $this->grant();
        $approved = $this->propose($d);
        $this->review($approved)->assertRedirect();
        $original = $this->original('PROFILE-REVOKE-ORIGINAL');
        $frozen = ReceiptBrand::frozen($original);
        self::assertSame('Reviewed art', $frozen['name']);

        $pending = $this->propose($d);
        $this->actingAs($this->admin, 'admin');
        app(ResellerAccess::class)->transition($this->a->id, 'revoke', 1);

        $this->review($pending)->assertConflict();
        $this->actingAs($this->a, 'franchise')
            ->getJson(route('connect.reseller.art.form', $d))->assertNotFound();
        self::assertNull($this->original('PROFILE-REVOKE-NEW')->receipt_brand_snapshot);
        self::assertSame($frozen, ReceiptBrand::frozen($original));
        $this->assertDatabaseHas(ReceiptBrand::TABLE, ['id' => $pending, 'state' => 'staged']);
        Http::assertNothingSent();
    }

    public function test_orphaned_partner_version_prevents_destructive_rollback(): void
    {
        $this->flag();
        $this->readConsent();
        $d = $this->grant();
        $this->propose($d);
        DB::table(PartnerArt::TABLE)->delete(); // Simulate partial restored evidence.
        $m = require database_path('migrations/2027_01_01_000153_create_connect_partner_art_delegations.php');
        $this->expectException(\RuntimeException::class);
        $m->down();
    }

    public function test_empty_migration_is_reversible_without_altering_existing_subscriptions(): void
    {
        $m = require database_path('migrations/2027_01_01_000153_create_connect_partner_art_delegations.php');
        $m->down();
        self::assertFalse(Schema::hasTable(PartnerArt::TABLE));
        $m->up();
        self::assertTrue(Schema::hasColumn('connect_partner_branch_grants', 'art_consent_nonce'));
        self::assertNull(DB::table(PartnerArt::TABLE)->first());
        $this->assertDatabaseCount('scoped_product_entitlements', 1);
        $this->assertDatabaseCount('connect_reseller_assignments', 1);
    }
}
