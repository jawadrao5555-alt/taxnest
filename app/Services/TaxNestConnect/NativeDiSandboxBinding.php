<?php

namespace App\Services\TaxNestConnect;

use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Internal, no-dispatch foundation. Only pass an identity derived from an
 * authorized grant. This neither creates a native draft nor authorizes its use.
 */
final class NativeDiSandboxBinding
{
    public const SOURCE = 'connect_di';

    public static function nativeReference(InvoiceIdentity $identity): string
    {
        return 'connect-di:'.$identity->key();
    }

    /** Allow an exact replay, but never update either side of an existing binding. */
    public function bind(InvoiceIdentity $identity, int $nativeInvoiceId): void
    {
        if ($identity->service !== 'fbr_di' || $identity->environment !== 'sandbox' || $nativeInvoiceId < 1) {
            throw new DomainException('Native DI binding requires an authorized sandbox DI identity.');
        }

        DB::transaction(function () use ($identity, $nativeInvoiceId): void {
            // Serializes claims for both sides of a company-local binding.
            $company = DB::table('companies')->where('id', $identity->companyId)->lockForUpdate()->first();
            if ($company?->fbr_environment !== 'sandbox' || ! DB::table('branches')
                ->where('id', $identity->branchId)->where('company_id', $identity->companyId)
                ->where('is_active', true)->exists()) {
                throw new DomainException('Native DI sandbox configuration does not match the authorized scope.');
            }

            $inbox = DB::table('connect_invoice_inbox')
                ->where('identity_hash', $identity->key())
                ->where('company_id', $identity->companyId)
                ->where('branch_id', $identity->branchId)
                ->where('environment', 'sandbox')
                ->where('service', 'fbr_di')
                ->lockForUpdate()->first();

            $invoice = Invoice::withoutGlobalScopes()->whereKey($nativeInvoiceId)
                ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
                ->lockForUpdate()->first();

            if ($inbox === null || $invoice === null
                || $invoice->source !== self::SOURCE
                || $invoice->client_reference !== self::nativeReference($identity)
                || $invoice->fiscal_submission_environment !== 'sandbox'
                || ! is_string($invoice->di_api_request_hash)
                || ! $this->matchesOriginalPayload($identity, $inbox)
                || ! hash_equals($inbox->payload_hash, $invoice->di_api_request_hash)) {
                throw new DomainException('Native DI draft does not match the original Connect invoice.');
            }

            $link = DB::table('connect_di_links')->where('inbox_id', $inbox->id)->first();
            if ($link !== null && (int) $link->native_invoice_id === $nativeInvoiceId) {
                return;
            }
            if ($link !== null || DB::table('connect_di_links')->where('native_invoice_id', $nativeInvoiceId)->exists()) {
                throw new DomainException('Native DI invoice correlation cannot be rebound.');
            }
            if ($inbox->status !== 'received'
                || (bool) $inbox->dispatch_intended
                || $invoice->status !== 'draft'
                || ! in_array($invoice->fiscal_submission_state, [null, DiFiscalSubmissionState::DRAFT], true)
                || $invoice->is_fbr_processing || $invoice->submitted_at !== null
                || $invoice->fbr_invoice_number !== null || $invoice->fbr_invoice_id !== null) {
                throw new DomainException('Only an undispatched sandbox draft can be bound.');
            }

            DB::table('connect_di_links')->insert([
                'inbox_id' => $inbox->id,
                'native_invoice_id' => $nativeInvoiceId,
                'created_at' => now(),
            ]);
        }, 3);
    }

