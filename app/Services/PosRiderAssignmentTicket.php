<?php

namespace App\Services;

use App\Models\PosTransaction;

/**
 * A signed observation of a final, unassigned cash delivery. This never
 * authorizes collection. Only the authenticated, locked assign route can
 * turn the cashier's pending choice into a rider assignment.
 */
final class PosRiderAssignmentTicket
{
    public static function issue(PosTransaction $bill, string $day, ?int $at = null): ?string
    {
        $actor = auth('pos')->user();
        $branch = app()->bound('currentBranchId') ? app('currentBranchId') : null;
        if (!$actor || !$actor->id || (int) $actor->company_id !== (int) $bill->company_id
            || (int) $bill->company_id !== (int) app('currentCompanyId')
            || (int) $branch !== (int) $bill->branch_id
            || $bill->order_type !== 'delivery' || $bill->payment_method !== 'cash'
            || $bill->status !== 'completed' || $bill->is_archived || $bill->rider_id
            || $bill->delivery_status || $bill->rider_settlement_id || $bill->has_delivery_items
            || (float) $bill->rider_partial_paid || (float) $bill->delivery_credit_amount
            || (float) $bill->total_amount <= 0 || $bill->isLocalBill()
            || ($bill->rider_collection_amount !== null && (float) $bill->rider_collection_amount !== (float) $bill->total_amount)
            || (string) $bill->getRawOriginal('business_date') !== $day) return null;

        $at ??= now()->timestamp;
        $data = ['rider-choice-v1', $actor->id, $bill->company_id, $bill->branch_id, $bill->id,
            $bill->invoice_number, $bill->delivery_address, $bill->customer_phone, $day,
            (int) round(100 * $bill->total_amount), $bill->rider_assignment_revision, $at];

        return $at.'.'.hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function matches(PosTransaction $bill, string $ticket): bool
    {
        if (!preg_match('/^([0-9]{10})\.[a-f0-9]{64}$/D', $ticket, $match)) return false;
        $at = (int) $match[1];
        $age = now()->timestamp - $at;

        return $age >= 0 && $age < 43200 && hash_equals(
            self::issue($bill, PosBusinessDay::current($bill->company_id), $at) ?? '', $ticket
        );
    }

    /** A receipt for this specific attempt. Never accept a client-chosen revision. */
    public static function revision(PosTransaction $bill, int $rider, string $ticket): string
    {
        $data = ['rider-receipt-v1', auth('pos')->id(), $bill->company_id, $bill->branch_id, $bill->id, $rider, $ticket];
        $hex = hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), config('app.key'));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-8'.substr($hex, 13, 3).'-a'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }
}
