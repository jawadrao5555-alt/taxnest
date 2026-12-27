<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiReportPartyFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_party_and_displayed_period_survive_year_end_exports(): void
    {
        $company = Company::create([
            'name' => 'DI Report Fixture', 'ntn' => '2500123', 'email' => 'mis-fixture@example.test',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => true,
        ]);
        $other = Company::create([
            'name' => 'Foreign MIS Fixture', 'ntn' => '2500124', 'email' => 'mis-foreign@example.test',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => true,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs($actor, 'web');

        $this->travelTo(now()->setDate(2025, 12, 31)->setTime(23, 55));
        $row = ['company_id' => $company->id, 'status' => 'locked', 'buyer_name' => 'Match',
            'buyer_ntn' => '1234056', 'buyer_cnic' => null, 'invoice_date' => '2025-12-31',
            'created_at' => now(), 'updated_at' => now(), 'total_value_excluding_st' => 100,
            'total_sales_tax' => 17, 'wht_rate' => 2, 'wht_amount' => 2, 'total_amount' => 117, 'net_receivable' => 115];
        DB::table('invoices')->insert([
            $row + ['invoice_number' => 'SELECTED'],
            array_replace($row, ['invoice_number' => 'OTHER', 'buyer_name' => 'Excluded', 'buyer_ntn' => '1234567']),
            array_replace($row, ['invoice_number' => 'DRAFT', 'status' => 'draft']),
            array_replace($row, ['invoice_number' => 'FOREIGN', 'company_id' => $other->id]),
            array_replace($row, ['invoice_number' => 'NEXT', 'invoice_date' => '2026-01-01', 'buyer_name' => 'Excluded']),
        ]);

        $links = [];
        foreach (['reports.wht' => 'totals', 'reports.tax-summary' => 'yearTotals'] as $route => $key) {
            $all = $this->get(route($route))->assertOk();
            $this->assertSame(2, (int) $all->viewData($key)['invoice_count']);
            $page = $this->get(route($route, ['party' => '0']))->assertOk();
            $this->assertSame(1, (int) $page->viewData($key)['invoice_count']);
            $filters = $route === 'reports.wht'
                ? ['from_date' => '2025-12-01', 'to_date' => '2025-12-31', 'period' => 'daily']
                : ['year' => 2025];
            $filters += ['status' => 'production', 'party' => '0'];
            foreach (['whole', 'partywise'] as $view) {
                foreach (['download', 'pdf'] as $kind) {
                    $url = route($route.'.'.$kind, $filters + ['view' => $view]);
                    $page->assertSee('href="'.e($url).'"', false);
                    $links[] = [$url, $kind, $key];
                }
            }
            $page->assertSee('href="'.e(route($route.'.pdf', $filters + ['view' => 'partywise', 'parts' => 1])).'"', false);
        }

        $this->travel(10)->minutes();
        $rendered = [];
        view()->composer(['reports.wht-pdf', 'reports.tax-summary-pdf'], function ($view) use (&$rendered) {
            $rendered = $view->getData();
        });
        foreach ($links as [$url, $kind, $key]) {
            $response = $this->get($url)->assertOk();
            if ($kind === 'pdf') {
                $this->assertSame(1, (int) $rendered[$key]['invoice_count']);
                $this->assertSame('0', $rendered['partyFilter']);
                $rendered = [];
            } else {
                $csv = $response->streamedContent();
                $this->assertStringContainsString('115.00', $csv);
                $this->assertStringNotContainsString('Excluded', $csv);
                $this->assertCount(2, explode("\n", trim($csv)));
            }
        }
    }

    public function test_cleared_dates_resolve_separately_from_literal_zero_party(): void
    {
        $company = Company::create([
            'name' => 'DI Report Fixture', 'ntn' => '2500123', 'email' => 'mis-fixture@example.test',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => true,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs($actor, 'web');

        $this->travelTo(now()->setDate(2025, 12, 31)->setTime(23, 55));
        $this->get(route('reports.wht').'?from_date=&to_date=')
            ->assertOk()->assertViewHas('fromDate', '2025-12-01')->assertViewHas('toDate', '2025-12-31');
        $this->get(route('reports.tax-summary').'?year=')
            ->assertOk()->assertViewHas('year', 2025);
    }
}
