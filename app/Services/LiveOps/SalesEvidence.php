<?php

namespace App\Services\LiveOps;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SalesEvidence
{
    // IDs must come from the diagnostic's already scoped company list.
    public function read(array $ids, Carbon $from, Carbon $to): array
    {
        if (! $ids) {
            return [];
        }
        $range = [$from->toDateString(), $to->toDateString()];
        $fields = [];
        $live = $closed = $receipts = null;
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
                ];
            }
        }

        return $out;
    }
}
