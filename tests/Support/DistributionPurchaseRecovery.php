<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Supplier;
use App\Models\User;
use App\Services\DistributionPurchasing;
use App\Services\DistributionStockLedger;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class DistributionPurchaseRecovery
{
    public static function verify(User $actor, int $warehouse, int $item, int $piece): void
    {
        $tenant = ['company_id' => $actor->company_id];
        $supplier = Supplier::create($tenant + ['name' => 'Synthetic recovery', 'is_active' => true]);
        $service = app(DistributionPurchasing::class);
        $stock = fn () => app(DistributionStockLedger::class)->stockAt($actor, $warehouse, $item)['quantity_base_units'];
        $opening = $stock();
        $moves = fn () => DB::table('distribution_stock_movements')->where($tenant)->count();
        $initialMoves = $moves();
        $documents = fn () => DB::table('distribution_purchase_documents')->where($tenant)->where('supplier_id', $supplier->id);
        $po = $service->order($actor, $supplier->id, $warehouse, $piece, '5', 125, 'PKR', 'PO-R', (string) Str::uuid());

        // Interrupt each posting after the stock movement and document SQL, before commit.
        $interrupt = false;
        $failure = new RuntimeException('Synthetic document interruption');
        DB::listen(static function (QueryExecuted $query) use (&$interrupt, $failure): void {
            if ($interrupt && preg_match('/^insert into [`"]distribution_purchase_documents[`"]/i', $query->sql)) {
                $interrupt = false;
                throw $failure;
            }
        });
        $reconcile = function (int $count, int $delta) use ($service, $actor, $supplier, $stock, $opening, $moves, $initialMoves, $documents): void {
            Assert::assertSame($count + 1, $documents()->count());
            Assert::assertSame($initialMoves + $count, $moves());
            Assert::assertSame($opening + $delta, $stock());
            Assert::assertSame((string) ($delta * 125), $service->payableMinor($actor, $supplier->id, 'PKR'));
            Assert::assertSame($delta * 125, (int) $documents()->sum('payable_minor'));
        };
        $recover = function (callable $post, int $count, int $before, int $after) use (&$interrupt, $failure, $reconcile): object {
            $interrupt = true;
            try {
                $post();
                Assert::fail('The document insert was not interrupted');
            } catch (RuntimeException $caught) {
                Assert::assertSame($failure, $caught);
            }
            $reconcile($count, $before);
            $saved = $post();
            Assert::assertSame($saved->id, $post()->id);
            Assert::assertSame($saved->movement_id, $post()->movement_id);
            $reconcile($count + 1, $after);
            return $saved;
        };
        $invoiceKey = (string) Str::uuid();
        $invoice = $recover(fn () => $service->receive($actor, $po->id, '5', '1', null, 500, 'INV-R', $invoiceKey), 0, 0, 4);
        $creditKey = (string) Str::uuid();
        $credit = $recover(fn () => $service->credit($actor, $invoice->id, 2, 250, 'CR-R', $creditKey), 1, 4, 2);
        Assert::assertSame($invoice->id, $credit->parent_id);
        Assert::assertSame(1, (int) $invoice->damaged_units);
    }
}
