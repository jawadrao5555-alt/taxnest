<?php

namespace App\Services;

use App\Models\PosDayCloseReport;
use App\Models\PosProduct;
use App\Models\PosTransaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Business-day accounting. Aggregate retention never creates a recoverable bill or opts into support copies. */
class PosFinancialHistory
{
    public static function stream(PosTransaction $bill): string
    {
        if ($bill->pra_status === 'exempt_internal') return 'exempt';
        if ($bill->invoice_mode === 'local' || $bill->pra_status === 'local') return 'local';
        return $bill->pra_status !== null || $bill->pra_invoice_number !== null ? 'pra' : 'local';
    }

    private static function zero(): array
    {
        return ['sales' => 0, 'returns' => 0, 'gross' => 0, 'returned' => 0, 'net' => 0, 'tax' => 0, 'discount' => 0, 'base' => 0];
    }

    private static function add(array &$into, array $values): void
    {
        foreach (self::zero() as $key => $_) $into[$key] = round(($into[$key] ?? 0) + ($values[$key] ?? 0), 2);
    }

    private static function money(mixed $v): int { return (int) round((float) $v * 100); }

    /** The query caller supplies already authorized rows. Never reads another company's product master. */
    public static function groups(Collection $bills): Collection
    {
        if ($bills->isEmpty()) return collect();
        $bills = new \Illuminate\Database\Eloquent\Collection($bills->all());
        $bills->loadMissing('items');
        $products = collect();
        if (Schema::hasTable('pos_products')) {
            foreach ($bills->groupBy('company_id') as $companyId => $companyBills) {
                $ids = $companyBills->flatMap(fn ($b) => $b->items->where('item_type', 'product')->pluck('item_id'))->filter()->unique();
                foreach (PosProduct::where('company_id', $companyId)->whereIn('id', $ids)->get() as $p) $products[$companyId . ':' . $p->id] = $p;
            }
        }
        $groups = [];
        foreach ($bills as $bill) {
            $stage = $bill->status !== 'completed' ? 'draft' : ($bill->invoice_mode === 'local' ? 'provisional' : 'final');
            $scope = ['company_id' => (int) $bill->company_id, 'branch_id' => $bill->branch_id,
                'business_date' => $bill->business_date ?: $bill->created_at?->toDateString(),
                'created_by' => $bill->created_by, 'stream' => self::stream($bill), 'stage' => $stage,
                'payment_method' => $bill->payment_method ?: 'other'];
            if (!$scope['business_date']) continue;
            $key = json_encode($scope);
            $groups[$key] ??= $scope + ['totals' => self::zero(), 'products' => []];
            $sign = $bill->transaction_type === 'return' ? -1 : 1;
            $amount = (float) $bill->total_amount;
            self::add($groups[$key]['totals'], ['sales' => $sign > 0 ? 1 : 0, 'returns' => $sign < 0 ? 1 : 0,
                'gross' => $sign > 0 ? $amount : 0, 'returned' => $sign < 0 ? $amount : 0,
                'net' => $sign * $amount, 'tax' => $sign * (float) $bill->tax_amount,
                'base' => $sign * ($amount - (float) $bill->tax_amount), 'discount' => $sign * ((float) $bill->discount_amount + (float) $bill->items->sum('item_discount_amount') + (float) $bill->items->sum('promotion_discount'))]);
            if (array_key_exists('delivery_charges',$bill->getAttributes())) {
                $groups[$key]['totals']['delivery']=round(($groups[$key]['totals']['delivery'] ?? 0)+$sign*(float)$bill->delivery_charges,2);
            }
            $orderType = in_array($bill->order_type, ['delivery', 'dine_in', 'takeaway', 'counter'], true)
                ? $bill->order_type : 'counter';
            $groups[$key]['totals']['order_types'][$orderType] ??= self::zero();
            self::add($groups[$key]['totals']['order_types'][$orderType], [
                'sales' => $sign > 0 ? 1 : 0, 'net' => $sign * $amount,
                'tax' => $sign * (float) $bill->tax_amount,
            ]);
            $weights = $bill->items->map(fn ($i) => max(0, self::money($i->subtotal)))->all();
            $discounts = PosDealAllocation::cents(self::money($bill->discount_amount), $weights);
            $lineTotal = 0; $lineTax = 0;
            foreach ($bill->items->values() as $index => $item) {
                $snapshot = $item->deal_snapshot;
                if (PosDealAllocation::supported($snapshot) && collect($snapshot)->every(fn ($c) => isset($c['allocation']))) {
                    foreach ($snapshot as $component) {
                        $a = $component['allocation'];
                        $base = (float) ($a['taxable_base'] ?? 0) + (float) ($a['exempt_base'] ?? 0);
                        $tax = (float) ($a['tax'] ?? 0);
                        $row = ['product_id' => $component['product_id'] ?? null, 'name' => $component['name'] ?? 'Deal component',
                            'category' => $component['category'] ?? 'Uncategorized', 'size' => $component['size'] ?? '',
                            'channel' => 'deal component', 'basis' => 'frozen',
                            'qty' => $sign * (float) $item->quantity * (float) ($component['qty'] ?? 1),
                            'base' => $sign * $base, 'tax' => $sign * $tax, 'net' => $sign * ($base + $tax)];
                        self::addProduct($groups[$key]['products'], $row);
                        $lineTotal += self::money($base + $tax); $lineTax += self::money($tax);
                    }
                    continue; // The bundle parent is never added as a second sale.
                }
                $master = $products[$bill->company_id . ':' . $item->item_id] ?? null;
                $facts = $item->reporting_snapshot ?? [];
                $tax = (float) $item->tax_amount;
                $base = $item->taxable_base !== null && $item->exempt_base !== null
                    ? (float) $item->taxable_base + (float) $item->exempt_base
                    : (float) $item->subtotal - ($discounts[$index] ?? 0) / 100 - ($bill->tax_inclusive ? $tax : 0);
                $row = ['product_id' => $item->item_id, 'name' => $item->item_name,
                    'category' => $facts['category'] ?? ($item->item_type === 'product' ? ($master?->category ?: 'Uncategorized') : ($item->item_type === 'deal' ? 'Legacy deals' : 'Other')),
                    'size' => $facts['size'] ?? ($master->size ?? ''), 'channel' => $item->item_type === 'deal' ? 'legacy bundle' : 'standalone',
                    'basis' => $facts ? 'frozen' : 'legacy labels', 'qty' => $sign * (float) $item->quantity,
                    'base' => $sign * $base, 'tax' => $sign * $tax, 'net' => $sign * ($base + $tax)];
                self::addProduct($groups[$key]['products'], $row);
                $lineTotal += self::money($base + $tax); $lineTax += self::money($tax);
            }
            // Header rounding, delivery charges and legacy unallocated differences stay explicit.
            $gap = self::money($amount) - $lineTotal - self::money($bill->delivery_charges ?? 0);
            $taxGap = self::money($bill->tax_amount) - $lineTax;
            if ($gap || $taxGap) self::addProduct($groups[$key]['products'], [
                'product_id' => null, 'name' => 'Rounding / legacy difference', 'category' => 'Reconciliation', 'size' => '',
                'channel' => 'adjustment', 'basis' => 'header difference', 'qty' => 0,
                'base' => $sign * ($gap - $taxGap) / 100, 'tax' => $sign * $taxGap / 100, 'net' => $sign * $gap / 100,
            ]);
        }
        return collect(array_values($groups))->map(function ($g) { $g['products'] = array_values($g['products']); return $g; });
    }

