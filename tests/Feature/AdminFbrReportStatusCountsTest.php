<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ReportsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminFbrReportStatusCountsTest extends TestCase
{
    public function test_report_separates_statuses_and_preserves_scope_and_totals(): void
    {
        $name = 'admin_fbr_report_fixture';
        config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:']]);
        try {
            DB::usingConnection($name, function () {
                DB::statement('CREATE TABLE fbr_pos_transactions (
                    company_id INTEGER, branch_id INTEGER, created_at TEXT, fbr_status TEXT, total_amount NUMERIC
                )');
                $seed = static function (?string $status, string $when, int $company = 1, int $branch = 11): void {
                    DB::table('fbr_pos_transactions')->insert([
                        'company_id' => $company, 'branch_id' => $branch, 'created_at' => $when,
                        'fbr_status' => $status, 'total_amount' => 10.25,
                    ]);
                };
                $seed('failed', '2026-01-01 00:00:00');
                foreach (['pending', 'pending', 'verification_pending', 'verification_pending',
                    'submitted', 'config_error', 'pending_verification', null] as $status) {
                    $seed($status, '2026-01-01 12:00:00');
                }
                $seed('verification_pending', '2026-01-02 23:59:59');
                $seed('failed', '2026-01-01 12:00:00', 1, 12);
                $seed('pending', '2026-01-01 12:00:00', 2, 21);
                $seed('verification_pending', '2025-12-31 23:59:59');
                $seed('failed', '2026-01-03 00:00:00');
                $seed('pending', '2025-01-02 12:00:00');

                $read = static function (array $filters = []): array {
                    $request = Request::create('/admin/reports/fbr', 'GET', $filters + [
                        'export' => 'json', 'date_from' => '2026-01-01', 'date_to' => '2026-01-02',
                        'company_id' => 1, 'branch_id' => 11,
                    ]);

                    return app(ReportsController::class)->fbrComplianceReport($request)->getData(true);
                };
                $counts = static fn (array $t) => [
                    $t['failed_count'], $t['pending_count'], $t['verification_pending_count'],
                ];
                $before = DB::table('fbr_pos_transactions')->orderBy('rowid')->get()->toArray();
                $data = $read();
                $this->assertSame(1, $data['totals']['failed_count']);
                $this->assertSame([1, 2, 3], $counts($data['totals']));
                $this->assertSame(10, $data['totals']['total_count']);
                $this->assertSame(1, $data['totals']['submitted_count']);
                $this->assertEquals(10, $data['totals']['compliance_pct']);
                $this->assertEquals(102.50, array_sum(array_column($data['excelRows'], 2)));
                $this->assertSame(1, array_column($data['rows'], 'cnt', 'fbr_status')['pending_verification']);
                $this->assertSame([2, 2, 3], $counts($read(['branch_id' => 0])['totals']));
                $this->assertSame([2, 3, 3], $counts($read(['company_id' => 0, 'branch_id' => 0])['totals']));
                $this->assertSame([0, 1, 0], $counts($read(['company_id' => 2, 'branch_id' => 21])['totals']));
                $empty = $read(['company_id' => 2])['totals'];
                $this->assertSame([0, 0, 0], $counts($empty));
                $this->assertSame(0, $empty['total_count']);
                $this->assertEquals(0, $empty['compliance_pct']);
                $comparison = $read(['period' => 'two_year', 'comparison_as_of' => '2026-01-02']);
                $this->assertSame([1, 2, 3], $counts($comparison['totals']));
                $this->assertSame([0, 1, 0], $counts($comparison['comparison']['totals']));
                $this->assertEquals($before, DB::table('fbr_pos_transactions')->orderBy('rowid')->get()->toArray());
            });
        } finally {
            DB::purge($name);
        }
    }
}
