<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TaxNestConnectPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";

    private function start(int $allowance = 10): array
    {
        Storage::fake('local');
        config(['taxnest-connect-billing.enabled' => true, 'taxnest-connect-billing.activation_enabled' => true,
            'taxnest-connect-billing.purchase_enabled' => true]);
        $staff = AdminUser::create(['name' => 'Reviewer', 'email' => 'review@example.test',
            'password' => 'test-only', 'role' => 'admin']);
        $tenant = $this->tenant();
        $owner = User::factory()->create(['role' => 'company_admin', 'company_id' => $tenant->id, 'is_active' => true]);
        $url = '/admin/connect/billing/companies/'.$tenant->id.'/quotes';
        $quote = $this->actingAs($staff, 'admin')->postJson($url, ['request_id' => (string) Str::uuid(),
            'service' => 'fbr_di', 'term_months' => 1, 'subtotal_minor' => 12345, 'discount_minor' => 0,
            'invoice_allowance' => $allowance, 'overage_unit_minor' => 250, 'expires_on' => today()->addDays(4)->toDateString(),
        ])->assertCreated()->json('reference');

        return [$owner, $staff, $url.'/'.$quote, '/di/connect/billing/quotes/'.$quote, $tenant];
    }

    private function tenant(): Company
    {
        return Company::create(['name' => 'QA Test Tenant', 'ntn' => (string) random_int(1000000, 9999999),
            'product_type' => 'di', 'status' => 'approved', 'company_status' => 'active', 'onboarding_completed' => true]);
    }

    private function transfer(string $data = self::FILE): array
    {
        return ['amount_minor' => 12345, 'bank_reference' => 'QA-TR-001', 'payment_date' => today()->toDateString(),
            'proof' => UploadedFile::fake()->createWithContent('proof.pdf', $data)];
    }

    private function approve(): array
    {
        return ['decision' => 'approve', 'verified_bank_reference' => 'qa-tr-001', 'verified_amount_minor' => 12345];
    }

    public function test_owner_upload_and_bank_review_are_scoped_atomic_and_idempotent(): void
    {
        [$owner, $admin, $adminUrl, $url, $company] = $this->start();
        $this->actingAs($owner, 'web')->get('/di/connect/billing/quotes')->assertOk()->assertSee('fbr_di');
        $this->get($url)->assertOk()->assertSee('Submit proof');
        $this->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $this->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertOk();
        $this->post($url.'/proof', $this->transfer(self::FILE."\na"), ['Accept' => 'application/json'])->assertConflict();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('subscription_payments', 0);
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
        $this->actingAs($admin, 'admin')->get($adminUrl.'/review')->assertOk()->assertSee('Approve verified payment');
        $this->assertSame(self::FILE, $this->get($adminUrl.'/proof')->assertOk()->getContent());
        $this->postJson($adminUrl.'/review', array_replace($this->approve(), ['verified_amount_minor' => 12344]))->assertConflict();
        $this->postJson($adminUrl.'/review', $this->approve())->assertOk()->assertJsonPath('payment_status', 'verified');
        $this->postJson($adminUrl.'/review', $this->approve())->assertOk();
        $this->actingAs($owner, 'web')->getJson($url)->assertOk()->assertJsonPath('payment_status', 'verified');
        $this->assertDatabaseHas('payment_proofs', ['status' => 'verified', 'company_id' => $company->id]);
        $this->assertDatabaseCount('scoped_product_entitlements', 1);
        $this->assertDatabaseCount('subscription_invoices', 1);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('connect_bank_claims', 1);
        config(['taxnest-connect-billing.purchase_enabled' => false]);
        try {
            PaymentProof::create(['company_id' => $company->id, 'status' => 'verified', 'payment_method' => 'bank',
                'reference' => ' qa-tr-001 ', 'proof_path' => 'test', 'request_type' => 'subscription']);
            self::fail('A later legacy approval cannot reuse an allocated Connect transfer.');
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
    }

    public function test_legacy_bank_evidence_blocks_new_activation_without_a_partial_receipt(): void
    {
        [$owner, $admin, $adminUrl, $url] = $this->start();
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $other = $this->tenant();
        PaymentProof::create(['company_id' => $other->id, 'status' => 'verified', 'payment_method' => 'bank',
            'reference' => ' qa-tr-001 ', 'proof_path' => 'test', 'request_type' => 'subscription']);
        $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertConflict();
        $this->assertDatabaseHas('payment_proofs', ['company_id' => $owner->company_id, 'status' => 'pending']);
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
        $this->assertDatabaseCount('subscription_invoices', 0);
        $this->assertDatabaseCount('subscription_payments', 0);
    }

    public function test_wrong_tenant_employee_support_and_modified_file_cannot_approve_or_disclose(): void
    {
        [$owner, $admin, $adminUrl, $url] = $this->start();
        $foreign = User::factory()->create(['role' => 'company_admin', 'company_id' => $this->tenant()->id, 'is_active' => true]);
        $this->actingAs($foreign, 'web')->getJson($url)->assertNotFound();
        $this->getJson('/di/connect/billing/quotes')->assertOk()->assertJsonCount(0, 'quotes');
        $employee = User::factory()->create(['role' => 'employee', 'company_id' => $owner->company_id, 'is_active' => true]);
        $this->actingAs($employee, 'web')->getJson($url)->assertForbidden();
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $support = AdminUser::create(['name' => 'Support', 'email' => 'support@example.test', 'password' => 'test', 'role' => 'support']);
        $this->actingAs($support, 'admin')->getJson($adminUrl.'/proof')->assertForbidden();
        $this->postJson($adminUrl.'/review', $this->approve())->assertForbidden();
        Storage::disk('local')->put(DB::table('payment_proofs')->value('proof_path'), 'changed');
        $this->actingAs($admin, 'admin')->get($adminUrl.'/proof')->assertConflict();
        $this->postJson($adminUrl.'/review', $this->approve())->assertConflict();
        $this->postJson($adminUrl.'/review', ['decision' => 'reject', 'reason' => 'Cannot verify'])->assertOk();
        $this->postJson($adminUrl.'/review', ['decision' => 'reject', 'reason' => 'Cannot verify'])->assertOk();
        $this->postJson($adminUrl.'/review', $this->approve())->assertConflict();
        $this->assertDatabaseCount('connect_bank_claims', 0);
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
    }

    public function test_early_renewal_requires_explicit_original_term_and_starts_exactly_at_old_expiry(): void
    {
        [$owner, $admin, $adminUrl, $url, $company] = $this->start();
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $old = $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertOk()->json();
        $oldTerm = DB::table('scoped_product_entitlements')->sole();
        $path = '/admin/connect/billing/companies/'.$company->id.'/quotes';
        $reference = $this->postJson($path, ['request_id' => (string) Str::uuid(),
            'service' => 'fbr_di', 'term_months' => 3, 'subtotal_minor' => 12345, 'discount_minor' => 0,
            'invoice_allowance' => 70, 'overage_unit_minor' => 150, 'expires_on' => today()->addDays(4)->toDateString(),
        ])->assertCreated()->json('reference');
        $upload = array_replace($this->transfer(), ['bank_reference' => 'QA-TR-002']);
        $verify = array_replace($this->approve(), ['verified_bank_reference' => 'QA-TR-002']);
        $this->actingAs($owner, 'web')->post('/di/connect/billing/quotes/'.$reference.'/proof', $upload, ['Accept' => 'application/json'])->assertCreated();
        $review = $path.'/'.$reference.'/review';
        $this->actingAs($admin, 'admin')->postJson($review, $verify)->assertConflict();
        $new = $this->postJson($review, $verify + ['renew_from_term' => $oldTerm->id])->assertOk()->json();
        $this->assertSame($old['ends_at_epoch'], $new['starts_at_epoch']);
        $this->postJson($review, $verify)->assertConflict();
        $this->postJson($review, $verify + ['renew_from_term' => $oldTerm->id])->assertOk();
        $this->assertDatabaseCount('scoped_product_entitlements', 2);
        $this->assertDatabaseCount('subscription_payments', 2);
        $this->assertDatabaseCount('subscriptions', 0);
        $branch = DB::table('branches')->insertGetId(['name' => 'Main', 'code' => 'QABB', 'company_id' => $company->id, 'is_active' => true]);
        $grant = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id, 'branch_id' => $branch,
            'service' => 'fbr_di', 'environment' => 'production', 'generation' => 1, 'token_hash' => hash('sha256', 'synthetic')]);
        $identity = new \App\Services\TaxNestConnect\InvoiceIdentity($company->id, $branch, 'production', 'fbr_di', 'unit-test');
        config(['taxnest-connect-billing.admission_enabled' => true]);
        $this->travelTo(\Carbon\CarbonImmutable::createFromTimestamp($new['starts_at_epoch']));
        $binding = DB::transaction(fn () => app(\App\Services\TaxNestConnect\PaidAdmission::class)->resolve($identity, $grant, 1));
        $this->assertSame(70, $binding['invoice_allowance']);
        $this->assertSame($reference, $binding['quote_reference']);
    }

    public function test_only_original_centrally_accepted_production_di_consumes_the_purchased_allowance_once(): void
    {
        [$owner, $admin, $adminUrl, $url, $company] = $this->start(1);
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertOk();
        $company->forceFill(['fbr_environment' => 'production'])->save();
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Branch A', 'code' => 'A', 'is_active' => true]);
        $grant = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id, 'branch_id' => $branch, 'generation' => 1,
            'environment' => 'production', 'service' => 'fbr_di', 'token_hash' => hash('sha256', 'fictional-do-not-use')]);
        config(['taxnest-connect-billing.admission_enabled' => true]);
        $usage = app(\App\Services\TaxNestConnect\PaidInvoiceUsage::class);
        $id = fn ($key, $env = 'production', $service = 'fbr_di') => new \App\Services\TaxNestConnect\InvoiceIdentity(
            $company->id, $branch, $env, $service, $key);
        $payload = fn ($key) => ['external_invoice_id' => $key, 'amount' => '100.00'];
        foreach (['one', 'two'] as $i => $key) {
            $identity = $id($key);
            $inbox = $usage->admit($identity, $payload($key), $grant, 1);
            $number = 'QA-FICTIONAL-'.$key;
            $invoice = \App\Models\Invoice::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch,
                'invoice_number' => 'QA-'.$key, 'buyer_name' => 'QA fixture', 'total_amount' => 100,
                'source' => 'connect_di', 'client_reference' => \App\Services\TaxNestConnect\NativeDiSandboxBinding::nativeReference($identity),
                'di_api_request_hash' => $inbox->payload_hash, 'submitted_at' => now(), 'fiscal_submission_environment' => 'production']);
            $invoice->items()->create(['hs_code' => '1234.5678', 'schedule_type' => 'standard', 'description' => 'QA test item',
                'quantity' => 1, 'price' => 100, 'tax' => 0, 'tax_rate' => 0, 'default_uom' => 'Numbers, pieces, units']);
            DB::table('connect_di_links')->insert(['inbox_id' => $inbox->id, 'native_invoice_id' => $invoice->id, 'created_at' => now()]);

            self::assertNull($usage->recordAcceptedDi($identity)); // disabled, no provider request
            config(['taxnest-connect-billing.di_metering_enabled' => true]);
            self::assertNull($usage->recordAcceptedDi($identity)); // neither intake nor draft can charge
            $invoice->refresh();
            \App\Services\DiFiscalSubmissionState::accepted($invoice, $number, 'production', 'fbr_authoritative_acknowledgement');
            $wire = app(\App\Services\FbrService::class)->buildPayload($invoice, true);
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            $invoice->fiscal_payload_hash = hash('sha256', json_encode($wire, $flags | JSON_PRESERVE_ZERO_FRACTION));
            $invoice->integrity_hash = \App\Services\IntegrityHashService::generate($invoice);
            $invoice->save();
            self::assertNull($usage->recordAcceptedDi($identity)); // a status marker alone is insufficient
            $log = \App\Models\FbrLog::create(['invoice_id' => $invoice->id, 'status' => 'success', 'environment_used' => 'production',
                'request_payload' => json_encode(['redacted' => true, 'payload_sha256' => hash('sha256', json_encode($wire, $flags))]),
                'response_payload' => json_encode(['redacted' => true, 'invoiceNumber' => $number, 'response_sha256' => hash('sha256', 'synthetic receipt '.$key)])]);
            if ($i === 0) {
                $otherBranch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Other', 'code' => 'C', 'is_active' => true]);
                foreach (['fiscal_submission_environment' => 'sandbox', 'fiscal_submission_provenance' => 'manual_portal_confirmation',
                    'fiscal_submission_state' => 'verification_required', 'di_api_request_hash' => str_repeat('0', 64), 'branch_id' => $otherBranch,
                    'integrity_hash' => str_repeat('0', 64)] as $field => $changed) {
                    $old = $invoice->getRawOriginal($field);
                    DB::table('invoices')->where('id', $invoice->id)->update([$field => $changed]);
                    self::assertNull($usage->recordAcceptedDi($identity));
                    DB::table('invoices')->where('id', $invoice->id)->update([$field => $old]);
                }
                $log->update(['environment_used' => 'sandbox']);
                self::assertNull($usage->recordAcceptedDi($identity));
                $log->update(['environment_used' => 'production']);
            }
            $row = $usage->recordAcceptedDi($identity);
            self::assertNotNull($row);
            self::assertSame($i + 1, (int) $row->ordinal);
            self::assertSame($i === 0 ? 0 : 250, (int) $row->charge_minor);
            self::assertEquals($row, $usage->recordAcceptedDi($identity));
        }
        self::assertNull($usage->recordAcceptedDi($id('one', 'sandbox')));
        self::assertNull($usage->recordAcceptedDi($id('one', 'production', 'fbr_pos')));
        self::assertNull($usage->recordAcceptedDi($id('one', 'production', 'pra_eims')));
        $this->assertDatabaseCount('connect_accepted_usage', 2);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->actingAs($owner, 'web')->getJson($url)->assertOk()->assertJsonPath('usage.accepted_count', 2)->assertJsonPath('usage.accrued_minor', 250);
        $this->travel(2)->months();
        try {
            $usage->admit($id('expired'), $payload('expired'), $grant, 1);
            self::fail('Expired term admitted invoice.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('active Connect paid term', $error->getMessage());
        }
        $this->assertDatabaseCount('connect_invoice_inbox', 2);
        $this->assertDatabaseCount('connect_invoice_admissions', 2);
        // Reconciliation of earlier acceptance does not depend on entitlement being active today.
        self::assertSame(1, (int) $usage->recordAcceptedDi($id('one'))->ordinal);
    }

    public static function panels(): array
    {
        return [
            'standalone hospital' => ['fbrpos', 'fbr-pos', 'fbrpos', ['pos_type' => 'clinic', 'business_category' => 'clinic', 'fbr_pos_enabled' => true]],
            'standalone school' => ['fbrpos', 'fbr-pos', 'fbrpos', ['pos_type' => 'education', 'business_category' => 'education', 'fbr_pos_enabled' => true]],
            'PRA POS' => ['pos', 'pos', 'pos', []],
            'health ERP' => ['health', 'health', 'erps', ['erps_vertical' => 'health', 'health_org_type' => 'lab']],
            'school ERP' => ['schoolerp', 'school-erp', 'erps', ['erps_vertical' => 'school']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('panels')]
    public function test_company_panel_can_review_only_its_own_quote_and_submit_proof(string $guard, string $prefix, string $product, array $fields): void
    {
        [$owner, , $adminUrl, , $company] = $this->start();
        $company->forceFill(['product_type' => $product] + $fields)->save();
        $quote = basename($adminUrl);
        $index = '/'.$prefix.'/connect/billing/quotes';
        $this->actingAs($owner->fresh(), $guard)->getJson($index)->assertOk()->assertJsonPath('quotes.0.reference', $quote);
        $this->getJson($index.'/'.$quote)->assertOk()->assertJsonPath('quote', $quote);
        $this->post($index.'/'.$quote.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
        $this->assertDatabaseCount('subscription_payments', 0);
        if ($guard === 'fbrpos') {
            $this->postJson('/fbr-pos/fail-queue/retry-all')->assertUnprocessable();
        }
    }

    public function test_health_staff_cannot_access_owner_billing_even_with_delegated_billing_permission(): void
    {
        [, , $adminUrl, , $company] = $this->start();
        $company->forceFill(['product_type' => 'erps', 'erps_vertical' => 'health', 'health_org_type' => 'lab'])->save();
        $index = '/health/connect/billing/quotes';
        $url = $index.'/'.basename($adminUrl);
        foreach (['health_nurse', 'health_admin'] as $role) {
            $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'staff', 'is_active' => true]);
            $staff->forceFill(['health_role' => $role, 'health_permissions' => json_encode(['billing.manage'])])->save();
            $this->actingAs($staff->fresh(), 'health')->getJson($index)->assertForbidden();
            $this->getJson($url)->assertForbidden();
            $this->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertForbidden();
        }
        $this->assertDatabaseCount('payment_proofs', 0);
        $this->assertDatabaseCount('scoped_product_entitlements', 0);
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_default_off_and_expiry_do_not_collect_evidence(): void
    {
        [$owner, , , $url] = $this->start();
        config(['taxnest-connect-billing.purchase_enabled' => false]);
        $this->actingAs($owner, 'web')->getJson($url)->assertNotFound();
        $this->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertNotFound();
        config(['taxnest-connect-billing.purchase_enabled' => true]);
        $this->travel(5)->days();
        $this->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertConflict();
        $this->assertDatabaseCount('payment_proofs', 0);
        self::assertSame([], Storage::disk('local')->allFiles());
    }
}
