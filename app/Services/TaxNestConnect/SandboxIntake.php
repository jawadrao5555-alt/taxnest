<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\LabIms\VendorInvoice;
use DomainException;

/**
 * Initial sandbox contract reuses the existing normalized service-line format.
 * This is intake only; it never creates a fiscal transaction or dispatches IMS.
 */
final class SandboxIntake
{
    public function submit(?string $token, array $input): array
    {
        return $this->authorized($token, function (object $grant) use ($input): array {
            $payload = VendorInvoice::normalize($input);
            $identity = new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id,
                $grant->environment, $grant->service, $payload['external_invoice_id']);
            try {
                $record = app(InvoiceInbox::class)->receive($identity, $payload);
            } catch (DomainException $e) {
                abort(409, $e->getMessage());
            }
            if (config('taxnest-connect.lab_ims_pilot') === true) {
                app(LabImsBridge::class)->enqueue($record);
            }
            return $this->response($record);
        });
    }

    public function lookup(?string $token, string $reference): array
    {
        return $this->authorized($token, function (object $grant) use ($reference): array {
            $record = DB::table('connect_invoice_inbox')->where('reference', $reference)
                ->where('company_id', $grant->company_id)->where('branch_id', $grant->branch_id)
                ->where('environment', $grant->environment)->where('service', $grant->service)->first();
            abort_unless($record, 404);
            return $this->response($record);
        });
    }

    private function authorized(?string $token, callable $operation): array
    {
        abort_unless(config('taxnest-connect.enabled') === true, 404);
        abort_unless(Schema::hasTable('connect_api_grants') && Schema::hasTable('connect_invoice_inbox'), 503);
        abort_unless(is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token), 401);
        $hash = hash('sha256', $token);
        $initial = DB::table('connect_api_grants')->where('token_hash', $hash)->first();
        abort_unless($initial, 401);

        return DB::transaction(function () use ($initial, $hash, $operation): array {
            // Same company-first lock order as issue/rotate/revoke and inbox.
            $company = Company::whereKey($initial->company_id)->lockForUpdate()->first();
            $grant = DB::table('connect_api_grants')->where('id', $initial->id)
                ->where('token_hash', $hash)->lockForUpdate()->first();
            abort_unless($grant && $company && (int) $grant->company_id === (int) $company->id
                && $grant->environment === 'sandbox' && $grant->service === 'fbr_pos'
                && $company->status === 'approved' && $company->isActive()
                && DB::table('branches')->where('company_id', $company->id)
                    ->where('id', $grant->branch_id)->where('is_active', true)->exists(), 401);
            return $operation($grant);
        }, 3);
    }

    private function response(object $record): array
    {
        $result = app(LabImsBridge::class)->status($record) ?? [
            'status' => 'received', 'fiscal_number' => null, 'qr_payload' => null,
            'central_verification' => 'unknown',
        ];
        return ['reference' => $record->reference, 'environment' => $record->environment,
            'service' => $record->service, 'reported' => ($result['central_verification'] ?? null) === 'verified'
                && $result['status'] === 'ims_local_accepted'] + $result;
    }
}
