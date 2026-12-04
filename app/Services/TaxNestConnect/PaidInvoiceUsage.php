<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\FbrLog;
use App\Models\Invoice;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Models\SubscriptionInvoice;
use App\Services\DiFiscalSubmissionState;
use App\Services\FbrService;
use App\Services\IntegrityHashService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Internal only. Production credentials and submission routes remain unavailable.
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
    public function recordAcceptedDi(InvoiceIdentity $identity): ?object
    {
        if (! CommercialRehearsal::enabled() || config('taxnest-connect-billing.di_metering_enabled') !== true) {
            return null;
        }

        return $this->reconcile($identity, true);
    }

    /** Re-check evidence for an existing accrual. This path cannot insert usage. */
    public function verifyRecordedDi(InvoiceIdentity $identity): ?object
    {
        return $this->reconcile($identity, false);
    }

    private function reconcile(InvoiceIdentity $identity, bool $post): ?object
    {
        if ($identity->environment !== 'production' || $identity->service !== 'fbr_di') {
            return null;
        }

        return DB::transaction(function () use ($identity, $post) {
            if (! Company::withoutGlobalScopes()->whereKey($identity->companyId)->lockForUpdate()->first(['id'])) {
                return null;
            }
            $inbox = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())
                ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
                ->where('service', 'fbr_di')->where('environment', 'production')->where('dispatch_intended', true)
                ->lockForUpdate()->first();
            if (! $inbox || ! $this->original($inbox, $identity)) {
                return null;
            }
            $admission = DB::table('connect_invoice_admissions')->where('inbox_id', $inbox->id)
                ->where('identity_hash', $identity->key())->lockForUpdate()->first();
            $claim = DB::table('connect_di_links')->where('inbox_id', $inbox->id)->lockForUpdate()->first();
            if (! $admission || ! $claim) {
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
            $admitted = (int) $admission->admitted_epoch;
            try {
                $submitted = CarbonImmutable::parse($native->submitted_at)->timestamp;
            } catch (\Carbon\Exceptions\InvalidFormatException) {
                return null;
            }
            if (! $this->providerEvidence($native)) {
                return null;
            }
            if ($submitted < $admitted || $accepted < $submitted || $accepted > now()->timestamp) {
                return null;
            }
            $term = ScopedProductEntitlement::whereKey($admission->entitlement_id)->where('scope_type', 'company_installation')
                ->where('scope_id', $identity->companyId)->where('product_key', 'taxnest_connect')->where('module_key', 'fbr_di')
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
                || ($terms['service'] ?? null) !== 'fbr_di'
                || ($terms['currency'] ?? null) !== 'PKR' || ! is_int($terms['invoice_allowance']) || $terms['invoice_allowance'] < 1
                || ! is_int($terms['overage_unit_minor']) || $terms['overage_unit_minor'] < 0
                || ($doc->document_snapshot['connect_quote']['snapshot_hash'] ?? null) !== $admission->quote_hash
                || ($receipt->first()->receipt_snapshot['connect_quote']['snapshot_hash'] ?? null) !== $admission->quote_hash) {
                return null;
            }
            // Same fiscal identifier for this tenant/provider must never be
            // chargeable twice, even with different external IDs or branches.
            $fiscal = hash('sha256', json_encode([$identity->companyId, 'fbr_di', 'production', trim($native->fbr_invoice_number)], JSON_THROW_ON_ERROR));
            $rows = DB::table('connect_accepted_usage');
            $existing = (clone $rows)->where('inbox_id', $inbox->id)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->fiscal_hash !== $fiscal || (int) $existing->native_invoice_id !== (int) $native->id
                    || (int) $existing->ordinal < 1
                    || (int) $existing->charge_minor !== ((int) $existing->ordinal > $terms['invoice_allowance'] ? $terms['overage_unit_minor'] : 0)
                    || (int) $existing->entitlement_id !== (int) $term->id || (int) $existing->accepted_epoch !== $accepted) {
                    throw new DomainException('Existing usage conflicts with provider evidence.');
                }

                return $existing;
            }
            if (! $post) {
                return null;
            }
            if ((clone $rows)->where('fiscal_hash', $fiscal)->orWhere('native_invoice_id', $native->id)->lockForUpdate()->first()) {
                throw new DomainException('Provider acceptance is already attributed to a different invoice.');
            }
            $last = (clone $rows)->where('entitlement_id', $term->id)->orderByDesc('ordinal')->lockForUpdate()->first(['ordinal']);
            $ordinal = ((int) ($last->ordinal ?? 0)) + 1;
            $rows->insert(['inbox_id' => $inbox->id, 'native_invoice_id' => $native->id, 'fiscal_hash' => $fiscal,
                'entitlement_id' => $term->id, 'ordinal' => $ordinal, 'accepted_epoch' => $accepted,
                'charge_minor' => $ordinal > $terms['invoice_allowance'] ? $terms['overage_unit_minor'] : 0]);

            return (clone $rows)->where('inbox_id', $inbox->id)->first();
        }, 3);
    }

    private function providerEvidence(Invoice $native): bool
    {
        // The local status alone cannot post a charge. Require the retained
        // success from the native client for this exact production invoice.
        $logs = FbrLog::where('invoice_id', $native->id)->where('status', 'success')
            ->where('environment_used', 'production')->lockForUpdate()->limit(2)->get();
        if ($logs->count() !== 1 || $logs[0]->failure_type || $logs[0]->failure_category
            || ! is_string($native->fiscal_payload_hash) || ! is_string($native->integrity_hash)) {
            return false;
        }
        $native->setRelation('items', $native->items()->orderBy('id')->lockForUpdate()->get());
        if (! hash_equals($native->integrity_hash, IntegrityHashService::generate($native))) {
            return false;
        }
        $native->load('company');
        if (! $native->company) {
            return false;
        }
        $native->company->setAttribute('fbr_environment', 'production');
        try {
            $payload = app(FbrService::class)->buildPayload($native, true);
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            $request = json_decode($logs[0]->request_payload, true, flags: JSON_THROW_ON_ERROR);
            $response = json_decode($logs[0]->response_payload, true, flags: JSON_THROW_ON_ERROR);

            return ! empty($payload['items'])
                && hash_equals($native->fiscal_payload_hash, hash('sha256', json_encode($payload, $flags | JSON_PRESERVE_ZERO_FRACTION)))
                && ($request['redacted'] ?? null) === true
                && ($request['payload_sha256'] ?? null) === hash('sha256', json_encode($payload, $flags))
                && ($response['redacted'] ?? null) === true && is_string($response['response_sha256'] ?? null)
                && preg_match('/\A[a-f0-9]{64}\z/', $response['response_sha256']) === 1
                && ($response['invoiceNumber'] ?? null) === $native->fbr_invoice_number;
        } catch (\JsonException|\TypeError) {
            return false;
        }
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
