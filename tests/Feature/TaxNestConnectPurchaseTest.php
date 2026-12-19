<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TaxNestConnectPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";

    private function start(int $allowance = 10, string $service = 'fbr_di'): array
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
            'service' => $service, 'term_months' => 1, 'subtotal_minor' => 12345, 'discount_minor' => 0,
            'invoice_allowance' => $allowance, 'overage_unit_minor' => $service === 'white_label' ? 0 : 250, 'expires_on' => today()->addDays(4)->toDateString(),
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
        Http::fake();
        [$owner, $admin, $adminUrl, $url, $company] = $this->start(1);
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertOk();
        $company->forceFill(['fbr_environment' => 'production'])->save();
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Branch A', 'code' => 'A', 'is_active' => true]);
        $vendorToken = 'tn_live_'.str_repeat('a', 64);
        $otherToken = 'tn_live_'.str_repeat('b', 64);
        $otherBranch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Other', 'code' => 'C', 'is_active' => true]);
        $grant = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id, 'branch_id' => $branch, 'generation' => 1,
            'environment' => 'production', 'service' => 'fbr_di', 'token_hash' => hash('sha256', $vendorToken)]);
        DB::table('connect_api_grants')->insert(['company_id' => $company->id, 'branch_id' => $otherBranch, 'generation' => 1,
            'environment' => 'production', 'service' => 'fbr_di', 'token_hash' => hash('sha256', $otherToken)]);
        config(['taxnest-connect-billing.admission_enabled' => true, 'connect-developer.production_management' => true]);
        $recover = fn (string $token, string $externalId) => $this->getJson('/api/connect/v1/production/fbr_di/invoices/recovery', [
            'Authorization' => 'Bearer '.$token, 'X-Connect-External-Invoice-Id' => $externalId,
        ]);
        $usage = app(\App\Services\TaxNestConnect\PaidInvoiceUsage::class);
        $id = fn ($key, $env = 'production', $service = 'fbr_di') => new \App\Services\TaxNestConnect\InvoiceIdentity(
            $company->id, $branch, $env, $service, $key);
        $payload = fn ($key) => ['external_invoice_id' => $key, 'amount' => '100.00'];
        foreach (['one', 'two'] as $i => $key) {
            $identity = $id($key);
            $inbox = $usage->admit($identity, $payload($key), $grant, 1);
            $number = 'QA-99101-'.$key;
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
            $recover($vendorToken, $key)->assertOk()
                ->assertJsonPath('status', 'verification_pending')->assertJsonPath('fiscal_number', null);
            $this->assertDatabaseCount('connect_accepted_usage', $i);
            $invoice->refresh();
            $wire = app(\App\Services\FbrService::class)->buildPayload($invoice, true);
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            $invoice->fiscal_payload_hash = hash('sha256', json_encode($wire, $flags | JSON_PRESERVE_ZERO_FRACTION));
            \App\Services\DiFiscalSubmissionState::verificationRequired($invoice, 'production', 'original_connect_dispatch');
            $invoice->save();
            $complete = function () use ($invoice, $number, $inbox) {
                DB::transaction(function () use ($invoice, $number, $inbox) {
                    $native = $invoice->fresh();
                    \App\Services\DiFiscalSubmissionState::accepted($native, $number, 'production', 'fbr_authoritative_acknowledgement');
                    app(\App\Services\TaxNestConnect\OriginalDiAcceptance::class)->persist($inbox->id, $native);
                });
            };
            try {
                $complete();
                self::fail('A missing provider response cannot be treated as accepted.');
            } catch (\DomainException $e) {
                self::assertStringContainsString('regulator acknowledgement', $e->getMessage());
            }
            self::assertSame('verification_required', $invoice->fresh()->fiscal_submission_state);
            self::assertNull($usage->recordAcceptedDi($identity));
            $log = \App\Models\FbrLog::create(['invoice_id' => $invoice->id, 'status' => 'success', 'environment_used' => 'production',
                'request_payload' => json_encode(['redacted' => true, 'payload_sha256' => hash('sha256', json_encode($wire, $flags))]),
                'response_payload' => json_encode(['redacted' => true, 'invoiceNumber' => $number, 'response_sha256' => hash('sha256', 'synthetic receipt '.$key)])]);
            $complete();
            $invoice->refresh();
            $this->assertDatabaseHas('connect_invoice_admissions', ['inbox_id' => $inbox->id, 'di_usage_completion_state' => 'recorded']);
            $before = $invoice->fiscal_acknowledged_at->timestamp;
            $complete();
            self::assertSame($before, $invoice->fresh()->fiscal_acknowledged_at->timestamp);
            if ($i === 0) {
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

            $recover($otherToken, $key)->assertNotFound();
            for ($replay = 0; $replay < 2; $replay++) {
                $recover($vendorToken, $key)->assertOk()->assertExactJson([
                    'reference' => $inbox->reference, 'environment' => 'production', 'service' => 'fbr_di',
                    'status' => 'accepted', 'fiscal_number' => $number, 'qr_payload' => $number,
                ]);
            }
            self::assertEquals($row, $usage->verifyRecordedDi($identity));
            $this->assertDatabaseCount('connect_accepted_usage', $i + 1);
        }
        Http::assertNothingSent();
        self::assertNull($usage->recordAcceptedDi($id('one', 'sandbox')));
        self::assertNull($usage->recordAcceptedDi($id('one', 'production', 'fbr_pos')));
        self::assertNull($usage->recordAcceptedDi($id('one', 'production', 'pra_eims')));
        $this->assertDatabaseCount('connect_accepted_usage', 2);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->actingAs($owner, 'web')->getJson($url)->assertOk()->assertJsonPath('usage.accepted_count', 2)->assertJsonPath('usage.accrued_minor', 250);
        $this->exerciseOverageReview($owner, $admin, $adminUrl, $url, $company);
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

    public function test_financial_failure_keeps_original_acknowledgement_and_no_read_or_duplicate_can_charge_it_later(): void
    {
        [$owner, $admin, $adminUrl, $url, $company] = $this->start(1);
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertOk();
        $company->forceFill(['fbr_environment' => 'production'])->save();
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Branch', 'code' => 'A', 'is_active' => true]);
        $grant = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id, 'branch_id' => $branch,
            'generation' => 1, 'environment' => 'production', 'service' => 'fbr_di', 'token_hash' => hash('sha256', 'synthetic')]);
        config(['taxnest-connect-billing.admission_enabled' => true, 'taxnest-connect-billing.di_metering_enabled' => true]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake();
        $usage = app(\App\Services\TaxNestConnect\PaidInvoiceUsage::class);
        foreach (['held', 'historical', 'copied-production', 'ordinary-erp'] as $n => $case) {
            $identity = new \App\Services\TaxNestConnect\InvoiceIdentity($company->id, $branch, 'production', 'fbr_di', $case);
            $inbox = $usage->admit($identity, ['external_invoice_id' => $case, 'amount' => '100.00'], $grant, 1);
            $native = \App\Models\Invoice::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch,
                'invoice_number' => 'NATIVE-'.$case, 'buyer_name' => 'Synthetic', 'total_amount' => 100,
                'source' => $case === 'ordinary-erp' ? 'manual' : 'connect_di',
                'client_reference' => \App\Services\TaxNestConnect\NativeDiSandboxBinding::nativeReference($identity),
                'di_api_request_hash' => $inbox->payload_hash, 'submitted_at' => now(), 'fiscal_submission_environment' => 'production']);
            $native->items()->create(['hs_code' => '1234.5678', 'schedule_type' => 'standard', 'description' => 'Synthetic',
                'quantity' => 1, 'price' => 100, 'tax' => 0, 'tax_rate' => 0, 'default_uom' => 'Numbers, pieces, units']);
            DB::table('connect_di_links')->insert(['inbox_id' => $inbox->id, 'native_invoice_id' => $native->id, 'created_at' => now()]);
            $native->refresh();
            $wire = app(\App\Services\FbrService::class)->buildPayload($native, true);
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            $native->fiscal_payload_hash = hash('sha256', json_encode($wire, $flags | JSON_PRESERVE_ZERO_FRACTION));
            \App\Services\DiFiscalSubmissionState::verificationRequired($native, 'production', 'original_connect_dispatch');
            $native->save();
            $number = 'QA-147200-'.$n;
            \App\Models\FbrLog::create(['invoice_id' => $native->id, 'status' => 'success', 'environment_used' => 'production',
                'request_payload' => json_encode(['redacted' => true, 'payload_sha256' => hash('sha256', json_encode($wire, $flags))]),
                'response_payload' => json_encode(['redacted' => true, 'invoiceNumber' => $number, 'response_sha256' => hash('sha256', 'fixture'.$n)])]);
            \App\Services\DiFiscalSubmissionState::accepted($native, $number, 'production', 'fbr_authoritative_acknowledgement');
            $complete = fn () => DB::transaction(fn () => app(\App\Services\TaxNestConnect\OriginalDiAcceptance::class)->persist($inbox->id, $native));
            if ($case === 'held') {
                // Fail only the projection in the disposable SQLite fixture. No write to the regulator is possible.
                DB::statement("CREATE TEMP TRIGGER connect_usage_fault BEFORE INSERT ON connect_accepted_usage BEGIN SELECT RAISE(ABORT, 'fictional ledger unavailable'); END");
                try { $complete(); } finally { DB::statement('DROP TRIGGER connect_usage_fault'); }
                $this->assertDatabaseHas('connect_invoice_admissions', ['inbox_id' => $inbox->id, 'di_usage_completion_state' => 'held']);
                self::assertSame($number, $native->fresh()->fbr_invoice_number);
                $complete(); // Original acknowledgement replay after the ledger has recovered.
            } elseif ($case === 'historical') {
                $native->integrity_hash = \App\Services\IntegrityHashService::generate($native);
                $native->saveQuietly(); // A historical row with real matching local evidence, prior to any completion event.
                $complete();
            } else {
                if ($case === 'copied-production') { $this->app->detectEnvironment(fn () => 'production'); }
                try {
                    $complete();
                    self::fail('A live runtime or ordinary ERP document cannot initiate this completion.');
                } catch (\LogicException $e) {
                    self::assertNotSame('', $e->getMessage());
                } finally {
                    $this->app->detectEnvironment(fn () => 'testing');
                }
                self::assertSame('verification_required', $native->fresh()->fiscal_submission_state);
            }
            if ($case !== 'held') {
                $this->assertDatabaseHas('connect_invoice_admissions', ['inbox_id' => $inbox->id,
                    'di_usage_completion_state' => null, 'di_usage_completion_hash' => null]);
            }
            self::assertNull($usage->recordAcceptedDi($identity));
            self::assertNull($usage->verifyRecordedDi($identity));
            $this->assertDatabaseCount('connect_accepted_usage', 0);
        }
        $this->actingAs($owner, 'web')->getJson($url)->assertOk()->assertJsonPath('usage.accepted_count', 0);
        $this->getJson($url)->assertOk()->assertJsonPath('usage.accrued_minor', 0);
        $this->assertDatabaseCount('subscription_invoices', 1);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $migration = require database_path('migrations/2027_01_01_000154_add_connect_di_usage_completions.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Retain original Connect DI completion evidence');
        $migration->down();
    }

    private function exerciseOverageReview($owner, $admin, $adminUrl, $url, $company): void
    {
        $input = ['request_id' => (string) Str::uuid(), 'through_ordinal' => 2, 'due_on' => today()->addDays(7)->toDateString(),
            'amount_minor' => 1, 'subscription_invoice_id' => 999];
        $this->actingAs($admin, 'admin')->postJson($adminUrl.'/usage-invoices', $input)->assertNotFound();
        config(['taxnest-connect-billing.finance_enabled' => true, 'taxnest-connect-billing.di_metering_enabled' => false]);
        $reference = basename($adminUrl);
        $mixedCaseUrl = dirname($adminUrl).'/'.strtoupper($reference);
        $this->get($mixedCaseUrl.'/review')->assertOk()->assertSee('Issue an overage invoice');
        $this->postJson($adminUrl.'/usage-invoices', array_replace($input, ['through_ordinal' => 3]))->assertConflict();
        $accrual = DB::table('connect_accepted_usage')->where('ordinal', 2);
        $accrual->update(['charge_minor' => 1]);
        $this->postJson($adminUrl.'/usage-invoices', $input)->assertConflict();
        $accrual->update(['charge_minor' => 250]);
        $nativeId = $accrual->value('native_invoice_id');
        $log = DB::table('fbr_logs')->where('invoice_id', $nativeId);
        $log->update(['environment_used' => 'sandbox']);
        $this->postJson($adminUrl.'/usage-invoices', $input)->assertConflict();
        $log->update(['environment_used' => 'production']);
        $number = $this->postJson($mixedCaseUrl.'/usage-invoices', $input)->assertOk()->assertJsonPath('total_minor', 250)->json('number');
        $this->postJson($adminUrl.'/usage-invoices', $input)->assertOk()->assertJsonPath('number', $number);
        $this->postJson($adminUrl.'/usage-invoices', array_replace($input, ['request_id' => (string) Str::uuid()]))->assertConflict();
        $doc = \App\Models\SubscriptionInvoice::where('document_number', $number)->sole();
        self::assertSame($reference, $doc->document_snapshot['connect_quote']['reference']);
        self::assertSame(2, $doc->document_snapshot['lines'][0]['ordinal']);
        self::assertCount(1, $doc->document_snapshot['lines']);
        self::assertSame(0, \App\Models\SubscriptionInvoice::packageCharge()->count());
        $this->assertDatabaseCount('connect_usage_statements', 1);
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->travel(2)->minutes();
        $this->actingAs($owner, 'web')->get($url)->assertOk()->assertSee($number)->assertDontSee('Record completed external transfer');
        $this->getJson($url)->assertOk()->assertJsonPath('finance.documents.1.number', $number);
        $this->actingAs($admin, 'admin')->get($adminUrl.'/review')->assertOk()->assertSee('Record completed external transfer');
        $adjust = ['request_id' => (string) Str::uuid(), 'document_number' => $number, 'kind' => 'refund_record', 'amount_minor' => 251,
            'external_reference' => 'FAKE-REFUND', 'reason' => 'fictional bank reconciliation'];
        $this->postJson($adminUrl.'/adjustments', $adjust)->assertConflict();
        $transfer = ['request_id' => (string) Str::uuid(), 'document_number' => $number, 'amount_minor' => 249,
            'transfer_on' => today()->toDateString(), 'bank_reference' => 'QA-TR-001'];
        $upload = fn ($params, $bytes = self::FILE) => $this->post($mixedCaseUrl.'/usage-settlements', $params + [
            'proof' => UploadedFile::fake()->createWithContent('transfer.pdf', $bytes)], ['Accept' => 'application/json']);
        $upload($transfer)->assertConflict();
        $transfer['amount_minor'] = 250;
        $upload($transfer)->assertConflict(); // original purchase already used this transfer
        $transfer['bank_reference'] = 'QA-USAGE-002';
        $receipt = $upload($transfer)->assertOk()->json('receipt_number');
        $upload($transfer)->assertOk()->assertJsonPath('receipt_number', $receipt);
        $upload($transfer, self::FILE.'x')->assertConflict();
        $bytes = $this->get($mixedCaseUrl.'/usage-settlements/'.$number)->assertOk()->getContent();
        self::assertSame(self::FILE, $bytes);
        self::assertStringNotContainsString('%PDF', DB::table('connect_usage_settlements')->value('evidence_encrypted'));
        $this->assertDatabaseCount('subscription_payments', 2);
        $this->postJson($adminUrl.'/adjustments', $adjust)->assertConflict(); // beyond the exact receipt
        $adjust['amount_minor'] = 250;
        $id = $this->postJson($adminUrl.'/adjustments', $adjust)->assertOk()->assertJsonPath('effect', 'evidence_only')->json('adjustment_id');
        $this->postJson($adminUrl.'/adjustments', $adjust)->assertOk()->assertJsonPath('adjustment_id', $id);
        $this->postJson($adminUrl.'/adjustments', array_replace($adjust, ['request_id' => (string) Str::uuid(), 'kind' => 'reversal',
            'reverses_adjustment_id' => $id]))->assertOk();
        $this->postJson($adminUrl.'/adjustments', array_replace($adjust, ['request_id' => (string) Str::uuid(), 'kind' => 'credit_note']))->assertOk();
        $this->assertDatabaseCount('subscription_financial_adjustments', 3);
        $this->assertDatabaseCount('scoped_product_entitlements', 1);
        $this->assertDatabaseCount('subscriptions', 0);
        // The original frozen unpaid issue remains unchanged; receipt is separate.
        self::assertSame('pending', $doc->fresh()->status);
        $this->travel(2)->minutes();
        $this->actingAs($owner, 'web')->get($url)->assertOk()->assertSee($receipt)->assertDontSee('FAKE-REFUND')
            ->assertDontSee('QA-USAGE-002')->assertDontSee('reviewed bank evidence');
        $this->assertDatabaseCount('connect_accepted_usage', 2);
        $pdf = $this->actingAs($admin, 'admin')->get(route('saas.admin.billing.documents.invoice', [$company->id, $doc->id]))
            ->assertOk()->getContent();
        self::assertStringStartsWith('%PDF-', $pdf);
        $support = AdminUser::create(['name' => 'QA Support', 'email' => 'pdf-support@qa.test', 'role' => 'support', 'password' => 'fixture']);
        $this->actingAs($support, 'admin')->get(route('saas.admin.billing.documents.invoice', [$company->id, $doc->id]))->assertForbidden();
        $rollback = require database_path('migrations/2027_01_01_000150_create_connect_usage_statements.php');
        try {
            $rollback->down();
            self::fail('Must retain issued financial evidence.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Retain issued', $e->getMessage());
        }
        $this->assertDatabaseCount('connect_usage_settlements', 1);
        config(['taxnest-connect-billing.di_metering_enabled' => true, 'taxnest-connect-billing.finance_enabled' => false]);
    }

    public function test_finance_and_activation_remain_closed_in_production_even_if_cached_rehearsal_settings_are_copied(): void
    {
        [$owner, $admin, $adminUrl, $url] = $this->start();
        config(['taxnest-connect-billing.finance_enabled' => true, 'taxnest-connect-billing.di_metering_enabled' => true,
            'taxnest-connect-billing.admission_enabled' => true]);
        $csrf = Str::random(40);
        $this->withSession(['_token' => $csrf])->withHeader('X-CSRF-TOKEN', $csrf);
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->actingAs($owner, 'web')->getJson($url)->assertNotFound();
            $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertNotFound();
            $this->postJson($adminUrl.'/usage-invoices', [])->assertNotFound();
            $this->postJson($adminUrl.'/usage-settlements', [])->assertNotFound();
            $this->postJson($adminUrl.'/adjustments', [])->assertNotFound();
            self::assertFalse(\App\Services\TaxNestConnect\CommercialRehearsal::enabled());
            $this->assertDatabaseCount('subscription_payments', 0);
            $this->assertDatabaseCount('connect_accepted_usage', 0);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonBillableServices')]
    public function test_services_without_retained_central_connect_evidence_cannot_be_invoiced(string $service): void
    {
        [$owner, $admin, $adminUrl, $url] = $this->start(1, $service);
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertOk();
        config(['taxnest-connect-billing.finance_enabled' => true]);
        $this->postJson($adminUrl.'/usage-invoices', ['request_id' => (string) Str::uuid(), 'through_ordinal' => 2,
            'due_on' => today()->toDateString(), 'accepted' => true, 'central_verified' => true, 'provider_invoice' => 'fictional'])->assertConflict();
        $this->assertDatabaseCount('connect_accepted_usage', 0);
        $this->assertDatabaseCount('connect_usage_statements', 0);
        $this->assertDatabaseCount('subscription_invoices', 1);
        $this->actingAs($owner, 'web')->getJson($url)->assertOk()->assertJsonPath('finance.through_ordinal', null);
    }

    public function test_paid_white_label_activates_only_branding_and_renews_at_original_expiry(): void
    {
        [$owner, $admin, $adminUrl, $url, $company] = $this->start(0, 'white_label');
        $catalog = app(\App\Services\ScopedProductEntitlementService::class);
        $allowed = fn ($at = null) => $catalog->allows($company, 'taxnest_connect', 'white_label', $at);
        self::assertFalse($allowed());
        $this->actingAs($owner, 'web')->get($url)->assertOk()->assertSee('branding only');
        $this->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        self::assertFalse($allowed());
        $this->actingAs($admin, 'admin')->get($adminUrl.'/review')->assertOk()->assertSee('no fiscal service');
        $this->postJson($adminUrl.'/review', $this->approve())->assertOk();
        $first = DB::table('scoped_product_entitlements')->sole();
        $purchaseInvoice = \App\Models\SubscriptionInvoice::query()->sole();
        $receipt = $purchaseInvoice->payments()->sole();
        $invoiceUrl = route('saas.admin.billing.documents.invoice', [$company->id, $purchaseInvoice->id]);
        $receiptUrl = route('saas.admin.billing.documents.receipt', [$company->id, $receipt->id]);
        $this->get($invoiceUrl)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get($receiptUrl)->assertOk()->assertHeader('content-type', 'application/pdf');
        $support = AdminUser::create(['name' => 'QA Support', 'email' => 'brand-docs@qa.test', 'role' => 'support', 'password' => 'fixture']);
        $this->actingAs($support, 'admin')->get($invoiceUrl)->assertForbidden();
        $this->get($receiptUrl)->assertForbidden();
        config(['taxnest-connect-billing.finance_enabled' => true]);
        $this->actingAs($owner, 'web')->getJson($url)->assertOk()->assertJsonPath('term_status', 'active');
        $ownerPdf = route('web.connect.purchase.document', ['invoice', $purchaseInvoice->id]);
        $ownerReceiptPdf = route('web.connect.purchase.document', ['receipt', $receipt->id]);
        $this->get($url)->assertOk()->assertSee($ownerPdf)->assertSee($ownerReceiptPdf);
        $this->get($ownerPdf)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get($ownerReceiptPdf)->assertOk()->assertHeader('content-type', 'application/pdf');
        $otherOwner = User::factory()->create(['role' => 'company_admin', 'is_active' => true, 'company_id' => $this->tenant()->id]);
        $this->actingAs($otherOwner, 'web')->get($ownerPdf)->assertNotFound();
        $this->get($ownerReceiptPdf)->assertNotFound();
        $this->actingAs($admin, 'admin');
        self::assertTrue($allowed());
        foreach (['fbr_pos_ims', 'fbr_di', 'pra_eims'] as $service) {
            self::assertFalse($catalog->allows($company, 'taxnest_connect', $service));
        }
        $branch = DB::table('branches')->insertGetId(['name' => 'Main', 'code' => 'WLAB', 'company_id' => $company->id, 'is_active' => true]);
        $grant = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id, 'branch_id' => $branch, 'service' => 'fbr_di',
            'environment' => 'production', 'generation' => 1, 'token_hash' => hash('sha256', 'fixture')]);
        config(['taxnest-connect-billing.admission_enabled' => true, 'taxnest-connect-billing.finance_enabled' => true]);
        try {
            $id = new \App\Services\TaxNestConnect\InvoiceIdentity($company->id, $branch, 'production', 'fbr_di', 'not-a-branding-right');
            app(\App\Services\TaxNestConnect\PaidInvoiceUsage::class)->admit($id, ['external_invoice_id' => $id->sourceInvoiceId], $grant, 1);
            self::fail('A branding purchase cannot admit a fiscal invoice.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('active Connect paid term', $e->getMessage());
        }
        $this->assertDatabaseCount('connect_invoice_admissions', 0);
        $this->postJson($adminUrl.'/usage-invoices', ['request_id' => (string) Str::uuid(), 'through_ordinal' => 1,
            'due_on' => today()->toDateString()])->assertConflict();
        $quotes = dirname($adminUrl);
        $offer = ['request_id' => (string) Str::uuid(), 'service' => 'white_label', 'term_months' => 3, 'subtotal_minor' => 12345,
            'discount_minor' => 0, 'expires_on' => today()->addDays(4)->toDateString()];
        $this->postJson($quotes, $offer + ['invoice_allowance' => 1])->assertUnprocessable();
        $this->postJson($quotes, $offer + ['overage_unit_minor' => 2])->assertUnprocessable();
        $next = $this->postJson($quotes, $offer)->assertCreated()->assertJsonPath('terms.invoice_allowance', 0)
            ->assertJsonPath('terms.overage_unit_minor', 0)->json('reference');
        $this->travel(2)->minutes();
        $this->actingAs($owner, 'web')->post(dirname($url).'/'.$next.'/proof', array_replace($this->transfer(), ['bank_reference' => 'QA-WL-002']),
            ['Accept' => 'application/json'])->assertCreated();
        $approval = array_replace($this->approve(), ['verified_bank_reference' => 'QA-WL-002']);
        $end = \Carbon\CarbonImmutable::createFromTimestamp($first->ends_at_epoch);
        self::assertFalse($allowed($end));
        $this->actingAs($admin, 'admin')->postJson($quotes.'/'.$next.'/review', $approval)->assertConflict();
        $renewed = $this->postJson($quotes.'/'.$next.'/review', $approval + ['renew_from_term' => $first->id])->assertOk()
            ->assertJsonPath('starts_at_epoch', (int) $first->ends_at_epoch)->json();
        self::assertTrue($allowed($end));
        self::assertFalse($allowed(\Carbon\CarbonImmutable::createFromTimestamp($renewed['ends_at_epoch'])));
        $this->assertDatabaseCount('subscription_invoices', 2);
        $this->assertDatabaseCount('subscription_payments', 2);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
        $renewalUrl = dirname($url).'/'.$next;
        $this->actingAs($owner, 'web')->getJson($renewalUrl)->assertOk()->assertJsonPath('term_status', 'scheduled');
        $this->travelTo($end);
        $this->getJson($renewalUrl)->assertOk()->assertJsonPath('term_status', 'active');
        $this->getJson($url)->assertOk()->assertJsonPath('term_status', 'expired');
    }

    public static function nonBillableServices(): array
    {
        return [['fbr_pos_ims'], ['pra_eims']];
    }

    public function test_adjustment_requires_original_purchase_document_tenant_and_financial_reviewer(): void
    {
        [$owner, $admin, $adminUrl, $url, $company] = $this->start();
        $this->actingAs($owner, 'web')->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $number = $this->actingAs($admin, 'admin')->postJson($adminUrl.'/review', $this->approve())->assertOk()->json('invoice_number');
        config(['taxnest-connect-billing.finance_enabled' => true]);
        $input = ['request_id' => (string) Str::uuid(), 'kind' => 'credit_note', 'document_number' => $number, 'amount_minor' => 100,
            'reason' => 'fictional reviewed adjustment', 'subscription_invoice_id' => 9999, 'subscription_payment_id' => 9999];
        $other = $this->tenant();
        $this->postJson(str_replace('/companies/'.$company->id.'/', '/companies/'.$other->id.'/', $adminUrl).'/adjustments', $input)->assertNotFound();
        $this->postJson($adminUrl.'/adjustments', array_replace($input, ['document_number' => 'not-this-purchase']))->assertNotFound();
        $support = AdminUser::create(['name' => 'QA Support', 'role' => 'support', 'email' => 'support@qa.test', 'password' => 'fixture']);
        $this->actingAs($support, 'admin')->postJson($adminUrl.'/adjustments', $input)->assertForbidden();
        $super = AdminUser::create(['name' => 'QA Supervisor', 'role' => 'super_admin', 'email' => 'super@qa.test', 'password' => 'fixture']);
        $this->actingAs($owner, 'web')->actingAs($super, 'admin')->withSession(['impersonation' =>
            ['admin_id' => $super->id, 'guard' => 'web', 'readonly' => false, 'company_id' => $company->id]])->postJson($adminUrl.'/adjustments', $input)->assertForbidden();
        session()->forget('impersonation');
        $this->postJson($adminUrl.'/adjustments', $input)->assertOk();
        $this->assertDatabaseHas('subscription_financial_adjustments', ['company_id' => $company->id, 'subscription_payment_id' => null]);
        $this->assertDatabaseCount('subscription_payments', 1);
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

    public static function ownerDocumentPanels(): array
    {
        return [
            'DI' => ['web', ['product_type' => 'di']],
            'PRA POS' => ['pos', ['product_type' => 'pos']],
            'FBR POS' => ['fbrpos', ['product_type' => 'fbrpos', 'fbr_pos_enabled' => true]],
            'School collection' => ['fbrpos', ['product_type' => 'fbrpos', 'fbr_pos_enabled' => true, 'pos_type' => 'education']],
            'Hospital collection' => ['fbrpos', ['product_type' => 'fbrpos', 'fbr_pos_enabled' => true, 'pos_type' => 'hospital']],
            'Health' => ['health', ['product_type' => 'erps', 'erps_vertical' => 'health', 'health_org_type' => 'lab']],
            'School ERP' => ['schoolerp', ['product_type' => 'erps', 'erps_vertical' => 'school']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ownerDocumentPanels')]
    public function test_panel_owner_can_download_reviewed_purchase_and_receipt_without_opening_erp_billing(string $guard, array $installation): void
    {
        [$owner, $admin, $adminUrl, , $company] = $this->start(0, 'white_label');
        $company->forceFill($installation)->save();
        config(['taxnest-connect-billing.finance_enabled' => true]);
        $url = route($guard.'.connect.purchase.show', basename($adminUrl));
        $purchasePage = $this->actingAs($owner, $guard)->get($url)->assertOk()->assertSee('Submit proof');
        $this->post($url.'/proof', $this->transfer(), ['Accept' => 'application/json'])->assertCreated();
        $reviewPage = $this->actingAs($admin, 'admin')->get($adminUrl.'/review')->assertOk()->assertSee('Approve verified payment');
        $this->postJson($adminUrl.'/review', $this->approve())->assertOk();
        $invoice = \App\Models\SubscriptionInvoice::query()->sole();
        $payment = $invoice->payments()->sole();
        $invoiceUrl = route($guard.'.connect.purchase.document', ['invoice', $invoice->id]);
        $receiptUrl = route($guard.'.connect.purchase.document', ['receipt', $payment->id]);
        $paidPage = $this->actingAs($owner, $guard)->get($url)->assertOk()->assertSee($invoiceUrl)->assertSee($receiptUrl);
        foreach ([$invoiceUrl, $receiptUrl] as $download) {
            $response = $this->get($download)->assertOk()->assertHeader('content-type', 'application/pdf');
            $headers = $response->baseResponse->headers;
            foreach (['private', 'no-store', 'no-cache', 'must-revalidate'] as $directive) {
                self::assertTrue($headers->hasCacheControlDirective($directive), $directive);
            }
            self::assertFalse($headers->hasCacheControlDirective('public'));
            self::assertStringStartsWith('%PDF-', $response->getContent());
        }
        $legacy = \App\Models\SubscriptionInvoice::create(['company_id' => $company->id, 'amount' => 1,
            'due_date' => today(), 'status' => 'pending', 'document_number' => 'ERP-SYNTHETIC',
            'document_snapshot' => ['kind' => 'subscription', 'version' => 1]]);
        $this->get(route($guard.'.connect.purchase.document', ['invoice', $legacy->id]))->assertNotFound();
        config(['taxnest-connect-billing.purchase_enabled' => false]);
        $this->get($receiptUrl)->assertNotFound();

        // Optional, disposable browser input. Only the three fictional DI responses
        // from this feature test are exported with their CSRF inputs removed.
        if ($guard === 'web' && ($dir = getenv('CONNECT_FINANCE_BROWSER_VIEWS'))) {
            self::assertMatchesRegularExpression('~^/tmp/tn-connect-finance-[A-Za-z0-9]+$~D', $dir);
            self::assertSame($dir, realpath($dir));
            self::assertSame(':memory:', config('database.connections.sqlite.database'));
            foreach (['purchase' => $purchasePage, 'review' => $reviewPage, 'paid' => $paidPage] as $name => $page) {
                $html = preg_replace('~<input\b[^>]*\bname="_token"[^>]*>~i', '', $page->getContent());
                self::assertStringNotContainsString('name="_token"', $html);
                $file = fopen($dir.'/'.$name.'.html', 'xb');
                self::assertIsResource($file);
                fwrite($file, $html);
                fclose($file);
            }
        }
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