    private static function addProduct(array &$products, array $row): void
    {
        $key = json_encode(array_intersect_key($row, array_flip(['product_id', 'name', 'category', 'size', 'channel', 'basis'])));
        if (!isset($products[$key])) { $products[$key] = $row; return; }
        foreach (['qty', 'base', 'tax', 'net'] as $field) $products[$key][$field] = round($products[$key][$field] + $row[$field], $field === 'qty' ? 4 : 2);
    }

    /** Must be immediately followed by deletion of these rows in the SAME locked transaction. */
    public static function captureDeleted(Collection $bills, ?int $reportId, string $source): void
    {
        if (!Schema::hasTable('pos_deleted_history_totals') || $bills->isEmpty()) return;
        if (DB::transactionLevel() < 1) throw new \LogicException('History capture requires the deletion transaction.');
        foreach (self::groups($bills) as $group) {
            DB::table('pos_deleted_history_totals')->insert(array_merge($group, [
                'totals' => json_encode($group['totals'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'products' => json_encode($group['products'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'dayclose_report_id' => $reportId, 'source' => $source, 'captured_at' => now(),
            ]));
        }
    }

    public static function report(int $companyId, string $from, string $to, string $tab, mixed $cashier, ?User $user, callable $scopeLive): array
    {
        return self::consistentReportRead(fn () => self::readReport($companyId, $from, $to, $tab, $cashier, $user, $scopeLive));
    }

    /** Keep every read of a single accounting summary on the same snapshot. */
    public static function consistentReportRead(callable $read): mixed
    {
        $db = DB::connection();
        if ($db->transactionLevel() !== 0) {
            return $read();
        }

        // Day close can move final bills into retained aggregates in a single
        // transaction. Read both sources from one snapshot to avoid seeing
        // the same bill in both sets (or in neither) during that move.
        $driver = $db->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return $db->transaction(function () use ($db, $driver, $read) {
            if ($driver === 'pgsql') {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            return $read();
        });
    }

    private static function readReport(int $companyId, string $from, string $to, string $tab, mixed $cashier, ?User $user, callable $scopeLive): array
    {
        $live = PosTransaction::withoutGlobalScope('hide_archived')->where('company_id', $companyId)->where('status', 'completed')
            ->whereBetween('business_date', [$from, $to])->tap($scopeLive)->with('items')->reorder();
        $retained = null;
        $hasRetained = Schema::hasTable('pos_deleted_history_totals');
        if ($hasRetained) {
            $retained = DB::table('pos_deleted_history_totals')->where('company_id', $companyId)->whereBetween('business_date', [$from, $to]);
            app(BranchContextService::class)->applyToQuery($retained);
            if ($tab !== 'combined') $retained->where(function ($w) use ($tab, $user) {
                $w->where('stream', $tab);
                if ($user && $user->posBillingScopeIsDerived() && in_array($tab, ['pra', 'local'], true)) $w->orWhere('created_by', $user->id);
            });
            if ($cashier && $cashier !== 'all') $retained->where('created_by', $cashier);
        }

        $liveCount = $retainedCount = 0;
        $groups = function () use ($live, $retained, &$liveCount, &$retainedCount) {
            foreach ($live->lazyById(250)->chunk(250) as $batch) {
                $liveCount += $batch->count();
                yield from self::groups($batch->collect());
            }
            if ($retained !== null) {
                foreach ($retained->lazyById(250) as $retainedRow) {
                    $row = (array) $retainedRow;
                    $row['totals'] = json_decode($retainedRow->totals, true, flags: JSON_THROW_ON_ERROR);
                    $row['products'] = json_decode($retainedRow->products, true, flags: JSON_THROW_ON_ERROR);
                    if (!is_array($row['totals']) || !is_array($row['products'])) {
                        throw new \UnexpectedValueException('Retained POS totals or product breakdown are unreadable.');
                    }
                    $retainedCount += (int) ($row['totals']['sales'] ?? 0);
                    yield $row;
                }
            }
        };

        $summary = self::zero(); $provisional = self::zero(); $daily = []; $payments = []; $cashiers = []; $products = []; $orderTypes = []; $streams = []; $delivery = 0; $deliveryKnown = true;
        foreach ($groups() as $g) {
            if ($g['stage'] !== 'final') { self::add($provisional, $g['totals']); continue; }
            self::add($summary, $g['totals']);
            $streams[$g['stream']] ??= self::zero(); self::add($streams[$g['stream']],$g['totals']);
            $deliveryKnown=$deliveryKnown && array_key_exists('delivery',$g['totals']);
            $delivery+=$g['totals']['delivery'] ?? 0;

            $date = $g['business_date']; $payment = $g['payment_method']; $creator = $g['created_by'] ?? 0;
            $daily[$date] ??= self::zero(); $payments[$payment] ??= self::zero(); $cashiers[$creator] ??= self::zero();
            self::add($daily[$date], $g['totals']); self::add($payments[$payment], $g['totals']); self::add($cashiers[$creator], $g['totals']);
            // Old snapshots cannot reveal the original order type. Keep their
            // known amount explicit instead of assigning it to Delivery/Counter.
            foreach (($g['totals']['order_types'] ?? ['unknown' => $g['totals']]) as $type => $totals) {
                $orderTypes[$type] ??= self::zero();
                self::add($orderTypes[$type], $totals);
            }
            foreach ($g['products'] as $row) self::addProduct($products, $row);
        }
        ksort($daily);
        // Older deletions cannot be reconstructed. Report their evidence separately,
        // never inject whole-company Z totals into a cashier/product-filtered total.
        $gaps = [];
        if ((in_array($tab, ['local', 'combined'], true) || ($user && $user->posBillingScopeIsDerived()))
            && Schema::hasTable('pos_day_close_reports') && Schema::hasColumn('pos_day_close_reports', 'deleted_final_count')) {
            $q = PosDayCloseReport::where('company_id', $companyId)->whereBetween('report_date', [$from, $to])
                ->where(fn ($w) => $w->where('deleted_final_count', '>', 0)->orWhere('deleted_provisional_count', '>', 0));
            $branch = app(BranchContextService::class)->getActiveBranchId();
            if ($branch !== null && Schema::hasColumn('pos_day_close_reports', 'branch_id')) $q->whereIn('branch_id', [$branch, 0]);
            foreach ($q->lazyById(250) as $z) {
                $captured = $hasRetained ? DB::table('pos_deleted_history_totals')
                    ->where('company_id', $companyId)->where('dayclose_report_id', $z->id)->lazyById(250)
                    ->sum(fn ($r) => (int) (json_decode($r->totals, true, flags: JSON_THROW_ON_ERROR)['sales'] ?? 0)) : 0;
                if ($captured < (int) $z->deleted_final_count + (int) $z->deleted_provisional_count) $gaps[] = [
                    'date' => $z->report_date->toDateString(), 'id' => $z->id, 'number' => $z->report_number,
                    'reason' => 'Older deleted detail / breakdown unavailable; retained Z report is separate evidence.',
                ];
            }
        }
        return ['from' => $from, 'to' => $to, 'tab' => $tab, 'summary' => $summary, 'provisional' => $provisional,
            'daily' => $daily, 'payments' => $payments, 'cashiers' => $cashiers, 'products' => array_values($products), 'order_types' => $orderTypes, 'streams'=>$streams, 'delivery'=>$deliveryKnown ? round($delivery,2):null,
            'retained_count' => $retainedCount, 'live_count' => $liveCount,
            'gaps' => $gaps, 'complete' => !$gaps];
    }
}
