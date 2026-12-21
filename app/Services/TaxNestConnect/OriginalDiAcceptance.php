<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use DomainException;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/** Only the original Connect sender calls this after it verifies an authoritative reply.
 * No transport, lookup endpoint, historical scan, ERP model listener or retry worker.
 */
final class OriginalDiAcceptance
{
    public function persist(int $inboxId, Invoice $native): void
    {
        if (DB::transactionLevel() < 1 || ! $native->exists || $native->source !== NativeDiSandboxBinding::SOURCE
            || $native->fiscal_submission_state !== DiFiscalSubmissionState::ACCEPTED
            || $native->fiscal_submission_provenance !== 'fbr_authoritative_acknowledgement'
            || $native->status !== 'locked' || ! is_string($native->fbr_invoice_number) || trim($native->fbr_invoice_number) === ''
            || $native->fbr_invoice_id !== $native->fbr_invoice_number) {
            throw new LogicException('An authorized original DI acceptance transaction is required.');
        }
        if ($native->fiscal_submission_environment === 'sandbox' && $native->fbr_status === 'sandbox') {
            // Consume only the claim and unique provider acknowledgement already locked by the sandbox sender.
            $claim = DB::table('connect_di_sandbox_dispatches as d')
                ->join('connect_invoice_inbox as i', 'i.id', '=', 'd.inbox_id')
                ->join('connect_di_links as l', fn ($join) => $join->on('l.inbox_id', '=', 'd.inbox_id')->on('l.native_invoice_id', '=', 'd.native_invoice_id'))
                ->join('connect_di_sandbox_acknowledgements as a', 'a.inbox_id', '=', 'd.inbox_id')
                ->where('d.inbox_id', $inboxId)->where('d.native_invoice_id', $native->id)->where('d.state', 'claimed')
                ->whereNotNull('d.claimed_at')->whereNull('d.finished_at')->where('d.wire_digest', $native->fiscal_payload_hash)
                ->where('i.company_id', $native->company_id)->where('i.branch_id', $native->branch_id)
                ->where('i.service', 'fbr_di')->where('i.environment', 'sandbox')->where('i.dispatch_intended', true)
                ->where('i.payload_hash', $native->di_api_request_hash)->where('a.conflicted', false)
                ->where('a.reference_hash', DiSandboxDispatch::referenceHash($native->fbr_invoice_number))
                ->lockForUpdate()->first(['d.inbox_id']);
            if (! $claim) {
                throw new DomainException('Original sandbox acknowledgement claim unavailable.');
            }
            $native->saveQuietly();

            return;
        }
        $production = app()->environment('production') && config('taxnest-connect.di_production_dispatch') === true
            && ProductionPurchaseAdmission::usageEnabled((int) $native->company_id);
        if ((! SandboxRuntime::permitsNewWork() && ! $production) || $native->fiscal_submission_environment !== 'production' || $native->fbr_status !== 'production') {
            throw new LogicException('Production Connect DI completion is disabled.');
        }

        Company::withoutGlobalScopes()->whereKey($native->company_id)->lockForUpdate()->firstOrFail(['id']);
        $original = DB::table('connect_invoice_inbox')->where('id', $inboxId)->where('company_id', $native->company_id)
            ->where('branch_id', $native->branch_id)->where('service', 'fbr_di')->where('environment', 'production')
            ->where('dispatch_intended', true)->lockForUpdate()->first();
        $source = $original ? FrozenInvoiceSource::read($original) : null;
        $bound = DB::table('connect_di_links')->where('inbox_id', $inboxId)->where('native_invoice_id', $native->id)->lockForUpdate()->first();
        $prior = Invoice::withoutGlobalScopes()->whereKey($native->id)->where('company_id', $native->company_id)
            ->where('branch_id', $native->branch_id)->where('source', NativeDiSandboxBinding::SOURCE)
            ->where('fiscal_submission_environment', 'production')->lockForUpdate()->first();
        if (! $bound || ! $source || ! $prior || ! $prior->submitted_at) {
            throw new DomainException('The original DI dispatch cannot be verified.');
        }
        $identity = new InvoiceIdentity((int) $original->company_id, (int) $original->branch_id, 'production', 'fbr_di', $source['external_invoice_id']);
        if ($prior->client_reference !== NativeDiSandboxBinding::nativeReference($identity)
            || $prior->di_api_request_hash !== $original->payload_hash || ! is_string($prior->fiscal_payload_hash)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $prior->fiscal_payload_hash)) {
            throw new DomainException('The original DI dispatch cannot be verified.');
        }
        if ($prior->fiscal_submission_state === DiFiscalSubmissionState::ACCEPTED
            && $prior->fiscal_submission_provenance === 'fbr_authoritative_acknowledgement'
            && $prior->fbr_invoice_number === $native->fbr_invoice_number && $prior->fbr_invoice_id === $native->fbr_invoice_number) {
            // Old acceptances, later reads and duplicate callbacks cannot open a financial event.
            return;
        }
        if ($production && ($prior->fiscal_submission_provenance !== 'connect_production_reserved'
            || $prior->fiscal_payload_hash !== $native->fiscal_payload_hash)) {
            throw new DomainException('The original DI reservation does not match.');
        }
        if (! in_array($prior->fiscal_submission_state, [DiFiscalSubmissionState::SUBMITTING, DiFiscalSubmissionState::VERIFICATION_REQUIRED], true)
            || $prior->fbr_invoice_number !== null || $prior->fbr_invoice_id !== null || $prior->fiscal_acknowledged_at !== null) {
            throw new DomainException('DI completion requires the original outstanding attempt.');
        }

