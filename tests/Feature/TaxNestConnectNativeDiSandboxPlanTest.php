<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Services\TaxNestConnect\NativeDiSandboxPlan;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TaxNestConnectNativeDiSandboxPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_original_mapped_invoice_projects_exact_native_amounts_without_creating_a_draft(): void
    {
        Http::fake();
        [$company, $identity, $inbox] = $this->fixture();
        $adapter = app(NativeDiSandboxPlan::class);
        $invoiceNumber = $company->fresh()->getRawOriginal('next_invoice_number');
        $plan = $adapter->forOriginal($identity);
        self::assertSame($plan, $adapter->forOriginal($identity));
        self::assertSame('plan_only', $plan['status']);
        self::assertSame($inbox->reference, $plan['reference']);
        self::assertSame($inbox->payload_hash, $plan['original_digest']);
        self::assertSame('2026-12-02', $plan['invoice_date']); // Source instant crosses midnight in PKT.
        self::assertSame(['value' => '100.00', 'tax' => '18.00', 'amount' => '118.00'], $plan['totals']);
        self::assertSame('200.00', $plan['items'][0]['price']);
        self::assertSame('0.500', $plan['items'][0]['quantity']);
        self::assertSame('2523.2900', $plan['items'][0]['hs_code']);
        self::assertSame('Fictional good', $plan['items'][0]['description']);
        self::assertSame(InvoiceIdentity::digest(array_diff_key($plan, ['plan_digest' => true])), $plan['plan_digest']);
        self::assertSame($invoiceNumber, $company->fresh()->getRawOriginal('next_invoice_number'));
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
        $this->assertDatabaseCount('connect_di_links', 0);
        $this->assertDatabaseCount('di_invoice_inventory_postings', 0);
        self::assertEquals($inbox, DB::table('connect_invoice_inbox')->find($inbox->id));
        Http::assertNothingSent();
    }

    public function test_wrong_scope_unreviewed_mapping_and_changed_native_money_fail_closed(): void
    {
        Http::fake();
        [$company, $identity, $inbox] = $this->fixture();
        $adapter = app(NativeDiSandboxPlan::class);
        $foreignCompany = Company::create(['name' => 'Other fictional DI company', 'ntn' => '9990732', 'product_type' => 'di']);
        foreach ([
            new InvoiceIdentity($foreignCompany->id, $identity->branchId, 'sandbox', 'fbr_di', $identity->sourceInvoiceId),
            new InvoiceIdentity($identity->companyId, $identity->branchId, 'production', 'fbr_di', $identity->sourceInvoiceId),
            new InvoiceIdentity($identity->companyId, $identity->branchId, 'sandbox', 'fbr_pos', $identity->sourceInvoiceId),
        ] as $invalid) {
            $this->assertRejected(fn () => $adapter->forOriginal($invalid));
        }

        config(['taxnest-connect.di_sandbox_item_maps' => [$company->id => [999 => ['CODE' => $this->mapping()]]]]);
        $this->assertRejected(fn () => $adapter->forOriginal($identity));
        $this->setMap($identity, ['hs_code' => '2402.2000'] + $this->mapping());
        $this->assertRejected(fn () => $adapter->forOriginal($identity));
        $this->setMap($identity, $this->mapping());
        $company->forceFill(['fbr_environment' => 'production'])->save();
        $this->assertRejected(fn () => $adapter->forOriginal($identity));
        $company->forceFill(['fbr_environment' => 'sandbox'])->save();
        DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update(['payload_hash' => str_repeat('1', 64)]);
        $this->assertRejected(fn () => $adapter->forOriginal($identity));
        $this->assertDatabaseCount('invoices', 0);
        Http::assertNothingSent();
    }

    public function test_unmatched_tax_is_not_repriced_or_accepted(): void
    {
        Http::fake();
        [, $identity] = $this->fixture('17.00', '117.00');
        $this->assertRejected(fn () => app(NativeDiSandboxPlan::class)->forOriginal($identity));
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('connect_di_links', 0);
        Http::assertNothingSent();
    }

    private function fixture(string $tax = '18.00', string $total = '118.00'): array
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03T11:00:00+05:00'));
        config(['taxnest-connect.enabled' => true]);
        $company = Company::create([
            'name' => 'Fictional DI plan', 'ntn' => '9990731', 'product_type' => 'di',
            'status' => 'approved', 'company_status' => 'active',
        ]);
        $company->forceFill(['fbr_environment' => 'sandbox', 'standard_tax_rate' => 18])->save();
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Fictional branch', 'code' => 'DIQA', 'is_active' => true,
        ]);
        $identity = new InvoiceIdentity($company->id, $branch, 'sandbox', 'fbr_di', 'DI-PLAN-001');
        $this->setMap($identity, $this->mapping());
        $inbox = app(InvoiceInbox::class)->receive($identity, [
            'schema_version' => 'connect-generic-v1', 'external_invoice_id' => 'DI-PLAN-001',
            'issued_at' => '2026-12-01T22:00:00+00:00', 'currency' => 'PKR', 'payment_method' => 'card',
            'lines' => [['item_code' => 'CODE', 'item_type' => 'goods', 'quantity' => '0.500',
                'unit_price' => '200.00', 'discount_amount' => '0.00', 'tax_amount' => $tax, 'line_total' => $total]],
            'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => $tax,
            'invoice_total' => $total, 'received_amount' => $total,
        ]);

        return [$company, $identity, $inbox];
    }

    private function mapping(): array
    {
        return ['hs_code' => '2523.2900', 'description' => 'Fictional good', 'default_uom' => 'Numbers, pieces, units',
            'schedule_type' => 'standard', 'tax_rate' => '18.00'];
    }

    private function setMap(InvoiceIdentity $identity, array $mapping): void
    {
        config(['taxnest-connect.di_sandbox_item_maps' => [$identity->companyId => [$identity->branchId => ['CODE' => $mapping]]]]);
    }

    private function assertRejected(callable $action): void
    {
        try {
            $action();
            self::fail('Expected DI sandbox plan to be rejected.');
        } catch (DomainException) {
            self::assertTrue(true);
        }
    }
}
