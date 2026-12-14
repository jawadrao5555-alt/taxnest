<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PosTransaction;
use App\Services\PraIntegrationService;
use App\Services\TaxNestConnect\NativePraSandboxPreview;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TaxNestConnectNativePraSandboxPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_redacted_preview_reuses_native_totals_without_writes(): void
    {
        Http::fake();
        config(['taxnest-connect.enabled' => true]);
        [$company, $branch, $bill, $token] = $this->fixture();
        $before = (array) DB::table('pos_transactions')->find($bill);
        $native = (new PraIntegrationService($company))->generatePayload(PosTransaction::findOrFail($bill));
        $preview = app(NativePraSandboxPreview::class);

        for ($i = 0; $i < 2; $i++) {
            self::assertSame([
                'environment' => 'sandbox', 'service' => 'pra_eims', 'status' => 'preview_only',
                'reported' => false, 'fiscal_number' => null, 'qr_payload' => null,
                'total_sale_value' => $native['TotalSaleValue'],
                'total_tax_charged' => $native['TotalTaxCharged'],
                'total_bill_amount' => $native['TotalBillAmount'],
                'total_quantity' => $native['TotalQuantity'],
                'payment_mode' => $native['PaymentMode'],
                'line_count' => count($native['Items']),
            ], $preview->forTransaction($token, $bill));
        }
        self::assertEquals(158, $native['TotalBillAmount']);
        self::assertEquals(8, $native['TotalTaxCharged']);
        self::assertSame(2, $native['PaymentMode']);
        self::assertSame($before, (array) DB::table('pos_transactions')->find($bill));
        $this->assertDatabaseCount('pra_logs', 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        Http::assertNothingSent();
    }

    public function test_denies_out_of_scope_and_existing_attempts(): void
    {
        Http::fake();
        config(['taxnest-connect.enabled' => true]);
        [$company, $branch, $bill, $token] = $this->fixture();
        [, , $foreignBill] = $this->fixture(2);
        $preview = app(NativePraSandboxPreview::class);
        $this->assertNotVisible(fn () => $preview->forTransaction($token, $foreignBill));
        $anotherBranch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Another branch', 'code' => 'QAPRAALT', 'is_active' => true,
        ]);
        $rows = DB::table('pos_transactions')->where('id', $bill);
        foreach ([
            ['branch_id', $anotherBranch, $branch], ['branch_id', null, $branch],
            ['pra_status', 'pending', null], ['pra_status', 'offline', null],
            ['pra_status', 'failed', null], ['pra_status', 'local', null],
            ['pra_invoice_number', 'fixture-only', null], ['submission_hash', str_repeat('a', 64), null],
            ['is_archived', true, false], ['transaction_type', 'return', 'sale'],
        ] as [$column, $invalid, $original]) {
            (clone $rows)->update([$column => $invalid]);
            $this->assertNotVisible(fn () => $preview->forTransaction($token, $bill));
            (clone $rows)->update([$column => $original]);
        }
        $grant = DB::table('connect_api_grants')->where('company_id', $company->id);
        foreach ([['service', 'fbr_pos', 'pra_eims'], ['environment', 'production', 'sandbox'],
            ['token_hash', null, hash('sha256', $token)]] as [$column, $invalid, $original]) {
            (clone $grant)->update([$column => $invalid]);
            $this->assertDenied(401, fn () => $preview->forTransaction($token, $bill));
            (clone $grant)->update([$column => $original]);
        }
        $company->update(['pra_environment' => 'production']);
        $this->assertDenied(401, fn () => $preview->forTransaction($token, $bill));
        $company->update(['pra_environment' => 'sandbox']);
        config(['taxnest-connect.enabled' => false]);
        $this->assertDenied(404, fn () => $preview->forTransaction($token, $bill));
        $this->assertDatabaseCount('pra_logs', 0);
        Http::assertNothingSent();
    }

    private function fixture(int $n = 1): array
    {
        $company = Company::create([
            'name' => 'Synthetic PRA '.$n, 'ntn' => '999098'.$n, 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'active', 'pra_environment' => 'sandbox',
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'PRA branch', 'code' => 'QAPRA'.$n, 'is_active' => true,
        ]);
        $bill = DB::table('pos_transactions')->insertGetId([
            'company_id' => $company->id, 'branch_id' => $branch, 'status' => 'completed',
            'invoice_number' => 'QA-PRA-'.$n, 'transaction_type' => 'sale', 'payment_method' => 'card',
            'subtotal' => 150, 'tax_rate' => 16, 'tax_amount' => 8, 'total_amount' => 158,
            'customer_name' => 'Synthetic Name', 'customer_phone' => '03000000000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([true, false] as $exempt) {
            DB::table('pos_transaction_items')->insert([
                'transaction_id' => $bill, 'item_type' => 'service', 'item_name' => 'Synthetic detail',
                'quantity' => 1, 'subtotal' => $exempt ? 100 : 50, 'unit_price' => $exempt ? 100 : 50,
                'is_tax_exempt' => $exempt, 'tax_rate' => $exempt ? 0 : 16,
            ]);
        }
        $token = 'tn_sandbox_'.str_repeat((string) $n, 64);
        DB::table('connect_api_grants')->insert([
            'company_id' => $company->id, 'branch_id' => $branch, 'environment' => 'sandbox',
            'service' => 'pra_eims', 'token_hash' => hash('sha256', $token), 'generation' => 1,
        ]);

        return [$company, $branch, $bill, $token];
    }

    private function assertNotVisible(callable $action): void
    {
        try {
            $action();
            self::fail('The preview exposed an unavailable native transaction.');
        } catch (ModelNotFoundException $e) {
            self::assertSame(PosTransaction::class, $e->getModel());
        }
    }

    private function assertDenied(int $status, callable $action): void
    {
        try {
            $action();
            self::fail('The preview allowed an invalid grant or environment.');
        } catch (HttpException $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }
}
