<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\TaxNestConnect\ImsReceipt;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Services\TaxNestConnect\NativePraSandboxOutcome;
use App\Services\TaxNestConnect\NativePraSandboxReceipt;
use App\Services\TaxNestConnect\ReceiptBrand;
use App\Services\TaxNestConnect\ReceiptBrandLogo;
use chillerlan\QRCode\QRCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ConnectReceiptBrandTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(int $id): array
    {
        $company = Company::create(['ntn' => '999150'.$id, 'name' => 'Fictional facility '.$id, 'product_type' => 'erps',
            'erps_vertical' => 'health', 'health_org_type' => 'lab', 'status' => 'approved', 'company_status' => 'active']);
        $owner = User::factory()->create(['company_id' => $company->id, 'health_role' => 'health_owner', 'is_active' => true]);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'West '.$id, 'code' => 'WEST'.$id, 'is_active' => true]);
        return [$company, $branch, $owner];
    }

    private function enable(Company $company): void
    {
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-branding.receipts_enabled' => true]);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'qa-brand-'.$company->id,
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
    }

    private function upload(string $suffix = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKAQMAAACOm+ylAAAAA1BMVEU4esm6amKaAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12NgIA4AAAAoAAHkd23bAAAAAElFTkSuQmCC').$suffix);
    }

    public function test_upload_review_and_replacement_are_scoped_and_do_not_change_original_print_evidence(): void
    {
        [$company, $branch, $owner] = $this->tenant(1);
        [$other, $foreignBranch] = $this->tenant(2);
        $admin = AdminUser::create(['role' => 'super_admin', 'name' => 'QA reviewer', 'password' => 'fixture', 'email' => 'reviewer@example.test']);
        $path = '/health/connect/receipt-branding';
        $adminPath = fn ($c, $b) => "/admin/companies/{$c}/branches/{$b}/connect/receipt-branding";
        $form = fn () => ['selected_branch' => (string) $branch, 'display_name' => 'West & Co', 'accent' => '#1234Ab',
            'logo' => $this->upload('untrusted metadata')];
        $this->actingAs($owner, 'health')->withSession([BranchContextService::SESSION_KEY => $branch]);
        $this->getJson($path)->assertNotFound();
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-branding.receipts_enabled' => true]);
        $this->getJson($path)->assertForbidden();
        $this->enable($company);
        $this->withoutVite();
        $this->get('/health/settings')->assertOk()->assertSee('Connect receipt artwork')->assertSee($path, false);
        $ownerView = $this->get($path)->assertOk()->assertSee('Submit artwork for review')->assertDontSee('Approve artwork');
        $this->post($path, $form() + ['logo_url' => 'https://example.test/tracker'])->assertUnprocessable();
        $this->post($path, array_replace($form(), ['selected_branch' => (string) $foreignBranch]))->assertConflict();
        $this->post($path, $form())->assertRedirect();
        $row = DB::table(ReceiptBrand::TABLE)->sole();
        self::assertSame('staged', $row->state);
        self::assertStringNotContainsString('untrusted metadata', base64_decode($row->logo_base64));
        self::assertSame(hash('sha256', base64_decode($row->logo_base64)), $row->logo_sha256);
        $id = fn ($external, $b = null, $service = 'pra_eims') => new InvoiceIdentity($company->id, $b ?? $branch, 'sandbox', $service, $external);
        $store = fn ($identity, bool $fiscal = true) => app(InvoiceInbox::class)->receive($identity, ['sku' => 'QA'], $fiscal);
        self::assertNull($store($id('PRE-APPROVAL'))->receipt_brand_snapshot);
        $reviewView = $this->actingAs($admin, 'admin')->get($adminPath($company->id, $branch))->assertOk()->assertSee('Approve artwork')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee('untrusted metadata');
        $this->postJson($adminPath($company->id, $foreignBranch).'/'.$row->id.'/approve')->assertNotFound();
        $this->enable($other);
        $this->post($adminPath($other->id, $foreignBranch).'/'.$row->id.'/approve')->assertConflict();
        $this->post($adminPath($company->id, $branch).'/'.$row->id.'/approve')->assertRedirect();
        $this->post($adminPath($company->id, $branch).'/'.$row->id.'/approve')->assertConflict();
        $inbox = $store($id('ORIGINAL'));
        self::assertNull($store($id('INTAKE'), false)->receipt_brand_snapshot);
        $expected = ReceiptBrand::frozen($inbox);
        self::assertSame('West & Co', $expected['name']);
        self::assertSame('#1234ab', $expected['accent']);
        self::assertArrayNotHasKey('receipt_brand', ImsReceipt::forRecord($store($id('PENDING', null, 'fbr_pos'))));
        $wire = json_encode(['USIN' => 'QA-MERCHANT', 'POSID' => 151, 'DateTime' => '2026-12-04T09:10:00',
            'Items' => [], 'TotalSaleValue' => 100, 'TotalTaxCharged' => 16, 'TotalBillAmount' => 116], JSON_THROW_ON_ERROR);
        $number = 'QA-151-12345';
        $attempt = (object) ['merchant_reference' => 'QA-MERCHANT', 'pra_pos_id' => 151, 'request_encrypted' => Crypt::encryptString($wire),
            'fiscal_key' => hash('sha256', $number)];
        $attempt->outcome_encrypted = Crypt::encryptString(json_encode(['status' => 'pra_accepted', 'number' => $number, 'code' => '100',
            'binding' => NativePraSandboxOutcome::binding($inbox, $attempt), 'request_digest' => hash('sha256', $wire)], JSON_THROW_ON_ERROR));
        $html = NativePraSandboxReceipt::render($inbox, $attempt);
        $directory = getenv('CONNECT_BRAND_BROWSER_FIXTURES');
        if ($directory !== false) {
            // Only the synthetic loopback browser smoke opens a private temporary output directory.
            self::assertMatchesRegularExpression('~\A/tmp/tn-connect-brand-[a-zA-Z0-9]{6}\z~', $directory);
            self::assertSame($directory, realpath($directory));
            foreach (['owner' => $ownerView->getContent(), 'review' => $reviewView->getContent(), 'receipt' => $html] as $page => $fixture) {
                file_put_contents($directory.'/'.$page.'.html', $fixture);
            }
        }
        self::assertStringContainsString('West &amp; Co', $html);
        self::assertStringContainsString('src="data:image/png;base64,'.$row->logo_base64.'"', $html);
        self::assertSame(1, preg_match('/alt="Sandbox fiscal number QR code" src="data:image\/png;base64,([^"]+)"/', $html, $m));
        self::assertSame($number, (string) (new QRCode)->readFromBlob(base64_decode($m[1])));
        $this->post($adminPath($company->id, $branch).'/'.$row->id.'/retire')->assertRedirect();
        self::assertNull($store($id('AFTER'))->receipt_brand_snapshot);
        DB::table('scoped_product_entitlements')->update(['revoked_at_epoch' => now()->timestamp]);
        config(['taxnest-connect-branding.receipts_enabled' => false, 'taxnest-connect.enabled' => false]);
        self::assertSame($html, NativePraSandboxReceipt::render($store($id('ORIGINAL')), $attempt));
        $swapped = clone $inbox;
        $swapped->reference = $store($id('ANOTHER'))->reference;
        self::assertNull(ReceiptBrand::frozen($swapped));
        DB::table(ReceiptBrand::TABLE)->where('id', $row->id)->update(['display_name' => 'Tampered']);
        self::assertNull(ReceiptBrand::frozen($inbox));
        $fallback = NativePraSandboxReceipt::render($inbox, $attempt);
        self::assertStringNotContainsString('Tampered', $fallback);
        self::assertStringContainsString($number, $fallback);
        Http::assertNothingSent();
    }

    public function test_production_artwork_review_requires_verified_payment_and_isolates_sandbox_artwork(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');
        [$company, $branch, $owner] = $this->tenant(7);
        [, $foreignBranch, $foreignOwner] = $this->tenant(8);
        $owner->forceFill(['role' => 'company_admin'])->save();
        $token = Str::random(40);
        $this->withHeader('X-CSRF-TOKEN', $token)->withSession(['_token' => $token]);
        $admin = AdminUser::create(['role' => 'super_admin', 'name' => 'Reviewer', 'password' => 'fixture', 'email' => 'art-reviewer@example.test']);
        $path = '/health/connect/receipt-branding';
        $review = "/admin/companies/{$company->id}/branches/{$branch}/connect/receipt-branding";
        $ownerSession = fn () => $this->actingAs($owner, 'health')->withSession([BranchContextService::SESSION_KEY => $branch]);
        $scope = fn ($mode) => DB::table(ReceiptBrand::TABLE)->where('environment', $mode)->where('company_id', $company->id);
        $form = fn ($name) => ['selected_branch' => (string) $branch, 'display_name' => $name, 'accent' => '#123456', 'logo' => $this->upload()];

        // A manual sandbox right and its historical artwork cannot authorize production artwork.
        $this->enable($company);
        $ownerSession()->post($path, $form('Sandbox artwork'))->assertRedirect();
        $sandbox = $scope('sandbox')->sole();
        $this->actingAs($admin, 'admin')->post($review.'/'.$sandbox->id.'/approve')->assertRedirect();
        $original = app(InvoiceInbox::class)->receive(new InvoiceIdentity($company->id, $branch, 'sandbox', 'pra_eims', 'ART-ORIGINAL'), ['qa' => true], true);
        self::assertSame('Sandbox artwork', ReceiptBrand::frozen($original)['name']);

        $this->app->detectEnvironment(fn () => 'production');
        $ownerSession()->getJson($path)->assertNotFound();
        config(['taxnest-connect-branding.production_workspace' => true]);
        $this->getJson($path)->assertForbidden();
        $this->app->detectEnvironment(fn () => 'testing');
        DB::table('scoped_product_entitlements')->where('scope_id', $company->id)->delete();

        config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.activation_enabled' => true,
            'taxnest-connect-billing.purchase_enabled' => true]);
        $quotes = '/admin/connect/billing/companies/'.$company->id.'/quotes';
        $reference = $this->actingAs($admin, 'admin')->postJson($quotes, [
            'request_id' => (string) Str::uuid(), 'service' => 'white_label', 'term_months' => 1,
            'subtotal_minor' => 12345, 'discount_minor' => 0, 'invoice_allowance' => 0, 'overage_unit_minor' => 0,
            'expires_on' => today()->addDays(4)->toDateString(),
        ])->assertCreated()->json('reference');
        $ownerSession()->post('/health/connect/billing/quotes/'.$reference.'/proof', [
            'amount_minor' => 12345, 'bank_reference' => 'QA-WHITE-LABEL', 'payment_date' => today()->toDateString(),
            'proof' => UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF"),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'admin')->postJson($quotes.'/'.$reference.'/review', [
            'decision' => 'approve', 'verified_bank_reference' => 'QA-WHITE-LABEL', 'verified_amount_minor' => 12345,
        ])->assertOk();

        $this->app->detectEnvironment(fn () => 'production');
        $this->actingAs($foreignOwner, 'health')->withSession([BranchContextService::SESSION_KEY => $foreignBranch])
            ->getJson($path)->assertForbidden();
        $productionOwnerView = $ownerSession()->get($path)->assertOk()->assertSee('Production receipt artwork')->assertDontSee('Sandbox artwork');
        $this->withoutVite()->get('/health/settings')->assertOk()->assertSee($path, false);
        $this->post($path, $form('Production artwork'))->assertRedirect($path)->assertSessionHasNoErrors();
        $production = $scope('production')->sole();
        self::assertSame('staged', $production->state);
        $productionReviewView = $this->actingAs($admin, 'admin')->get($review)->assertOk()
            ->assertSee('Production artwork')->assertDontSee('Sandbox artwork');
        $directory = getenv('CONNECT_BRAND_BROWSER_FIXTURES');
        if ($directory !== false) {
            self::assertMatchesRegularExpression('~\A/tmp/tn-connect-brand-[a-zA-Z0-9]{6}\z~', $directory);
            self::assertSame($directory, realpath($directory));
            file_put_contents($directory.'/production-owner.html', $productionOwnerView->getContent());
            file_put_contents($directory.'/production-review.html', $productionReviewView->getContent());
        }
        $this->postJson($review.'/'.$sandbox->id.'/retire')->assertConflict();
        $this->post($review.'/'.$production->id.'/approve')->assertRedirect();
        self::assertSame('approved', $scope('production')->sole()->state);
        self::assertSame('approved', $scope('sandbox')->sole()->state);
        $productionOriginal = app(InvoiceInbox::class)->receive(
            new InvoiceIdentity($company->id, $branch, 'production', 'fbr_di', 'ART-PRODUCTION'), ['qa' => true], true);
        self::assertNull($productionOriginal->receipt_brand_snapshot);

        DB::table('subscription_payments')->update(['amount' => 1]);
        $ownerSession()->getJson($path)->assertForbidden();
        $this->post($path, $form('Unverified replacement'), ['Accept' => 'application/json'])->assertForbidden();
        $this->app->detectEnvironment(fn () => 'testing');
        DB::table('scoped_product_entitlements')->update(['revoked_at_epoch' => now()->timestamp]);
        config(['taxnest-connect-branding.production_workspace' => false]);
        self::assertSame('Sandbox artwork', ReceiptBrand::frozen($original)['name']);
        $migration = require database_path('migrations/2027_01_01_000158_scope_connect_receipt_artwork_by_environment.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Retain production receipt artwork');
        Http::assertNothingSent();
        $migration->down();
    }

    public function test_rollback_preserves_reviewed_art_and_snapshots_even_if_the_version_is_unavailable(): void
    {
        [$company, $branch, $owner] = $this->tenant(4);
        $this->enable($company);
        $png = ReceiptBrandLogo::normalize($this->upload());
        ReceiptBrand::stage($company->id, $branch, $owner->id, 'QA brand', '#123456', $png);
        $art = DB::table(ReceiptBrand::TABLE)->sole();
        $admin = AdminUser::create(['role' => 'super_admin', 'name' => 'QA reviewer', 'password' => 'fixture', 'email' => 'rollback@example.test']);
        ReceiptBrand::review($company->id, $branch, $admin->id, $art->id, 'approve');
        $migration = require database_path('migrations/2027_01_01_000151_create_connect_receipt_brands.php');
        $assertRetained = function () use ($migration) {
            try {
                $migration->down();
                self::fail('Destructive rollback of existing receipt history was permitted');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('branding history exists', $e->getMessage());
            }
            self::assertTrue(Schema::hasTable(ReceiptBrand::TABLE));
            self::assertTrue(Schema::hasColumn('connect_invoice_inbox', 'receipt_brand_snapshot'));
        };
        $assertRetained();
        $original = app(InvoiceInbox::class)->receive(new InvoiceIdentity($company->id, $branch, 'sandbox', 'pra_eims', 'ROLLBACK'), ['qa' => true], true);
        $assertRetained();
        self::assertSame('QA brand', ReceiptBrand::frozen($original)['name']);
        // A missing artwork version cannot authorize dropping evidence from the original.
        DB::table(ReceiptBrand::TABLE)->where('id', $art->id)->delete();
        $assertRetained();
        self::assertSame($original->receipt_brand_snapshot, DB::table('connect_invoice_inbox')->where('id', $original->id)->value('receipt_brand_snapshot'));
    }

    public function test_staff_cannot_stage_and_ordinary_admin_cannot_approve_or_retire(): void
    {
        foreach (['connect.receipt-brand.health.owner', 'connect.receipt-brand.health.stage'] as $route) {
            self::assertContains('health.can:billing.manage', app('router')->getRoutes()->getByName($route)->gatherMiddleware());
        }
        [$company, $branch, $owner] = $this->tenant(3);
        $this->enable($company);
        $path = '/health/connect/receipt-branding';
        $this->actingAs($owner, 'health')->withSession([BranchContextService::SESSION_KEY => $branch]);
        $data = ['display_name' => 'Awaiting Review', 'accent' => '#234567', 'selected_branch' => (string) $branch];
        $this->post($path, $data + ['logo' => $this->upload()])->assertRedirect();
        $first = DB::table(ReceiptBrand::TABLE)->sole();
        $this->post($path, $data + ['logo' => $this->upload()])->assertRedirect();
        self::assertSame('replaced', DB::table(ReceiptBrand::TABLE)->where('id', $first->id)->value('state'));
        $current = DB::table(ReceiptBrand::TABLE)->where('state', 'staged')->sole();
        User::whereKey($owner->id)->update(['health_role' => 'health_lab_tech']);
        $this->post($path, $data + ['logo' => $this->upload()])->assertForbidden();
        $admin = AdminUser::create(['role' => 'admin', 'name' => 'QA admin', 'password' => 'fixture', 'email' => 'qa-admin@example.test']);
        $adminPath = "/admin/companies/{$company->id}/branches/{$branch}/connect/receipt-branding";
        $this->actingAs($admin, 'admin')->getJson($adminPath)->assertForbidden();
        $this->postJson($adminPath.'/'.$current->id.'/approve')->assertForbidden();
        $super = AdminUser::create(['role' => 'super_admin', 'name' => 'QA super', 'password' => 'fixture', 'email' => 'qa-super@example.test']);
        $this->actingAs($super, 'admin')->postJson($adminPath.'/'.$first->id.'/approve')->assertConflict();
        $this->post($adminPath.'/'.$current->id.'/reject')->assertRedirect();
        self::assertSame(0, DB::table(ReceiptBrand::TABLE)->where('state', 'approved')->count());
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        Http::assertNothingSent();
    }

    public function test_standalone_school_owner_stages_selected_campus_art_without_creating_fiscal_or_school_activity(): void
    {
        [$school, $first, $owner] = $this->tenant(5);
        $school->forceFill(['erps_vertical' => \App\Support\NestErps::SCHOOL, 'health_org_type' => null])->save();
        $owner->forceFill(['role' => 'company_admin', 'health_role' => null])->save();
        [$elsewhere, $foreign] = $this->tenant(6);
        $this->enable($school);
        $path = fn ($campus) => "/school-erp/connect/campuses/{$campus}/receipt-branding";
        $this->actingAs($owner, \App\Support\SchoolErpPanel::GUARD)->withoutVite();
        $this->get('/school-erp/dashboard?campus_id='.$first)->assertOk()->assertSee($path($first), false);
        $this->get('/school-erp/dashboard')->assertOk()->assertDontSee($path($first), false);
        $this->get($path($first))->assertOk()->assertSee('Submit artwork for review')->assertDontSee('Approve artwork');
        $this->getJson($path($foreign))->assertNotFound();
        $input = fn ($id) => ['selected_branch' => (string) $id, 'display_name' => 'Fictional Campus',
            'accent' => '#452397', 'logo' => $this->upload()];
        $this->post($path($first), $input($foreign))->assertConflict();
        $this->post($path($first), $input($first))->assertRedirect($path($first));
        $this->assertDatabaseHas(ReceiptBrand::TABLE, ['company_id' => $school->id, 'branch_id' => $first, 'state' => 'staged']);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $this->assertDatabaseCount('school_erp_students', 0);
        $owner->forceFill(['role' => 'viewer'])->save();
        $this->post($path($first), $input($first), ['Accept' => 'application/json'])->assertForbidden();
        $owner->forceFill(['role' => 'school_family'])->save();
        $this->getJson($path($first))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_untrusted_images_are_rejected_and_jpeg_is_regenerated_as_a_bounded_png(): void
    {
        $original = $this->upload();
        foreach (['<svg xmlns="http://www.w3.org/2000/svg"/>', str_repeat('a', 262145), "\x89PNG\r\n", file_get_contents($original->getPathname(), false, null, 0, 32)] as $input) {
            try {
                ReceiptBrandLogo::normalize(UploadedFile::fake()->createWithContent('appears.png', $input));
                self::fail('Invalid image accepted');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('logo', $error->errors());
            }
        }
        foreach ([[2000, 10, false], [1500, 1500, false], [1000, 100, true]] as [$w, $h, $valid]) {
            $im = imagecreatetruecolor($w, $h);
            ob_start();
            imagejpeg($im);
            $jpeg = ob_get_clean();
            try {
                $png = ReceiptBrandLogo::normalize(UploadedFile::fake()->createWithContent('fixture.jpg', $jpeg));
                self::assertTrue($valid);
                self::assertSame([256, 26, IMAGETYPE_PNG], array_slice(getimagesizefromstring($png), 0, 3));
                self::assertLessThanOrEqual(24576, strlen($png));
            } catch (ValidationException $e) {
                self::assertFalse($valid);
            }
        }
    }
}
