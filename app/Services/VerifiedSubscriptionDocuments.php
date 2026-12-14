<?php

namespace App\Services;

use App\Services\TaxNestConnect\ProductionPurchaseAdmission;
use App\Models\{AdminUser, Company, PaymentProof, Subscription, SubscriptionInvoice, SubscriptionPayment};
use App\Services\TaxNestConnect\BillingQuoteSnapshot;
use Illuminate\Support\Facades\{DB, Schema};

/** Documents the existing reviewed assignment; does not grant access or move money. */
final class VerifiedSubscriptionDocuments
{
    public const HISTORICAL_DISCOUNT = 'historical_package_discount';

    public static function record(PaymentProof $proof, Subscription $subscription, float $received, ?\Carbon\CarbonInterface $paidOn = null, ?SubscriptionInvoice $legacy = null, ?array $historicalDiscount = null): ?SubscriptionInvoice
    {
        // Keep the existing deploy-before-migrate / minimal legacy-schema path.
        // A partially migrated document schema must fail and roll back approval.
        if (!Schema::hasColumn('subscription_invoices', 'payment_proof_id')) return null;
        if (DB::transactionLevel() < 1 || $proof->status !== 'verified' || !$proof->verified_by
            || (int) $proof->company_id !== (int) $subscription->company_id
            || (int) $proof->subscription_id !== (int) $subscription->id || !is_finite($received) || $received <= 0) {
            throw new \LogicException('Verified subscription documents require an atomic, scoped reviewed payment.');
        }
        if (($proof->admin_settlement_origin === PaymentProof::HISTORICAL_DISCOUNT_ORIGIN) !== ($historicalDiscount !== null)
            || ($historicalDiscount !== null && (!$paidOn || $legacy || !self::matchesHistoricalDiscount($historicalDiscount, $subscription->final_price, $received)))) {
            throw new \LogicException('Historical discounts require a reconciled amount and original payment date on a new document.');
        }
        $expected = $historicalDiscount !== null ? $historicalDiscount['net_paisa'] / 100
            : round((float) (($proof->distributor_quote_snapshot)['net_quote'] ?? $subscription->final_price), 2);
        return self::recordDocument($proof, $subscription, $received, $expected,
            'subscription', $subscription->purchase_snapshot, $proof->distributor_quote_snapshot, $paidOn, $legacy, $historicalDiscount);
    }

    public static function matchesHistoricalDiscount(array $discount, mixed $gross, mixed $net): bool
    {
        if (!is_numeric($gross) || !is_numeric($net)) return false;

        $grossPaisa = (int) round((float) $gross * 100);
        $netPaisa = (int) round((float) $net * 100);
        $basisPoints = $discount['discount_basis_points'] ?? null;
        return ($discount['version'] ?? null) === 1
            && is_int($basisPoints) && $basisPoints > 0 && $basisPoints < 10000
            && $netPaisa > 0 && $grossPaisa > $netPaisa
            && ($discount['gross_paisa'] ?? null) === $grossPaisa
            && ($discount['net_paisa'] ?? null) === $netPaisa
            && ($discount['discount_paisa'] ?? null) === $grossPaisa - $netPaisa
            && $grossPaisa - $netPaisa === intdiv($grossPaisa * $basisPoints + 5000, 10000)
            && filled($discount['reason'] ?? null) && filled($discount['reference'] ?? null);
    }

    public static function recordAddon(
        PaymentProof $proof,
        ?Subscription $subscription,
        float $received,
        float $expected,
        string $kind,
        array $purchase,
        ?\Carbon\CarbonInterface $paidOn = null
    ): ?SubscriptionInvoice {
        if (!in_array($kind, ['extra_branch', 'pos_addon', 'ai_pages'], true)) {
            throw new \LogicException('Unknown verified add-on document kind.');
        }
        if (!Schema::hasColumn('subscription_invoices', 'payment_proof_id')) return null;
        if (DB::transactionLevel() < 1 || $proof->status !== 'verified' || !$proof->verified_by
            || !is_finite($received) || $received <= 0 || !is_finite($expected) || $expected < 0
            || ($subscription && (int) $subscription->company_id !== (int) $proof->company_id)) {
            throw new \LogicException('Verified add-on documents require an atomic, scoped reviewed payment.');
        }

        return self::recordDocument($proof, $subscription, $received, $expected, $kind, $purchase, null, $paidOn);
    }

