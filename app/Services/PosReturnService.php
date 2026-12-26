<?php

namespace App\Services;

use App\Models\Company;
use App\Models\InventoryMovement;
use App\Models\PosProduct;
use App\Models\PosTransaction;
use App\Models\PosTransactionItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * PRA POS Return / Credit-Note processing (Task 570; extracted to a shared
 * service in Task 586 so the manual return form AND the rider auto-return
 * both run the exact same math and guards).
 *
 * Invariants carried over unchanged from the manual flow:
 *  - Parent re-fetched UNDER LOCK; concurrent returns serialize (over-return
 *    guard via returned_quantity on the parent lines).
 *  - Return rows store POSITIVE amounts (FBR convention); PraIntegrationService
 *    flips to InvoiceType=3 + RefUSIN at submit time.
 *  - Bill-level discount share prorated and capped across partial returns.
 *  - PRA whole-rupee refund total; tax-inclusive parents keep menu-money
 *    header semantics.
 *  - Stock restored ONLY for products the original sale actually deducted
 *    (inventory_movements TYPE_SALE symmetry guard) + pos_products mirror.
 *  - Only parents with a PRA fiscal number queue a credit note ('pending');
 *    everything else stays a local return (pra_status NULL).
 *
 * Task 586 additions (rider auto-return path):
 *  - wastage: returned goods were spoiled — stock restore is SKIPPED and the
 *    return row carries is_wastage=1 for future reporting.
 *
 * Task 678 (counter-sale returns, both streams): local parents are returnable
 * on EVERY path now — the return mirrors the parent's stream exactly (local
 * triple ↔ local triple; reporting-OFF final ↔ mode 'pra' + NULL status) and
 * non-PRA parents never attempt a PRA submission. The old allow_provisional
 * opt is inert (kept for caller compatibility).
 */
class PosReturnService
{
    /**
     * Which parent bills can be returned: ANY completed final — PRA stream OR
     * local stream (Task 678: counter-sale returns work for both; a local
     * parent simply produces a local-stream return that is never reported).
     * Returns of returns never; non-completed (held/provisional-in-progress)
     * bills keep their existing delete flow.
     * (Single source of truth — PosReturnController::returnableReason delegates here.)
     */
    public static function returnableReason(PosTransaction $txn, bool $hotelCredit = false): ?string
    {
        if ($txn->hotel_money_from_folio && !$hotelCredit) return 'hotel_credit_required';
        if (($txn->transaction_type ?? 'sale') === 'return') {
            return 'return_of_return';
        }
        if ($txn->status !== 'completed') {
            return 'not_completed';
        }
        // Owner rule (14 Aug 2026): day close = hisaab settled. Once the
        // bill's business day has a Z-report, no returns from ANY entry
        // point (list/detail/form/quick-return/rider all funnel here).
        if (self::dayClosed($txn)) {
            return 'day_closed';
        }
        return null;
    }

