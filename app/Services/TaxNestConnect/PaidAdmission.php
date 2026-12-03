<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Models\SubscriptionInvoice;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Internal contract for new commercial admissions only. Never use to recover
 * existing invoices, and never treat admission as provider acceptance or usage.
 */
final class PaidAdmission
{
    /**
     * The caller owns the transaction and must persist the new invoice and
     * returned binding in it. Grant IDs/generations come from authenticated
     * server context, never request fields. All reads are current under the
     * company lock so a pre-existing REPEATABLE READ snapshot cannot authorize
     * stale grants or terms.
     *
     * @return array{entitlement_id: int, purchase_document_id: int, quote_reference: string,
     *     quote_hash: string, starts_at_epoch: int, ends_at_epoch: int,
     *     invoice_allowance: int, overage_unit_minor: int}
     */
    public function resolve(InvoiceIdentity $identity, int $grantId, int $authenticatedGeneration): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Connect admission requires the invoice transaction.');
        }
        if ($identity->environment !== 'production'
            || config('taxnest-connect-billing.enabled') !== true
            || config('taxnest-connect-billing.admission_enabled', false) !== true
            || session('impersonation.readonly')) {
            throw new DomainException('Connect commercial admission is disabled.');
        }

        $company = Company::query()->whereKey($identity->companyId)->lockForUpdate()->first();
        if (! $company || $company->status !== 'approved' || ! $company->isActive()
            || DB::table('branches')->where('company_id', $identity->companyId)->where('id', $identity->branchId)
                ->where('is_active', true)->lockForUpdate()->first() === null) {
            throw new DomainException('Connect credential scope is unavailable.');
        }
        $grant = DB::table('connect_api_grants')->where('id', $grantId)
            ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
            ->where('service', $identity->service)->where('environment', 'production')
            ->lockForUpdate()->first();
        if (! $grant || ! is_string($grant->token_hash) || ! preg_match('/\A[a-f0-9]{64}\z/', $grant->token_hash)
            || $authenticatedGeneration < 1 || (int) $grant->generation !== $authenticatedGeneration) {
            throw new DomainException('Connect credential scope is unavailable.');
        }

        $module = $identity->service === 'fbr_pos' ? 'fbr_pos_ims' : $identity->service;
        $epoch = now()->getTimestamp();
        $terms = ScopedProductEntitlement::query()->where('scope_type', 'company_installation')
            ->where('scope_id', $identity->companyId)->where('product_key', 'taxnest_connect')
            ->where('module_key', $module)->where('starts_at_epoch', '<=', $epoch)
            ->where('ends_at_epoch', '>', $epoch)
            ->where(fn ($query) => $query->whereNull('revoked_at_epoch')->orWhere('revoked_at_epoch', '>', $epoch))
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        $term = $terms->count() === 1 ? $terms->first() : null;
        if (! $term || ! preg_match('/\Aconnect-purchase:([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\z/', $term->source_reference, $source)) {
            throw new DomainException('No unambiguous active Connect paid term.');
        }

        $quote = DB::table('connect_billing_quotes')->where('company_id', $identity->companyId)
            ->where('reference', $source[1])->lockForUpdate()->first();
        $purchase = $quote ? BillingQuoteSnapshot::verified($quote) : null;
        $minor = $purchase['quoted_total_minor'] ?? null;
        if (! $purchase || ($purchase['currency'] ?? null) !== 'PKR' || ($purchase['service'] ?? null) !== $module
            || ! in_array($purchase['term_months'] ?? null, [1, 3, 6, 12], true)
            || ! is_int($minor) || $minor <= 0 || $minor > 100000000000
            || ! is_int($purchase['invoice_allowance']) || $purchase['invoice_allowance'] < 1 || $purchase['invoice_allowance'] > 10000000
            || ! is_int($purchase['overage_unit_minor']) || $purchase['overage_unit_minor'] < 0 || $purchase['overage_unit_minor'] > 1000000) {
            throw new DomainException('Invalid Connect purchase evidence.');
        }
        $amount = sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
        $proof = PaymentProof::query()->where('company_id', $identity->companyId)
            ->where('connect_quote_id', $quote->id)->lockForUpdate()->first();
        $reviewed = $proof?->verified_at;
        if (! $proof || ! $proof->isConnectPurchase() || $proof->status !== 'verified'
            || $proof->subscription_id !== null || $proof->pricing_plan_id !== null
            || ! $reviewed || (int) $proof->verified_by < 1 || $proof->amount !== $amount
            || ! is_string($purchase['expires_on']) || $reviewed->toDateString() > $purchase['expires_on']
            || $reviewed->timestamp !== $term->starts_at_epoch
            || CarbonImmutable::instance($reviewed)->addMonthsNoOverflow($purchase['term_months'])->timestamp !== $term->ends_at_epoch) {
            throw new DomainException('Invalid Connect purchase evidence.');
        }

        $document = SubscriptionInvoice::query()->where('company_id', $identity->companyId)
            ->where('payment_proof_id', $proof->id)->lockForUpdate()->first();
        $receipts = $document?->payments()->orderBy('id')->limit(2)->lockForUpdate()->get();
        $receipt = $receipts?->count() === 1 ? $receipts->first() : null;
        $matches = static fn (?array $snapshot): bool => ($snapshot['kind'] ?? null) === PaymentProof::CONNECT_PURCHASE
            && ($snapshot['company']['id'] ?? null) === $identity->companyId
            && ($snapshot['payment_proof_id'] ?? null) === (int) $proof->id
            && array_key_exists('subscription_id', $snapshot) && $snapshot['subscription_id'] === null
            && ($snapshot['review']['admin_id'] ?? null) === (int) $proof->verified_by
            && ($snapshot['review']['at'] ?? null) === $reviewed->toIso8601String()
            && ($snapshot['verified_received'] ?? null) === $amount
            && ($snapshot['connect_quote']['reference'] ?? null) === $quote->reference
            && ($snapshot['connect_quote']['snapshot_hash'] ?? null) === $quote->snapshot_hash;
        $savedPurchase = $document?->document_snapshot['purchase'] ?? null;
        if (! $document || ! $document->isPaid() || $document->subscription_id !== null
            || ! $receipt || ! $matches($document->document_snapshot) || ! $matches($receipt->receipt_snapshot)
            || ($receipt->receipt_snapshot['invoice_number'] ?? null) !== $document->document_number
            || ! is_array($savedPurchase)
            || BillingQuoteSnapshot::verified((object) [
                'snapshot' => json_encode($savedPurchase, JSON_THROW_ON_ERROR), 'snapshot_hash' => $quote->snapshot_hash,
            ]) !== $purchase
            || (int) round($document->amount * 100) !== $minor || (int) round($receipt->amount * 100) !== $minor) {
            throw new DomainException('Invalid Connect purchase evidence.');
        }

        return [
            'entitlement_id' => (int) $term->id,
            'purchase_document_id' => (int) $document->id,
            'quote_reference' => $quote->reference,
            'quote_hash' => $quote->snapshot_hash,
            'starts_at_epoch' => $term->starts_at_epoch,
            'ends_at_epoch' => $term->ends_at_epoch,
            'invoice_allowance' => $purchase['invoice_allowance'],
            'overage_unit_minor' => $purchase['overage_unit_minor'],
        ];
    }
}