    /** Internal documentary seam for an already-reviewed Connect proof. No approval or access grant. */
    public static function recordConnectPurchase(int $companyId, int $proofId): SubscriptionInvoice
    {
        if ((! \App\Services\TaxNestConnect\CommercialRehearsal::enabled() && ! ProductionPurchaseAdmission::enrolled($companyId))
            || DB::transactionLevel() < 1
            || session('impersonation.readonly')
            || ! Schema::hasTable('connect_billing_quotes')
            || ! Schema::hasColumn('payment_proofs', 'connect_quote_id')
            || ! Schema::hasColumn('subscription_invoices', 'payment_proof_id')) {
            throw new \LogicException('Connect documents require enabled billing, full schema and an approval transaction.');
        }
        $actor = AdminUser::requireBillingAdministrator();
        $company = Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
        $proof = PaymentProof::where('company_id', $company->id)->lockForUpdate()->findOrFail($proofId);
        if (! $proof->isConnectPurchase() || $proof->status !== 'verified'
            || $proof->subscription_id !== null || $proof->pricing_plan_id !== null
            || (int) $proof->verified_by !== (int) $actor->id || ! $proof->verified_at || ! $proof->connect_quote_id) {
            throw new \LogicException('Connect documents require an exact reviewed quote payment.');
        }
        $quote = DB::table('connect_billing_quotes')->where('company_id', $company->id)
            ->where('id', $proof->connect_quote_id)->lockForUpdate()->first();
        $terms = $quote ? BillingQuoteSnapshot::verified($quote) : null;
        $minor = $terms['quoted_total_minor'] ?? null;
        if (app()->environment('production') && (! ProductionPurchaseAdmission::permits($company, $terms['service'] ?? '')
            || ! DB::table('connect_bank_claims')->where('connect_proof_id', $proof->id)
                ->where('transfer_hash', hash('sha256', strtolower(trim((string) $proof->reference))))->lockForUpdate()->first())) {
            throw new \LogicException('Production Connect documents require a scoped, allocated transfer.');
        }
        // Native documents take decimals but proof comparison uses its exact DECIMAL value.
        if (! is_int($minor) || $minor <= 0 || $minor > 100000000000
            || ($terms['currency'] ?? null) !== 'PKR'
            || ! in_array($terms['service'] ?? null, BillingQuoteSnapshot::SERVICES, true)
            || ! is_string($terms['expires_on'] ?? null)
            || $proof->verified_at->toDateString() > $terms['expires_on']
            || $proof->amount !== sprintf('%d.%02d', intdiv($minor, 100), $minor % 100)) {
            throw new \LogicException('Connect proof does not match the authorized quote and amount.');
        }
        $binding = ['reference' => $quote->reference, 'snapshot_hash' => $quote->snapshot_hash];
        $document = self::recordDocument($proof, null, $minor / 100, $minor / 100,
            PaymentProof::CONNECT_PURCHASE, $terms, null, connectBinding: $binding);
        $receipt = $document->payments()->lockForUpdate()->sole();
        $matches = static fn (array $snapshot) => ($snapshot['kind'] ?? null) === PaymentProof::CONNECT_PURCHASE
            && ($snapshot['connect_quote']['reference'] ?? null) === $binding['reference']
            && ($snapshot['connect_quote']['snapshot_hash'] ?? null) === $binding['snapshot_hash']
            && ($snapshot['payment_proof_id'] ?? null) === (int) $proof->id
            && ($snapshot['review']['admin_id'] ?? null) === (int) $actor->id
            && ($snapshot['verified_received'] ?? null) === $proof->amount;
        if (! $matches($document->document_snapshot ?? []) || ! $matches($receipt->receipt_snapshot ?? [])
            || ($receipt->receipt_snapshot['invoice_number'] ?? null) !== $document->document_number
            || ! $document->isPaid() || (int) round($document->amount * 100) !== $minor
            || (int) round($receipt->amount * 100) !== $minor) {
            throw new \LogicException('Existing Connect documents do not match the reviewed payment.');
        }

        return $document;
    }

