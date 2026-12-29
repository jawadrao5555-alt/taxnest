<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\DistributionStockLedger;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DistributionStockLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_index_disambiguates_duplicate_delete_targets(): void
    {
        [$owner] = $this->tenant('CUES');
        [$other] = $this->tenant('AWAY');
        $name = "O'Neil \"A\" & <B>\nSecond line";
        $create = fn ($user) => \App\Models\Supplier::create([
            'company_id' => $user->company_id, 'name' => $name, 'is_active' => true,
        ]);
        $first = $create($owner);
        $second = $create($owner);
        $foreign = $create($other);
        $page = $this->actingAs($owner)->get(route('suppliers.index'))->assertOk();
        $page->assertDontSee('action="'.route('suppliers.destroy', $foreign->id).'"', false);
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML('<?xml encoding="UTF-8">'.$page->getContent(),
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($doc);
        self::assertSame(2, $xpath->query('//form[@data-supplier-name]')->length);
        foreach ([$first, $second] as $supplier) {
            $url = route('suppliers.destroy', $supplier->id);
            $forms = $xpath->query('//form[@action="'.$url.'"]');
            self::assertSame(1, $forms->length);
            $form = $forms->item(0);
            self::assertSame('POST', strtoupper($form->getAttribute('method')));
            self::assertSame($name, $form->getAttribute('data-supplier-name'));
            self::assertSame("return confirm('Delete supplier #".$supplier->id."?\\n' + this.dataset.supplierName)", $form->getAttribute('onsubmit'));
            self::assertSame(1, $xpath->query('.//input[@name="_method" and @value="DELETE"]', $form)->length);
            self::assertSame(1, $xpath->query('.//input[@name="_token"]', $form)->length);
            self::assertSame(1, $xpath->query('.//button[@type="submit" and @title="Delete supplier #'.$supplier->id.'"]', $form)->length);
            self::assertSame(1, $xpath->query('ancestor::tr[1]/td[1]/span[normalize-space(.)="#'.$supplier->id.'"]', $form)->length);
        }
    }

    public function test_supplier_delete_cannot_orphan_a_distribution_receipt_or_prevent_original_credit(): void
    {
        [$owner, $warehouse, $item, $units] = $this->tenant('RETAIN');
        [$other] = $this->tenant('SECOND');
        $supplier = \App\Models\Supplier::create(['company_id' => $owner->company_id, 'name' => 'Original', 'is_active' => true]);
        $service = app(\App\Services\DistributionPurchasing::class);
        $order = $service->order($owner, $supplier->id, $warehouse, $units['piece'], '2', 125, 'PKR', 'PO-1', (string) Str::uuid());
        $receipt = $service->receive($owner, $order->id, '2', '0', null, 250, 'INV-1', (string) Str::uuid());

        $url = route('suppliers.destroy', $supplier->id);
        $this->actingAs($other)->deleteJson($url)->assertNotFound();
        $this->actingAs($owner)->delete($url)->assertRedirect(route('suppliers.index'))
            ->assertSessionHas('error', 'Cannot delete a supplier with Distribution purchase history.');
        try {
            DB::table('suppliers')->where('id', $supplier->id)->delete();
            self::fail('A direct delete orphaned a Distribution receipt.');
        } catch (QueryException $error) {
            self::assertSame('23000', (string) $error->getCode());
        }

        self::assertSame('250', $service->payableMinor($owner, $supplier->id, 'PKR'));
        $key = (string) Str::uuid();
        $credit = fn () => $service->credit($owner, $receipt->id, 1, 125, 'CR-1', $key);
        self::assertSame($credit()->id, $credit()->id);
        self::assertSame('125', $service->payableMinor($owner, $supplier->id, 'PKR'));
        self::assertDatabaseCount('distribution_stock_movements', 2);
        self::assertDatabaseHas('distribution_stock_balances', ['warehouse_id' => $warehouse, 'item_id' => $item, 'quantity_base_units' => 1]);

        $unused = \App\Models\Supplier::create(['company_id' => $owner->company_id, 'name' => 'Unused', 'is_active' => true]);
        $this->delete(route('suppliers.destroy', $unused->id))->assertSessionHas('success');
        self::assertDatabaseMissing('suppliers', ['id' => $unused->id]);
    }

    public function test_operator_rehearsal_posts_and_reconciles_only_the_selected_supplier(): void
    {
        [$owner, $warehouse, $item, $units] = $this->tenant('OP');
        [$other] = $this->tenant('OTHER');
        $supplier = \App\Models\Supplier::create(['company_id' => $owner->company_id, 'name' => 'Operator supplier', 'is_active' => true]);
        $second = \App\Models\Supplier::create(['company_id' => $owner->company_id, 'name' => 'Second', 'is_active' => true]);
        $url = route('distribution.purchase', $supplier->id);
        $page = $url.'?currency=PKR';
        $this->actingAs($other)->getJson($page)->assertNotFound();
        $this->actingAs($owner)->get(route('suppliers.index'))->assertOk()->assertSee($page);
        $screen = $this->get($page)->assertOk()->assertSee('Create purchase order')->assertSee('Payable 0 PKR');
        self::assertSame(1, preg_match('/name="key" value="([^"]+)"/', $screen->getContent(), $matches));
        $order = ['kind' => 'order', 'warehouse' => $warehouse, 'unit' => $units['pack'], 'quantity' => '1',
            'amount' => '125', 'currency' => 'PKR', 'reference' => 'PO-X', 'key' => $matches[1]];
        $this->post($url, $order)->assertRedirect($page);
        $id = fn ($ref) => DB::table('distribution_purchase_documents')->where('reference', $ref)->value('id');
        $invoice = ['kind' => 'receipt', 'parent' => $id('PO-X'), 'quantity' => '1', 'damaged' => '0.5',
            'amount' => '375', 'currency' => 'PKR', 'reference' => 'INV-X', 'key' => (string) Str::uuid()];
        $this->get($page)->assertOk()->assertSee('Receive against this order');
        $this->postJson(route('distribution.purchase', $second->id), $invoice)->assertNotFound();
        $this->postJson($url, ['currency' => 'USD'] + $invoice)->assertNotFound();
        $this->postJson($url, ['amount' => '376'] + $invoice)->assertUnprocessable();
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->post($url, $invoice)->assertRedirect($page);
        $this->post($url, $invoice)->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Return against this receipt')->assertSee('Payable 375 PKR');
        $credit = ['kind' => 'credit', 'parent' => $id('INV-X'), 'quantity' => '2', 'amount' => '250',
            'currency' => 'PKR', 'reference' => 'CR-X', 'key' => (string) Str::uuid()];
        $this->postJson($url, ['quantity' => '2.5'] + $credit)->assertUnprocessable();
        $this->post($url, $credit)->assertRedirect($page);
        $this->post($url, $credit)->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Payable 125 PKR')->assertSee('CR-X')->assertSee('INV-X');
        $this->get($url.'?currency=USD')->assertOk()->assertSee('Payable 0 USD')->assertDontSee('INV-X');
        $this->app->instance('env', 'production');
        try {
            $this->getJson($page)->assertNotFound();
            $this->postJson($url, ['_token' => session()->token()] + $order)->assertNotFound();
        } finally {
            $this->app->instance('env', 'testing');
        }
        $admin = \App\Models\AdminUser::create(['name' => 'Synthetic supervisor', 'role' => 'super_admin',
            'email' => 'supervisor@example.test', 'password' => Str::random(32)]);
        $this->actingAs($admin, 'admin')->actingAs($owner, 'web')->withSession(['impersonation' => [
            'guard' => 'web', 'admin_id' => $admin->id, 'company_id' => $owner->company_id, 'readonly' => false,
        ]])->postJson($url, $credit)->assertForbidden();
        $this->assertDatabaseCount('distribution_purchase_documents', 3);
        $this->assertDatabaseCount('distribution_stock_movements', 2);
        $this->assertDatabaseHas('distribution_stock_balances', ['item_id' => $item, 'quantity_base_units' => 1]);
    }

    public function test_interrupted_receipt_and_credit_reconcile_after_retry(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('RECOVER');
        \Tests\Support\DistributionPurchaseRecovery::verify($actor, $warehouse, $item, $units['piece']);
    }

    public function test_partial_invoice_receipt_and_original_credit_replay_exact_amounts_once(): void
    {
        [$owner,$warehouse,$item,$units]=$this->tenant('POST');
        [$other,$elsewhere]=$this->tenant('FOREIGN');
        $supplier=\App\Models\Supplier::create(['company_id'=>$owner->company_id,'name'=>'Supplier','is_active'=>true]);
        $service=app(\App\Services\DistributionPurchasing::class);
        $key=(string)Str::uuid();
        $order=fn()=>$service->order($owner,$supplier->id,$warehouse,$units['pack'],'2',125,'PKR','PO-1',$key);
        $po=$order();
        self::assertSame($po->id,$order()->id);
        self::assertSame(12,(int)$po->base_units);
        self::assertSame('0',$service->payableMinor($owner,$supplier->id,'PKR'));
        $this->assertStockAccessDenied(fn()=>$service->order($other,$supplier->id,$elsewhere,$units['pack'],'2',125,'PKR','PO-1',(string)Str::uuid()),404);
        $this->assertStockAccessDenied(fn()=>$service->receive($other,$po->id,'1','0',null,750,'INV-1',(string)Str::uuid()),404);
        $invoiceKey=(string)Str::uuid();
        $expiry=now()->addMonth()->toDateString();
        $post=fn()=>$service->receive($owner,$po->id,'1','0.5',$expiry,375,'INV-1',$invoiceKey);
        $first=$post();
        self::assertSame($first->movement_id,$post()->movement_id);
        self::assertSame(3,(int)$first->damaged_units);
        self::assertSame('375',$service->payableMinor($owner,$supplier->id,'PKR'));
        foreach ([
            ['1','0',$expiry,750,'INV-1',(string)Str::uuid()],
            ['2','0',$expiry,1500,'INV-2',(string)Str::uuid()],
            ['1','0',$expiry,751,'INV-2',(string)Str::uuid()],
            ['1','0',today()->toDateString(),750,'INV-2',(string)Str::uuid()],
            ['1','0',$expiry,750,'INV-2',$invoiceKey],
        ] as $bad) {
            $this->assertInvalid(fn()=>$service->receive($owner,$po->id,...$bad),'document');
        }
        self::assertDatabaseCount('distribution_stock_movements',1);
        self::assertDatabaseCount('distribution_purchase_documents',2);
        $service->receive($owner,$po->id,'1.5','0',null,1125,'INV-2',(string)Str::uuid());
        $this->assertInvalid(fn()=>$service->credit($owner,$first->id,4,500,'CR-1',(string)Str::uuid()),'document');
        $returnKey=(string)Str::uuid();
        $credit=fn()=>$service->credit($owner,$first->id,2,250,'CR-1',$returnKey);
        self::assertSame($credit()->id,$credit()->id);
        self::assertSame('1250',$service->payableMinor($owner,$supplier->id,'PKR'));
        self::assertSame('0',$service->payableMinor($owner,$supplier->id,'USD'));
        $this->assertInvalid(fn()=>$service->credit($owner,$first->id,2,250,'CR-2',(string)Str::uuid()),'document');
        self::assertDatabaseHas('distribution_stock_balances',['warehouse_id'=>$warehouse,'item_id'=>$item,'quantity_base_units'=>10]);
        self::assertDatabaseCount('distribution_stock_movements',3);
        self::assertDatabaseCount('distribution_purchase_documents',4);
        self::assertSame(10,(int)DB::table('distribution_stock_movements')->sum('delta_base_units'));
        DB::table('users')->where('id',$owner->id)->update(['is_active'=>false]);
        $this->assertStockAccessDenied($credit,403);
    }

    public function test_goods_receipt_reconciles_mixed_units_per_item_without_losing_line_evidence(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('RECON');
        $second = DB::table('distribution_items')->insertGetId([
            'company_id' => $actor->company_id, 'sku' => 'ITEM-02', 'name' => 'Other item', 'base_unit' => 'piece',
        ]);
        $single = DB::table('distribution_item_units')->insertGetId([
            'company_id' => $actor->company_id, 'item_id' => $second, 'code' => 'single', 'base_units_per_unit' => 1,
        ]);
        $lines = [
            ['unit_id' => $units['carton'], 'ordered' => '1', 'received' => '0.75', 'damaged' => '0'],
            ['unit_id' => $single, 'ordered' => '2', 'received' => '1', 'damaged' => '0'],
            ['unit_id' => $units['pack'], 'ordered' => '1', 'received' => '3', 'damaged' => '1'],
        ];
        $ledger = new DistributionStockLedger;
        $result = $ledger->reconcileGoodsReceipt($actor, $warehouse, $lines);
        $this->assertSame($ledger->previewGoodsReceipt($actor, $warehouse, $lines), $result['lines']);
        $this->assertSame([$item, $second], array_column($result['items'], 'item_id'));
        $this->assertSame([
            'item_id' => $item, 'ordered_base_units' => 30, 'received_base_units' => 36,
            'damaged_base_units' => 6, 'accepted_base_units' => 30,
            'received_variance_base_units' => 6, 'variance_base_units' => 0, 'status' => 'exact',
        ], $result['items'][0]);
        // Extra deliveries can mask damage in the net quantity. Keep both visible.
        $this->assertSame([
            ['item_id' => $item, 'received_variance_base_units' => 6, 'damaged_base_units' => 6,
                'accepted_short_base_units' => 0, 'accepted_excess_base_units' => 0],
            ['item_id' => $second, 'received_variance_base_units' => -1, 'damaged_base_units' => 0,
                'accepted_short_base_units' => 1, 'accepted_excess_base_units' => 0],
        ], $result['exceptions'] ?? null);
        $this->assertSame([
            ['item_id' => $item, 'sku' => 'ITEM-01', 'name' => 'Synthetic item', 'base_unit' => 'piece',
                'lines' => [1, 3], 'short' => 0, 'excess' => 0, 'damaged' => 6],
            ['item_id' => $second, 'sku' => 'ITEM-02', 'name' => 'Other item', 'base_unit' => 'piece',
                'lines' => [2], 'short' => 1, 'excess' => 0, 'damaged' => 0],
        ], $result['supplier_review'] ?? null);
        $this->assertSame(-1, $result['items'][1]['variance_base_units']);
        $this->assertSame('partial', $result['items'][1]['status']);
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->assertDatabaseCount('distribution_stock_balances', 0);
    }

    public function test_goods_receipt_flags_pack_substitution_even_when_item_totals_match(): void
    {
        [$actor, $warehouse, , $units] = $this->tenant('RECON-PACK');
        $result = (new DistributionStockLedger)->reconcileGoodsReceipt($actor, $warehouse, [
            ['unit_id' => $units['carton'], 'ordered' => '1', 'received' => '0', 'damaged' => '0'],
            ['unit_id' => $units['piece'], 'ordered' => '2', 'received' => '2', 'damaged' => '0'],
            ['unit_id' => $units['pack'], 'ordered' => '1', 'received' => '5', 'damaged' => '0'],
        ]);

        // Four extra packs replace one missing carton. Stock totals match,
        // but the buyer still needs to check both packaging discrepancies.
        $this->assertSame('exact', $result['items'][0]['status']);
        $this->assertSame([], $result['exceptions']);
        $this->assertSame([1, 3], $result['review_line_numbers'] ?? null);
        $this->assertSame([1, 3], $result['supplier_review'][0]['lines'] ?? null);
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->assertDatabaseCount('distribution_stock_balances', 0);
    }

    public function test_goods_receipt_exceptions_separate_damage_from_accepted_shortage_and_excess(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('RECON-REVIEW');
        $ledger = new DistributionStockLedger;
        foreach ([
            // received, damaged, gross variance, accepted shortage, accepted excess
            [8, 2, -2, 4, 0],
            [12, 1, 2, 0, 1],
            [11, 1, 1, 0, 0],
            [10, 10, 0, 10, 0],
            [0, 0, -10, 10, 0],
            [10, 0, 0, 0, 0],
        ] as [$received, $damaged, $gross, $short, $extra]) {
            $result = $ledger->reconcileGoodsReceipt($actor, $warehouse, [[
                'unit_id' => $units['piece'], 'ordered' => '10',
                'received' => (string) $received, 'damaged' => (string) $damaged,
            ]]);
            $expected = $received === 10 && $damaged === 0 ? [] : [[
                'item_id' => $item, 'received_variance_base_units' => $gross,
                'damaged_base_units' => $damaged, 'accepted_short_base_units' => $short,
                'accepted_excess_base_units' => $extra,
            ]];
            $this->assertSame($expected, $result['exceptions'] ?? null);
            $this->assertSame($expected === [] ? [] : [1], $result['review_line_numbers'] ?? null);
            $this->assertSame($expected === [] ? [] : [[
                'item_id' => $item, 'sku' => 'ITEM-01', 'name' => 'Synthetic item', 'base_unit' => 'piece',
                'lines' => [1], 'short' => $short, 'excess' => $extra, 'damaged' => $damaged,
            ]], $result['supplier_review'] ?? null);
        }
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->assertDatabaseCount('distribution_stock_balances', 0);
    }

    public function test_goods_receipt_reconciliation_rejects_foreign_units_and_overflow_before_returning_totals(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('RECON-A');
        [, , , $foreign] = $this->tenant('RECON-B');
        $ledger = new DistributionStockLedger;
        $line = ['unit_id' => $foreign['piece'], 'ordered' => '1', 'received' => '1', 'damaged' => '0'];
        $this->assertStockAccessDenied(fn () => $ledger->reconcileGoodsReceipt($actor, $warehouse, [$line]), 404);

        DB::table('distribution_item_units')->where('company_id', $actor->company_id)
            ->where('item_id', $item)->where('id', $units['carton'])->update(['base_units_per_unit' => 10000000]);
        $lines = [
            ['unit_id' => $units['carton'], 'ordered' => '922337203685', 'received' => '0', 'damaged' => '0'],
            ['unit_id' => $units['piece'], 'ordered' => '4775807', 'received' => '0', 'damaged' => '0'],
        ];
        $this->assertSame(PHP_INT_MAX, $ledger->reconcileGoodsReceipt($actor, $warehouse, $lines)['items'][0]['ordered_base_units']);
        $lines[1]['ordered'] = '4775808';
        $this->assertInvalid(fn () => $ledger->reconcileGoodsReceipt($actor, $warehouse, $lines), 'lines');
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->assertDatabaseCount('distribution_stock_balances', 0);
    }

    public function test_goods_receipt_preview_reports_exact_variances_without_posting_stock(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('PREVIEW-ONE');
        $ledger = new DistributionStockLedger;
        $unitReads = 0;
        DB::listen(function ($query) use (&$unitReads): void {
            if (str_contains(strtolower($query->sql), 'distribution_item_units')
                && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $unitReads++;
            }
        });
        $preview = $ledger->previewGoodsReceipt($actor, $warehouse, [
            ['unit_id' => $units['carton'], 'ordered' => '2', 'received' => '1.25', 'damaged' => '0.25'],
            ['unit_id' => $units['pack'], 'ordered' => '1', 'received' => '1', 'damaged' => '0'],
            ['unit_id' => $units['piece'], 'ordered' => '1', 'received' => '2', 'damaged' => '0'],
        ]);
        $this->assertSame(1, $unitReads);
        $this->assertSame([$item, $item, $item], array_column($preview, 'item_id'));
        $this->assertSame([24, 6, 1], array_column($preview, 'base_units_per_unit'));
        $this->assertSame([48, 6, 1], array_column($preview, 'ordered_base_units'));
        $this->assertSame([30, 6, 2], array_column($preview, 'received_base_units'));
        $this->assertSame([6, 0, 0], array_column($preview, 'damaged_base_units'));
        $this->assertSame([24, 6, 2], array_column($preview, 'accepted_base_units'));
        $this->assertSame([-18, 0, 1], array_column($preview, 'received_variance_base_units'));
        $this->assertSame([-24, 0, 1], array_column($preview, 'variance_base_units'));
        $this->assertSame(['partial', 'exact', 'over'], array_column($preview, 'status'));
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->assertDatabaseCount('distribution_stock_balances', 0);
    }

    public function test_goods_receipt_preview_never_truncates_a_malformed_stored_conversion(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite permits non-integer values in integer columns.');
        }

        [$actor, $warehouse, , $units] = $this->tenant('PREVIEW-FACTOR');
        $ledger = new DistributionStockLedger;
        $line = ['unit_id' => $units['pack'], 'ordered' => '1', 'received' => '1', 'damaged' => '0'];
        $unit = DB::table('distribution_item_units')->where('company_id', $actor->company_id)
            ->where('id', $units['pack']);

        foreach (['6.5', '6 packs', '6.000000000000001', '4294967296'] as $invalid) {
            $unit->update(['base_units_per_unit' => $invalid]);
            $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse, [$line]), 'lines');
        }
        $unit->update(['base_units_per_unit' => 6]);
        $this->assertSame(6, $ledger->previewGoodsReceipt($actor, $warehouse, [$line])[0]['accepted_base_units']);
        $unit->update(['base_units_per_unit' => 4_294_967_295]);
        $this->assertSame(4_294_967_295, $ledger->previewGoodsReceipt($actor, $warehouse, [$line])[0]['accepted_base_units']);
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->assertDatabaseCount('distribution_stock_balances', 0);
    }

    public function test_goods_receipt_preview_rejects_cross_tenant_and_invalid_quantities(): void
    {
        [$actor, $warehouse, , $units] = $this->tenant('PREVIEW-TWO');
        [$other, $otherWarehouse, , $otherUnits] = $this->tenant('PREVIEW-THREE');
        $staff = User::factory()->create(['company_id' => $actor->company_id, 'role' => 'employee', 'is_active' => true]);
        $ledger = new DistributionStockLedger;
        $line = ['unit_id' => $units['piece'], 'ordered' => '2', 'received' => '1', 'damaged' => '0'];
        $this->assertStockAccessDenied(fn () => $ledger->previewGoodsReceipt($actor, $otherWarehouse, [$line]), 404);
        $this->assertStockAccessDenied(fn () => $ledger->previewGoodsReceipt($actor, $warehouse,
            [array_replace($line, ['unit_id' => $otherUnits['piece']])]), 404);
        $this->assertStockAccessDenied(fn () => $ledger->previewGoodsReceipt($staff, $warehouse, [$line]), 403);
        $this->assertStockAccessDenied(fn () => $ledger->previewGoodsReceipt($other, $warehouse, [$line]), 404);
        app()->instance('currentCompanyId', $other->company_id);
        try {
            $this->assertStockAccessDenied(fn () => $ledger->previewGoodsReceipt($actor, $warehouse, [$line]), 403);
        } finally {
            app()->forgetInstance('currentCompanyId');
        }
        $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse, [$line, $line]), 'lines');
        $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse, []), 'lines');
        $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse,
            [array_replace($line, ['ordered' => '0'])]), 'lines');
        $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse,
            [array_replace($line, ['damaged' => '2'])]), 'lines');
        $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse,
            [array_replace($line, ['received' => '-1'])]), 'lines');
        $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse,
            [array_replace($line, ['received' => '0.4'])]), 'lines');
        $this->assertInvalid(fn () => $ledger->previewGoodsReceipt($actor, $warehouse,
            [array_replace($line, ['received' => '1E2'])]), 'lines');
        $this->assertDatabaseCount('distribution_stock_movements', 0);
        $this->assertDatabaseCount('distribution_stock_balances', 0);
    }

    public function test_movements_use_exact_base_units_and_retries_keep_the_original_conversion(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('ONE');
        $ledger = new DistributionStockLedger;
        $key = (string) Str::uuid();
        $receipt = $ledger->record($actor, $warehouse, $units['carton'], '1.25', $key);
        $this->assertSame(30, $receipt->delta_base_units);
        $this->assertSame(30, $receipt->balance_after_base_units);
        $this->assertSame('1.250000', $receipt->quantity);
        $this->assertSame('carton', $receipt->unit_code);
        $this->assertSame(24, $receipt->base_units_per_unit);

        $dispatch = $ledger->record($actor, $warehouse, $units['pack'], '-1', (string) Str::uuid());
        $this->assertSame(-6, $dispatch->delta_base_units);
        $this->assertSame(24, $dispatch->balance_after_base_units);
        $piece = $ledger->record($actor, $warehouse, $units['piece'], '-3', (string) Str::uuid());
        $this->assertSame(21, $piece->balance_after_base_units);

        DB::table('distribution_item_units')->where('id', $units['carton'])->update(['base_units_per_unit' => 48]);
        $retry = $ledger->record($actor, $warehouse, $units['carton'], '1.2500', strtoupper($key));
        $this->assertSame($receipt->id, $retry->id);
        $this->assertSame(24, $retry->base_units_per_unit);
        $this->assertSame(30, $retry->balance_after_base_units);
        $this->assertDatabaseCount('distribution_stock_movements', 3);
        $this->assertDatabaseHas('distribution_stock_balances', [
            'company_id' => $actor->company_id, 'warehouse_id' => $warehouse, 'item_id' => $item, 'quantity_base_units' => 21,
        ]);

        foreach ([fn () => $receipt->update(['quantity' => '2.000000']), fn () => $receipt->delete()] as $mutation) {
            try {
                $mutation();
                $this->fail('Existing movements must remain append-only.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
    }

    public function test_invalid_and_conflicting_movements_leave_stock_unchanged(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('TWO');
        $ledger = new DistributionStockLedger;
        $key = (string) Str::uuid();
        $ledger->record($actor, $warehouse, $units['piece'], '3', $key);

        foreach (['0.4', '-0', '-4', '1E2', '0.0000001'] as $quantity) {
            $this->assertInvalid(fn () => $ledger->record($actor, $warehouse, $units['piece'], $quantity, (string) Str::uuid()), 'quantity');
        }
        $this->assertInvalid(fn () => $ledger->record($actor, $warehouse, $units['piece'], '4', $key), 'request_key');
        $this->assertInvalid(fn () => $ledger->record($actor, $warehouse, $units['piece'], '3', 'invalid'), 'request_key');
        $secondWarehouse = DB::table('distribution_warehouses')->insertGetId([
            'company_id' => $actor->company_id, 'code' => 'SECOND', 'name' => 'Synthetic second warehouse',
        ]);
        $this->assertInvalid(fn () => $ledger->record($actor, $secondWarehouse, $units['piece'], '3', $key), 'request_key');
        $this->assertDatabaseCount('distribution_stock_movements', 1);
        $this->assertDatabaseCount('distribution_stock_balances', 1);
        $this->assertDatabaseHas('distribution_stock_balances', [
            'company_id' => $actor->company_id, 'warehouse_id' => $warehouse, 'item_id' => $item, 'quantity_base_units' => 3,
        ]);
    }

    public function test_tenant_constraints_and_role_checks_contain_each_movement(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('THREE');
        [$other, $otherWarehouse, , $otherUnits] = $this->tenant('FOUR');
        $staff = User::factory()->create(['company_id' => $actor->company_id, 'role' => 'employee', 'is_active' => true]);
        $ledger = new DistributionStockLedger;
        $key = (string) Str::uuid();
        $ledger->record($actor, $warehouse, $units['piece'], '3', $key);
        $ledger->record($other, $otherWarehouse, $otherUnits['piece'], '4', $key);
        $inactive = User::factory()->create(['company_id' => $actor->company_id, 'role' => 'company_admin', 'is_active' => true]);
        User::query()->whereKey($inactive->id)->update(['is_active' => false]);

        foreach ([[$actor, $otherWarehouse, $units['piece'], 404], [$actor, $warehouse, $otherUnits['piece'], 404],
            [$staff, $warehouse, $units['piece'], 403], [$inactive, $warehouse, $units['piece'], 403]] as [$user, $targetWarehouse, $unit, $status]) {
            try {
                $ledger->record($user, $targetWarehouse, $unit, '5', (string) Str::uuid());
                $this->fail('An unauthorized movement was recorded.');
            } catch (HttpException $error) {
                $this->assertSame($status, $error->getStatusCode());
            }
        }
        $this->assertDatabaseCount('distribution_stock_balances', 2);
        $this->assertDatabaseCount('distribution_stock_movements', 2);

        $this->expectException(QueryException::class);
        DB::table('distribution_stock_balances')->insert([
            'company_id' => $actor->company_id, 'warehouse_id' => $otherWarehouse, 'item_id' => $item, 'quantity_base_units' => 1,
        ]);
    }

    public function test_rollback_of_new_schema_preserves_existing_inventory(): void
    {
        [$actor, $warehouse, , $units] = $this->tenant('FIVE');
        $product = Product::create(['company_id' => $actor->company_id, 'name' => 'Synthetic registered product', 'hs_code' => '0000.0000']);
        $legacyStock = ['company_id' => $actor->company_id, 'product_id' => $product->id, 'quantity' => 19];
        DB::table('inventory_stocks')->insert($legacyStock);

        (new DistributionStockLedger)->record($actor, $warehouse, $units['piece'], '2', (string) Str::uuid());
        $this->assertDatabaseHas('inventory_stocks', $legacyStock);
        $migration = require database_path('migrations/2027_01_01_000051_create_distribution_stock_ledger.php');
        $migration->down();
        try {
            $this->assertFalse(Schema::hasTable('distribution_stock_transfers'));
            $this->assertFalse(Schema::hasTable('distribution_stock_movements'));
            $this->assertFalse(Schema::hasTable('distribution_stock_balances'));
            $this->assertDatabaseHas('inventory_stocks', $legacyStock);
        } finally {
            $migration->up();
        }
        $this->assertDatabaseCount('distribution_stock_movements', 0);
    }

    public function test_stock_view_preserves_exact_balances_and_paginates_original_movements(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('READ-ONE');
        $ledger = new DistributionStockLedger;
        $empty = $ledger->stockAt($actor, $warehouse, $item);
        $this->assertSame(0, $empty['quantity_base_units']);
        $this->assertSame([], $empty['movements']);
        $this->assertNull($empty['next_before_movement_id']);

        $oldest = $ledger->record($actor, $warehouse, $units['carton'], '1.25', (string) Str::uuid());
        $middle = $ledger->record($actor, $warehouse, $units['pack'], '-1', (string) Str::uuid());
        $latest = $ledger->record($actor, $warehouse, $units['piece'], '-3', (string) Str::uuid());
        DB::table('distribution_item_units')->where('id', $units['carton'])->update(['base_units_per_unit' => 48]);

        $firstPage = $ledger->stockAt($actor, $warehouse, $item, 2);
        $this->assertSame('MAIN', $firstPage['warehouse']['code']);
        $this->assertSame('ITEM-01', $firstPage['item']['sku']);
        $this->assertSame('piece', $firstPage['item']['base_unit']);
        $this->assertSame(21, $firstPage['quantity_base_units']);
        $this->assertSame([(int) $latest->id, (int) $middle->id], array_column($firstPage['movements'], 'id'));
        $this->assertSame((int) $middle->id, $firstPage['next_before_movement_id']);

        $ledger->record($actor, $warehouse, $units['piece'], '1', (string) Str::uuid());
        $secondPage = $ledger->stockAt($actor, $warehouse, $item, 2, $firstPage['next_before_movement_id']);
        $this->assertSame(22, $secondPage['quantity_base_units']);
        $this->assertSame([(int) $oldest->id], array_column($secondPage['movements'], 'id'));
        $this->assertSame('1.250000', $secondPage['movements'][0]['quantity']);
        $this->assertSame(24, $secondPage['movements'][0]['base_units_per_unit']);
        $this->assertSame(30, $secondPage['movements'][0]['balance_after_base_units']);
        $this->assertArrayNotHasKey('request_key', $secondPage['movements'][0]);
        $this->assertArrayNotHasKey('recorded_by', $secondPage['movements'][0]);
        $this->assertNull($secondPage['next_before_movement_id']);
        $this->assertDatabaseCount('distribution_stock_movements', 4);
    }

    public function test_stock_view_rejects_foreign_stock_inactive_actors_and_invalid_cursors(): void
    {
        [$actor, $warehouse, $item, $units] = $this->tenant('READ-TWO');
        [$other, $otherWarehouse, $otherItem, $otherUnits] = $this->tenant('READ-THREE');
        $staff = User::factory()->create(['company_id' => $actor->company_id, 'role' => 'employee', 'is_active' => true]);
        $inactive = User::factory()->create(['company_id' => $actor->company_id, 'role' => 'company_admin', 'is_active' => true]);
        User::query()->whereKey($inactive->id)->update(['is_active' => false]);
        $ledger = new DistributionStockLedger;
        $ownMovement = $ledger->record($actor, $warehouse, $units['piece'], '3', (string) Str::uuid());
        $foreignMovement = $ledger->record($other, $otherWarehouse, $otherUnits['piece'], '9', (string) Str::uuid());

        foreach ([
            [$actor, $otherWarehouse, $item, 404],
            [$actor, $warehouse, $otherItem, 404],
            [$staff, $warehouse, $item, 403],
            [$inactive, $warehouse, $item, 403],
        ] as [$user, $targetWarehouse, $targetItem, $status]) {
            $this->assertStockAccessDenied(fn () => $ledger->stockAt($user, $targetWarehouse, $targetItem), $status);
        }
        $bounded = $ledger->stockAt($actor, $warehouse, $item, 10, $foreignMovement->id);
        $this->assertSame(3, $bounded['quantity_base_units']);
        $this->assertSame([(int) $ownMovement->id], array_column($bounded['movements'], 'id'));
        $this->assertInvalid(fn () => $ledger->stockAt($actor, $warehouse, $item, 101), 'page_size');
        $this->assertInvalid(fn () => $ledger->stockAt($actor, $warehouse, $item, 10, 0), 'before_movement_id');

        app()->instance('currentCompanyId', $other->company_id);
        try {
            $this->assertStockAccessDenied(fn () => $ledger->stockAt($actor, $warehouse, $item), 403);
            $this->assertStockAccessDenied(fn () => $ledger->record($actor, $warehouse, $units['piece'], '5', (string) Str::uuid()), 403);
        } finally {
            app()->forgetInstance('currentCompanyId');
        }
        Company::query()->whereKey($actor->company_id)->update(['company_status' => 'suspended']);
        $this->assertStockAccessDenied(fn () => $ledger->stockAt($actor, $warehouse, $item), 403);
        $this->assertStockAccessDenied(fn () => $ledger->record($actor, $warehouse, $units['piece'], '5', (string) Str::uuid()), 403);
        $this->assertDatabaseHas('distribution_stock_balances', [
            'company_id' => $actor->company_id, 'warehouse_id' => $warehouse, 'item_id' => $item, 'quantity_base_units' => 3,
        ]);
        $this->assertDatabaseCount('distribution_stock_movements', 2);
    }

    public function test_transfer_moves_exact_stock_once_and_replays_both_original_movements(): void
    {
        [$actor, $source, $item, $units] = $this->tenant('TRANSFER-ONE');
        $destination = DB::table('distribution_warehouses')->insertGetId([
            'company_id' => $actor->company_id, 'code' => 'OTHER', 'name' => 'Synthetic destination',
        ]);
        $ledger = new DistributionStockLedger;
        $ledger->record($actor, $source, $units['carton'], '2', (string) Str::uuid());
        $key = (string) Str::uuid();

        $result = $ledger->transfer($actor, $source, $destination, $units['carton'], '1.25', $key);
        $this->assertSame(-30, $result['debit']->delta_base_units);
        $this->assertSame(30, $result['credit']->delta_base_units);
        $this->assertSame(18, $ledger->stockAt($actor, $source, $item)['quantity_base_units']);
        $this->assertSame(30, $ledger->stockAt($actor, $destination, $item)['quantity_base_units']);

        DB::table('distribution_item_units')->where('id', $units['carton'])->update(['base_units_per_unit' => 48]);
        $retry = $ledger->transfer($actor, $source, $destination, $units['carton'], '1.2500', strtoupper($key));
        $this->assertTrue($result['debit']->is($retry['debit']));
        $this->assertTrue($result['credit']->is($retry['credit']));
        $this->assertSame(24, $retry['credit']->base_units_per_unit);
        $this->assertInvalid(fn () => $ledger->transfer($actor, $source, $destination, $units['carton'], '1', $key), 'request_key');
        $this->assertInvalid(fn () => $ledger->transfer($actor, $destination, $source, $units['carton'], '1.25', $key), 'request_key');
        $this->assertDatabaseCount('distribution_stock_transfers', 1);
        $this->assertDatabaseCount('distribution_stock_movements', 3);
        $this->assertSame(18, $ledger->stockAt($actor, $source, $item)['quantity_base_units']);
        $this->assertSame(30, $ledger->stockAt($actor, $destination, $item)['quantity_base_units']);
    }

    public function test_transfer_checks_tenancy_and_rolls_back_when_either_side_cannot_post(): void
    {
        [$actor, $source, $item, $units] = $this->tenant('TRANSFER-TWO');
        [, $otherWarehouse, , $otherUnits] = $this->tenant('TRANSFER-THREE');
        $destination = DB::table('distribution_warehouses')->insertGetId([
            'company_id' => $actor->company_id, 'code' => 'OTHER', 'name' => 'Synthetic destination',
        ]);
        $ledger = new DistributionStockLedger;
        $ledger->record($actor, $source, $units['piece'], '3', (string) Str::uuid());
        $key = (string) Str::uuid();

        $this->assertInvalid(fn () => $ledger->transfer($actor, $source, $source, $units['piece'], '1', $key), 'destination_warehouse_id');
        $this->assertInvalid(fn () => $ledger->transfer($actor, $source, $destination, $units['piece'], '-1', $key), 'quantity');
        $this->assertInvalid(fn () => $ledger->transfer($actor, $source, $destination, $units['piece'], '0.4', $key), 'quantity');
        $this->assertInvalid(fn () => $ledger->transfer($actor, $source, $destination, $units['piece'], '4', $key), 'quantity');
        $this->assertStockAccessDenied(fn () => $ledger->transfer($actor, $source, $otherWarehouse, $units['piece'], '1', $key), 404);
        $this->assertStockAccessDenied(fn () => $ledger->transfer($actor, $source, $destination, $otherUnits['piece'], '1', $key), 404);

        // The source can post but the destination would overflow exact base units.
        $destinationKey = ['company_id' => $actor->company_id, 'warehouse_id' => $destination, 'item_id' => $item];
        DB::table('distribution_stock_balances')->insert($destinationKey + ['quantity_base_units' => PHP_INT_MAX]);
        $this->assertInvalid(fn () => $ledger->transfer($actor, $source, $destination, $units['piece'], '1', $key), 'quantity');
        $this->assertSame(3, $ledger->stockAt($actor, $source, $item)['quantity_base_units']);
        $this->assertSame(PHP_INT_MAX, $ledger->stockAt($actor, $destination, $item)['quantity_base_units']);
        $this->assertDatabaseCount('distribution_stock_transfers', 0);
        $this->assertDatabaseCount('distribution_stock_movements', 1);

        DB::table('distribution_stock_balances')->where($destinationKey)->delete();
        $ledger->transfer($actor, $source, $destination, $units['piece'], '1', $key);
        $this->assertSame(2, $ledger->stockAt($actor, $source, $item)['quantity_base_units']);
        $this->assertSame(1, $ledger->stockAt($actor, $destination, $item)['quantity_base_units']);
    }

    private function assertStockAccessDenied(callable $read, int $status): void
    {
        try {
            $read();
            $this->fail('An unauthorized stock read succeeded.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    private function tenant(string $code): array
    {
        $company = Company::create([
            'name' => 'Synthetic distribution '.$code, 'ntn' => 'SYNTH-'.$code,
            'product_type' => 'di', 'status' => 'approved', 'company_status' => 'active',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'role' => 'company_admin', 'is_active' => true]);
        $warehouse = DB::table('distribution_warehouses')->insertGetId([
            'company_id' => $company->id, 'code' => 'MAIN', 'name' => 'Synthetic warehouse',
        ]);
        $item = DB::table('distribution_items')->insertGetId([
            'company_id' => $company->id, 'sku' => 'ITEM-01', 'name' => 'Synthetic item', 'base_unit' => 'piece',
        ]);
        $units = [];
        foreach (['piece' => 1, 'pack' => 6, 'carton' => 24] as $unit => $factor) {
            $units[$unit] = DB::table('distribution_item_units')->insertGetId([
                'company_id' => $company->id, 'item_id' => $item, 'code' => $unit, 'base_units_per_unit' => $factor,
            ]);
        }

        return [$actor, $warehouse, $item, $units];
    }

    private function assertInvalid(callable $operation, string $field): void
    {
        try {
            $operation();
            $this->fail('An invalid movement was recorded.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }
}
