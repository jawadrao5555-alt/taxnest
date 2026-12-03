<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Services\TaxNestConnect\NativeDiSandboxBinding;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaxNestConnectNativeDiSandboxBindingTest extends TestCase
{
    use RefreshDatabase;

    public function test_binding_is_idempotent_and_cannot_be_reassigned(): void
    {
        Http::fake();
        [, $identity, $inbox] = $this->fixture();
        $invoice = $this->draft($identity, $inbox);
        $binding = app(NativeDiSandboxBinding::class);

        $binding->bind($identity, $invoice->id);
        $binding->bind($identity, $invoice->id);

        $this->assertDatabaseCount('connect_di_links', 1);
        $this->assertDatabaseHas('connect_di_links', [
            'inbox_id' => $inbox->id, 'native_invoice_id' => $invoice->id,
        ]);
        // Simulate replacement/corruption outside the binding service. Even
        // an otherwise matching draft must not take over the original claim.
        $invoice->update(['client_reference' => 'historical-fixture-reference']);
        $replacement = $this->draft($identity, $inbox);
        $this->assertRejected(fn () => $binding->bind($identity, $replacement->id));
        $this->assertDatabaseCount('connect_di_links', 1);
        $this->assertDatabaseHas('connect_di_links', [
            'inbox_id' => $inbox->id, 'native_invoice_id' => $invoice->id,
        ]);
        $this->assertDatabaseHas('invoices', [
            'id' => $replacement->id, 'status' => 'draft', 'fbr_invoice_number' => null,
        ]);
        $this->assertDatabaseHas('connect_invoice_inbox', [
            'id' => $inbox->id, 'status' => 'received', 'dispatch_intended' => false,
        ]);
        Http::assertNothingSent();
    }

    public function test_binding_rejects_other_routes_environments_branches_payloads_and_legacy_drafts(): void
    {
        Http::fake();
        [$company, $identity, $inbox] = $this->fixture();
        $invoice = $this->draft($identity, $inbox);
        $binding = app(NativeDiSandboxBinding::class);

        foreach ([
            ['fbr_pos', 'sandbox'], ['fbr_di', 'production'],
        ] as [$service, $environment]) {
            $other = new InvoiceIdentity($identity->companyId, $identity->branchId, $environment, $service, $identity->sourceInvoiceId);
            $this->assertRejected(fn () => $binding->bind($other, $invoice->id));
        }

        $company->forceFill(['fbr_environment' => 'production'])->save();
        $this->assertRejected(fn () => $binding->bind($identity, $invoice->id));
        $company->forceFill(['fbr_environment' => 'sandbox'])->save();

        foreach ([
            'fiscal_submission_environment' => [null, 'sandbox'],
            'branch_id' => [$this->branch($company), $identity->branchId],
            'di_api_request_hash' => [str_repeat('0', 64), $inbox->payload_hash],
            'source' => ['api', NativeDiSandboxBinding::SOURCE],
            'status' => ['locked', 'draft'],
        ] as $field => [$invalid, $original]) {
            $invoice->update([$field => $invalid]);
            $this->assertRejected(fn () => $binding->bind($identity, $invoice->id));
            $invoice->update([$field => $original]);
        }

        DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update(['payload_encrypted' => 'invalid']);
        $this->assertRejected(fn () => $binding->bind($identity, $invoice->id));
        DB::table('connect_invoice_inbox')->where('id', $inbox->id)
            ->update(['payload_encrypted' => $inbox->payload_encrypted]);

        [, $foreignIdentity] = $this->fixture('9990852');
        $this->assertRejected(fn () => $binding->bind($foreignIdentity, $invoice->id));
        $this->assertDatabaseCount('connect_di_links', 0);
        $binding->bind($identity, $invoice->id);
        $this->assertDatabaseCount('connect_di_links', 1);
        Http::assertNothingSent();
    }

    public function test_recovery_reuses_original_native_state_without_dispatch_or_leaking_another_scope(): void
    {
        Http::fake();
        [$company, $identity, $inbox] = $this->fixture();
        $service = app(NativeDiSandboxBinding::class);
        $this->assertSame('received', $service->recover($identity)['status']);
        $invoice = $this->draft($identity, $inbox);
        $service->bind($identity, $invoice->id);
        $this->assertSame('draft', $service->recover($identity)['status']);

        [, $foreign] = $this->fixture('9990852');
        $this->assertSame('received', $service->recover($foreign)['status']);
        $this->assertNull($service->recover(new InvoiceIdentity($company->id, $this->branch($company),
            'sandbox', 'fbr_di', $identity->sourceInvoiceId)));
        $this->assertNull($service->recover(new InvoiceIdentity($company->id, $identity->branchId,
            'production', 'fbr_di', $identity->sourceInvoiceId)));

        // Synthetic frozen acknowledgement, not a provider submission.
        $pending = [
            'reference' => $inbox->reference, 'environment' => 'sandbox', 'service' => 'fbr_di',
            'status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
        ];
        $number = 'QA-SYNTHETIC-INVOICE';
        DiFiscalSubmissionState::accepted($invoice, $number, 'sandbox', 'fbr_authoritative_acknowledgement');
        $invoice->save();
        $this->assertSame($pending, $service->recover($identity));
        DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update(['dispatch_intended' => true]);
        $expected = array_replace($pending, ['status' => 'accepted', 'fiscal_number' => $number, 'qr_payload' => $number]);
        $this->assertSame($expected, $service->recover($identity));

        foreach ([
            'fiscal_submission_provenance' => 'manual_portal_confirmation',
            'fiscal_submission_environment' => 'production',
            'fiscal_acknowledged_at' => null,
            'fbr_invoice_id' => 'QA-WRONG-FISCAL-NUMBER',
            'di_api_request_hash' => str_repeat('0', 64),
            'branch_id' => $this->branch($company),
        ] as $column => $wrong) {
            $old = $invoice->getRawOriginal($column);
            $invoice->forceFill([$column => $wrong])->save();
            $this->assertSame($pending, $service->recover($identity));
            $invoice->forceFill([$column => $old])->save();
        }

        DiFiscalSubmissionState::verificationRequired($invoice, 'sandbox', 'synthetic_timeout');
        $invoice->save();
        $before = $invoice->fresh()->getRawOriginal();
        $this->assertSame($pending, $service->recover($identity));
        $this->assertSame($pending, $service->recover($identity));
        $this->assertSame($before, $invoice->fresh()->getRawOriginal());
        $this->assertDatabaseCount('connect_di_links', 1);
        Http::assertNothingSent();
    }

    public function test_connect_draft_is_not_claimable_through_native_submission_reservation(): void
    {
        Http::fake();
        [$company, $identity, $inbox] = $this->fixture();
        $invoice = $this->draft($identity, $inbox);
        app(NativeDiSandboxBinding::class)->bind($identity, $invoice->id);
        $company->forceFill(['fbr_environment' => 'production'])->save();
        foreach (['sandbox', 'production', null] as $environment) {
            $this->assertNull(DiFiscalSubmissionState::reserve($invoice->id, 'direct_mis', $environment));
        }
        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id,
            'status' => 'draft',
            'fiscal_submission_environment' => 'sandbox',
            'fbr_submission_hash' => null,
            'submitted_at' => null,
        ]);
        Http::assertNothingSent();
    }

    private function fixture(string $ntn = '9990851'): array
    {
        $company = Company::create([
            'name' => 'Synthetic Connect DI', 'ntn' => $ntn, 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $company->forceFill(['fbr_environment' => 'sandbox'])->save();
        $identity = new InvoiceIdentity($company->id, $this->branch($company), 'sandbox', 'fbr_di', 'fixture-1');
        $inbox = app(InvoiceInbox::class)->receive($identity, [
            'external_invoice_id' => $identity->sourceInvoiceId,
            'amount' => '100.00',
        ]);

        return [$company, $identity, $inbox];
    }

    private function branch(Company $company): int
    {
        return DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic DI branch',
            'code' => Str::upper(Str::random(6)), 'is_active' => true,
        ]);
    }

    private function draft(InvoiceIdentity $identity, object $inbox): Invoice
    {
        // Only a synthetic fixture supplies the marker and original digest.
        // This PR does not add a writer for native Connect DI drafts.
        return Invoice::withoutGlobalScopes()->create([
            'company_id' => $identity->companyId,
            'branch_id' => $identity->branchId,
            'invoice_number' => 'QA-'.Str::random(12),
            'buyer_name' => 'Synthetic DI buyer',
            'total_amount' => 100,
            'status' => 'draft',
            'source' => NativeDiSandboxBinding::SOURCE,
            'client_reference' => NativeDiSandboxBinding::nativeReference($identity),
            'fiscal_submission_environment' => 'sandbox',
            'di_api_request_hash' => $inbox->payload_hash,
        ]);
    }

    private function assertRejected(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('An invalid native DI binding was accepted.');
        } catch (DomainException) {
            self::assertTrue(true);
        }
    }
}