    /**
     * Read status by the original authorized identity only. An unbound or
     * damaged claim never falls back to a legacy invoice or a new submission.
     */
    public function recover(InvoiceIdentity $identity): ?array
    {
        if ($identity->service !== 'fbr_di' || $identity->environment !== 'sandbox') {
            return null;
        }

        $inbox = DB::table('connect_invoice_inbox as inbox')
            ->join('companies', 'companies.id', '=', 'inbox.company_id')
            ->join('branches', fn ($join) => $join->on('branches.id', '=', 'inbox.branch_id')
                ->on('branches.company_id', '=', 'inbox.company_id'))
            ->leftJoin('connect_di_links as link', 'link.inbox_id', '=', 'inbox.id')
            ->leftJoin('invoices as native', fn ($join) => $join
                ->on('native.id', '=', 'link.native_invoice_id')
                ->on('native.company_id', '=', 'inbox.company_id')
                ->on('native.branch_id', '=', 'inbox.branch_id'))
            ->where('inbox.company_id', $identity->companyId)
            ->where('inbox.branch_id', $identity->branchId)
            ->where('inbox.service', 'fbr_di')
            ->where('inbox.environment', 'sandbox')
            ->where('inbox.identity_hash', $identity->key())
            ->whereNull('companies.deleted_at')
            ->where('companies.status', 'approved')
            ->where('companies.company_status', 'active')
            ->where('branches.is_active', true)
            ->first([
                'inbox.reference', 'inbox.payload_hash', 'inbox.payload_encrypted', 'inbox.dispatch_intended',
                'link.native_invoice_id as bound_invoice_id', 'native.source', 'native.client_reference',
                'native.di_api_request_hash', 'native.fiscal_submission_state', 'native.fiscal_submission_environment',
                'native.fiscal_submission_provenance', 'native.fiscal_acknowledged_at', 'native.fbr_invoice_number',
                'native.fbr_invoice_id', 'native.fbr_status', 'native.status as native_status', 'native.is_fbr_processing',
            ]);

        if ($inbox === null) {
            return null;
        }

        $result = [
            'reference' => $inbox->reference,
            'environment' => 'sandbox',
            'service' => 'fbr_di',
            'status' => 'verification_pending',
            'fiscal_number' => null,
            'qr_payload' => null,
        ];
        if (! $this->matchesOriginalPayload($identity, $inbox)) {
            return $result;
        }
        if ($inbox->bound_invoice_id === null && ! $inbox->dispatch_intended) {
            return array_replace($result, ['status' => 'received']);
        }

        if ($inbox->source !== self::SOURCE
            || $inbox->client_reference !== self::nativeReference($identity)
            || $inbox->fiscal_submission_environment !== 'sandbox'
            || ! is_string($inbox->di_api_request_hash)
            || ! hash_equals($inbox->payload_hash, $inbox->di_api_request_hash)) {
            return $result;
        }

        if (! $inbox->dispatch_intended) {
            return $inbox->native_status === 'draft' && ! $inbox->is_fbr_processing
                && in_array($inbox->fiscal_submission_state, [null, DiFiscalSubmissionState::DRAFT], true)
                && $inbox->fbr_invoice_number === null && $inbox->fbr_invoice_id === null
                ? array_replace($result, ['status' => 'draft'])
                : $result;
        }

        // Narrowly trust only the native engine's direct authoritative
        // acknowledgement, not a sandbox simulator, manual mark, or override.
        if ($inbox->fiscal_submission_state === DiFiscalSubmissionState::REJECTED
            && $inbox->fiscal_submission_provenance === 'explicit_regulator_rejection'
            && $inbox->native_status === 'failed' && $inbox->fbr_status === 'failed' && ! $inbox->is_fbr_processing
            && $inbox->fbr_invoice_number === null && $inbox->fbr_invoice_id === null) {
            return array_replace($result, ['status' => 'rejected']);
        }
        $number = $inbox->fbr_invoice_number;
        if ($inbox->fiscal_submission_state !== DiFiscalSubmissionState::ACCEPTED
            || $inbox->fiscal_submission_provenance !== 'fbr_authoritative_acknowledgement'
            || $inbox->fiscal_acknowledged_at === null
            || $inbox->native_status !== 'locked'
            || $inbox->fbr_status !== 'sandbox'
            || $inbox->is_fbr_processing
            || ! is_string($number)
            || trim($number) === ''
            || $number !== $inbox->fbr_invoice_id) {
            return $result;
        }

        // The native invoice renderer encodes the fiscal number alone.
        return array_replace($result, ['status' => 'accepted', 'fiscal_number' => $number, 'qr_payload' => $number]);
    }

    private function matchesOriginalPayload(InvoiceIdentity $identity, object $inbox): bool
    {
        try {
            $payload = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, 512, JSON_THROW_ON_ERROR);

            return is_array($payload)
                && ($payload['external_invoice_id'] ?? null) === $identity->sourceInvoiceId
                && hash_equals($inbox->payload_hash, InvoiceIdentity::digest($payload));
        } catch (DecryptException | InvalidArgumentException | JsonException) {
            return false;
        }
    }
}
