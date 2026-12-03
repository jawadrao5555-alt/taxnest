<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\LabIms\VendorInvoice;
use DomainException;

/**
 * Initial sandbox contract reuses the existing normalized service-line format.
 * Dispatch is limited to an independently gated Lab pilot.
 */
final class SandboxIntake
{
    public function submit(?string $token, array $input, bool $intakeOnly = false): array
    {
        return $this->authorized($token, function (object $grant) use ($input, $intakeOnly): array {
            // Clients using the dry-run contract must fail closed at POST time,
            // not merely trust an earlier readiness response.
            abort_if($intakeOnly && config('taxnest-connect.lab_ims_pilot') !== false, 409,
                'Intake-only mode requires fiscal dispatch OFF.');
            $generic = array_key_exists('schema_version', $input);
            $labImsDispatch = ($input['schema_version'] ?? null) === 'connect-ims-v1'
                && config('taxnest-connect.lab_ims_pilot') === true;
            abort_if($generic && ! $intakeOnly && ! $labImsDispatch, 422,
                'This invoice schema requires intake-only mode outside the reviewed IMS pilot.');
            $payload = match ($input['schema_version'] ?? null) {
                'connect-ims-v1' => UniversalImsPlan::normalize($input),
                'connect-generic-v1' => UniversalInvoice::normalize($input),
                default => $generic ? abort(422, 'Unsupported invoice schema.') : VendorInvoice::normalize($input),
            };
            $identity = new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id,
                $grant->environment, $grant->service, $payload['external_invoice_id']);
            $dispatchIntended = ! $intakeOnly && config('taxnest-connect.lab_ims_pilot') === true;
            try {
                $record = app(InvoiceInbox::class)->receive($identity, $payload, $dispatchIntended);
            } catch (DomainException $e) {
                abort(409, $e->getMessage());
            }
            // Already queued records are status-only on replay, including if stored
            // correlation later becomes unavailable. Do not reconstruct dispatch.
            if ($dispatchIntended && $record->status === 'received') {
                app(LabImsBridge::class)->enqueue($record);
            }
            return $this->response($record);
        });
    }

    /** Inspect the existing IMS plan shape without creating an invoice or dispatch claim. */
    public function previewIms(?string $token, array $input): array
    {
        return $this->authorized($token, function (object $grant) use ($input): array {
            $plan = UniversalImsPlan::fromInvoice($input);

            return [
                'mode' => 'ims-preview',
                'environment' => $grant->environment,
                'service' => $grant->service,
                'status' => 'plan_compatible',
                'line_count' => count($plan['items']),
                'reported' => false,
                'fiscal_number' => null,
                'qr_payload' => null,
            ];
        });
    }

    public function capabilities(?string $token): array
    {
        return $this->authorized($token, function (object $grant): array {
            $off = config('taxnest-connect.lab_ims_pilot') === false;
            return [
                'api_version' => 'v1',
                'environment' => $grant->environment,
                'service' => $grant->service,
                'sandbox_authorized' => true,
                'fiscal_dispatch' => $off ? 'off' : 'potentially_enabled',
                'intake_only_supported' => true,
                'ims_preview_supported' => true,
                'external_invoice_recovery_supported' => true,
                'receipt_status_contract' => [
                    'local_acknowledgement' => [
                        'status' => 'ims_local_accepted',
                        'may_expose_saved_fiscal_number_and_qr' => true,
                        'implies_central_reporting' => false,
                    ],
                    'uncertain_result' => [
                        'status' => 'verification_pending',
                        'recovery_method' => 'GET',
                        'recovery_path' => '/api/connect/v1/invoices/recovery',
                        'external_id_header' => 'X-Connect-External-Invoice-Id',
                        'automatic_resubmission' => false,
                    ],
                    'sandbox_commercial_metering_eligible' => false,
                ],
                'intake_only_ready' => $off,
                'production_supported' => false,
                'invoice_schemas' => ['legacy-service-v1', 'connect-generic-v1', 'connect-ims-v1'],
                'generic_invoice_mode' => 'intake-only',
            ];
        });
    }

    public function lookup(?string $token, string $reference): array
    {
        return $this->authorized($token, fn (object $grant): array => $this->scopedStatus($grant, 'reference', $reference));
    }

    /** Read the original scoped result after a lost response, without replaying intake. */
    public function recover(?string $token, array $externalIds): array
    {
        return $this->authorized($token, function (object $grant) use ($externalIds): array {
            $externalId = $externalIds[0] ?? null;
            abort_unless(count($externalIds) === 1 && is_string($externalId)
                && preg_match('/\\A[A-Za-z0-9_.:-]{1,128}\\z/', $externalId), 422);
            $identity = new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id,
                $grant->environment, $grant->service, $externalId);

            return $this->scopedStatus($grant, 'identity_hash', $identity->key());
        });
    }

    private function scopedStatus(object $grant, string $column, string $key): array
    {
        $record = DB::table('connect_invoice_inbox')->where($column, $key)
            ->where('company_id', $grant->company_id)->where('branch_id', $grant->branch_id)
            ->where('environment', $grant->environment)->where('service', $grant->service)->first();
        abort_unless($record, 404);

        return $this->response($record);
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
            // Dispatch intent and its link are committed atomically. If that link
            // cannot be read, the result is uncertain, not a fresh intake.
            'status' => (bool) $record->dispatch_intended ? 'verification_pending' : 'received',
            'fiscal_number' => null, 'qr_payload' => null,
            'central_verification' => 'unknown',
        ];
        return ['reference' => $record->reference, 'environment' => $record->environment,
            'service' => $record->service, 'reported' => ($result['central_verification'] ?? null) === 'verified'
                && $result['status'] === 'ims_local_accepted'] + $result;
    }
}
