<?php

namespace Tests\Feature\LiveOps;

use App\Services\LiveOps\LiveOpsDiagnosticsService;
use Illuminate\Support\Facades\DB;

class PraDayCloseComparisonTest extends LiveOpsTestCase
{
    public function test_reconciliation_uses_the_saved_scopes_sale_count_and_net_amount(): void
    {
        $a = $this->makeCompany('A');
        $b = $this->makeCompany('B');
        $day = now()->subDay()->toDateString();
        $next = now()->toDateString();
        DB::statement('ALTER TABLE pos_transactions ADD COLUMN branch_id INTEGER');
        DB::statement('CREATE TABLE pos_day_close_reports (id INTEGER PRIMARY KEY, company_id INTEGER, report_date DATE, branch_id INTEGER, total_invoices INTEGER, total_amount DECIMAL(12,2))');
        $sale = fn ($company, $branch, $date, $amount, $extra = []) => $this->makeTxn($company, $extra + [
            'branch_id' => $branch, 'business_date' => $date, 'total_amount' => $amount, 'invoice_mode' => 'pra',
        ]);
        $close = fn ($company, $branch, $date, $count, $amount) => DB::table('pos_day_close_reports')->insert([
            'company_id' => $company, 'branch_id' => $branch, 'report_date' => $date,
            'total_invoices' => $count, 'total_amount' => $amount,
        ]);
        $sale($a, 7, $day, 45, ['invoice_mode' => null]);
        $sale($a, 7, $day, 10, ['transaction_type' => 'return']);
        $sale($a, 7, $day, 200, ['invoice_mode' => 'local']);
        $sale($a, 8, $day, 70);
        $sale($a, 9, $day, 15);
        $sale($b, 7, $day, 800);
        $sale($a, 7, $next, 900);
        $close($a, 7, $day, 1, 35);
        $close($a, 8, $day, 1, 69);
        $close($a, 10, $day, 0, 0);
        $close($b, 7, $day, 2, 100);
        $close($a, 7, $next, 3, 200);
        $service = app(LiveOpsDiagnosticsService::class);
        $read = fn () => $service->run('COMPANY_DIAGNOSTIC', ['company_id' => $a, 'date_from' => $day, 'date_to' => $day]);
        $report = $read();
        $row = $report['data']['sales_evidence'][0];
        $scopes = array_column($row['pra_day_close'], null, 'branch_id');
        $this->assertSame([7, 8, 9, 10], array_keys($scopes));
        $this->assertSame(['Match', 'Difference', 'Missing evidence', 'Missing evidence'], array_column($scopes, 'status'));
        $this->assertSame(1, $scopes[7]['bill_count']);
        $this->assertEquals(35, $scopes[7]['bill_net']);
        $this->assertSame(1, $row['verified_pra_day_close_scopes']);
        $features = array_column($report['data']['coverage']['features'], null, 'id');
        $this->assertSame(1, $features['pos.day_close']['verified_pra_day_close_scopes']);
        $this->assertSame(0, $report['data']['coverage']['fully_checked_features']);
        $this->assertStringContainsString('Verified PRA close scopes: 1', view('saas-admin.live-ops.sales-evidence', compact('report'))->render());

        $close($a, 7, $day, 1, 35);
        $scopes = array_column($read()['data']['sales_evidence'][0]['pra_day_close'], null, 'branch_id');
        $this->assertSame('Overlapping saved closes.', $scopes[7]['reason']);
        $sale($a, null, $day, 35);
        $row = $read()['data']['sales_evidence'][0];
        $scopes = array_column($row['pra_day_close'], null, 'branch_id');
        $this->assertSame('Legacy bills lack a unique branch attribution.', $scopes[8]['reason']);
        $this->assertSame(0, $row['verified_pra_day_close_scopes']);
    }
}
