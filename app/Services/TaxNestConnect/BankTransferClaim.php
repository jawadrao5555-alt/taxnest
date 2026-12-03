<?php

namespace App\Services\TaxNestConnect;

use App\Models\PaymentProof;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Serialize simultaneous allocation of the same bank transfer across product lanes. */
final class BankTransferClaim
{
    public static function enabled(): bool
    {
        return config('taxnest-connect-billing.enabled') === true
            && config('taxnest-connect-billing.purchase_enabled') === true;
    }

    public static function proof(PaymentProof $proof): void
    {
        if ($proof->status !== 'verified' || $proof->payment_method !== 'bank'
            || ! $proof->isDirty(['status', 'reference', 'payment_method'])) {
            return;
        }
        $ref = strtolower(trim((string) $proof->reference));
        if ($ref === '' && ! $proof->isConnectPurchase()) {
            return;
        }

        if (! self::enabled()) {
            if (! $proof->isConnectPurchase()) {
                self::protectExisting($ref);
            }

            return;
        }

        if ($proof->isConnectPurchase()) {
            abort_unless($proof->exists && DB::transactionLevel() > 0 && $ref !== '', 409);
        }
        self::reserve($ref, $proof->isConnectPurchase() ? (int) $proof->id : null);

        if ($proof->isConnectPurchase()) {
            // Include allocations made before this feature existed and pending
            // claims from other products. Do not disclose other tenants.
            $other = PaymentProof::query()->where('id', '!=', $proof->id)
                ->whereIn('status', ['pending', 'verified'])->where('payment_method', 'bank')
                ->whereRaw('LOWER(TRIM(reference)) = ?', [$ref])->lockForUpdate()->first(['id']);
            $payment = SubscriptionPayment::query()->where('payment_method', 'bank')
                ->whereRaw('LOWER(TRIM(transaction_ref)) = ?', [$ref])->lockForUpdate()->first(['id']);
            abort_if($other || $payment, 409, 'This bank transfer requires reconciliation.');
        }
    }

    public static function payment(SubscriptionPayment $payment): void
    {
        if ($payment->payment_method !== 'bank' || ! $payment->isDirty(['payment_method', 'transaction_ref', 'subscription_invoice_id'])) {
            return;
        }
        $ref = strtolower(trim((string) $payment->transaction_ref));
        if ($ref === '') {
            return;
        }
        if (! self::enabled()) {
            self::protectExisting($ref);

            return;
        }
        $proofId = SubscriptionInvoice::whereKey($payment->subscription_invoice_id)->value('payment_proof_id');
        $isConnect = $proofId && PaymentProof::whereKey($proofId)->where('request_type', PaymentProof::CONNECT_PURCHASE)
            ->where('status', 'verified')->whereRaw('LOWER(TRIM(reference)) = ?', [$ref])->exists();
        self::reserve($ref, $isConnect ? (int) $proofId : null);
    }

    private static function protectExisting(string $reference): void
    {
        // Disabling new sales must never free a transfer already allocated to Connect.
        if (Schema::hasTable('connect_bank_claims')) {
            abort_if(DB::table('connect_bank_claims')->where('transfer_hash', hash('sha256', $reference))
                ->whereNotNull('connect_proof_id')->lockForUpdate()->first(), 409, 'This bank transfer requires reconciliation.');
        }
    }

    private static function reserve(string $reference, ?int $proofId): void
    {
        $hash = hash('sha256', $reference);
        $claims = DB::table('connect_bank_claims');
        $claims->insertOrIgnore(['transfer_hash' => $hash, 'connect_proof_id' => $proofId]);
        $row = $claims->where('transfer_hash', $hash)->lockForUpdate()->first();
        abort_unless($row && ($row->connect_proof_id === null ? null : (int) $row->connect_proof_id) === $proofId,
            409, 'This bank transfer requires reconciliation.');
    }
}
