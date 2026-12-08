<?php

namespace App\Services\TaxNestConnect;

use App\Models\PaymentProof;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;

/** Verify original money, reviewer and attribution on both durable purchase documents. */
final class PaidPurchaseEvidence
{
    public static function matches(int $companyId, ?object $quote, ?array $terms, ?PaymentProof $proof,
        ?SubscriptionInvoice $document, ?SubscriptionPayment $receipt): bool
    {
        $minor = $terms['quoted_total_minor'] ?? null;
        $reviewed = $proof?->verified_at;
        if (! $quote || ! $proof || ! $document || ! $receipt || ! $reviewed || ! $terms
            || ! $proof->isConnectPurchase() || $proof->status !== 'verified' || (int) $proof->verified_by < 1
            || ! is_int($minor) || $minor < 1 || $minor > 100000000000 || ($terms['currency'] ?? null) !== 'PKR'
            || ! is_string($terms['expires_on'] ?? null) || $reviewed->toDateString() > $terms['expires_on']
            || (int) $proof->company_id !== $companyId || (int) $document->company_id !== $companyId || (int) $quote->company_id !== $companyId
            || $proof->subscription_id !== null || $proof->pricing_plan_id !== null || $document->subscription_id !== null
            || (int) $proof->connect_quote_id !== (int) $quote->id || (int) $document->payment_proof_id !== (int) $proof->id
            || (int) $receipt->subscription_invoice_id !== (int) $document->id || ! $document->isPaid()) {
            return false;
        }
        $amount = sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
        $matches = static fn (?array $snapshot): bool => ($snapshot['kind'] ?? null) === PaymentProof::CONNECT_PURCHASE
            && ($snapshot['company']['id'] ?? null) === $companyId
            && ($snapshot['payment_proof_id'] ?? null) === (int) $proof->id
            && array_key_exists('subscription_id', $snapshot) && $snapshot['subscription_id'] === null
            && ($snapshot['review']['admin_id'] ?? null) === (int) $proof->verified_by
            && ($snapshot['review']['at'] ?? null) === $reviewed->toIso8601String()
            && ($snapshot['verified_received'] ?? null) === $amount
            && ($snapshot['connect_quote']['reference'] ?? null) === $quote->reference
            && ($snapshot['connect_quote']['snapshot_hash'] ?? null) === $quote->snapshot_hash;
        $saved = $document->document_snapshot['purchase'] ?? null;

        return is_array($saved) && $matches($document->document_snapshot) && $matches($receipt->receipt_snapshot)
            && $proof->amount === $amount && (int) round($document->amount * 100) === $minor && (int) round($receipt->amount * 100) === $minor
            && ($receipt->receipt_snapshot['invoice_number'] ?? null) === $document->document_number
            && BillingQuoteSnapshot::verified((object) ['snapshot' => json_encode($saved, JSON_THROW_ON_ERROR), 'snapshot_hash' => $quote->snapshot_hash]) === $terms;
    }
}
