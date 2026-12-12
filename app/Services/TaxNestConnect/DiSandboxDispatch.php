<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\SystemSetting;
use App\Services\DiFiscalSubmissionState;
use App\Services\FbrService;
use App\Services\IntegrityHashService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Freeze the one-way send boundary before network I/O. A claimed reservation can only be reconciled. */
final class DiSandboxDispatch
{
    public function __construct(private readonly FbrService $fbr) {}

    public function send(int $id): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('The DI sandbox worker must start after commit.');
        }
        if (! DiSandboxIntake::canDispatch()) {
            return;
        }
        $attempt = DB::transaction(function () use ($id) {
            if (! ($rows = $this->locked($id))) {
                return null;
            }
            [$company, $branch, $grant, $inbox, $row, $invoice] = $rows;
            if ($row->state !== 'queued' || $row->claimed_at !== null || $row->finished_at !== null) {
                return null;
            }
            if (! $grant || ! $grant->token_hash || (int) $grant->id !== (int) $row->grant_id
                || (int) $grant->generation !== (int) $row->grant_generation || ! $company->isActive()
                || $company->status !== 'approved' || $company->product_type !== 'di' || $company->fbr_environment !== 'sandbox'
                || ! $branch->is_active || SystemSetting::get('demo_mode', 'false') === 'true'
                || ! $this->verify($inbox, $row, $invoice)) {
                $this->block($id);

                return null;
            }
            $wire = Crypt::decryptString($row->wire_encrypted);
            $payload = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
            $token = $this->fbr->resolveDiToken($company, 'sandbox');
            if ($token === '' || ! DiSandboxIntake::profileMatches($company, $branch, $payload)) {
                $this->block($id);

                return null;
            }
            DB::table('connect_di_sandbox_dispatches')->where('inbox_id', $id)->update(['state' => 'claimed', 'claimed_at' => now()]);

            $source = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);

            return [$wire, $token, [$source['external_invoice_id'], $inbox->reference, $invoice->client_reference,
                $invoice->invoice_number, $payload['invoiceRefNo'], $payload['sellerNTNCNIC'], $payload['buyerNTNCNIC']]];
        }, 3);
        if (! $attempt) {
            return;
        }
        [$wire, $token, $nonFiscal] = $attempt;
        $result = $this->fbr->submitConnectDiSandbox($wire, $token);
        DB::transaction(function () use ($id, $result, $wire, $nonFiscal) {
            $rows = $this->locked($id);
            $row = $rows ? $rows[4] : DB::table('connect_di_sandbox_dispatches')->where('inbox_id', $id)->lockForUpdate()->first();
            if (! $row || $row->state !== 'claimed' || $row->wire_digest !== hash('sha256', $wire)) {
                return;
            }
            $number = $result['reference'] ?? null;
            $accepted = $result['state'] === 'accepted' && self::issuedReference($number, $nonFiscal);
            $number = $accepted ? $number : null;
            $state = $accepted ? 'accepted' : ($result['state'] === 'rejected' ? 'rejected' : 'verification_pending');
            $unique = true;
            if ($accepted) {
                $hash = self::referenceHash($number);
                $table = DB::table('connect_di_sandbox_acknowledgements');
                $table->insertOrIgnore(['reference_hash' => $hash, 'inbox_id' => $id, 'conflicted' => false]);
                $owner = $table->where('reference_hash', $hash)->lockForUpdate()->first();
                $unique = $owner && (int) $owner->inbox_id === $id && ! $owner->conflicted
                    && ! self::anotherSandboxInvoiceHas($number, (int) $row->native_invoice_id);
                if (! $unique) {
                    $table->update(['conflicted' => true]);
                }
            }
            if (! $unique || ! $rows || ! $this->verify($rows[3], $row, $rows[5])) {
                // Keep the provider evidence even if a native record or sender changed in flight.
                // Never attach that reference to a changed invoice or POST again.
                DB::table('connect_di_sandbox_dispatches')->where('inbox_id', $id)->update([
                    'state' => $state === 'verification_pending' ? 'verification_pending' : 'reconcile_'.$state, 'fiscal_reference' => $number, 'finished_at' => now(),
                ]);

                return;
            }
            $invoice = $rows[5];
            if ($accepted) {
                DiFiscalSubmissionState::accepted($invoice, $number, 'sandbox', 'fbr_authoritative_acknowledgement');
                $invoice->integrity_hash = IntegrityHashService::generate($invoice);
            } elseif ($state === 'rejected') {
                DiFiscalSubmissionState::rejected($invoice);
            } else {
                DiFiscalSubmissionState::verificationRequired($invoice, 'sandbox', 'connect_sandbox_unknown_outcome');
            }
            if ($accepted) {
                app(OriginalDiAcceptance::class)->persist($id, $invoice);
            } else {
                $invoice->saveQuietly();
            }
            DB::table('connect_di_sandbox_dispatches')->where('inbox_id', $id)->update([
                'state' => $state, 'fiscal_reference' => $number, 'finished_at' => now(),
            ]);
        }, 3);
    }

    public static function anotherSandboxInvoiceHas(string $number, int $nativeId): bool
    {
        // Existing native invoices predate Connect's unique claims. Never reinterpret their acknowledgement.
        // Match the same case-insensitive authority identity used by referenceHash(). Database collations differ:
        // SQLite and PostgreSQL can otherwise miss a lower-case historical spelling that MariaDB finds.
        $canonical = strtoupper($number);

        return DB::table('invoices')->where('id', '!=', $nativeId)
            ->where(fn ($q) => $q->where('fiscal_submission_environment', 'sandbox')->orWhere('fbr_status', 'sandbox'))
            ->where(fn ($q) => $q->whereRaw('UPPER(fbr_invoice_number) = ?', [$canonical])
                ->orWhereRaw('UPPER(fbr_invoice_id) = ?', [$canonical]))->exists();
    }

    public static function referenceHash(string $number): string
    {
        return hash('sha256', 'fbr_di|sandbox|'.strtoupper($number));
    }

    /** A nonempty transport field can still be an echo, a mock or a placeholder. */
    public static function issuedReference(mixed $value, array $nonFiscal): bool
    {
        if (! is_string($value) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{5,99}\z/', $value)
            || ! preg_match('/[1-9]/', $value)
            || preg_match('/(?:^|[_.:-])(?:mock|demo|test|pending|unknown|placeholder|invalid|rejected|failed|none|null|sample)(?:[_.:-]|[0-9]|$)/i', $value)) {
            return false;
        }
        $normalized = strtoupper(preg_replace('/[^a-z0-9]/i', '', $value));
        foreach ($nonFiscal as $echo) {
            if (is_string($echo) && $normalized === strtoupper(preg_replace('/[^a-z0-9]/i', '', $echo))) {
                return false;
            }
        }

        return true;
    }

    private function block(int $id): void
    {
        DB::table('connect_di_sandbox_dispatches')->where('inbox_id', $id)
            ->update(['state' => 'blocked', 'finished_at' => now()]);
    }

    private function locked(int $id): ?array
    {
        $scope = DB::table('connect_invoice_inbox')->where('id', $id)->first(['company_id', 'branch_id']);
        if (! $scope) {
            return null;
        }
        $company = Company::whereKey($scope->company_id)->lockForUpdate()->first();
        $grant = DB::table('connect_api_grants')->where('company_id', $scope->company_id)
            ->where('branch_id', $scope->branch_id)->where('environment', 'sandbox')->where('service', 'fbr_di')
            ->lockForUpdate()->first();
        $branch = DB::table('branches')->where('company_id', $scope->company_id)->where('id', $scope->branch_id)
            ->lockForUpdate()->first();
        $inbox = DB::table('connect_invoice_inbox')->where('id', $id)->where('company_id', $scope->company_id)
            ->where('branch_id', $scope->branch_id)->where('environment', 'sandbox')->where('service', 'fbr_di')
            ->lockForUpdate()->first();
        if (! $company || ! $branch || ! $inbox || ! $inbox->dispatch_intended) {
            return null;
        }
        $row = DB::table('connect_di_sandbox_dispatches')->where('inbox_id', $id)->lockForUpdate()->first();
        if (! $row || ! DB::table('connect_di_links')->where('inbox_id', $id)->where('native_invoice_id', $row->native_invoice_id)
            ->lockForUpdate()->first()) {
            return null;
        }
        $invoice = Invoice::withoutGlobalScopes()->whereKey($row->native_invoice_id)->where('company_id', $scope->company_id)
            ->where('branch_id', $scope->branch_id)->where('source', NativeDiSandboxBinding::SOURCE)->lockForUpdate()->first();
        if (! $invoice) {
            return null;
        }

        return [$company, $branch, $grant, $inbox, $row, $invoice];
    }

    private function verify(object $inbox, object $row, Invoice $invoice): bool
    {
        if ($invoice->status !== 'pending_verification' || $invoice->is_fbr_processing
            || $invoice->fiscal_submission_environment !== 'sandbox' || $invoice->fbr_invoice_number !== null
            || $invoice->fbr_invoice_id !== null || $invoice->fiscal_submission_provenance !== 'connect_sandbox_reserved'
            || $invoice->di_api_request_hash !== $row->original_digest || $inbox->payload_hash !== $row->original_digest
            || $invoice->fiscal_payload_hash !== $row->wire_digest) {
            return false;
        }
        try {
            $source = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
            $identity = new InvoiceIdentity((int) $inbox->company_id, (int) $inbox->branch_id, 'sandbox', 'fbr_di', $source['external_invoice_id']);
            $wire = Crypt::decryptString($row->wire_encrypted);
            $invoice->setRelation('items', $invoice->items()->orderBy('id')->lockForUpdate()->get());
            $invoice->load('company');
            // Pin the serializer to sandbox even if the admin changed the company's environment after the send.
            $invoice->company->setAttribute('fbr_environment', 'sandbox');
            $current = $this->fbr->buildPayload($invoice, true);

            return $identity->key() === $inbox->identity_hash && InvoiceIdentity::digest($source) === $inbox->payload_hash
                && NativeDiSandboxBinding::nativeReference($identity) === $invoice->client_reference
                && hash_equals($row->wire_digest, hash('sha256', $wire))
                && $current === json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return false;
        }
    }
}
