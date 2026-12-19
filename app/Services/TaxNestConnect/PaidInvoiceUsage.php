<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Models\SubscriptionInvoice;
use App\Services\DiFiscalSubmissionState;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Internal usage ledger, independent of provider dispatch and payment collection.
 * No webhook, cost supplied by a caller, local acceptance, or print can post usage.
 */
final class PaidInvoiceUsage
{
    /** Only the server-authenticated grant and normalized original are accepted here. */
    public function admit(InvoiceIdentity $identity, array $payload, int $grantId, int $generation): object
    {
        if ($identity->environment !== 'production' || ($payload['external_invoice_id'] ?? null) !== $identity->sourceInvoiceId) {
            throw new DomainException('Invalid commercial invoice identity.');
        }

        return DB::transaction(function () use ($identity, $payload, $grantId, $generation) {
            Company::whereKey($identity->companyId)->lockForUpdate()->firstOrFail();
            $existing = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first();
            if ($existing) {
                // Recovery has its own authentication policy. Never attach a
                // new purchase/term to a historical or intake-only invoice.
                throw new DomainException('Invoice already exists. Use scoped recovery.');
            }
            $term = app(PaidAdmission::class)->resolve($identity, $grantId, $generation);
            $inbox = app(InvoiceInbox::class)->receive($identity, $payload, true);
            DB::table('connect_invoice_admissions')->insert([
                'inbox_id' => $inbox->id, 'identity_hash' => $identity->key(), 'entitlement_id' => $term['entitlement_id'],
                'purchase_document_id' => $term['purchase_document_id'], 'quote_reference' => $term['quote_reference'],
                'quote_hash' => $term['quote_hash'], 'admitted_epoch' => now()->timestamp,
            ]);

            return $inbox;
        }, 3);
    }

    /** Reconcile a single original from existing provider evidence. No dispatch or payment collection. */
    public function recordAcceptedDi(InvoiceIdentity $identity, ?string $completion = null): ?object
    {
        if (! ProductionPurchaseAdmission::usageEnabled($identity->companyId)
            && (! CommercialRehearsal::enabled() || config('taxnest-connect-billing.di_metering_enabled') !== true)) {
            return null;
        }

        return $this->reconcile($identity, DB::transactionLevel() > 0 ? $completion : null);
    }

    /** Re-check evidence for an existing accrual. This path cannot insert usage. */
    public function verifyRecordedDi(InvoiceIdentity $identity): ?object
    {
        return $this->reconcile($identity, null);
    }

    /** Called under the original production callback transaction, never from a vendor read. */
    public function recordAcceptedPos(InvoiceIdentity $identity): ?object
    {
        if (DB::transactionLevel() < 1 || ! ProductionPurchaseAdmission::usageEnabled($identity->companyId)
            || ! in_array($identity->service, ['pra_eims', 'fbr_pos'], true)) {
            return null;
        }

        try {
            return $this->reconcile($identity, null, true);
        } catch (\Throwable $error) {
            // Roll back only the billing savepoint. A ledger problem must never erase a provider acknowledgement.
            if ((new \Illuminate\Database\ConcurrencyErrorDetector)->causedByConcurrencyError($error)
                || (new \Illuminate\Database\LostConnectionDetector)->causedByLostConnection($error)) {
                throw $error;
            }
            \Illuminate\Support\Facades\Log::warning('Connect POS usage held after original acknowledgement.');

            return null;
        }
    }

    /** Statements can only consume pre-existing ledger entries, even if called during a write transaction. */
    public function verifyRecordedPos(InvoiceIdentity $identity): ?object
    {
        if (! in_array($identity->service, ['pra_eims', 'fbr_pos'], true)) {
            return null;
        }

        return $this->reconcile($identity, null, true, true);
    }

