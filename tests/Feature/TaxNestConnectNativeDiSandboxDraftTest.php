<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Services\TaxNestConnect\NativeDiSandboxDraft;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TaxNestConnectNativeDiSandboxDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_original_replays_the_frozen_native_plan_without_touching_native_lanes(): void
    {
        Http::fake();
        [$company, $identity, $inbox] = $this->original();
        $service = app(NativeDiSandboxDraft::class);
        $counter = $company->fresh()->getRawOriginal('next_invoice_number');
        $plan = $service->prepare($identity, $inbox->payload_hash);
        self::assertSame('plan_only', $plan['status']);
        self::assertSame(['value' => '100.00', 'tax' => '18.00', 'amount' => '118.00'], $plan['totals']);
        self::assertSame($inbox->reference, $plan['reference']);
        self::assertSame($inbox->payload_hash, $plan['original_digest']);

        $before = DB::table('connect_di_sandbox_drafts')->where('inbox_id', $inbox->id)->first();
        // Approved mapping drift cannot reprice a replay of the same source.
        $this->map($identity, ['description' => 'New catalog description']);
        self::assertSame($plan, $service->prepare($identity, $inbox->payload_hash));
        self::assertEquals($before, DB::table('connect_di_sandbox_drafts')->where('inbox_id', $inbox->id)->first());
        self::assertStringNotContainsString('Fictional original description', $before->plan_encrypted);
        $this->reject(fn () => $service->prepare($identity, str_repeat('a', 64)));
        $this->assertDatabaseCount('connect_di_sandbox_drafts', 1);
        self::assertSame($counter, $company->fresh()->getRawOriginal('next_invoice_number'));
        $this->assertNothingNative($inbox);
    }

    public function test_fail_closed_on_gate_scope_source_and_bound_state(): void
    {
        Http::fake();
        [$company, $identity, $inbox] = $this->original();
        $service = app(NativeDiSandboxDraft::class);
        config(['taxnest-connect.di_sandbox_draft_rehearsal' => false]);
        $this->reject(fn () => $service->prepare($identity, $inbox->payload_hash));
        config(['taxnest-connect.di_sandbox_draft_rehearsal' => true]);
        $this->app->instance('env', 'production');
        try {
            $this->reject(fn () => $service->prepare($identity, $inbox->payload_hash));
        } finally {
            $this->app->instance('env', 'testing');
        }

        $otherCompany = Company::create([
            'name' => 'Foreign fictional DI rehearsal', 'ntn' => '9990784', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $otherCompany->forceFill(['fbr_environment' => 'sandbox'])->save();
        $otherBranch = DB::table('branches')->insertGetId([
            'company_id' => $otherCompany->id, 'name' => 'Foreign fictional branch', 'is_active' => true,
        ]);
        foreach ([
            new InvoiceIdentity($otherCompany->id, $otherBranch, 'sandbox', 'fbr_di', $identity->sourceInvoiceId),
            new InvoiceIdentity($company->id, $otherBranch, 'sandbox', 'fbr_di', $identity->sourceInvoiceId),
            new InvoiceIdentity($company->id, $identity->branchId, 'production', 'fbr_di', $identity->sourceInvoiceId),
            new InvoiceIdentity($company->id, $identity->branchId, 'sandbox', 'pra_eims', $identity->sourceInvoiceId),
        ] as $other) {
            $this->reject(fn () => $service->prepare($other, $inbox->payload_hash));
        }

        $company->forceFill(['fbr_environment' => 'production'])->save();
        $this->reject(fn () => $service->prepare($identity, $inbox->payload_hash));
        $company->forceFill(['fbr_environment' => 'sandbox'])->save();

        DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update(['payload_encrypted' => 'damaged']);
        $this->reject(fn () => $service->prepare($identity, $inbox->payload_hash));
        DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update([
            'payload_encrypted' => $inbox->payload_encrypted, 'dispatch_intended' => true,
        ]);
        $this->reject(fn () => $service->prepare($identity, $inbox->payload_hash));
        DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update(['dispatch_intended' => false]);
        DB::table('connect_di_links')->insert([
            'inbox_id' => $inbox->id, 'native_invoice_id' => 99995, 'created_at' => now(),
        ]);
        $this->reject(fn () => $service->prepare($identity, $inbox->payload_hash));
        $this->assertDatabaseCount('connect_di_sandbox_drafts', 0);
        $this->assertDatabaseCount('invoices', 0);
        Http::assertNothingSent();
    }

    public function test_corrupt_frozen_plan_is_not_rebuilt_and_outer_rollback_releases_new_preparation(): void
    {
        Http::fake();
        [, $identity, $inbox] = $this->original();
        $service = app(NativeDiSandboxDraft::class);
        DB::beginTransaction();
        try {
            $plan = $service->prepare($identity, $inbox->payload_hash);
            $this->assertDatabaseCount('connect_di_sandbox_drafts', 1);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('connect_di_sandbox_drafts', 0);
        self::assertSame($plan, $service->prepare($identity, $inbox->payload_hash));
        $query = DB::table('connect_di_sandbox_drafts')->where('inbox_id', $inbox->id);
        $query->update(['plan_digest' => str_repeat('a', 64)]);
        $corrupt = $query->first();
        $this->reject(fn () => $service->prepare($identity, $inbox->payload_hash));
        self::assertEquals($corrupt, $query->first());
        $this->assertDatabaseCount('connect_di_sandbox_drafts', 1);
        $this->assertNothingNative($inbox);
    }

    private function original(): array
    {
        $this->travelTo(Carbon::parse('2026-12-03T11:00:00+05:00'));
        config(['taxnest-connect.enabled' => true, 'taxnest-connect.di_sandbox_draft_rehearsal' => true]);
        $company = Company::create([
            'name' => 'Fictional DI draft rehearsal', 'ntn' => '9990783', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $company->forceFill(['fbr_environment' => 'sandbox', 'standard_tax_rate' => 18])->save();
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Fictional branch', 'is_active' => true,
        ]);
        $identity = new InvoiceIdentity($company->id, $branch, 'sandbox', 'fbr_di', 'DI-REHEARSAL-001');
        $this->map($identity);
        $inbox = app(InvoiceInbox::class)->receive($identity, [
            'schema_version' => 'connect-generic-v1', 'external_invoice_id' => 'DI-REHEARSAL-001',
            'issued_at' => '2026-12-02T22:00:00+00:00', 'currency' => 'PKR', 'payment_method' => 'card',
            'lines' => [['item_code' => 'CODE', 'item_type' => 'goods', 'quantity' => '0.500',
                'unit_price' => '200.00', 'discount_amount' => '0.00', 'tax_amount' => '18.00', 'line_total' => '118.00']],
            'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '18.00',
            'invoice_total' => '118.00', 'received_amount' => '118.00',
        ]);

        return [$company, $identity, $inbox];
    }

    private function map(InvoiceIdentity $identity, array $overrides = []): void
    {
        config(['taxnest-connect.di_sandbox_item_maps' => [$identity->companyId => [$identity->branchId => [
            'CODE' => $overrides + ['hs_code' => '2523.2900', 'description' => 'Fictional original description',
                'default_uom' => 'Numbers, pieces, units', 'schedule_type' => 'standard', 'tax_rate' => '18.00'],
        ]]]]);
    }

    private function assertNothingNative(object $inbox): void
    {
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
        $this->assertDatabaseCount('connect_di_links', 0);
        $this->assertDatabaseCount('di_invoice_inventory_postings', 0);
        self::assertEquals($inbox, DB::table('connect_invoice_inbox')->find($inbox->id));
        Http::assertNothingSent();
    }

    private function reject(callable $action): void
    {
        try {
            $action();
            self::fail('Expected DI draft rehearsal to be rejected.');
        } catch (DomainException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }
}
