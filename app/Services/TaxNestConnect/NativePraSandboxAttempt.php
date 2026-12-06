<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use JsonException;

/**
 * Permanent sandbox reservation and read-only recovery. A receipt belongs
 * to the original inbox, provider POS and USIN. Recovery has no transport.
 */
final class NativePraSandboxAttempt
{
    /**
     * The first committed reservation owns this attempt. A lost response, a
     * process restart, or an identical retry never grants a second attempt.
     * Nothing here can release a reservation or authorize a retry.
     *
     * $merchantReference is the already planned native payload USIN, not an
     * arbitrary request field or the vendor-supplied external invoice ID.
     */
    public function reserve(?string $token, string $externalInvoiceId, int $posId, string $merchantReference): bool
    {
        abort_unless($posId > 0 && preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $merchantReference), 422);

        return $this->withOriginal($token, $externalInvoiceId, function (Company $company, object $inbox) use ($posId, $merchantReference): bool {
            abort_unless((int) $company->pra_pos_id === $posId, 409);
            abort_unless($inbox->status === 'received' && (bool) $inbox->dispatch_intended, 409);

            $attempts = DB::table('connect_pra_attempts');
            $existing = (clone $attempts)->where('inbox_id', $inbox->id)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless((int) $existing->pra_pos_id === $posId
                    && hash_equals($existing->merchant_reference, $merchantReference), 409);

                return false;
            }

            abort_unless(SandboxRuntime::permitsNewWork(), 404);
            // Uniqueness also rejects concurrent claims from different
            // branches/companies sharing a configured sandbox POS ID. Require
            // a new pair, never drop or reassign a conflicting reservation.
            $created = $attempts->insertOrIgnore([
                'inbox_id' => $inbox->id,
                'pra_pos_id' => $posId,
                'merchant_reference' => $merchantReference,
                'merchant_reference_key' => hash('sha256', strtoupper($merchantReference)),
                'created_at' => now(),
            ]);
            abort_unless($created === 1, 409);

            return true;
        });
    }

    /** Only the immutable saved outcome may supply receipt evidence. */
    public function recover(?string $token, string $externalInvoiceId): array
    {
        return $this->withOriginal($token, $externalInvoiceId, function (Company $_company, object $inbox): array {
            $attempt = DB::table('connect_pra_attempts')->where('inbox_id', $inbox->id)->lockForUpdate()->first();

            abort_unless(config('taxnest-connect.enabled') === true || $attempt !== null, 404);
            $outcome = $attempt ? NativePraSandboxOutcome::read($inbox, $attempt) : null;

            return [
                'reference' => $inbox->reference,
                'environment' => 'sandbox',
                'service' => 'pra_eims',
                'status' => $outcome['status'] ?? ($attempt === null && $inbox->status === 'received' && ! $inbox->dispatch_intended
                    ? 'received' : 'verification_pending'),
                'fiscal_number' => $outcome['number'] ?? null,
                'qr_payload' => $outcome['number'] ?? null,
            ];
        }, requireCurrentSandboxConfiguration: false);
    }

    public function receiptHtml(?string $token, string $externalInvoiceId): string
    {
        [$inbox, $attempt] = $this->scoped($token, fn (Company $_, object $grant) => $this->receiptRecords($grant, $externalInvoiceId),
            requireCurrentSandboxConfiguration: false, allowRecoveryDuringShutdown: true);

        return NativePraSandboxReceipt::render($inbox, $attempt);
    }

    /** Internal to an already company/branch-locked, authenticated sandbox read. */
    public function receiptHtmlForGrant(object $grant, string $externalInvoiceId): string
    {
        abort_unless($grant->service === 'pra_eims' && $grant->environment === 'sandbox', 401);

        return NativePraSandboxReceipt::render(...$this->receiptRecords($grant, $externalInvoiceId));
    }

    private function receiptRecords(object $grant, string $externalInvoiceId): array
    {
        $inbox = $this->original($grant, $externalInvoiceId);
        $attempt = DB::table('connect_pra_attempts')->where('inbox_id', $inbox->id)->lockForUpdate()->first();
        abort_unless($attempt !== null, 404);

        return [$inbox, $attempt];
    }

    private function original(object $grant, string $externalInvoiceId): object
    {
        try {
            $identity = new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id, 'sandbox', 'pra_eims', $externalInvoiceId);
        } catch (InvalidArgumentException) {
            abort(422, 'Invalid invoice reference.');
        }

        $inbox = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())
            ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
            ->where('environment', 'sandbox')->where('service', 'pra_eims')->lockForUpdate()->first();
        abort_unless($inbox && $this->matchesOriginal($identity, $inbox), 404);

        return $inbox;
    }

    private function withOriginal(?string $token, string $externalInvoiceId, callable $operation, bool $requireCurrentSandboxConfiguration = true): mixed
    {
        return $this->scoped($token, fn (Company $company, object $grant) => $operation($company, $this->original($grant, $externalInvoiceId)),
            $requireCurrentSandboxConfiguration, allowRecoveryDuringShutdown: ! $requireCurrentSandboxConfiguration);
    }

    /** Internal capability check. The closure owns no transport. */
    public function withGrant(?string $token, callable $operation): mixed
    {
        return $this->scoped($token, $operation, true, false);
    }

    private function scoped(?string $token, callable $operation, bool $requireCurrentSandboxConfiguration, bool $allowRecoveryDuringShutdown): mixed
    {
        abort_unless(config('taxnest-connect.enabled') === true || $allowRecoveryDuringShutdown, 404);
        abort_unless(Schema::hasTable('connect_pra_attempts') && Schema::hasTable('connect_api_grants'), 503);
        abort_unless(is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token), 401);

        $hash = hash('sha256', $token);
        $initial = DB::table('connect_api_grants')->where('token_hash', $hash)
            ->where('environment', 'sandbox')->where('service', 'pra_eims')->first();
        abort_unless($initial, 401);

        return DB::transaction(function () use ($initial, $hash, $operation, $requireCurrentSandboxConfiguration): mixed {
            $company = Company::query()->whereKey($initial->company_id)->lockForUpdate()->first();
            $grant = DB::table('connect_api_grants')->where('id', $initial->id)
                ->where('company_id', $initial->company_id)->where('branch_id', $initial->branch_id)
                ->where('token_hash', $hash)->where('service', 'pra_eims')
                ->where('environment', 'sandbox')->lockForUpdate()->first();
            abort_unless($company && $company->status === 'approved' && $company->isActive()
                && $company->product_type === 'pos' && $grant && (int) $grant->generation > 0, 401);
            abort_unless(DB::table('branches')->where('id', $grant->branch_id)
                ->where('company_id', $company->id)->where('is_active', true)->lockForUpdate()->first(), 401);
            abort_if($requireCurrentSandboxConfiguration && $company->pra_environment !== 'sandbox', 409);

            return $operation($company, $grant);
        }, 3);
    }

    private function matchesOriginal(InvoiceIdentity $identity, object $inbox): bool
    {
        try {
            $payload = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, 512, JSON_THROW_ON_ERROR);

            return is_array($payload) && ($payload['external_invoice_id'] ?? null) === $identity->sourceInvoiceId
                && hash_equals($inbox->payload_hash, InvoiceIdentity::digest($payload));
        } catch (DecryptException | InvalidArgumentException | JsonException) {
            return false;
        }
    }
}