    /**
     * Has this bill's business day already been closed (Z-report exists)?
     * business_date is a raw 'Y-m-d' string (no cast — see PosBusinessDay);
     * pre-migration rows fall back to the created_at calendar date.
     */
    public static function dayClosed(PosTransaction $txn): bool
    {
        $date = null;
        if (Schema::hasColumn('pos_transactions', 'business_date')) {
            $date = $txn->business_date;
        }
        $date = $date ?: optional($txn->created_at)->format('Y-m-d');
        if (!$date) {
            return false;
        }
        try {
            // whereDate: pos_day_close_reports is tiny (one row/day/company)
            // and the date-cast column may carry a time part on some drivers.
            // Task 1360: the close is PER BRANCH — this bill is frozen only by
            // its OWN branch's Z-report (plus any company-wide one, which is
            // what a branch-less shop and all pre-branch history produce).
            // Without this, Gulberg's close would block returns on Main Shop's
            // still-open bills.
            $branchKey = \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'branch_id')
                ? \App\Models\PosDayCloseReport::branchKey($txn->branch_id ? (int) $txn->branch_id : null)
                : null;

            return \App\Models\PosDayCloseReport::where('company_id', $txn->company_id)
                ->when($branchKey !== null && \Illuminate\Support\Facades\Schema::hasColumn('pos_day_close_reports', 'branch_id'),
                    fn ($q) => $q->whereIn('branch_id', array_unique([$branchKey, \App\Models\PosDayCloseReport::NO_BRANCH])))
                ->whereDate('report_date', $date)->exists();
        } catch (\Throwable $e) {
            // Prod schema drift — never block/500 the bills list over this.
            return false;
        }
    }

    /** Any return bill already created against this parent (partial or full). */
    public static function hasExistingReturn(PosTransaction $txn): bool
    {
        return PosTransaction::withoutGlobalScope('hide_archived')
            ->where('company_id', $txn->company_id)
            ->where('parent_transaction_id', $txn->id)
            ->where('transaction_type', 'return')
            ->exists();
    }

    /**
     * Create a return bill (credit note) against $originalId.
     *
     * @param array|null $items  [['item_id' => parent line id, 'return_qty' => qty], ...]
     *                           NULL = FULL return of every line's remaining
     *                           quantity (computed under the same lock).
     * @param string $refundMethod 'cash' | 'card'
     * @param array $opts  wastage: bool (skip stock restore + flag row),
     *                     allow_provisional: bool (LEGACY, Task 586 rider path
     *                     — inert since Task 678 made local parents returnable
     *                     everywhere; kept so existing callers don't break).
     *
     * @return array ['error' => msg] | ['return' => PosTransaction,
     *               'praEligible' => bool, 'company' => Company]
     */
    public static function createReturn(int $companyId, int $originalId, ?array $items, string $refundMethod, ?int $userId, array $opts = []): array
    {
        $hotelCredit = (bool) ($opts['hotel_credit_note'] ?? false);
        $wastage = (bool) ($opts['wastage'] ?? false);
        $expiryHours = isset($opts['expiry_hours']) ? (int) $opts['expiry_hours'] : null;

        return DB::transaction(function () use ($companyId, $originalId, $items, $refundMethod, $userId, $wastage, $expiryHours, $hotelCredit) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork($companyId);
            // Re-fetch UNDER LOCK — concurrent returns of the same bill must
            // serialize here or both see the same remaining quantities and
            // double-refund/double-restock.
            $original = PosTransaction::withoutGlobalScope('hide_archived')
                ->where('company_id', $companyId)
                ->lockForUpdate()->findOrFail($originalId);
            abort_if($original->offline_rider_claim !== null, 409, PosOfflineRider::WAIT);
            $original->load('items');

            $reason = self::returnableReason($original, $hotelCredit);
            if ($reason !== null) {
                return ['error' => __('pos.return_not_allowed_' . $reason)];
            }
            // Stream mirroring (Task 678): a 'local' parent (L-series triple)
            // produces a local-triple return; a reporting-OFF final (mode
            // pra/NULL + NULL status) produces the SAME category (pra_status
            // NULL — never stamped 'local'). Only real PRA parents may report.
            $localParent = ($original->invoice_mode === 'local' || $original->pra_status === 'local');

            // NULL items = full return: every line's remaining quantity,
            // computed under this same lock (race-free).
            if ($items === null) {
                $items = $original->items->map(fn ($it) => [
                    'item_id' => $it->id,
                    'return_qty' => round((float) $it->quantity - (float) ($it->returned_quantity ?? 0), 3),
                ])->all();
            }

            $taxInclusive = (bool) ($original->tax_inclusive ?? false);
            $allocatedBill = $original->items->contains(fn ($line) => PosDealAllocation::supported($line->deal_snapshot) || !empty($line->promotion_snapshot));
            $originalLineSum = (float) $original->items->sum('subtotal');
            $allocatedNet = $allocatedDiscount = $allocatedExempt = $allocatedBase = 0.0;

            $lineSum = 0.0;   // Σ prorated item subtotals (menu money on inclusive bills)
            $taxSum = 0.0;    // Σ prorated item tax
            $exemptSum = 0.0; // Σ prorated exempt-line subtotals (taxable/exempt split)
            $returnItems = [];
            $stockReturnItems = [];

            foreach ($items as $row) {
                $qty = (float) $row['return_qty'];
                if ($qty <= 0) {
                    continue;
                }
                $orig = $original->items->firstWhere('id', (int) $row['item_id']);
                if (!$orig) {
                    continue;
                }
                $remaining = round((float) $orig->quantity - (float) ($orig->returned_quantity ?? 0), 3);
                if ($qty > $remaining + 0.0005) {
                    return ['error' => __('pos.return_over_qty', ['item' => $orig->item_name, 'qty' => rtrim(rtrim(number_format($remaining, 3), '0'), '.')])];
                }
                $ratio = $qty / max((float) $orig->quantity, 0.001);
                $sub = round((float) $orig->subtotal * $ratio, 2);
                $tax = round((float) ($orig->tax_amount ?? 0) * $ratio, 2);
                $itemDisc = round((float) ($orig->item_discount_amount ?? 0) * $ratio, 2);
                if ($hotelCredit) {
                    $previousItems = PosTransactionItem::where('parent_item_id', $orig->id)
                        ->whereIn('transaction_id', PosTransaction::withoutGlobalScope('hide_archived')
                            ->where('company_id', $companyId)->where('parent_transaction_id', $original->id)
                            ->where('transaction_type', 'return')->select('id'))->get();
                    $finalLine = abs($qty - $remaining) < 0.0000001;
                    $subRemaining = max(0, round((float) $orig->subtotal - (float) $previousItems->sum('subtotal'), 2));
                    $taxRemaining = max(0, round((float) $orig->tax_amount - (float) $previousItems->sum('tax_amount'), 2));
                    $discRemaining = max(0, round((float) $orig->item_discount_amount - (float) $previousItems->sum('item_discount_amount'), 2));
                    $sub = $finalLine ? $subRemaining : min($sub, $subRemaining);
                    $tax = $finalLine ? $taxRemaining : min($tax, $taxRemaining);
                    $itemDisc = $finalLine ? $discRemaining : min($itemDisc, $discRemaining);
                }

                $soldQty = (float) $orig->quantity;
                $beforeQty = (float) ($orig->returned_quantity ?? 0);
                $promoDisc = (round((float) $orig->promotion_discount * 100 * min(1, ($beforeQty + $qty) / $soldQty))
                    - round((float) $orig->promotion_discount * 100 * min(1, $beforeQty / $soldQty))) / 100;
                $returnSnapshot = null;
                if ($allocatedBill) {
                    $soldQty = (float) $orig->quantity;
                    $beforeQty = (float) ($orig->returned_quantity ?? 0);
                    $slice = static fn (float $amount) => (round($amount * 100 * min(1, ($beforeQty + $qty) / $soldQty))
                        - round($amount * 100 * min(1, $beforeQty / $soldQty))) / 100;
                    $sub = $slice((float) $orig->subtotal);
                    $tax = $slice((float) $orig->tax_amount);
                    $itemDisc = $slice((float) ($orig->item_discount_amount ?? 0));
                    if (PosDealAllocation::supported($orig->deal_snapshot)) {
                        $returnSnapshot = PosDealAllocation::returnSlice($orig->deal_snapshot, $soldQty, $beforeQty, $qty);
                        $sub = PosDealAllocation::sum($returnSnapshot, 'subtotal');
                        $tax = PosDealAllocation::sum($returnSnapshot, 'tax');
                        $ownDiscount = PosDealAllocation::sum($returnSnapshot, 'discount');
                        $ownExempt = PosDealAllocation::sum($returnSnapshot, 'exempt_base');
                        $ownNet = PosDealAllocation::sum($returnSnapshot, 'total');
                    } else {
                        $fullDiscount = $orig->allocated_discount ?? ($originalLineSum > 0 ? round((float) $original->discount_amount * (float) $orig->subtotal / $originalLineSum, 2) : 0);
                        $ownDiscount = $slice($fullDiscount);
                        $ownExempt = $orig->is_tax_exempt ? $sub - $ownDiscount : 0;
                        $ownNet = $sub - $ownDiscount + ($taxInclusive ? 0 : $tax);
                        if ($taxInclusive && !$orig->is_tax_exempt && (float) $original->tax_menu_rate > 0) {
                            $ownNet = round(($sub - $ownDiscount) * 100 / (100 + (float) $original->tax_menu_rate), 2) + $tax;
                        }
                    }
                    $allocatedNet += $ownNet;
                    $allocatedDiscount += $ownDiscount;
                    $allocatedExempt += $ownExempt;
                    $allocatedBase += $ownNet - $tax + $ownDiscount;
                }

                $lineSum += $sub;
                $taxSum += $tax;
                if ($orig->is_tax_exempt) {
                    $exemptSum += $sub;
                }

                $disposition = $wastage
                    ? RecipeInventoryService::DISPOSITION_WASTAGE
                    : RecipeInventoryService::normalizeDisposition($row['disposition'] ?? null);

                $returnItems[] = [
                    // Only slice facts frozen on the original sale. Legacy nulls remain null.
                    ...(!$allocatedBill && $orig->taxable_base !== null && $orig->exempt_base !== null
                        && Schema::hasColumn('pos_transaction_items', 'taxable_base') ? [
                        'taxable_base' => (round((float)$orig->taxable_base * 100 * min(1, ($beforeQty+$qty)/$soldQty)) - round((float)$orig->taxable_base * 100 * min(1, $beforeQty/$soldQty))) / 100,
                        'exempt_base' => (round((float)$orig->exempt_base * 100 * min(1, ($beforeQty+$qty)/$soldQty)) - round((float)$orig->exempt_base * 100 * min(1, $beforeQty/$soldQty))) / 100,
                    ] : []),
                    'parent_item_id' => $orig->id,
                    'item_type' => $orig->item_type,
                    'item_id' => $orig->item_id,
                    'item_name' => $orig->item_name,
                    ...(Schema::hasColumn('pos_transaction_items', 'deal_snapshot') ? ['deal_snapshot' => $returnSnapshot ?? $orig->deal_snapshot] : []),
                    ...(Schema::hasColumn('pos_transaction_items', 'reporting_snapshot') ? ['reporting_snapshot' => $orig->reporting_snapshot] : []),
                    ...($returnSnapshot && Schema::hasColumn('pos_transaction_items', 'taxable_base') ? [
                        'taxable_base' => PosDealAllocation::sum($returnSnapshot, 'taxable_base'),
                        'exempt_base' => PosDealAllocation::sum($returnSnapshot, 'exempt_base'),
                    ] : []),
                    ...(Schema::hasColumn('pos_transaction_items', 'fulfillment') ? ['fulfillment' => $orig->fulfillment, 'line_uid' => $orig->line_uid] : []),
                    ...($returnSnapshot && Schema::hasColumn('pos_transaction_items', 'third_schedule_base') ? [
                        'third_schedule_base' => PosDealAllocation::thirdScheduleBase($returnSnapshot),
                    ] : []),
                    ...($allocatedBill && Schema::hasColumn('pos_transaction_items', 'allocated_discount') ? [
                        'allocated_discount' => $ownDiscount,
                        'exempt_base' => $ownExempt,
                        'taxable_base' => round($ownNet - $tax - $ownExempt, 2),
                    ] : []),
                    'quantity' => $qty,
                    'unit_price' => $orig->unit_price,
                    'cost_price' => $orig->cost_price,
                    'subtotal' => $sub,
                    'is_tax_exempt' => (bool) $orig->is_tax_exempt,
                    'is_third_schedule' => (bool) ($orig->is_third_schedule ?? false),
                    'tax_rate' => $orig->tax_rate,
                    'tax_amount' => $tax,
                    // Informational — the sold line's own item-discount share.
                    'item_discount_amount' => $itemDisc,
                    ...($allocatedBill && !$returnSnapshot && Schema::hasColumn('pos_transaction_items', 'taxable_base') ? ['taxable_base'=>$orig->is_tax_exempt ? 0 : round($ownNet-$tax,2), 'exempt_base'=>$ownExempt, 'allocated_discount'=>$ownDiscount] : []),
                    ...(Schema::hasColumn('pos_transaction_items', 'promotion_snapshot') ? ['promotion_discount'=>$promoDisc,'promotion_snapshot'=>$orig->promotion_snapshot ? array_replace($orig->promotion_snapshot,['discount'=>$promoDisc,'net'=>$sub,'gross'=>round($sub+$promoDisc,2)]) : null] : []),
                    'return_disposition' => $disposition,
                    'disposition' => $disposition,
                ];
                if (!$allocatedBill && $orig->taxable_base!==null && $orig->exempt_base!==null
                    && Schema::hasColumn('pos_transaction_items','taxable_base') && Schema::hasColumn('pos_transaction_items','exempt_base')) {
                    $sliceBase=static fn(float $value)=>(round($value*100*min(1,($beforeQty+$qty)/$soldQty))
                        -round($value*100*min(1,$beforeQty/$soldQty)))/100;
                    $last=array_key_last($returnItems);
                    $returnItems[$last] += ['taxable_base'=>$sliceBase((float)$orig->taxable_base),
                        'exempt_base'=>$sliceBase((float)$orig->exempt_base)];
                }
                if ($orig->item_type === 'product' && $orig->item_id) {
                    $stockReturnItems[] = [
                        'item_type' => 'product', 'item_id' => (int) $orig->item_id,
                        'quantity' => $qty, 'unit_price' => (float) $orig->unit_price,
                        'return_disposition' => $disposition,
                    ];
                } elseif ($orig->item_type === 'deal' && is_array($orig->deal_snapshot)) {
                    // A deal's sold components are immutable. Return the exact
                    // frozen products (including choices), never today's deal.
                    foreach ($orig->deal_snapshot as $component) {
                        $productId = (int) ($component['product_id'] ?? 0);
                        $componentQty = (float) ($component['qty'] ?? 0);
                        if ($productId > 0 && $componentQty > 0) {
                            $stockReturnItems[] = [
                                'item_type' => 'product', 'item_id' => $productId,
                                'quantity' => round($qty * $componentQty, 4), 'unit_price' => 0,
                                'return_disposition' => $disposition,
                            ];
                        }
                    }
                }

                // Over-return guard state ON the parent line.
                $orig->update(['returned_quantity' => round((float) ($orig->returned_quantity ?? 0) + $qty, 3)]);
            }

            if (empty($returnItems)) {
                return ['error' => __('pos.return_no_items')];
            }

            // Customer money returned before the bill-level discount share:
            // inclusive lines already carry their tax inside the menu price.
            $returnValue = $taxInclusive ? $lineSum : $lineSum + $taxSum;

            // ── PARENT BILL-LEVEL DISCOUNT PRORATION ─────────────────────────
            // Item subtotals are already net of ITEM discounts; the bill-level
            // discount reduced what the customer actually paid, so the refund
            // carries its proportional share. The return row's discount_amount
            // holds ONLY this share, capped across multiple partial returns.
            $billDiscShare = 0.0;
            $parentBillDisc = round((float) ($original->discount_amount ?? 0), 2);
            $parentGoods = round((float) $original->subtotal + (float) $original->tax_amount, 2);
            if ($parentBillDisc > 0 && $parentGoods > 0) {
                $ratio = $returnValue / $parentGoods;
                $billDiscShare = round($parentBillDisc * min($ratio, 1), 2);
                $alreadyShared = round((float) PosTransaction::withoutGlobalScope('hide_archived')
                    ->where('company_id', $companyId)
                    ->where('parent_transaction_id', $original->id)
                    ->where('transaction_type', 'return')->sum('discount_amount'), 2);
                $billDiscShare = max(0.0, min($billDiscShare, round($parentBillDisc - $alreadyShared, 2)));
                $billDiscShare = min($billDiscShare, round($returnValue, 2));
            }

            // ── HEADER MATH (PRA conventions) ────────────────────────────────
            // Whole-rupee grand total on every PRA write path; inclusive bills
            // keep 2dp header tax + ex-tax-consistent subtotal, exclusive bills
            // whole-rupee header tax (mirrors the sale-side storeInvoice math).
            if ($taxInclusive) {
                $headerTax = round($taxSum, 2);
                $headerSubtotal = round($lineSum - $headerTax, 2);
            } else {
                $headerTax = round($taxSum);
                $headerSubtotal = round($lineSum, 2);
            }
            $refundTotal = round($returnValue - $billDiscShare);
            if ($refundTotal < 0) {
                $refundTotal = 0.0;
            }

            if ($allocatedBill) {
                $billDiscShare = round($allocatedDiscount, 2);
                $exemptSum = round($allocatedExempt, 2);
                $headerSubtotal = round($allocatedBase, 2);
                $headerTax = $taxInclusive ? round($taxSum, 2) : round($taxSum);
                $refundTotal = round($headerSubtotal - $billDiscShare + $headerTax);
                $prior = PosTransaction::withoutGlobalScope('hide_archived')->where('company_id', $companyId)
                    ->where('parent_transaction_id', $original->id)->where('transaction_type', 'return')->get();
                $allReturned = !$original->items()->whereRaw('quantity > COALESCE(returned_quantity, 0)')->exists();
                foreach (['total_amount' => &$refundTotal, 'tax_amount' => &$headerTax,
                    'subtotal' => &$headerSubtotal, 'discount_amount' => &$billDiscShare,
                    'exempt_amount' => &$exemptSum] as $column => &$value) {
                    $left = max(0, round((float) $original->$column - (float) $prior->sum($column), 2));
                    $value = $allReturned ? $left : min($value, $left);
                }
                unset($value);
            }

            if ($hotelCredit) {
                if ($taxInclusive && (float) $original->tax_menu_rate > 0) {
                    $snapshot = PosTaxMath::inclusiveHeader($lineSum, $lineSum - $exemptSum, 0,
                        (float) $original->tax_rate, (float) $original->tax_menu_rate);
                    $headerSubtotal = $snapshot['subtotal_col'];
                    $refundTotal = $snapshot['total_amount'];
                }
                $prior = PosTransaction::withoutGlobalScope('hide_archived')->where('company_id', $companyId)
                    ->where('parent_transaction_id', $original->id)->where('transaction_type', 'return')->get();
                $remainingTotal = max(0, round((float) $original->total_amount - (float) $prior->sum('total_amount'), 2));
                $remainingTax = max(0, round((float) $original->tax_amount - (float) $prior->sum('tax_amount'), 2));
                $allReturned = !$original->items()->whereRaw('quantity > COALESCE(returned_quantity, 0)')->exists();
                $refundTotal = $allReturned ? $remainingTotal : min($refundTotal, $remainingTotal);
                $headerTax = $allReturned ? $remainingTax : min($headerTax, $remainingTax);
                if ($allReturned) {
                    $headerSubtotal = max(0, round((float) $original->subtotal - (float) $prior->sum('subtotal'), 2));
                }
            }

            $feeRefund = 0.0;
            if ((float)($original->fbr_service_charge ?? 0)>0) {
                $priorFeeReturns = PosTransaction::withoutGlobalScope('hide_archived')->where('company_id',$companyId)
                    ->where('parent_transaction_id',$original->id)->where('transaction_type','return')->get();
                $allFeeItemsReturned = !$original->items()->whereRaw('quantity > COALESCE(returned_quantity, 0)')->exists();
                if ($allFeeItemsReturned) {
                    $feeRefund = max(0,round((float)$original->fbr_service_charge-(float)$priorFeeReturns->sum('fbr_service_charge'),2));
                    $refundTotal = max(0,round((float)$original->total_amount-(float)$priorFeeReturns->sum('total_amount'),2));
                }
            }

            $invNum = 'RET-' . date('ymd') . '-' . strtoupper(Str::random(5));

            $data = [
                'company_id' => $companyId,
                'terminal_id' => $original->terminal_id,
                'invoice_number' => $invNum,
                // Stream mirroring: a PRA-stream parent's return lives in the
                // PRA stream; a LOCAL parent (L-series triple) mirrors the
                // local triple so the local stream/day-close treats parent
                // and return consistently (Task 586 rider path, Task 678
                // manual path). Reporting-OFF finals get mode 'pra' + NULL
                // status — the reporting-OFF category, never 'local'.
                'invoice_mode' => $localParent ? 'local' : 'pra',
                'transaction_type' => 'return',
                'parent_transaction_id' => $original->id,
                'customer_id' => $original->customer_id,
                'customer_name' => $original->customer_name,
                'customer_phone' => $original->customer_phone,
                'subtotal' => $headerSubtotal,
                'discount_amount' => $billDiscShare,
                'tax_rate' => $original->tax_rate,
                'tax_amount' => $headerTax,
                'exempt_amount' => round($exemptSum, 2),
                'total_amount' => $refundTotal,
                // Card bucket normalization: 'card' is stored as 'debit_card'.
                'payment_method' => $refundMethod === 'card' ? 'debit_card' : 'cash',
                'status' => 'completed',
                // NULL pra_status = local return (reporting-OFF-final category);
                // local parents mirror the 'local' triple; eligible
                // returns flip to 'pending' below.
                'pra_status' => $localParent ? 'local' : null,
                'created_by' => $userId,
            ];
            $data += PosImsFee::fields($feeRefund);
            // Tax-inclusive snapshot rides the return so payload math branches
            // exactly like the parent (schema-drift guard: columns may lag).
            if (Schema::hasColumn('pos_transactions', 'tax_inclusive')) {
                $data['tax_inclusive'] = $taxInclusive;
                $data['tax_menu_rate'] = $original->tax_menu_rate ?? null;
            }
            // Wastage flag (Task 586) — schema-drift guard.
            if (Schema::hasColumn('pos_transactions', 'is_wastage')) {
                $data['is_wastage'] = $wastage
                    || collect($returnItems)->contains(fn ($it) =>
                        ($it['return_disposition'] ?? null) === RecipeInventoryService::DISPOSITION_WASTAGE);
            }

            if (Schema::hasColumn('pos_transactions', 'hotel_money_from_folio')) {
                $data['hotel_money_from_folio'] = (bool) $original->hotel_money_from_folio;
            }
            $return = PosTransaction::create($data);
            PosDeliveryAccount::offsetReturn($original, $return, $userId);

            foreach ($returnItems as $it) {
                $it['transaction_id'] = $return->id;
                // The return-flow migration is deliberately deploy-safe:
                // older live/test schemas must keep accepting returns while
                // the new disposition columns are being rolled out.
                if (!Schema::hasColumn('pos_transaction_items', 'return_disposition')) {
                    unset($it['return_disposition']);
                }
                unset($it['disposition']);
                PosTransactionItem::create($it);
            }

            // ── STOCK RESTORE (symmetry guard) ───────────────────────────────
            // Only restore products the ORIGINAL sale actually deducted — if
            // tracking was OFF at sale time there is no deduct movement, and
            // restoring would mint stock out of thin air.
            // Wastage (Task 586): goods came back spoiled — NOTHING is restored.
            $company = Company::find($companyId);
            if (!$hotelCredit && !$wastage && $company && $company->inventory_enabled) {
                $deductedProductIds = InventoryMovement::where('company_id', $companyId)
                    ->where('reference_type', 'pos_transaction')
                    ->where('reference_id', $original->id)
                    ->where('type', InventoryMovement::TYPE_SALE)
                    ->pluck('product_id')->map(fn ($v) => (int) $v)->all();
                foreach ($stockReturnItems as $it) {
                    if (($it['item_type'] ?? null) === 'product'
                        && !empty($it['item_id'])
                        && ($it['return_disposition'] ?? RecipeInventoryService::DISPOSITION_NORMAL)
                            === RecipeInventoryService::DISPOSITION_NORMAL
                        && in_array((int) $it['item_id'], $deductedProductIds, true)
                        && (float) $it['quantity'] > 0) {
                        try {
                            InventoryService::addStock(
                                $companyId,
                                (int) $it['item_id'],
                                (float) $it['quantity'],
                                (float) $it['unit_price'],
                                InventoryMovement::TYPE_RETURN_IN,
                                // Per-branch stock (Task 1354): goods go back to
                                // the shop that sold them, keeping the restore
                                // symmetric with the original sale's deduction.
                                \App\Services\BranchStockService::writeBranchId($companyId, $original->branch_id ?? null),
                                ['type' => 'pos_return', 'id' => $return->id, 'number' => $invNum],
                                'POS return restock (bill ' . $original->invoice_number . ')',
                                $userId
                            );
                            // Mirror sync: pos_products.stock_quantity stays in
                            // lockstep with inventory_stocks on EVERY write path.
                            PosProduct::where('company_id', $companyId)
                                ->where('id', (int) $it['item_id'])
                                ->whereNotNull('stock_quantity')
                                ->increment('stock_quantity', (int) round((float) $it['quantity']));
                        } catch (\Throwable $stockEx) {
                            Log::warning('POS return stock restore failed', ['tx' => $return->id, 'err' => $stockEx->getMessage()]);
                        }
                    }
                }
            }

            // Recipe products have their own immutable sale snapshot.  Restore
            // only normal-restock lines; cooked and wastage lines intentionally
            // leave the consumed ingredients untouched.
            if (!$hotelCredit && $company && $company->inventory_enabled) {
                RecipeInventoryService::restoreForReturn(
                    $companyId,
                    (int) $original->id,
                    (int) $return->id,
                    $stockReturnItems,
                    $original->branch_id ?? null,
                    $userId,
                    $invNum
                );
                RecipeInventoryService::recordPreparedReturns(
                    $companyId,
                    (int) $return->id,
                    $original->branch_id ?? null,
                    $stockReturnItems,
                    $userId,
                    $expiryHours
                );
            }

            // ── PRA CREDIT NOTE ELIGIBILITY ──────────────────────────────────
            // Only a parent PRA has actually numbered gives a valid RefUSIN.
            // 'pending' queues it for cloud submit (post-commit) or the desktop
            // agent in fiscal-device mode — same pipeline as sales. Local
            // parents NEVER report (their return is a local-stream record).
            $praEligible = !$localParent
                && !empty($original->pra_invoice_number)
                && $company && $company->praReportingActive();
            if ($praEligible) {
                $return->update(['pra_status' => 'pending']);
            }

            return ['return' => $return, 'praEligible' => $praEligible, 'company' => $company];
        });
    }

    /**
     * PRA submission AFTER commit — network I/O never inside the DB txn.
     * sendInvoice handles cloud, fiscal-device queueing, and the failure
     * fallback (pending/offline) itself; the row is already 'pending' so a
     * hard crash here still leaves it retryable by the sync job/agent.
     */
    public static function submitToPraPostCommit(array $result): void
    {
        if (empty($result['praEligible']) || empty($result['return'])) {
            return;
        }
        // ENTERPRISE SAFE MODE (Task 639, mirrors 637/638 retry fix): when the
        // desktop agent handles PRA submission (Agent Sync or fiscal-device),
        // NEVER curl PRA cloud from the server at bill time — the US-IP hop
        // freezes the cashier ~8s. The row is already 'pending', so the agent
        // picks it up on its next poll. fiscal_device would self-queue inside
        // sendInvoice anyway, but agent_enabled cloud mode would NOT.
        $company = $result['company'] ?? null;
        if ($company && $company->agentHandlesPra()) {
            return;
        }
        try {
            $svc = new PraIntegrationService($result['company']);
            $svc->sendInvoice($result['return']->fresh());
        } catch (\Throwable $e) {
            Log::warning('POS return PRA submit failed post-commit', ['tx' => $result['return']->id, 'err' => $e->getMessage()]);
        }
    }
}
