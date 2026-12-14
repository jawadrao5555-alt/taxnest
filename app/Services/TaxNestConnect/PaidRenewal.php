<?php

namespace App\Services\TaxNestConnect;

use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

final class PaidRenewal
{
    /** The only permitted early renewal follows a complete, reviewed, same-scope purchase. */
    public static function startsAt(PaymentProof $new, string $service, CarbonImmutable $reviewed): CarbonImmutable
    {
        $prior = ScopedProductEntitlement::whereKey($new->connect_renews_term_id)
            ->where('scope_type', 'company_installation')->where('scope_id', $new->company_id)
            ->where('product_key', 'taxnest_connect')->where('module_key', $service)
            ->where('starts_at_epoch', '<=', $reviewed->timestamp)->where('ends_at_epoch', '>', $reviewed->timestamp)
            ->where(fn ($q) => $q->whereNull('revoked_at_epoch')->orWhere('revoked_at_epoch', '>', $reviewed->timestamp))
            ->lockForUpdate()->first();
        if (! $prior || ! preg_match('/\Aconnect-purchase:([a-f0-9-]{36})\z/', $prior->source_reference, $match)) {
            throw new LogicException('Choose the original active paid term for this service.');
        }
        $quote = DB::table('connect_billing_quotes')->where('company_id', $new->company_id)->where('reference', $match[1])
            ->lockForUpdate()->first();
        $terms = $quote ? BillingQuoteSnapshot::verified($quote) : null;
        $proof = $terms ? PaymentProof::where('connect_quote_id', $quote->id)->where('company_id', $new->company_id)
            ->where('request_type', PaymentProof::CONNECT_PURCHASE)->where('status', 'verified')->lockForUpdate()->first() : null;
        $doc = $proof ? SubscriptionInvoice::where('company_id', $new->company_id)->where('payment_proof_id', $proof->id)
            ->whereNull('subscription_id')->lockForUpdate()->first() : null;
        $receipt = $doc?->payments()->orderBy('id')->limit(2)->lockForUpdate()->get();
        if ($receipt?->count() !== 1 || ! PaidPurchaseEvidence::matches((int) $new->company_id, $quote, $terms, $proof, $doc, $receipt->first())
            || (! $proof->connect_renews_term_id && $proof->verified_at->timestamp !== $prior->starts_at_epoch)
            || ($terms['service'] ?? null) !== $service || ! in_array($terms['term_months'] ?? null, [1, 3, 6, 12], true)
            || ($doc->document_snapshot['connect_quote']['snapshot_hash'] ?? null) !== $quote->snapshot_hash
            || ($receipt->first()->receipt_snapshot['connect_quote']['reference'] ?? null) !== $quote->reference
            || CarbonImmutable::createFromTimestamp($prior->starts_at_epoch, $reviewed->getTimezone())
                ->addMonthsNoOverflow($terms['term_months'])->timestamp !== $prior->ends_at_epoch) {
            throw new LogicException('Original purchase evidence could not be verified.');
        }

        return CarbonImmutable::createFromTimestamp($prior->ends_at_epoch, $reviewed->getTimezone());
    }
}
