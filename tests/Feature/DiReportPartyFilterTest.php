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
        fwrite(STDERR, __METHOD__ . " assertions completed" . PHP_EOL);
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
        fwrite(STDERR, __METHOD__ . " assertions completed" . PHP_EOL);
    }

    public function test_annual_parts_reject_previous_literal_zero_definition_even_when_group_count_is_unchanged(): void
    {
        $company = Company::create([
            'name' => 'DI Report Fixture', 'ntn' => '2500123', 'email' => 'mis-fixture@example.test',
            'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
            'onboarding_completed' => true, 'is_internal_account' => true,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs($actor, 'web');

        $this->travelTo(now()->setDate(2025, 12, 31)->setTime(23, 55));
        $row = ['company_id' => $company->id, 'status' => 'locked', 'buyer_name' => 'Match',
            'buyer_ntn' => '1234056', 'buyer_cnic' => null, 'invoice_date' => '2025-05-18',
            'created_at' => now(), 'updated_at' => now(), 'total_value_excluding_st' => 100,
            'total_sales_tax' => 17, 'wht_rate' => 2, 'wht_amount' => 2, 'total_amount' => 117, 'net_receivable' => 115];
        $rows = [];
        for ($i = 1; $i <= 201; $i++) {
            $rows[] = array_replace($row, [
                'invoice_number' => 'FIX-'.$i,
                'buyer_name' => $i === 201 ? 'Final Buyer' : 'Buyer '.$i,
            ]);
        }
        // Same name and month. Only the first of these two NTNs matches 0.
        $rows[] = array_replace($rows[200], ['invoice_number' => 'FIX-202', 'buyer_ntn' => '1234567']);
        foreach (array_chunk($rows, 40) as $chunk) {
            DB::table('invoices')->insert($chunk);
        }

        $rendered = [];
        view()->composer('reports.tax-summary-pdf', function ($view) use (&$rendered) {
            $rendered = $view->getData();
        });
        $route = 'reports.tax-summary.pdf';
        $params = ['year' => 2025, 'status' => 'production', 'view' => 'partywise', 'parts' => 1];
        // A no-party first page has the base revision's unfiltered semantics.
        $this->get(route($route, $params))->assertOk();
        $this->assertSame(201, $rendered['printPart']['total']);
        $this->assertSame(23634.0, (float) $rendered['yearTotals']['total_billed']);
        $next = $rendered['printPart']['next'];
        parse_str(parse_url($next, PHP_URL_QUERY), $state);
        $this->assertSame('200', $state['sent']);
        $this->assertSame('201', $state['expected']);
        $this->assertSame(hash('sha256', json_encode([$actor->id, $actor->company_id, $actor->role, $route], JSON_THROW_ON_ERROR)), $state['print_scope']);
        $this->get($next)->assertOk();
        $this->assertSame(234.0, (float) $rendered['monthly']->sole()->total_billed);

        // Issue a fresh synthetic test URL with the original definition and signing API.
        unset($state['signature'], $state['expires']);
        $state['party'] = '0';
        $legacy = \Illuminate\Support\Facades\URL::temporarySignedRoute($route, now()->addMinutes(30), $state);
        $rendered = [];
        $this->get($legacy)->assertStatus(409);
        $this->assertSame([], $rendered);

        $this->get(route($route, $params + ['party' => '0']))->assertOk();
        $this->assertSame(201, $rendered['printPart']['total']);
        $this->assertCount(200, $rendered['monthly']);
        $this->assertSame(23517.0, (float) $rendered['yearTotals']['total_billed']);
        $fresh = $rendered['printPart']['next'];
        $pdf = $this->get($fresh)->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertNull($rendered['printPart']['next']);
        $this->assertSame(117.0, (float) $rendered['monthly']->sole()->total_billed);
        $this->assertSame(201, (int) $rendered['yearTotals']['invoice_count']);
        $this->assertSame(23517.0, (float) $rendered['yearTotals']['total_billed']);
        $this->assertSame(23115.0, (float) $rendered['yearTotals']['total_net']);

        $this->get($legacy.'&extra=1')->assertForbidden();
        $this->get($fresh.'&extra=1')->assertForbidden();
        parse_str(parse_url($fresh, PHP_URL_QUERY), $newState);
        $this->assertNotSame($state['print_scope'], $newState['print_scope']);
        $this->assertSame($state['cursor'], $newState['cursor']);
        $this->assertSame('0', $newState['party']);

        // Both fixture NTNs contain 1234. A nonzero link keeps the original scope.
        $state['party'] = '1234';
        $nonzero = \Illuminate\Support\Facades\URL::temporarySignedRoute($route, now()->addMinutes(30), $state);
        $this->get($nonzero)->assertOk();
        $this->assertSame(234.0, (float) $rendered['monthly']->sole()->total_billed);

        view()->composer('reports.wht-pdf', function ($view) use (&$rendered) {
            $rendered = $view->getData();
        });
        $this->get(route('reports.wht.pdf', [
            'from_date' => '2025-05-01', 'to_date' => '2025-05-31', 'period' => 'daily',
            'status' => 'production', 'view' => 'partywise', 'party' => '0', 'parts' => 1,
        ]))->assertOk();
        $this->assertSame(201, $rendered['printPart']['total']);
        $whtNext = $rendered['printPart']['next'];
        $pdf = $this->get($whtNext)->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame('Final Buyer', $rendered['results']->sole()->buyer_name);
        $this->assertSame(402.0, (float) $rendered['totals']['total_wht']);
        $this->assertNull($rendered['printPart']['next']);

        $other = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $this->actingAs($other, 'web');
        $this->get($legacy)->assertForbidden();
        $this->get($fresh)->assertForbidden();
        $this->actingAs($actor, 'web');
        $this->travel(31)->minutes();
        $this->get($legacy)->assertForbidden();
        $this->get($fresh)->assertForbidden();
        fwrite(STDERR, __METHOD__ . " assertions completed" . PHP_EOL);
    }
}
