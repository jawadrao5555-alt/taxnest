<?php

namespace App\Services\LiveOps;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SalesEvidence
{
    private const SETTLEMENT_DETAIL_LIMIT = 5000;

    // IDs must come from the diagnostic's already scoped company list.
    public function read(array $ids, Carbon $from, Carbon $to): array
    {
        if (! $ids) {
            return [];
        }
        $range = [$from->toDateString(), $to->toDateString()];
        $fields = [];
        $live = $closed = $receipts = $receiptDetails = $undatedReceipts = null;
        $receiptDetailsLimited = false;
        if (Schema::hasColumns('pos_transactions', ['company_id', 'status', 'total_amount', 'created_at'])) {
            $day = Schema::hasColumn('pos_transactions', 'business_date')
                ? 'COALESCE(business_date, DATE(created_at))' : 'DATE(created_at)';
            $live = DB::table('pos_transactions')->whereIn('company_id', $ids)->where('status', 'completed')
                ->whereBetween(DB::raw($day), $range)->groupBy('company_id', DB::raw($day))
                ->selectRaw("company_id, $day as report_day, COUNT(*) as n, SUM(total_amount) as amount")->get();
        }
        if (Schema::hasColumns('pos_day_close_reports', ['company_id', 'report_date', 'total_invoices', 'total_amount'])) {
            $fields = array_intersect(['cash_amount', 'card_amount', 'other_amount', 'returns_amount', 'expected_cash', 'counted_cash', 'cash_variance'], Schema::getColumnListing('pos_day_close_reports'));
            $extra = implode('', array_map(fn ($field) => ", MAX($field) as $field", $fields));
            // Multiple closes can overlap. Never combine shop and branch snapshots.
            $closed = DB::table('pos_day_close_reports')->whereIn('company_id', $ids)
                ->whereBetween('report_date', $range)->groupBy('company_id', 'report_date')
                ->selectRaw('company_id, report_date as report_day, COUNT(*) as copies, MAX(total_invoices) as n, MAX(total_amount) as amount'.$extra)->get();
        }
        if (Schema::hasColumns('pos_rider_settlements', ['company_id', 'business_date', 'panel', 'bill_count', 'total_amount'])) {
            $receipts = DB::table('pos_rider_settlements')->whereIn('company_id', $ids)->where('panel', 'pra')
                ->whereBetween('business_date', $range)->groupBy('company_id', 'business_date')
                ->selectRaw('company_id, business_date as report_day, COUNT(*) as n, SUM(bill_count) as bill_entries, SUM(total_amount) as amount')->get();

            // The settlement UI can select several bills while a partial cash
            // handover fully settles only some of them. bill_count deliberately
            // stores the latter. Allocation history is the only retained source
            // that tells us how many bills actually received cash; the original
            // selection and a later dashboard count are not historical fields.
            // Keep this diagnostic bounded and return an explicit limited state
            // instead of presenting a partial sample as an exact total.
            if (Schema::hasColumn('pos_rider_settlements', 'allocation')) {
                $detailRows = DB::table('pos_rider_settlements')
                    ->whereIn('company_id', $ids)->where('panel', 'pra')
                    ->whereBetween('business_date', $range)
                    ->select(['company_id', 'business_date', 'allocation'])
                    ->limit(self::SETTLEMENT_DETAIL_LIMIT + 1)->get();
                $receiptDetailsLimited = $detailRows->count() > self::SETTLEMENT_DETAIL_LIMIT;
                $receiptDetails = [];
                foreach ($detailRows->take(self::SETTLEMENT_DETAIL_LIMIT) as $row) {
                    $key = $row->company_id.'|'.$row->business_date;
                    $receiptDetails[$key] ??= ['allocation_entries' => 0, 'invalid_allocations' => 0, 'limited' => $receiptDetailsLimited];
                    $allocation = json_decode((string) $row->allocation, true);
                    if (! is_array($allocation)) {
                        $receiptDetails[$key]['invalid_allocations']++;
                        continue;
                    }
                    $receiptDetails[$key]['allocation_entries'] += count(array_filter(
                        $allocation,
                        static fn ($entry) => is_array($entry) && isset($entry['bill_id'], $entry['amount'])
                    ));
                }
            }

            $undatedReceipts = DB::table('pos_rider_settlements')
                ->whereIn('company_id', $ids)->where('panel', 'pra')->whereNull('business_date')
                ->groupBy('company_id')
                ->selectRaw('company_id, COUNT(*) as n, SUM(total_amount) as amount')->get()->keyBy('company_id');
        }
        $key = fn ($row) => $row->company_id.'|'.$row->report_day;
        $live = $live?->keyBy($key);
        $closed = $closed?->keyBy($key);
        $receipts = $receipts?->keyBy($key);
        $out = [];
        foreach ($ids as $id) {
            for ($date = $from->copy()->startOfDay(); $date->toDateString() <= $range[1]; $date->addDay()) {
                $day = $date->toDateString();
                $k = $id.'|'.$day;
                $l = $live?->get($k);
                $c = $closed?->get($k);
                $r = $receipts?->get($k);
                $receiptDetail = is_array($receiptDetails) ? ($receiptDetails[$k] ?? ['allocation_entries' => 0, 'invalid_allocations' => 0, 'limited' => $receiptDetailsLimited]) : null;
                $undated = $undatedReceipts?->get($id);
                $single = (int) ($c->copies ?? 0) === 1;
                $count = $live === null ? null : (int) ($l->n ?? 0);
                $amount = $live === null ? null : ($l ? $l->amount : 0);
                $status = match (true) {
                    $closed === null || $live === null => 'Source unavailable',
                    ! $c => 'No saved close',
                    ! $single => 'Multiple closes, review branches',
                    ! isset($c->n, $c->amount, $amount) => 'Incomplete amounts',
                    ! $count && ((int) $c->n || (float) $c->amount) => 'Saved sales, no retained completed rows',
                    $count !== (int) $c->n || round((float) $amount, 2) !== round((float) $c->amount, 2) => 'Figures differ',
                    default => 'Figures agree',
                };
                $out[$id][] = [
                    'day' => $day, 'status' => $status, 'rows' => $count, 'amount' => $amount,
                    'closed_bills' => $single ? $c->n : null, 'closed_amount' => $single ? $c->amount : null,
                    'closing' => $single ? array_intersect_key((array) $c, array_flip($fields)) : [],
                    'receipts' => $receipts === null ? null : (int) ($r->n ?? 0),
                    'bill_entries' => $r?->bill_entries, 'received' => $r?->amount,
                    // Compatibility: bill_entries remains available to existing
                    // consumers, while this name states its actual meaning.
                    'fully_settled_bills' => $r?->bill_entries,
                    'allocation_entries' => $receiptDetail && ! $receiptDetail['limited'] && ! $receiptDetail['invalid_allocations']
                        ? $receiptDetail['allocation_entries'] : null,
                    'settlement_detail_status' => $receiptDetail === null ? 'Unavailable'
                        : ($receiptDetail['limited'] ? 'Limited'
                            : ($receiptDetail['invalid_allocations'] ? 'Invalid allocation history' : 'Complete')),
                    'original_open_bills' => null,
                    'selected_bills' => null,
                    'current_dashboard_open_bills' => null,
                    'undated_receipts' => $undatedReceipts === null ? null : (int) ($undated->n ?? 0),
                    'undated_received' => $undated?->amount,
                ];
            }
        }

        return $out;
    }
}
