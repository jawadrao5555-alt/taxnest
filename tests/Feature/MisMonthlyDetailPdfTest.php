<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MisMonthlyDetailPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_monthly_detail_keeps_signed_totals_and_scope_across_bounded_parts(): void
    {
        $company = Company::create([
            'name' => 'MIS Report Fixture', 'ntn' => '2500123', 'email' => 'mis-fixture@example.test',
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

        $row = ['company_id' => $company->id, 'status' => 'locked', 'buyer_name' => " =Buyer(\"x\")",
            'buyer_ntn' => '0012345', 'invoice_date' => '2024-01-01', 'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00', 'total_value_excluding_st' => 100, 'total_sales_tax' => 17,
            'wht_amount' => 2, 'total_amount' => 117];
        foreach (array_chunk(range(1, 101), 25) as $batch) {
            DB::table('invoices')->insert(array_map(fn ($n) => $row + ['invoice_number' => 'ROW-'.$n], $batch));
        }
        DB::table('invoices')->insert([
            array_replace($row, ['invoice_number' => 'CREDIT', 'created_at' => '2024-01-31 23:59:59',
                'total_value_excluding_st' => -10, 'total_sales_tax' => -1.7, 'wht_amount' => -0.2, 'total_amount' => -11.7]),
            array_replace($row, ['invoice_number' => 'NEXT', 'created_at' => '2024-02-01 00:00:00']),
            array_replace($row, ['invoice_number' => 'DRAFT', 'status' => 'draft']),
            array_replace($row, ['invoice_number' => 'OTHER', 'company_id' => $other->id]),
        ]);
        $this->travelTo(now()->setDate(2024, 1, 31)->setTime(23, 55));
        $this->withoutVite();
        $data = null;
        view()->composer('reports.mis-pdf', function ($view) use (&$data) {
            $data = $view->getData();
        });
        foreach (['whole', 'partywise'] as $view) {
            $url = route('mis.pdf', ['type' => 'monthly', 'view' => $view, 'status' => 'production']);
            $this->get(route('mis.index'))->assertOk()->assertSee($url);
            $first = $this->get($url)->assertOk()->assertDownload("MIS_Monthly_production_2024-01_{$view}_part_1.pdf");
            $this->assertStringStartsWith('%PDF-', $first->getContent());
            $this->assertSame(array_map(fn ($n) => 'ROW-'.$n, range(1, 100)), $data['invoices']->pluck('invoice_number')->all());
            $next = $data['printPart']['next'];
            $this->assertNotEmpty($next);
            $this->assertStringContainsString('Open next PDF part', view('reports.mis-pdf', $data)->render());
            $this->get(str_replace('part=2', 'part=3', $next))->assertForbidden();
            $this->get($next)->assertOk()->assertDownload("MIS_Monthly_production_2024-01_{$view}_part_2.pdf");
            $this->assertSame(['ROW-101', 'CREDIT'], $data['invoices']->pluck('invoice_number')->all());
            $this->assertNull($data['printPart']['next']);
            $this->assertSame(102, (int) $data['totals']->invoices);
            $this->assertEqualsWithDelta(11805.3, $data['totals']->billed, 0.001);
            $this->assertEqualsWithDelta(1715.3, $data['totals']->sales_tax, 0.001);
            $this->assertEqualsWithDelta(201.8, $data['totals']->wht, 0.001);
        }
        $this->get(route('mis.pdf', ['type' => 'monthly', 'status' => 'draft']))
            ->assertDownload('MIS_Monthly_draft_2024-01_whole.pdf');
        $this->assertNull($data['printPart']);
        $this->assertSame(['DRAFT'], $data['invoices']->pluck('invoice_number')->all());

        $this->actingAs(User::factory()->create(['company_id' => $other->id, 'role' => 'company_admin', 'is_active' => true]), 'web');
        $this->get($next)->assertForbidden();
        $this->actingAs($actor, 'web');
        $this->travel(10)->minutes();
        DB::table('invoices')->insert($row + ['invoice_number' => 'NEW']);
        $this->get($next)->assertOk();
        $this->assertSame(['ROW-101', 'CREDIT'], $data['invoices']->pluck('invoice_number')->all());
        DB::table('invoices')->where('invoice_number', 'ROW-1')->update(['status' => 'draft']);
        $this->get($next)->assertStatus(409);
        $this->travel(31)->minutes();
        $this->get($next)->assertForbidden();
    }
}
