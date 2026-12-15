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
        return CommercialRehearsal::enabled()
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

        if (! self::enabled() && ! ($proof->isConnectPurchase() && ProductionPurchaseAdmission::enrolled((int) $proof->company_id))) {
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
        if (! $payment->isDirty(['payment_method', 'transaction_ref', 'subscription_invoice_id'])) {
            return;
        }
        $ref = strtolower(trim((string) $payment->transaction_ref));
        $invoice = SubscriptionInvoice::whereKey($payment->subscription_invoice_id)->first();
        if (($invoice?->document_snapshot['kind'] ?? null) === SubscriptionInvoice::CONNECT_USAGE) {
            $settled = CommercialRehearsal::finance() && DB::transactionLevel() > 0
                ? DB::table('connect_usage_settlements')->where('subscription_invoice_id', $invoice->id)
                    ->where('transfer_hash', hash('sha256', $ref))->lockForUpdate()->first() : null;
            abort_unless($payment->payment_method === 'bank' && $ref !== '' && $settled && ! $payment->exists
                && ! $invoice->payments()->lockForUpdate()->first(['id'])
                && ($payment->receipt_snapshot['kind'] ?? null) === SubscriptionInvoice::CONNECT_USAGE
                && ($payment->receipt_snapshot['evidence_hash'] ?? null) === $settled->evidence_hash
                && (int) round($payment->amount * 100) === (int) $settled->amount_minor,
                409, 'A reviewed usage settlement is required.');

            return;
        }
        if ($payment->payment_method !== 'bank' || $ref === '') {
            return;
        }
        if (! self::enabled() && ! (($invoice?->document_snapshot['kind'] ?? null) === PaymentProof::CONNECT_PURCHASE
            && ProductionPurchaseAdmission::enrolled((int) $invoice->company_id))) {
            self::protectExisting($ref);

            return;
        }
        $proofId = $invoice?->payment_proof_id;
        $isConnect = $proofId && PaymentProof::whereKey($proofId)->where('request_type', PaymentProof::CONNECT_PURCHASE)
            ->where('status', 'verified')->whereRaw('LOWER(TRIM(reference)) = ?', [$ref])->exists();
        self::reserve($ref, $isConnect ? (int) $proofId : null);
    }

    public static function reserveUsage(int $invoiceId, string $reference): void
    {
        abort_unless(CommercialRehearsal::finance() && DB::transactionLevel() > 0, 409);
        $ref = strtolower(trim($reference));
        $hash = hash('sha256', $ref);
        $claims = DB::table('connect_bank_claims');
        $claims->insertOrIgnore(['transfer_hash' => $hash, 'connect_proof_id' => null, 'usage_invoice_id' => $invoiceId]);
        $claim = $claims->where('transfer_hash', $hash)->lockForUpdate()->first();
        abort_unless($claim && $claim->connect_proof_id === null && (int) $claim->usage_invoice_id === $invoiceId, 409, 'Transfer already allocated.');
        $other = PaymentProof::whereIn('status', ['pending', 'verified'])->where('payment_method', 'bank')
            ->whereRaw('LOWER(TRIM(reference)) = ?', [$ref])->lockForUpdate()->first(['id']);
        $payment = SubscriptionPayment::where('payment_method', 'bank')->whereRaw('LOWER(TRIM(transaction_ref)) = ?', [$ref])->lockForUpdate()->first(['id']);
        abort_if($other || $payment, 409, 'Transfer already allocated.');
    }

    private static function protectExisting(string $reference): void
    {
        // Disabling new sales must never free a transfer already allocated to Connect.
        if (Schema::hasTable('connect_bank_claims')) {
            $row = DB::table('connect_bank_claims')->where('transfer_hash', hash('sha256', $reference))->lockForUpdate()->first();
            abort_if($row && ($row->connect_proof_id !== null || ($row->usage_invoice_id ?? null) !== null), 409, 'This bank transfer requires reconciliation.');
        }
    }

    private static function reserve(string $reference, ?int $proofId): void
    {
        $hash = hash('sha256', $reference);
        $claims = DB::table('connect_bank_claims');
        $claims->insertOrIgnore(['transfer_hash' => $hash, 'connect_proof_id' => $proofId]);
        $row = $claims->where('transfer_hash', $hash)->lockForUpdate()->first();
        abort_unless($row && ($row->usage_invoice_id ?? null) === null && ($row->connect_proof_id === null ? null : (int) $row->connect_proof_id) === $proofId,
            409, 'This bank transfer requires reconciliation.');
    }
}
