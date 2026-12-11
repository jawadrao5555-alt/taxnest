<?php

namespace Tests\Feature\LiveOps;

use App\Models\AdminUser;
use App\Services\Reporting\DiagnosticSourceEvidence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class LiveOpsProductDiagnosticsTest extends LiveOpsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00', 'Asia/Karachi'));
        Schema::table('companies', function (Blueprint $table) {
            $table->string('erps_vertical')->nullable();
            $table->string('pos_type')->nullable();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
        });
        Schema::table('pos_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id')->nullable();
        });
    }

    public function test_scope_is_resolved_from_company_and_foreign_branch_is_rejected_before_reading(): void
    {
        $company = $this->makeCompany('Synthetic PRA');
        $other = $this->makeCompany('Foreign PRA');
        $branch = $this->branch($company, 'Main Branch');
        $otherBranch = $this->branch($other, 'Foreign Branch');

        $visible = DB::table('pos_transactions')->insertGetId([
            'company_id' => $company, 'branch_id' => $branch, 'created_at' => '2026-12-04 08:00:00',
        ]);
        $hidden = DB::table('pos_transactions')->insertGetId([
            'company_id' => $other, 'branch_id' => $otherBranch, 'created_at' => '2026-12-04 09:00:00',
        ]);
        DB::table('pra_logs')->insert([
            ['company_id' => $company, 'transaction_id' => $visible, 'created_at' => '2026-12-04 08:02:00'],
            ['company_id' => $company, 'transaction_id' => $hidden, 'created_at' => '2026-12-04 09:02:00'],
            ['company_id' => $other, 'transaction_id' => $visible, 'created_at' => '2026-12-04 09:03:00'],
        ]);

        $this->actingAsAdmin()->get('/admin/live-ops?search=Synthetic&product=pos')
            ->assertSee(route('saas.admin.live-ops.product-company', ['id' => $company, 'product' => 'pos']))
            ->assertSee(route('saas.admin.live-ops.company', $company));
        $response = $this->get($this->path($company, 'pos', ['branch_id' => $branch]))
            ->assertOk()->assertSee('Main Branch')->assertDontSee('Foreign Branch');
        $this->assertSame(1, $response->viewData('report')['measurements'][1]['count']);
        $this->assertSame('2026-12-04 08:02:00', $response->viewData('report')['measurements'][1]['latest_evidence']);

        $this->getJson($this->path($company, 'pos', ['branch_id' => $otherBranch]))
            ->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->getJson($this->path($company, 'di'))->assertNotFound();
        $this->getJson($this->path($company, 'pos', ['date_from' => '2026-11-25']))->assertUnprocessable();

        $staff = AdminUser::first();
        $staff->forceFill(['role' => 'support'])->save();
        $this->actingAs($staff, 'admin')->get($this->path($company, 'pos'))->assertForbidden();
    }

    public function test_retail_fbr_di_and_healthcare_use_only_the_selected_branch_and_erp_vertical(): void
    {
        $this->createSources();
        foreach ([
            ['fbrpos', null, 'fbr_pos_transactions', 'fbr_pos_logs', 'transaction_id', 'FBR POS fiscal attempts'],
            ['di', null, 'invoices', 'fbr_logs', 'invoice_id', 'Digital invoicing fiscal attempts'],
            ['erps', 'health', 'health_bills', 'health_fbr_submissions', 'health_bill_id', 'Healthcare federal submissions'],
        ] as [$product, $vertical, $parents, $logs, $foreign, $label]) {
            $company = $this->makeCompany('Synthetic '.$product, ['product_type' => $product, 'erps_vertical' => $vertical]);
            $branch = $this->branch($company, 'Selected site');
            $sibling = $this->branch($company, 'Sibling site');
            foreach ([$branch, $sibling] as $i => $site) {
                $parent = DB::table($parents)->insertGetId([
                    'company_id' => $company, 'branch_id' => $site, 'created_at' => '2026-12-04 08:00:00',
                ]);
                $log = [$foreign => $parent, 'created_at' => '2026-12-04 0'.($i + 8).':00:00'];
                if ($product !== 'di') {
                    $log['company_id'] = $company;
                }
                DB::table($logs)->insert($log);
            }

            $response = $this->actingAsAdmin()->get($this->path($company, $product, ['branch_id' => $branch]))
                ->assertOk()->assertSee($label);
            $measurements = collect($response->viewData('report')['measurements'])->keyBy('label');
            $this->assertSame(1, $measurements[$label]['count']);
            $this->assertSame('2026-12-04 08:00:00', $measurements[$label]['latest_evidence']);
        }

        $schoolErp = $this->makeCompany('School ERP', ['product_type' => 'erps', 'erps_vertical' => 'school']);
        $this->get($this->path($schoolErp, 'erps', ['vertical' => 'school']))
            ->assertOk()->assertSee('Platform audit records')->assertSee('Not applicable')->assertDontSee('Healthcare federal submissions');
        $this->getJson($this->path($schoolErp, 'erps', ['vertical' => 'health']))->assertNotFound();
        $unknown = $this->makeCompany('Unregistered ERP', ['product_type' => 'erps', 'erps_vertical' => 'future']);
        $this->get($this->path($unknown, 'erps'))
            ->assertOk()->assertSee('Module-specific diagnostics are unavailable')->assertDontSee('Healthcare federal submissions');
    }

    public function test_counter_filter_is_tenant_scoped_and_shows_signal_printer_and_last_attempt_without_action(): void
    {
        $company = $this->makeCompany('Counter scope');
        $other = $this->makeCompany('Other counter scope');
        $counter = \App\Models\PosAgentDevice::create([
            'company_id' => $company,
            'device_uid' => 'counter-a',
            'name' => 'Front counter',
            'agent_version' => '2.4.1',
            'last_seen_at' => now()->subMinute(),
            'printers' => [['name' => 'Receipt 80']],
            'printers_reported_at' => now()->subMinute(),
            'receipt_printer' => 'Receipt 80',
        ]);
        $foreign = \App\Models\PosAgentDevice::create([
            'company_id' => $other,
            'device_uid' => 'counter-b',
            'name' => 'Foreign counter',
        ]);
        DB::table('pos_print_jobs')->insert([
            'company_id' => $company,
            'device_uid' => 'counter-a',
            'status' => 'printed',
            'attempts' => 1,
            'target_printer' => 'Receipt 80',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);
        $before = DB::table('pos_print_jobs')->get()->toArray();

        $response = $this->actingAsAdmin()->get($this->path($company, 'pos', ['counter_id' => $counter->id]))
            ->assertOk()->assertSee('Selected counter')->assertSee('Front counter')
            ->assertSee('Healthy')->assertSee('Receipt 80')->assertSee('printed');
        $this->assertSame('Healthy', $response->viewData('report')['counter']['state']);
        $this->assertEquals($before, DB::table('pos_print_jobs')->get()->toArray());
        $this->getJson($this->path($company, 'pos', ['counter_id' => $foreign->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('counter_id');
    }

    public function test_school_and_hospital_receipt_and_fiscal_state_are_branch_scoped_and_read_only(): void
    {
        Http::fake();
        Queue::fake();
        foreach ([
            ['education', 'school', 'school_fee_accounts', 'school_fee_receipts', 'school_fee_day_closes'],
            ['clinic', 'hospital', 'hospital_invoices', 'hospital_payments', 'hospital_day_closes'],
        ] as [$type, $category, $principal, $receipts, $closings]) {
            $this->createLocalLedger($principal, $receipts, $closings, $category);
            $company = $this->makeCompany('Synthetic '.$category, ['product_type' => 'fbrpos', 'pos_type' => $type]);
            $campus = $this->branch($company, 'Selected '.$category.' campus');
            $sibling = $this->branch($company, 'Sibling '.$category.' campus');
            $other = $this->makeCompany('Other '.$category, ['product_type' => 'fbrpos', 'pos_type' => $type]);
            $foreign = $this->branch($other, 'Other '.$category.' campus');
            $stamp = '2026-12-04 08:00:00';
            foreach ([[$company, $campus], [$company, $sibling], [$other, $foreign]] as $i => [$tenant, $site]) {
                $account = DB::table($principal)->insertGetId([
                    'company_id' => $tenant, 'branch_id' => $site,
                    $category === 'school' ? 'payable_paisa' : 'total_paisa' => 30000, 'created_at' => $stamp,
                ]);
                DB::table($receipts)->insert([
                    'id' => $i === 0 ? 100 : 900 + $i, 'company_id' => $tenant, 'branch_id' => $site,
                    $category === 'school' ? 'account_id' : 'invoice_id' => $account,
                    'amount_paisa' => 10000 + $i, 'payment_method' => 'cash', 'collected_at' => $stamp,
                    'fiscal_route_snapshot' => json_encode([
                        'company_id' => $tenant, 'category' => $category,
                        'route' => $category === 'school' ? 'off' : 'ims', 'eligible' => $category !== 'school',
                    ]),
                    'fbr_status' => $category === 'school' ? null : 'submitted',
                ]);
            }
            $receiptSnapshot = DB::table($receipts)->orderBy('id')->get()->toArray();

            $response = $this->actingAsAdmin()->get($this->path($company, 'fbrpos', ['branch_id' => $campus]))
                ->assertOk()->assertSee('Local collections')->assertSee('Receipt #100')
                ->assertSee($category === 'school' ? 'Not applicable · local-only receipt' : 'Stored submission')
                ->assertDontSee('Receipt #901')->assertDontSee('Receipt #902')->assertDontSee('FBR POS sales records');
            $report = $response->viewData('report');
            $this->assertSame(10000, $report['local']['payments']['collected_paisa']);
            $this->assertSame(20000, $report['local']['balances']['outstanding_paisa']);
            $this->assertSame(1, $report['fiscal']['total']);
            $this->assertEquals($receiptSnapshot, DB::table($receipts)->orderBy('id')->get()->toArray());
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_measured_zero_missing_and_stale_are_distinct(): void
    {
        Schema::create('diagnostic_source_observations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('source');
            $table->date('business_date');
            $table->unsignedInteger('registry_version');
            $table->timestamp('collected_at');
            $table->string('status');
            $table->unsignedInteger('retained_rows')->nullable();
            $table->timestamp('first_source_at')->nullable();
            $table->timestamp('last_source_at')->nullable();
        });
        $company = $this->makeCompany('Freshness fixture');
        DB::table('diagnostic_source_observations')->insert([
            'company_id' => $company, 'source' => 'pos.sales', 'business_date' => '2026-12-01',
            'registry_version' => DiagnosticSourceEvidence::REGISTRY_VERSION,
            'status' => 'NO_RETAINED_EVENTS', 'retained_rows' => 0, 'collected_at' => '2026-12-01 03:15:00',
        ]);
        $this->actingAsAdmin()->get($this->path($company, 'pos'))
            ->assertOk()
            ->assertSee('Measured zero')
            ->assertSee('Collection observation Stale')
            ->assertSee('Collection observation Missing');
        $branch = $this->branch($company, 'Fixture campus');
        $this->get($this->path($company, 'pos', ['branch_id' => $branch]))
            ->assertOk()->assertSee('Unsupported at branch scope');
    }

    private function path(int $company, string $product, array $filters = []): string
    {
        return route('saas.admin.live-ops.product-company', ['id' => $company, 'product' => $product] + $filters);
    }

    private function branch(int $company, string $name): int
    {
        return DB::table('branches')->insertGetId(['company_id' => $company, 'name' => $name]);
    }

    private function createSources(): void
    {
        foreach (['fbr_pos_transactions', 'invoices', 'health_bills'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->timestamps();
            });
        }
        foreach (['fbr_pos_logs' => 'transaction_id', 'fbr_logs' => 'invoice_id', 'health_fbr_submissions' => 'health_bill_id'] as $name => $foreign) {
            Schema::create($name, function (Blueprint $table) use ($name, $foreign) {
                $table->id();
                if ($name !== 'fbr_logs') {
                    $table->unsignedBigInteger('company_id');
                }
                $table->unsignedBigInteger($foreign);
                $table->timestamps();
            });
        }
    }

    private function createLocalLedger(string $principal, string $receipts, string $closings, string $category): void
    {
        Schema::create($principal, function (Blueprint $table) use ($category) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger($category === 'school' ? 'payable_paisa' : 'total_paisa');
            $table->timestamps();
        });
        Schema::create($receipts, function (Blueprint $table) use ($category) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger($category === 'school' ? 'account_id' : 'invoice_id');
            $table->unsignedBigInteger('amount_paisa');
            $table->string('payment_method');
            $table->timestamp('collected_at');
            $table->text('fiscal_route_snapshot')->nullable();
            $table->string('fbr_status')->nullable();
            $table->unsignedBigInteger('fbr_pos_transaction_id')->nullable();
        });
        Schema::create($closings, function (Blueprint $table) use ($category) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_key');
            $table->date('report_date');
            $table->integer('receipt_count');
            $table->unsignedBigInteger($category === 'school' ? 'cash_amount_paisa' : 'cash_paisa');
            $table->unsignedBigInteger('counted_cash_paisa')->nullable();
            $table->bigInteger('variance_paisa')->nullable();
            $table->timestamp('closed_at');
        });
    }
}