    private function reconcile(InvoiceIdentity $identity, ?string $completion, bool $pos = false, bool $readOnly = false): ?object
    {
        if ($identity->environment !== 'production' || (! $pos && $identity->service !== 'fbr_di')) {
            return null;
        }

        return DB::transaction(function () use ($identity, $completion, $readOnly) {
            if (! Company::withoutGlobalScopes()->whereKey($identity->companyId)->lockForUpdate()->first(['id'])) {
                return null;
            }
            $inbox = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())
                ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
                ->where('service', $identity->service)->where('environment', 'production')->where('dispatch_intended', true)
                ->lockForUpdate()->first();
            if (! $inbox || ! $this->original($inbox, $identity)) {
                return null;
            }
            $admission = DB::table('connect_invoice_admissions')->where('inbox_id', $inbox->id)
                ->where('identity_hash', $identity->key())->lockForUpdate()->first();
            if (! $admission) {
                return null;
            }
            $admitted = (int) $admission->admitted_epoch;
            $module = $identity->service === 'fbr_pos' ? 'fbr_pos_ims' : $identity->service;
            $native = null;
            if ($identity->service === 'fbr_di') {
                $claim = DB::table('connect_di_links')->where('inbox_id', $inbox->id)->lockForUpdate()->first();
                if (! $claim) {
                    return null;
                }
                $native = Invoice::withoutGlobalScopes()->whereKey($claim->native_invoice_id)
                    ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
                    ->where('source', NativeDiSandboxBinding::SOURCE)
                    ->where('client_reference', NativeDiSandboxBinding::nativeReference($identity))
                    ->where('fiscal_submission_environment', 'production')->where('fbr_status', 'production')
                    ->where('fiscal_submission_state', DiFiscalSubmissionState::ACCEPTED)
                    ->where('fiscal_submission_provenance', 'fbr_authoritative_acknowledgement')
                    ->where('status', 'locked')->where('is_fbr_processing', false)->lockForUpdate()->first();
                if (! $native || ! $native->fiscal_acknowledged_at || ! $native->submitted_at
                    || ! is_string($native->di_api_request_hash) || ! hash_equals($inbox->payload_hash, $native->di_api_request_hash)
                    || ! is_string($native->fbr_invoice_number) || trim($native->fbr_invoice_number) === ''
                    || $native->fbr_invoice_number !== $native->fbr_invoice_id) {
                    return null;
                }
                $accepted = $native->fiscal_acknowledged_at->timestamp;
                try {
                    $submitted = CarbonImmutable::parse($native->submitted_at)->timestamp;
                } catch (\Carbon\Exceptions\InvalidFormatException) {
                    return null;
                }
                if (! OriginalDiProviderEvidence::matches($native)) {
                    return null;
                }
                if ($submitted < $admitted || $accepted < $submitted || $accepted > now()->timestamp) {
                    return null;
                }
                $number = trim($native->fbr_invoice_number);
            } else {
                // Never derive an accrual from the inbox status or a number provided by the caller.
                $number = match ($identity->service) {
                    'pra_eims' => ProductionPraDispatch::verifiedNumber($inbox),
                    'fbr_pos' => ProductionImsDispatch::verifiedNumber($inbox),
                };
                if (! is_string($number) || trim($number) === '' || ! $inbox->updated_at) {
                    return null;
                }
                $number = strtoupper(trim($number));
                $accepted = CarbonImmutable::parse($inbox->updated_at)->timestamp;
                if ($accepted < $admitted || $accepted > now()->timestamp) {
                    return null;
                }
            }
            $term = ScopedProductEntitlement::whereKey($admission->entitlement_id)->where('scope_type', 'company_installation')
                ->where('scope_id', $identity->companyId)->where('product_key', 'taxnest_connect')->where('module_key', $module)
                ->where('source_reference', 'connect-purchase:'.$admission->quote_reference)
                ->where('starts_at_epoch', '<=', $admitted)->where('ends_at_epoch', '>', $accepted)
                ->where(fn ($q) => $q->whereNull('revoked_at_epoch')->orWhere('revoked_at_epoch', '>', $accepted))
                ->lockForUpdate()->first();
            $quote = DB::table('connect_billing_quotes')->where('company_id', $identity->companyId)
                ->where('reference', $admission->quote_reference)->where('snapshot_hash', $admission->quote_hash)->lockForUpdate()->first();
            $terms = $quote ? BillingQuoteSnapshot::verified($quote) : null;
            $doc = SubscriptionInvoice::whereKey($admission->purchase_document_id)->where('company_id', $identity->companyId)
                ->whereNull('subscription_id')->lockForUpdate()->first();
            $proof = $doc && $quote ? PaymentProof::whereKey($doc->payment_proof_id)->where('company_id', $identity->companyId)
                ->where('connect_quote_id', $quote->id)->where('status', 'verified')->where('request_type', PaymentProof::CONNECT_PURCHASE)
                ->lockForUpdate()->first() : null;
            $receipt = $doc?->payments()->lockForUpdate()->get();
            if (! $term || $receipt?->count() !== 1
                || ! PaidPurchaseEvidence::matches($identity->companyId, $quote, $terms, $proof, $doc, $receipt->first())
                || ($terms['service'] ?? null) !== $module
                || ($terms['currency'] ?? null) !== 'PKR' || ! is_int($terms['invoice_allowance']) || $terms['invoice_allowance'] < 1
                || ! is_int($terms['overage_unit_minor']) || $terms['overage_unit_minor'] < 0
                || ($doc->document_snapshot['connect_quote']['snapshot_hash'] ?? null) !== $admission->quote_hash
                || ($receipt->first()->receipt_snapshot['connect_quote']['snapshot_hash'] ?? null) !== $admission->quote_hash) {
                return null;
            }
            // Same fiscal identifier for this tenant/provider must never be
            // chargeable twice, even with different external IDs or branches.
            $fiscal = hash('sha256', json_encode([$identity->companyId, $identity->service, 'production', $number], JSON_THROW_ON_ERROR));
            $rows = DB::table('connect_accepted_usage');
            $existing = (clone $rows)->where('inbox_id', $inbox->id)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->fiscal_hash !== $fiscal || ($native ? (int) $existing->native_invoice_id !== (int) $native->id : $existing->native_invoice_id !== null)
                    || (int) $existing->ordinal < 1
                    || (int) $existing->charge_minor !== ((int) $existing->ordinal > $terms['invoice_allowance'] ? $terms['overage_unit_minor'] : 0)
                    || (int) $existing->entitlement_id !== (int) $term->id || (int) $existing->accepted_epoch !== $accepted) {
                    throw new DomainException('Existing usage conflicts with provider evidence.');
                }

                return $existing;
            }
            if ($readOnly) {
                return null;
            }
            if ($native && ($completion === null || ($admission->di_usage_completion_state ?? null) !== 'pending'
                || ($admission->di_usage_completion_hash ?? null) !== $completion
                || ! hash_equals(OriginalDiAcceptance::digest($identity, (int) $inbox->id, $native), $completion))) {
                return null;
            }
            if ((clone $rows)->where('fiscal_hash', $fiscal)->when($native, fn ($q) => $q->orWhere('native_invoice_id', $native->id))->lockForUpdate()->first()) {
                throw new DomainException('Provider acceptance is already attributed to a different invoice.');
            }
            $last = (clone $rows)->where('entitlement_id', $term->id)->orderByDesc('ordinal')->lockForUpdate()->first(['ordinal']);
            $ordinal = ((int) ($last->ordinal ?? 0)) + 1;
            $rows->insert(['inbox_id' => $inbox->id, 'native_invoice_id' => $native?->id, 'fiscal_hash' => $fiscal,
                'entitlement_id' => $term->id, 'ordinal' => $ordinal, 'accepted_epoch' => $accepted,
                'charge_minor' => $ordinal > $terms['invoice_allowance'] ? $terms['overage_unit_minor'] : 0]);

            return (clone $rows)->where('inbox_id', $inbox->id)->first();
        }, 3);
    }

    private function original(object $record, InvoiceIdentity $identity): bool
    {
        try {
            $data = json_decode(Crypt::decryptString($record->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);

            return is_array($data) && ($data['external_invoice_id'] ?? null) === $identity->sourceInvoiceId
                && hash_equals($record->payload_hash, InvoiceIdentity::digest($data));
        } catch (DecryptException|\JsonException|\InvalidArgumentException) {
            return false;
        }
    }
}