    private static function recordDocument(
        PaymentProof $proof,
        ?Subscription $subscription,
        float $received,
        float $expected,
        string $kind,
        ?array $purchase,
        ?array $quote,
        ?\Carbon\CarbonInterface $paidOn = null,
        ?SubscriptionInvoice $legacy = null,
        ?array $historicalDiscount = null,
        ?array $connectBinding = null
    ): SubscriptionInvoice {
        $existing = SubscriptionInvoice::where('payment_proof_id', $proof->id)->lockForUpdate()->first();
        if ($existing) {
            if ((int) $existing->company_id !== (int) $proof->company_id
                || ($subscription && (int) $existing->subscription_id !== (int) $subscription->id)
                || (!$subscription && $existing->subscription_id !== null)) {
                throw new \LogicException('Payment document attribution does not match.');
            }
            return $existing;
        }
        $company = Company::findOrFail($proof->company_id);
        $expected = round($expected, 2);
        $received = round($received, 2);
        if (!is_finite($expected) || $expected < 0) throw new \LogicException('Invalid subscription document amount.');
        $balance = max(0, round($expected - $received, 2));
        $excess = max(0, round($received - $expected, 2));
        $when = $proof->verified_at ?? now();
        $suffix = $when->format('Y').'-'.str_pad((string) $proof->id, 10, '0', STR_PAD_LEFT);
        $common = ['version' => 1, 'currency' => 'PKR', 'kind' => $kind,
            'company' => ['id' => (int) $company->id, 'name' => $company->name, 'product_type' => $company->product_type],
            'payment_proof_id' => (int) $proof->id, 'subscription_id' => $subscription?->id,
            'review' => ['admin_id' => (int) $proof->verified_by, 'at' => $when->toIso8601String()],
            'amount_due' => number_format($expected, 2, '.', ''), 'verified_received' => number_format($received, 2, '.', ''),
            'allocated' => number_format(min($expected, $received), 2, '.', ''),
            'remaining_balance' => number_format($balance, 2, '.', ''),
            // Evidence only: this is NOT an automatic reusable credit/refund.
            'unallocated_excess' => number_format($excess, 2, '.', '')];
        if (isset($quote[PosSignupBundle::KEY])) {
            $common[PosSignupBundle::KEY] = $quote[PosSignupBundle::KEY];
        }
        if ($historicalDiscount !== null) {
            $common[self::HISTORICAL_DISCOUNT] = $historicalDiscount;
        }
        if ($paidOn !== null) {
            $common['payment_date'] = $paidOn->toDateString();
            $common['payment_origin'] = $proof->admin_settlement_origin ?: 'verified_proof';
            $common['recorded_subscription'] = [
                'plan_id' => $subscription?->pricing_plan_id, 'cycle' => $subscription?->billing_cycle,
                'start' => $subscription?->start_date?->toDateString(), 'end' => $subscription?->end_date?->toDateString(),
            ];
        }
        if ($connectBinding !== null) {
            $common['connect_quote'] = $connectBinding;
        }
        $prefix = match ($kind) {
            'subscription' => 'SUB-',
            PaymentProof::CONNECT_PURCHASE => 'CON-',
            default => 'ADD-',
        };
        if ($legacy) {
            if ((int) $legacy->company_id !== (int) $company->id || (int) $legacy->subscription_id !== (int) $subscription?->id
                || $legacy->document_snapshot !== null || $legacy->payment_proof_id || $legacy->paid_at
                || !in_array($legacy->status, ['pending', 'unpaid'], true) || $legacy->payments()->exists()
                || round((float) $legacy->amount, 2) !== $received || $received !== $expected) {
                throw \Illuminate\Validation\ValidationException::withMessages(['payment' => 'The selected charge is not the exact unpaid package amount. Review existing payments.']);
            }
            $invoice = $legacy;
            $invoice->update(['status' => 'paid', 'paid_at' => $paidOn ?? $when]);
        } else {
            $invoice = SubscriptionInvoice::create(['company_id' => $company->id, 'subscription_id' => $subscription?->id,
                'payment_proof_id' => $proof->id, 'document_number' => $prefix.$suffix, 'amount' => $expected,
                'status' => $balance > 0 ? 'part_paid' : 'paid', 'due_date' => $when->toDateString(),
                'paid_at' => $balance > 0 ? null : ($paidOn ?? $when),
                'document_snapshot' => $common + ['purchase' => $purchase, 'distributor_quote' => $quote]]);
        }
        SubscriptionPayment::create(['subscription_invoice_id' => $invoice->id, 'amount' => $received,
            'payment_method' => $proof->payment_method, 'transaction_ref' => $proof->reference, 'paid_at' => $paidOn ?? $when,
            'receipt_number' => 'RCP-'.$suffix,
            'receipt_snapshot' => $common + ['invoice_number' => $invoice->document_number,
                'payment_method' => $proof->payment_method, 'transaction_ref' => $proof->reference]]);
        return $invoice;
    }
}
