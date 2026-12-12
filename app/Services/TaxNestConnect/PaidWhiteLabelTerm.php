<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class PaidWhiteLabelTerm
{
    public static function allows(Company $company): bool
    {
        if (! $company->exists || $company->status !== 'approved' || ! $company->isActive()
            || ! Schema::hasTable('scoped_product_entitlements') || ! Schema::hasTable('connect_billing_quotes')) {
            return false;
        }

        $currentRead = DB::transactionLevel() > 0;
        // A workspace mutation already holds this company lock, as does purchase activation.
        $epoch = now()->timestamp;
        $terms = ScopedProductEntitlement::query()->where('scope_type', 'company_installation')
            ->where('scope_id', $company->id)->where('product_key', 'taxnest_connect')
            ->where('module_key', BillingQuoteSnapshot::WHITE_LABEL)->where('starts_at_epoch', '<=', $epoch)
            ->where('ends_at_epoch', '>', $epoch)
            ->where(fn ($query) => $query->whereNull('revoked_at_epoch')->orWhere('revoked_at_epoch', '>', $epoch))
            ->orderBy('id')->limit(2)->when($currentRead, fn ($query) => $query->lockForUpdate())->get();
        $term = $terms->count() === 1 ? $terms->first() : null;
        if (! $term || ! preg_match('/\Aconnect-purchase:([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\z/', $term->source_reference, $source)) {
            return false;
        }

        $quote = DB::table('connect_billing_quotes')->where('company_id', $company->id)
            ->where('reference', $source[1])->when($currentRead, fn ($query) => $query->lockForUpdate())->first();
        $purchase = $quote ? BillingQuoteSnapshot::verified($quote) : null;
        if (($purchase['service'] ?? null) !== BillingQuoteSnapshot::WHITE_LABEL
            || ($purchase['invoice_allowance'] ?? null) !== 0 || ($purchase['overage_unit_minor'] ?? null) !== 0
            || ! in_array($purchase['term_months'] ?? null, [1, 3, 6, 12], true)) {
            return false;
        }

        $proof = PaymentProof::where('company_id', $company->id)->where('connect_quote_id', $quote->id)
            ->when($currentRead, fn ($query) => $query->lockForUpdate())->first();
        $document = $proof ? SubscriptionInvoice::where('company_id', $company->id)->where('payment_proof_id', $proof->id)
            ->when($currentRead, fn ($query) => $query->lockForUpdate())->first() : null;
        $receipts = $document?->payments()->orderBy('id')->limit(2)->when($currentRead, fn ($query) => $query->lockForUpdate())->get();
        if ($receipts?->count() !== 1 || ! PaidPurchaseEvidence::matches($company->id, $quote, $purchase, $proof, $document, $receipts->first())) {
            return false;
        }

        $start = CarbonImmutable::instance($proof->verified_at);
        if ($proof->connect_renews_term_id) {
            try {
                $start = PaidRenewal::startsAt($proof, BillingQuoteSnapshot::WHITE_LABEL, $start);
            } catch (LogicException) {
                return false;
            }
        }

        return $start->timestamp === $term->starts_at_epoch
            && $start->addMonthsNoOverflow($purchase['term_months'])->timestamp === $term->ends_at_epoch;
    }
}