        // Copy only the verified acknowledgement fields onto the locked record, preserving all original fiscal inputs.
        DiFiscalSubmissionState::accepted($prior, $native->fbr_invoice_number, 'production', 'fbr_authoritative_acknowledgement');
        if ($production) {
            $prior->qr_data = $native->fbr_invoice_number;
        }
        $prior->integrity_hash = \App\Services\IntegrityHashService::generate($prior);
        if (! DiSandboxDispatch::issuedReference($prior->fbr_invoice_number, [$identity->sourceInvoiceId, $original->reference,
            $prior->client_reference, $prior->invoice_number, $prior->internal_invoice_number, $prior->buyer_ntn, $prior->buyer_cnic])
            || ! OriginalDiProviderEvidence::matches($prior)) {
            throw new DomainException('The regulator acknowledgement does not match the original DI submission.');
        }
        $prior->saveQuietly();
        if (! $production && (! CommercialRehearsal::enabled() || config('taxnest-connect-billing.di_metering_enabled') !== true)) {
            return;
        }
        $event = self::digest($identity, $inboxId, $prior);
        $admission = DB::table('connect_invoice_admissions')->where('inbox_id', $inboxId)->where('identity_hash', $identity->key());
        if ((clone $admission)->whereNull('di_usage_completion_hash')->whereNull('di_usage_completion_state')
            ->update(['di_usage_completion_hash' => $event, 'di_usage_completion_state' => 'pending']) !== 1) {
            return;
        }
        try {
            $posted = app(PaidInvoiceUsage::class)->recordAcceptedDi($identity, $event);
        } catch (Throwable $error) {
            // A transaction destroyed by the DB must be retried only at the local commit boundary.
            if ((new ConcurrencyErrorDetector)->causedByConcurrencyError($error)
                || (new LostConnectionDetector)->causedByLostConnection($error)) {
                throw $error;
            }
            // Never log native payloads, responses, bank evidence or exception details.
            Log::warning('Connect DI usage held after original acknowledgement.');
            $posted = null;
        }
        $admission->where('di_usage_completion_hash', $event)->where('di_usage_completion_state', 'pending')
            ->update(['di_usage_completion_state' => $posted ? 'recorded' : 'held']);
    }

    public static function digest(InvoiceIdentity $identity, int $inboxId, Invoice $native): string
    {
        return hash('sha256', json_encode(['connect_di_acceptance_v1', $identity->key(), $inboxId, (int) $native->id,
            $native->di_api_request_hash, $native->fiscal_payload_hash, $native->fbr_invoice_number,
            $native->fiscal_acknowledged_at->timestamp], JSON_THROW_ON_ERROR));
    }
}
