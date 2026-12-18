<?php

namespace Tests\Feature;

use App\Http\Controllers\PosController;
use App\Models\PosTransaction;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Reconciled sales survive deletion policy without retaining recoverable bill details. */
class PosFinancialHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        User::flushScopeColumnCache();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->nullable();
            $table->string('status')->nullable();
            $table->string('pos_dayclose_provisional_action')->nullable();
            $table->string('pos_dayclose_final_local_action')->nullable();
            $table->boolean('pos_customer_spend_persist')->default(true);
            $table->string('pos_business_day_cutoff')->nullable();
            $table->boolean('is_internal_account')->default(false);
            $table->integer('invoice_limit_override')->nullable();
            $table->boolean('pra_reporting_enabled')->default(false);
            $table->string('pra_connection_mode')->nullable();
            $table->boolean('pos_setup_completed')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable()->unique();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('role')->nullable();
            $table->string('pos_role')->nullable();
            $table->string('pos_billing_scope')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('pos_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('invoice_number');
            $table->string('transaction_type')->nullable()->default('sale');
            $table->unsignedBigInteger('parent_transaction_id')->nullable();
            $table->string('business_date')->nullable();
            $table->string('status');
            $table->string('invoice_mode')->nullable();
            $table->string('pra_status')->nullable();
            $table->string('pra_invoice_number')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('archived_by_report_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('exempt_amount', 12, 2)->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('payment_method')->nullable();
            $table->boolean('tax_inclusive')->default(false);
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->string('delivery_status')->nullable();
            $table->unsignedBigInteger('rider_settlement_id')->nullable();
            $table->timestamp('rider_settled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id');
            $table->string('item_type')->nullable();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->string('item_name');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->boolean('is_tax_exempt')->default(false);
            $table->decimal('tax_rate', 8, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->nullable();
            $table->decimal('item_discount_amount', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('pos_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id');
            $table->string('payment_method')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('pos_day_close_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->date('report_date');
            $table->string('report_number')->nullable();
            $table->integer('deleted_final_count')->default(0);
            $table->integer('deleted_provisional_count')->default(0);
            $table->text('local_summary')->nullable();
            $table->text('rider_summary')->nullable();
            $table->text('stream_summary')->nullable();
            $table->text('returns_detail')->nullable();
            $table->integer('total_invoices')->default(0);
            $table->integer('pra_invoices')->default(0);
            $table->integer('local_invoices')->default(0);
            $table->integer('offline_invoices')->default(0);
            $table->decimal('gross_sales', 14, 2)->default(0);
            $table->decimal('total_discount', 14, 2)->default(0);
            $table->decimal('net_sales', 14, 2)->default(0);
            $table->decimal('total_tax', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('cash_amount', 14, 2)->default(0);
            $table->decimal('card_amount', 14, 2)->default(0);
            $table->decimal('other_amount', 14, 2)->default(0);
            $table->integer('returns_count')->default(0);
            $table->decimal('returns_amount', 14, 2)->default(0);
            $table->string('first_invoice_number')->nullable();
            $table->string('last_invoice_number')->nullable();
            $table->timestamp('first_invoice_time')->nullable();
            $table->timestamp('last_invoice_time')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->text('notes')->nullable();
            $table->string('hash')->nullable();
            $table->decimal('opening_float', 14, 2)->nullable();
            $table->decimal('counted_cash', 14, 2)->nullable();
            $table->decimal('expected_cash', 14, 2)->nullable();
            $table->decimal('cash_variance', 14, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('pos_riders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('restaurant_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('status')->nullable();
            $table->unsignedBigInteger('table_id')->nullable();
            $table->string('source')->nullable();
            $table->unsignedBigInteger('pos_transaction_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('category')->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('cost_price', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('pricing_plan_id')->nullable();
            $table->boolean('active')->default(false);
            $table->timestamps();
        });

        Schema::create('pricing_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('restaurant_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('pos_day_openings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->date('business_date');
            $table->decimal('opening_cash', 14, 2)->default(0);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Auth::guard('pos')->logout();
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────────

    private function makeCompany(array $attrs = []): int
    {
        return (int) DB::table('companies')->insertGetId(array_merge([
            'name' => 'Historical Archived Co',
            'product_type' => 'pos',
            'status' => 'active',
            'pos_dayclose_provisional_action' => 'save',
            'pos_dayclose_final_local_action' => 'save',
            'pos_setup_completed' => true,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    private function makePosUser(int $companyId): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'POS Admin',
            'email' => 'admin' . $companyId . '@taxnest.test',
            'company_id' => $companyId,
            'role' => 'user',
            'pos_role' => 'pos_admin',
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::find($id);
    }

    private function makeTxn(int $companyId, string $number, array $attrs = []): int
    {
        return (int) DB::table('pos_transactions')->insertGetId(array_merge([
            'company_id' => $companyId,
            'invoice_number' => $number,
            'transaction_type' => 'sale',
            'business_date' => now()->toDateString(),
            'status' => 'completed',
            'invoice_mode' => 'pra',
            'pra_status' => 'submitted',
            'pra_invoice_number' => 'PRA-' . $number,
            'subtotal' => 0, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0,
            'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }


    private function history(int $companyId, string $from, string $to, string $tab = 'local', mixed $cashier = 'all', ?User $user = null): array
    {
        return \App\Services\PosFinancialHistory::report($companyId, $from, $to, $tab, $cashier, $user,
            function ($q) use ($tab, $cashier) {
                if ($tab !== 'combined') PosTransaction::applyStreamTab($q, $tab);
                if ($cashier !== 'all') $q->where('created_by', $cashier);
            });
    }

    private function migrateHistory(): void
    {
        (require database_path('migrations/2026_12_21_000004_add_pos_history_aggregates.php'))->up();
        (require database_path('migrations/2026_12_21_000003_add_pos_deal_allocated_bases.php'))->up();
    }

    public function test_actual_day_close_preserves_accounting_once_without_customer_or_invoice_copy(): void
    {
        $this->migrateHistory();
        $company = $this->makeCompany(['pos_dayclose_final_local_action'=>'delete', 'pos_customer_spend_persist'=>false]);
        $owner = $this->makePosUser($company); Auth::guard('pos')->setUser($owner); app()->instance('currentCompanyId', $company);
        $date = now()->toDateString();
        $bill = $this->makeTxn($company, 'PRIVATE-BILL-REF', ['pra_status'=>null,'pra_invoice_number'=>null,
            'subtotal'=>500,'tax_amount'=>80,'total_amount'=>580,'created_by'=>$owner->id,'customer_name'=>'PRIVATE CUSTOMER', 'customer_phone'=>'PRIVATE PHONE']);
        DB::table('pos_transaction_items')->insert(['transaction_id'=>$bill,'item_type'=>'product','item_id'=>44,'item_name'=>'Tea',
            'quantity'=>2,'unit_price'=>250,'subtotal'=>500,'tax_amount'=>80,
            'reporting_snapshot'=>json_encode(['category'=>'Drinks','size'=>'Large'])]);
        $before = $this->history($company,$date,$date);
        $this->assertEquals(580,$before['summary']['net']);
        $close = (new PosController())->performDayClose($company,$date,$owner->id);
        $this->assertSame('created',$close['status']);
        $this->assertSame(0,PosTransaction::withoutGlobalScope('hide_archived')->count());
        $after = $this->history($company,$date,$date);
        $this->assertSame($before['summary'],$after['summary']);
        $this->assertSame($before['products'],$after['products']);
        $this->assertSame(1,$after['retained_count']); $this->assertTrue($after['complete']);
        $this->assertEquals(580,array_sum(array_column($after['products'],'net')));
        $raw=json_encode(DB::table('pos_deleted_history_totals')->get());
        foreach(['PRIVATE-BILL-REF','PRIVATE CUSTOMER','PRIVATE PHONE','invoice_number','customer_phone'] as $private) $this->assertStringNotContainsString($private,$raw);
        $again=(new PosController())->performDayClose($company,$date,$owner->id);
        $this->assertSame('exists',$again['status']);
        $this->assertSame(1,DB::table('pos_deleted_history_totals')->count());
        $this->assertSame($after['summary'],$this->history($company,$date,$date)['summary']);
    }

    public function test_deleted_backlog_uses_original_business_date_and_cashier_with_tenant_isolation(): void
    {
        $this->migrateHistory(); $company=$this->makeCompany(); $other=$this->makeCompany(); $date='2026-10-28';
        $one=$this->makeTxn($company,'QA-ONE',['business_date'=>$date,'created_at'=>'2026-10-29 00:01:00','pra_status'=>null,'pra_invoice_number'=>null,'total_amount'=>300,'created_by'=>7]);
        $two=$this->makeTxn($company,'QA-TWO',['business_date'=>$date,'pra_status'=>null,'pra_invoice_number'=>null,'total_amount'=>90,'created_by'=>8,'payment_method'=>'card']);
        $foreign=$this->makeTxn($other,'QA-FOREIGN',['business_date'=>$date,'pra_status'=>null,'pra_invoice_number'=>null,'total_amount'=>9999,'created_by'=>7]);
        DB::transaction(function() use($one,$two,$foreign) {
            $rows=PosTransaction::whereIn('id',[$one,$two,$foreign])->get();
            \App\Services\PosFinancialHistory::captureDeleted($rows,null,'archive-clear');
            PosTransaction::whereIn('id',[$one,$two,$foreign])->delete();
        });
        $this->assertEquals(390,$this->history($company,$date,$date)['summary']['net']);
        $own=$this->history($company,$date,$date,'local',7);
        $this->assertEquals(300,$own['summary']['net']);
        $this->assertArrayHasKey($date,$own['daily']);
        $this->assertEquals(0,$this->history($company,'2026-10-29','2026-10-29')['summary']['net']);
        $this->assertEquals(0,$this->history($company,$date,$date,'pra')['summary']['net']);
        $this->assertEquals(9999,$this->history($other,$date,$date)['summary']['net']);
    }

    public function test_gross_returns_net_provisional_and_legacy_missing_evidence_are_distinct(): void
    {
        $this->migrateHistory(); $company=$this->makeCompany();$date=now()->toDateString();
        foreach([['sale',500,'pra',null],['return',120,'pra',null],['sale',800,'local','local']] as [$type,$amount,$mode,$status])
            $this->makeTxn($company,'QA-'.$amount,['transaction_type'=>$type,'total_amount'=>$amount,'invoice_mode'=>$mode,'pra_status'=>$status,'pra_invoice_number'=>null]);
        $report=$this->history($company,$date,$date);
        $this->assertEquals(500,$report['summary']['gross']);$this->assertEquals(120,$report['summary']['returned']);$this->assertEquals(380,$report['summary']['net']);
        $this->assertEquals(800,$report['provisional']['net']);
        DB::table('pos_day_close_reports')->insert(['company_id'=>$company,'report_date'=>$date,'report_number'=>'ZRPT-OLD','deleted_final_count'=>3,'total_amount'=>1600]);
        $report=$this->history($company,$date,$date);
        $this->assertFalse($report['complete']);$this->assertCount(1,$report['gaps']);
        $this->assertEquals(380,$report['summary']['net'],'Missing totals must not be invented from an unrelated Z scope.');
    }

    public function test_mixed_deal_and_size_groups_net_returns_without_parent_double_count(): void
    {
        $this->migrateHistory();Schema::table('pos_transaction_items',fn(Blueprint $t)=>$t->json('deal_snapshot')->nullable());
        $company=$this->makeCompany();$date=now()->toDateString();
        $snapshot=\App\Services\PosDealAllocation::capture([
            ['allocation_version'=>1,'allocation_weight'=>800,'product_id'=>1,'name'=>'Meal','qty'=>1,'category'=>'Food','size'=>'Regular','tax_facts'=>['is_tax_exempt'=>false]],
            ['allocation_version'=>1,'allocation_weight'=>200,'product_id'=>2,'name'=>'Drink','qty'=>1,'category'=>'Drinks','size'=>'Large','tax_facts'=>['is_tax_exempt'=>true]],
        ],1600,160,16,false);
        $bill=$this->makeTxn($company,'QA-DEAL',['pra_status'=>null,'pra_invoice_number'=>null,'total_amount'=>1624,'subtotal'=>1600,'discount_amount'=>160,'tax_amount'=>184]);
        DB::table('pos_transaction_items')->insert(['transaction_id'=>$bill,'item_type'=>'deal','item_id'=>5,'item_name'=>'Bundle','quantity'=>2,'subtotal'=>1600,'deal_snapshot'=>json_encode($snapshot)]);
        $return=$this->makeTxn($company,'QA-RETURN',['transaction_type'=>'return','parent_transaction_id'=>$bill,'pra_status'=>null,'pra_invoice_number'=>null,'total_amount'=>812,'subtotal'=>800,'discount_amount'=>80,'tax_amount'=>92]);
        DB::table('pos_transaction_items')->insert(['transaction_id'=>$return,'item_type'=>'deal','item_id'=>5,'item_name'=>'Bundle','quantity'=>1,'subtotal'=>800,'deal_snapshot'=>json_encode(\App\Services\PosDealAllocation::returnSlice($snapshot,2,0,1))]);
        $small=$this->makeTxn($company,'QA-SMALL',['pra_status'=>null,'pra_invoice_number'=>null,'total_amount'=>30,'subtotal'=>30]);
        DB::table('pos_transaction_items')->insert(['transaction_id'=>$small,'item_type'=>'product','item_id'=>3,'item_name'=>'Drink','quantity'=>1,'subtotal'=>30,'reporting_snapshot'=>json_encode(['category'=>'Drinks','size'=>'Small'])]);
        $report=$this->history($company,$date,$date);
        $this->assertEquals(842,$report['summary']['net']);
        $this->assertEquals(842,array_sum(array_column($report['products'],'net')));
        $drinks=collect($report['products'])->where('category','Drinks');$this->assertCount(2,$drinks);
        $this->assertEquals(1,$drinks->where('size','Large')->first()['qty']);
        $this->assertSame('deal component',$drinks->where('size','Large')->first()['channel']);
        $this->assertSame('standalone',$drinks->where('size','Small')->first()['channel']);
        $this->assertFalse(collect($report['products'])->contains('name','Bundle'));
    }

    public function test_reconciliation_csv_covers_old_archives_and_retained_rows_without_inventing_missing_details(): void
    {
        $this->migrateHistory();
        $company = $this->makeCompany(['is_internal_account' => true]);
        $foreign = $this->makeCompany();
        $owner = $this->makePosUser($company);
        $owner->pos_billing_scope = 'both';
        $owner->save();
        Auth::guard('pos')->setUser($owner);
        app()->instance('currentCompanyId', $company);
        $old = now()->subDays(550)->toDateString();
        $base = ['business_date' => $old, 'created_by' => $owner->id, 'total_amount' => 10.25, 'is_archived' => true];
        for ($i = 1; $i <= 251; $i++) {
            $this->makeTxn($company, 'ARCHIVE-'.$i, $base);
        }
        $this->makeTxn($company, 'CREDIT', $base + ['transaction_type' => 'return']);
        $this->makeTxn($company, 'PROVISIONAL', array_replace($base, ['invoice_mode' => 'local', 'pra_status' => 'local', 'pra_invoice_number' => null, 'total_amount' => 80]));
        $deleted = $this->makeTxn($company, 'CONFIDENTIAL-DELETED', array_replace($base, ['total_amount' => 39.50, 'pra_status' => null, 'pra_invoice_number' => null]));
        DB::transaction(function () use ($deleted) {
            $rows = PosTransaction::withoutGlobalScope('hide_archived')->whereKey($deleted)->get();
            \App\Services\PosFinancialHistory::captureDeleted($rows, null, 'test');
            DB::table('pos_transactions')->where('id', $deleted)->delete();
        });
        $this->makeTxn($foreign, 'OTHER-COMPANY', array_replace($base, ['total_amount' => 99999]));
        $this->makeTxn($company, 'OTHER-CASHIER', array_replace($base, ['created_by' => 999, 'total_amount' => 99999]));
        DB::table('pos_day_close_reports')->insert([
            'company_id' => $company, 'report_date' => $old, 'report_number' => 'LEGACY-PARTIAL',
            'deleted_final_count' => 1, 'total_amount' => 99999,
        ]);

        $response = (new PosController())->exportReportCsv(Request::create('/pos/reports/csv', 'GET', [
            'tab' => 'combined', 'cashier' => (string) $owner->id,
            'from' => $old, 'to' => now()->toDateString(), 'reconciliation' => '1',
        ]));
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
        ob_start();
        try {
            $response->sendContent();
            $csv = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertStringContainsString($old.',', $csv);
        $this->assertStringContainsString('net,2602', $csv);
        $this->assertStringContainsString('sales,252', $csv);
        $this->assertStringContainsString('returns,1', $csv);
        $this->assertStringContainsString('"Provisional amount (excluded from final net)",80', $csv);
        $this->assertStringContainsString('PARTIAL: older deleted breakdown unavailable', $csv);
        $this->assertStringContainsString('LEGACY-PARTIAL', $csv);
        $this->assertStringNotContainsString('99999', $csv);
        $this->assertStringNotContainsString('CONFIDENTIAL-DELETED', $csv);
    }

    public function test_reconciliation_archive_resumes_record_parts_and_preserves_exact_csv_bytes(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        $company = $this->makeCompany(['is_internal_account' => true]);
        $owner = $this->makePosUser($company);
        $service = \App\Services\PosReconciliationArchive::class;
        $rows = function () {
            yield ['Synthetic header', 'Value'];
            for ($i = 1; $i <= 1003; $i++) yield ["Data {$i},\nsecond line", $i];
        };
        $id = $service::capture([
            'company_id' => $company, 'actor_id' => $owner->id, 'scope_key' => $service::scopeKey(\App\Models\Company::findOrFail($company), $owner, null),
            'branch_id' => null, 'cashier_scope' => 'all', 'date_from' => '2024-01-01', 'date_to' => '2026-07-01',
            'tab' => 'combined', 'source_complete' => false, 'gap_count' => 2,
        ], $rows());
        $this->assertTrue($service::advance($id));
        $first = DB::table($service::TABLE)->where('id', $id)->first();
        $this->assertSame('building', $first->status);
        $this->assertSame(1000, (int) $first->completed_rows);
        $this->assertSame(1004, (int) $first->expected_rows);
        file_put_contents($service::file($id, 2).'.tmp', 'interrupted');
        $this->assertFalse($service::advance($id));
        $ready = DB::table($service::TABLE)->where('id', $id)->first();
        $this->assertSame('ready', $ready->status);
        $this->assertFalse((bool) $ready->source_complete, 'Artifact readiness cannot upgrade old fiscal evidence.');
        $manifest = json_decode($ready->parts, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([1000, 4], array_column($manifest, 'records'));
        foreach ($manifest as $part) {
            $this->assertSame($part['sha256'], hash_file('sha256', $service::file($id, $part['part'])));
        }
        $this->assertSame(file_get_contents($service::file($id)), file_get_contents($service::file($id, 1)).file_get_contents($service::file($id, 2)));
        $this->assertFalse($service::advance($id), 'Ready archives cannot be processed again.');

        DB::table($service::TABLE)->where('id', $id)->update(['expires_at' => now()->subMinute()]);
        $service::prune();
        $this->assertDatabaseMissing($service::TABLE, ['id' => $id]);
        $this->assertFileDoesNotExist($service::file($id));
    }

    public function test_abandoned_initial_archive_restarts_fresh_and_late_writer_cannot_seal(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        $company = $this->makeCompany(['is_internal_account' => true]);
        $owner = $this->makePosUser($company);
        $service = \App\Services\PosReconciliationArchive::class;
        $scope = [
            'company_id' => $company, 'actor_id' => $owner->id,
            'scope_key' => $service::scopeKey(\App\Models\Company::findOrFail($company), $owner, null),
            'branch_id' => null, 'cashier_scope' => 'all', 'date_from' => '2024-01-01', 'date_to' => '2026-07-01',
            'tab' => 'combined', 'source_complete' => true, 'gap_count' => 0,
        ];
        $old = $new = null;
        try {
            $service::capture($scope, function ($emit) use ($service, $scope, &$old, &$new) {
                $emit(['Partial old inputs']);
                $old = DB::table($service::TABLE)->where('status', 'capturing')->value('id');
                $stale = now()->subMinutes(16);
                DB::table($service::TABLE)->where('id', $old)->update(['updated_at' => $stale]);
                // A long capture with recent spool activity still owns admission.
                try {
                    $service::capture($scope, [['must not be written']]);
                    $this->fail('An active spool must not be displaced.');
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $blocked) {
                    $this->assertSame(409, $blocked->getStatusCode());
                }
                $this->assertDatabaseCount($service::TABLE, 1);
                $this->assertTrue(touch($service::file($old).'.tmp', $stale->getTimestamp()));
                $this->assertTrue(touch($service::typedFile($old).'.tmp', $stale->getTimestamp()));
                $new = $service::capture($scope, [['Fresh snapshot']]);
                $emit(['Late write from abandoned request']);
            });
            $this->fail('A fenced writer must not publish its unfinished snapshot.');
        } catch (\RuntimeException $fenced) {
            $this->assertSame('Reconciliation archive capture expired.', $fenced->getMessage());
        }
        $this->assertNotSame($old, $new);
        $this->assertDatabaseHas($service::TABLE, ['id' => $old, 'status' => 'failed']);
        $this->assertFileDoesNotExist($service::file($old));
        $this->assertFalse($service::advance($old));
        $this->assertFalse($service::advance($new));
        $this->assertDatabaseHas($service::TABLE, ['id' => $new, 'status' => 'ready', 'expected_rows' => 1]);
        $this->assertSame("\"Fresh snapshot\"\n", file_get_contents($service::file($new)));
    }

    public function test_archive_worker_rechecks_branch_and_actor_before_more_private_parts(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->boolean('is_head_office')->default(false);
            $table->boolean('is_active')->default(true);
        });
        $companyId = $this->makeCompany(['is_internal_account' => true]);
        $company = \App\Models\Company::findOrFail($companyId);
        $owner = $this->makePosUser($companyId);
        $branch = DB::table('branches')->insertGetId(['company_id' => $companyId, 'name' => 'Reports branch']);
        $service = \App\Services\PosReconciliationArchive::class;
        $rows = array_fill(0, 1001, ['Known totals', '50.00']);
        $id = $service::capture([
            'company_id' => $companyId, 'actor_id' => $owner->id, 'scope_key' => $service::scopeKey($company, $owner, $branch),
            'branch_id' => $branch, 'cashier_scope' => 'all', 'date_from' => '2024-01-01', 'date_to' => '2026-07-01',
            'tab' => 'combined', 'source_complete' => true,
        ], $rows);
        $this->assertTrue($service::advance($id));
        DB::table('branches')->where('id', $branch)->update(['is_active' => false]);
        $this->assertFalse($service::advance($id));
        $this->assertDatabaseHas($service::TABLE, ['id' => $id, 'status' => 'revoked', 'completed_rows' => 1000]);
        $this->assertFileDoesNotExist($service::file($id, 2));

        DB::table('branches')->where('id', $branch)->update(['is_active' => true]);
        $second = $service::capture([
            'company_id' => $companyId, 'actor_id' => $owner->id, 'scope_key' => $service::scopeKey($company, $owner, $branch),
            'branch_id' => $branch, 'cashier_scope' => 'all', 'date_from' => '2024-01-01', 'date_to' => '2026-07-01',
            'tab' => 'combined', 'source_complete' => true,
        ], $rows);
        DB::table('users')->where('id', $owner->id)->update(['is_active' => false]);
        $this->assertFalse($service::advance($second));
        $this->assertDatabaseHas($service::TABLE, ['id' => $second, 'status' => 'revoked', 'completed_rows' => 0]);
        $this->assertFileDoesNotExist($service::file($second, 1));
    }

    public function test_archive_manifest_and_byte_resume_require_original_actor_and_scope(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['queue.default' => 'sync']);
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        $company = $this->makeCompany(['is_internal_account' => true]);
        $owner = $this->makePosUser($company);
        $owner->pos_billing_scope = 'both';
        $owner->save();
        Auth::guard('pos')->setUser($owner);
        app()->instance('currentCompanyId', $company);
        $day = now()->subDays(550)->toDateString();
        $this->makeTxn($company, 'SECRET-INVOICE-ID', ['business_date' => $day, 'total_amount' => 125, 'created_by' => $owner->id]);

        $controller = new PosController();
        $controller->createReconciliationArchive(Request::create('/pos/reports/reconciliation-archives', 'POST', [
            'tab' => 'combined', 'from' => $day, 'to' => now()->toDateString(), 'cashier' => 'all',
        ]));
        $id = DB::table(\App\Services\PosReconciliationArchive::TABLE)->value('id');
        $controller->advanceReconciliationArchive($id);
        $manifest = $controller->reconciliationArchiveManifest($id)->getData(true);
        $this->assertSame($day, $manifest['scope']['from']);
        $this->assertSame($company, (int) $manifest['scope']['company_id']);
        $this->assertSame($owner->id, (int) $manifest['scope']['actor_id']);
        $this->assertSame(1, count($manifest['parts']));
        $path = \App\Services\PosReconciliationArchive::file($id);
        $this->assertStringNotContainsString('SECRET-INVOICE-ID', file_get_contents($path));
        $download = $controller->downloadReconciliationArchive($id);
        $download->prepare(Request::create('/file', 'GET', server: ['HTTP_RANGE' => 'bytes=1-15']));
        $this->assertSame(206, $download->getStatusCode());
        $this->assertSame('bytes 1-15/'.$manifest['bytes'], $download->headers->get('Content-Range'));
        $this->assertSame('"'.$manifest['sha256'].'"', $download->getEtag());
        $this->assertResumedDownloadBytes(fn () => $controller->downloadReconciliationArchive($id), $manifest['sha256']);

        (new \App\Jobs\BuildPosReconciliationPackage($id))->handle();
        $manifest = $controller->reconciliationArchiveManifest($id)->getData(true);
        $this->assertSame('ready', $manifest['package_status']);
        $this->assertGreaterThan(0, $manifest['package_files']['xlsx']['bytes']);
        $this->assertGreaterThan(0, $manifest['package_files']['zip']['bytes']);
        $xlsx = $controller->downloadReconciliationPackage($id, 'xlsx');
        $zip = $controller->downloadReconciliationPackage($id, 'zip');
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $xlsx->headers->get('Content-Type'));
        $this->assertSame('application/zip', $zip->headers->get('Content-Type'));
        $this->assertSame('"'.$manifest['package_files']['xlsx']['sha256'].'"', $xlsx->getEtag());
        foreach (['xlsx', 'zip'] as $format) {
            $this->assertResumedDownloadBytes(
                fn () => $controller->downloadReconciliationPackage($id, $format),
                $manifest['package_files'][$format]['sha256'],
            );
        }
        if (class_exists(\ZipArchive::class)) {
            $package = new \ZipArchive();
            $this->assertTrue($package->open($zip->getFile()->getPathname()));
            try {
                $this->assertSame(file_get_contents($path), $package->getFromName('reconciliation.csv'));
                $this->assertSame(file_get_contents($xlsx->getFile()->getPathname()), $package->getFromName('reconciliation.xlsx'));
                $this->assertSame($manifest['sha256'], json_decode($package->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR)['sha256']);
            } finally {
                $package->close();
            }
            $workbook = new \ZipArchive();
            $this->assertTrue($workbook->open($xlsx->getFile()->getPathname()));
            try {
                $xml = $workbook->getFromName('xl/worksheets/sheet1.xml');
                $this->assertStringContainsString('t="inlineStr"', $xml);
                $this->assertStringContainsString('t="n"><v>125.0</v>', $xml);
                $this->assertStringNotContainsString('<f>', $xml);
            } finally {
                $workbook->close();
            }
        }

        // Same company and same role still do not confer someone else's file.
        $otherId = DB::table('users')->insertGetId([
            'name' => 'Second owner', 'email' => 'second@test.local', 'company_id' => $company,
            'role' => 'user', 'pos_role' => 'pos_admin', 'pos_billing_scope' => 'both', 'is_active' => true,
        ]);
        Auth::guard('pos')->setUser(User::findOrFail($otherId));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $controller->downloadReconciliationArchive($id);
    }

    public function test_database_worker_recovers_abandoned_archive_package_and_fences_exhaustion(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        Schema::create('jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        config(['queue.default' => 'database', 'queue.connections.database.queue' => 'archive-restart',
            'queue.connections.database.retry_after' => 360, 'queue.connections.database.after_commit' => false,
            'queue.failed.driver' => 'null']);
        $archive = \App\Services\PosReconciliationArchive::class;
        $packages = \App\Services\PosReconciliationPackage::class;
        $job = \App\Jobs\BuildPosReconciliationPackage::class;
        $company = $this->makeCompany(['is_internal_account' => true]);
        $owner = $this->makePosUser($company);
        $owner->pos_billing_scope = 'both';
        $owner->save();
        $scope = [
            'company_id' => $company, 'actor_id' => $owner->id,
            'scope_key' => $archive::scopeKey(\App\Models\Company::findOrFail($company), $owner, null),
            'branch_id' => null, 'cashier_scope' => 'all', 'date_from' => '2024-01-01', 'date_to' => '2026-07-01',
            'tab' => 'combined', 'source_complete' => true, 'gap_count' => 0,
        ];
        $prepare = function (bool $schedule = true) use ($archive, $scope, $job): array {
            $id = $archive::capture($scope, [['Fictional report', 'Value'], ['A', 125.0]]);
            $this->assertFalse($archive::advance($id));
            $csv = file_get_contents($archive::file($id));
            if (!$schedule) return [$id, null, $csv];
            $job::schedule($id);
            $record = DB::table($archive::TABLE)->where('id', $id)->first();
            $this->assertSame('queued', $record->package_status);
            $this->assertNotNull($record->package_request_id);
            return [$id, $record->package_request_id, $csv];
        };
        $worker = fn () => \Illuminate\Support\Facades\Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'archive-restart', '--once' => true, '--sleep' => 0,
        ]);
        $verify = function (string $id, string $csv) use ($archive): void {
            $meta = DB::table($archive::TABLE)->where('id', $id)->first();
            $this->assertSame('ready', $meta->package_status);
            $this->assertSame(hash('sha256', $csv), $meta->sha256);
            $this->assertSame($csv, file_get_contents($archive::file($id)));
            $files = json_decode($meta->package_files, true, flags: JSON_THROW_ON_ERROR);
            $dir = \Illuminate\Support\Facades\Storage::disk('local')->path($archive::packageDirectory($id, $meta->package_lease));
            foreach (['xlsx', 'zip'] as $format) {
                $path = $dir.'/reconciliation.'.$format;
                $this->assertSame($files[$format]['bytes'], filesize($path));
                $this->assertSame($files[$format]['sha256'], hash_file('sha256', $path));
            }
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($dir.'/reconciliation.zip'));
            try {
                $this->assertSame($csv, $zip->getFromName('reconciliation.csv'));
                $this->assertSame(file_get_contents($dir.'/reconciliation.xlsx'), $zip->getFromName('reconciliation.xlsx'));
            } finally {
                $zip->close();
            }
        };

        [$id, $request, $csv] = $prepare();
        $job::schedule($id);
        $this->assertDatabaseCount('jobs', 1);
        $dead = app('queue')->connection('database')->pop('archive-restart');
        $this->assertSame(1, $dead->attempts());
        [, $oldLease] = $packages::claim($id, $request, $dead->attempts());
        // Abandon real database reservation and persisted lease without ack or
        // exception callback, as if the first worker was killed after its claim.
        $this->travel(361)->seconds();
        $worker();
        $this->assertDatabaseHas('jobs', ['queue' => 'archive-restart', 'attempts' => 2, 'reserved_at' => null]);
        $this->assertDatabaseHas($archive::TABLE, ['id' => $id, 'package_lease' => $oldLease, 'package_status' => 'building']);
        $this->travel(16)->minutes();
        $worker();
        $this->assertDatabaseCount('jobs', 0);
        $verify($id, $csv);

        [$retryId, $oldRequest, $retryCsv] = $prepare();
        $last = app('queue')->connection('database')->pop('archive-restart');
        $budget = (new $job($retryId, $oldRequest))->tries;
        // Simulate earlier lost reservations and strand the last attempt.
        DB::table('jobs')->where('id', $last->getJobId())->update(['attempts' => $budget]);
        [, $lastLease] = $packages::claim($retryId, $oldRequest, $budget);
        $this->travel(361)->seconds();
        $worker();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas($archive::TABLE, [
            'id' => $retryId, 'status' => 'ready', 'package_status' => 'failed',
            'package_request_id' => null, 'package_lease' => null, 'sha256' => hash('sha256', $retryCsv),
        ]);
        $fence = new \ReflectionMethod($packages, 'update');
        $this->assertSame(0, $fence->invoke(null, $retryId, $lastLease, ['package_status' => 'ready']));
        $job::schedule($retryId);
        $replacement = DB::table($archive::TABLE)->where('id', $retryId)->value('package_request_id');
        $this->assertNotSame($oldRequest, $replacement);
        $packages::failRequest($retryId, $oldRequest, $budget + 1);
        $this->assertDatabaseHas($archive::TABLE, ['id' => $retryId, 'package_status' => 'queued', 'package_request_id' => $replacement]);
        $worker();
        $verify($retryId, $retryCsv);

        [$legacyId, , $legacyCsv] = $prepare(false);
        $legacyLease = (string) \Illuminate\Support\Str::uuid();
        DB::table($archive::TABLE)->where('id', $legacyId)->update([
            'package_status' => 'building', 'package_lease' => $legacyLease, 'package_leased_at' => now(),
        ]);
        \Illuminate\Support\Facades\Bus::dispatch(new $job($legacyId)); // serialized without a request token
        $legacyPayload = json_decode(DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $worker();
        $this->assertDatabaseHas('jobs', ['queue' => 'archive-restart', 'attempts' => 1, 'reserved_at' => null]);
        $this->assertDatabaseHas($archive::TABLE, [
            'id' => $legacyId, 'package_status' => 'building', 'package_lease' => $legacyLease,
            'package_request_id' => $legacyPayload['uuid'],
        ]);
        $this->travel(16)->minutes();
        $worker();
        $verify($legacyId, $legacyCsv);
    }

    private function assertResumedDownloadBytes(callable $download, string $sha256): void
    {
        $read = function (array $headers) use ($download): array {
            $response = $download();
            $response->prepare(Request::create('/file', 'GET', server: $headers));
            ob_start();
            try {
                $response->sendContent();
                return [$response, (string) ob_get_contents()];
            } finally {
                ob_end_clean();
            }
        };
        $etag = '"'.$sha256.'"';
        [$full, $original] = $read([]);
        $this->assertSame(200, $full->getStatusCode());
        $this->assertSame($etag, $full->getEtag());
        $this->assertSame($sha256, hash('sha256', $original));
        $cut = intdiv(strlen($original), 2);
        $this->assertGreaterThan(0, $cut);
        [$suffix, $resumed] = $read(['HTTP_RANGE' => 'bytes='.$cut.'-', 'HTTP_IF_RANGE' => $etag]);
        $this->assertSame(206, $suffix->getStatusCode());
        $this->assertSame('bytes '.$cut.'-'.(strlen($original) - 1).'/'.strlen($original), $suffix->headers->get('Content-Range'));
        $this->assertSame($sha256, hash('sha256', substr($original, 0, $cut).$resumed));
        [$stale, $replacement] = $read(['HTTP_RANGE' => 'bytes='.$cut.'-', 'HTTP_IF_RANGE' => '"different-export"']);
        $this->assertSame(200, $stale->getStatusCode());
        $this->assertSame($original, $replacement);
    }

    public function test_sales_archive_uses_the_same_exact_selected_rows_as_ordinary_scoped_sales_csv(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['queue.default' => 'sync']);
        (require database_path('migrations/2026_12_31_010000_create_pos_reconciliation_archives.php'))->up();
        $company = $this->makeCompany(['is_internal_account' => true]);
        $foreign = $this->makeCompany();
        $owner = $this->makePosUser($company);
        $owner->pos_billing_scope = 'both';
        $owner->save();
        Auth::guard('pos')->setUser($owner);
        app()->instance('currentCompanyId', $company);
        $day = now()->subDays(550)->toDateString();
        $base = ['business_date' => $day, 'created_by' => $owner->id, 'subtotal' => 100, 'tax_amount' => 20, 'total_amount' => 120];
        for ($i = 1; $i <= 501; $i++) $this->makeTxn($company, 'PRA-SALE-'.$i, $base);
        $this->makeTxn($company, 'PRA-CREDIT', $base + ['transaction_type' => 'return']);
        $this->makeTxn($foreign, 'OTHER-COMPANY-SALE', $base);
        $this->makeTxn($company, 'OTHER-CASHIER-SALE', array_replace($base, ['created_by' => 123]));
        $filters = ['source' => 'sales', 'tab' => 'pra', 'cashier' => (string) $owner->id, 'from' => $day, 'to' => $day];
        $controller = new PosController();
        $controller->createReconciliationArchive(Request::create('/pos/reports/reconciliation-archives', 'POST', $filters));
        $id = DB::table(\App\Services\PosReconciliationArchive::TABLE)->value('id');
        $controller->advanceReconciliationArchive($id);
        $manifest = $controller->reconciliationArchiveManifest($id)->getData(true);
        $this->assertSame('sales', $manifest['source']);
        $file = file_get_contents(\App\Services\PosReconciliationArchive::file($id));
        $this->assertSame(501, preg_match_all('/PRA-SALE-\d+,/m', $file));
        $this->assertStringContainsString('PRA-CREDIT', $file);
        $this->assertStringContainsString('TOTALS,50000,10000,60000', $file);
        $this->assertStringNotContainsString('OTHER-', $file);
        $this->assertStringContainsString('Total Transactions: 502', $file);
    }

    public function test_report_range_rejects_invalid_calendar_date(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $method=new \ReflectionMethod(PosController::class,'resolveReportRange');
        $method->invoke(new PosController(),Request::create('/pos/reports','GET',['from'=>'2026-02-31']));
    }
    public function test_html_and_csv_share_scope_and_reconciled_amounts(): void
    {
        $this->migrateHistory();$company=$this->makeCompany(['is_internal_account'=>true]);$owner=$this->makePosUser($company);
        $owner->pos_billing_scope='both';$owner->save();Auth::guard('pos')->setUser($owner);app()->instance('currentCompanyId',$company);
        $date=now()->toDateString();
        $this->makeTxn($company,'QA-LOCAL',['pra_status'=>null,'pra_invoice_number'=>null,'total_amount'=>150,'created_by'=>$owner->id]);
        $this->makeTxn($company,'QA-FISCAL',['total_amount'=>300,'created_by'=>$owner->id]);
        $history=$this->history($company,$date,$date,'combined','all',$owner);
        $method=new \ReflectionMethod(PosController::class,'financialHistoryCsv');
        $response=$method->invoke(new PosController(),$history,true);
        ob_start();$response->sendContent();$csv=ob_get_clean();
        $this->assertStringContainsString('net,450',$csv);
        $this->assertStringContainsString('Business-day reconciliation',$csv);
        $tab=new \ReflectionMethod(PosController::class,'salesReportTab');
        $request=Request::create('/pos/reports','GET',['tab'=>'combined']);
        $this->assertSame('combined',$tab->invoke(new PosController(),$request,$owner));
        $owner->pos_role='pos_cashier';$owner->pos_billing_scope='local';
        $this->assertSame('local',$tab->invoke(new PosController(),$request,$owner));
        $owner->pos_billing_scope='pra';
        $this->assertSame('pra',$tab->invoke(new PosController(),$request,$owner));
        $view=view('pos.partials.financial-history',[
            'financialHistory'=>$history,'canExportsPlan'=>true,'canAnalyticsPlan'=>true,'tab'=>'combined','selectedCashier'=>'all',
            'user'=>$owner,'teamMembers'=>collect([$owner]),
        ])->render();
        $this->assertStringContainsString('450.00',$view);
        $this->assertStringContainsString('reconciliation=1',$view);
    }

}
