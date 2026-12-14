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
    public function submit(?string $token, array $input, bool $intakeOnly = false, bool $imsSubmit = false, ?string $deviceUid = null, ?string $companyId = null): array
    {
        abort_unless(SandboxRuntime::permitsNewWork(), 404);
        return $this->authorized($token, function (object $grant) use ($input, $intakeOnly, $imsSubmit, $deviceUid, $companyId): array {
            // Clients using the dry-run contract must fail closed at POST time,
            // not merely trust an earlier readiness response.
            abort_if($intakeOnly && (config('taxnest-connect.lab_ims_pilot') !== false || $this->saleConfigured($grant)), 409,
                'Intake-only mode requires fiscal dispatch OFF.');
            if ($imsSubmit) {
                abort_unless(($input['schema_version'] ?? null) === 'connect-ims-v1', 422);
                abort_unless($companyId === (string) $grant->company_id && $deviceUid !== null
                    && $this->imsSubmissionDevice($grant) === $deviceUid, 409, 'Reviewed sandbox IMS submission is unavailable.');
            }
            $generic = array_key_exists('schema_version', $input);
            $imsDispatch = ($input['schema_version'] ?? null) === 'connect-ims-v1'
                && ($imsSubmit || config('taxnest-connect.lab_ims_pilot') === true);
            abort_if($generic && ! $intakeOnly && ! $imsDispatch, 422,
                'This invoice schema requires intake-only mode outside the reviewed IMS pilot.');
            $payload = match ($input['schema_version'] ?? null) {
                'connect-ims-v1' => UniversalImsPlan::normalize($input),
                'connect-generic-v1' => UniversalInvoice::normalize($input),
                default => $generic ? abort(422, 'Unsupported invoice schema.') : VendorInvoice::normalize($input),
            };
            $identity = new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id,
                $grant->environment, $grant->service, $payload['external_invoice_id']);
            abort_if(NativeCollectionBinding::reserved($identity), 409, 'Identity reserved for an original native payment.');
            $dispatchIntended = ! $intakeOnly && ($imsSubmit || config('taxnest-connect.lab_ims_pilot') === true);
            // Third-party sale scopes have no legacy implicit dispatch mode.
            abort_if(! $imsSubmit && $dispatchIntended && $this->saleConfigured($grant), 409, 'Explicit IMS submission required.');
            // The caller already holds the company lock. A restored/missing
            // correlation can never turn an existing inbox row into a new sale.
            $originalExists = $dispatchIntended && DB::table('connect_invoice_inbox')
                ->where('identity_hash', $identity->key())->lockForUpdate()->first(['id']) !== null;
            try {
                $record = app(InvoiceInbox::class)->receive($identity, $payload, $dispatchIntended);
            } catch (DomainException $e) {
                abort(409, $e->getMessage());
            }
            // Already queued records are status-only on replay, including if stored
            // correlation later becomes unavailable. Do not reconstruct dispatch.
            if ($dispatchIntended && ! $originalExists && $record->status === 'received') {
                app(LabImsBridge::class)->enqueue($record);
            }
            return ImsReceipt::forRecord($record);
        });
    }

    /** Inspect the existing IMS plan shape without creating an invoice or dispatch claim. */
    public function previewIms(?string $token, array $input): array
    {
        abort_unless(SandboxRuntime::permitsNewWork(), 404);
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
            $available = SandboxRuntime::permitsNewWork();
            $off = ! $available || (config('taxnest-connect.lab_ims_pilot') === false && ! $this->saleConfigured($grant));
            return [
                'api_version' => 'v1',
                'environment' => $grant->environment,
                'service' => $grant->service,
                'sandbox_authorized' => true,
                'fiscal_dispatch' => $off ? 'off' : 'potentially_enabled',
                'intake_only_supported' => $available,
                'ims_preview_supported' => $available,
                'ims_submission_supported' => $available && $this->imsSubmissionDevice($grant) !== null,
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
                'intake_only_ready' => $available && $off,
                'production_supported' => false,
                'invoice_schemas' => ['legacy-service-v1', 'connect-generic-v1', 'connect-ims-v1'],
                'generic_invoice_mode' => 'intake-only',
            ];
        });
    }

    private function saleConfigured(object $grant): bool
    {
        return isset(ImsSaleProfile::branches((int) $grant->company_id)[(int) $grant->branch_id]);
    }

    private function imsSubmissionDevice(object $grant): ?string
    {
        $company = (int) $grant->company_id;
        $branch = (int) $grant->branch_id;

        $tenant = Company::find($company);
        $sale = $tenant ? ImsSaleProfile::reviewed($tenant, $branch) : null;
        if ($sale) {
            return $sale['device_uid'];
        }
        if (! $tenant || config('taxnest-connect.lab_ims_pilot') !== true
            || LabImsBridge::serviceMap($company, $branch) === []
            || ! LabImsBridge::exclusiveSandboxRoute($company, $branch)) {
            return null;
        }

        return \App\Services\LabImsTransport::profile($tenant, $branch, 'sandbox')?->device_uid;
    }

    public function reserveNativePayment(?string $token, array $input): array
    {
        abort_unless(NativeCollectionBinding::enabled(), 404);
        return $this->authorized($token, fn (object $grant) => NativeCollectionBinding::reserve($grant, $input));
    }

    public function lookup(?string $token, string $reference): array
    {
        return $this->authorized($token, fn (object $grant): array => $this->scopedStatus($grant, 'reference', $reference), readOnly: true);
    }

    /** Read the original scoped result after a lost response, without replaying intake. */
    public function recover(?string $token, array $externalIds, array $companies = [], array $devices = []): array
    {
        return $this->authorized($token, function (object $grant) use ($externalIds, $companies, $devices): array {
            $externalId = $externalIds[0] ?? null;
            abort_unless(count($externalIds) === 1 && is_string($externalId)
                && preg_match('/\\A[A-Za-z0-9_.:-]{1,128}\\z/', $externalId), 422);
            $identity = new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id,
                $grant->environment, $grant->service, $externalId);

            $device = null;
            if ($companies !== [] || $devices !== []) {
                abort_unless(count($companies) === 1 && count($devices) === 1
                    && $companies[0] === (string) $grant->company_id && is_string($devices[0]) && $devices[0] !== '', 404);
                $device = $devices[0];
            }
            return $this->scopedStatus($grant, 'identity_hash', $identity->key(), $device);
        }, readOnly: true);
    }

    public function receiptHtml(?string $token, string $externalId): string
    {
        return $this->authorized($token, fn (object $grant): array => [
            'html' => $this->receiptHtmlForGrant($grant, $externalId),
        ], readOnly: true)['html'];
    }

    /** Internal reader. The caller has locked the current active company, branch and authorized grant. */
    public function receiptHtmlForGrant(object $lockedGrant, string $externalId): string
    {
        abort_unless($lockedGrant->service === 'fbr_pos' && $lockedGrant->environment === 'sandbox'
            && (int) $lockedGrant->generation > 0, 404);
        abort_unless(preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $externalId), 422);
        $identity = new InvoiceIdentity((int) $lockedGrant->company_id, (int) $lockedGrant->branch_id,
            $lockedGrant->environment, $lockedGrant->service, $externalId);
        $record = $this->scopedRecord($lockedGrant, 'identity_hash', $identity->key());
        $payload = FrozenInvoiceSource::read($record, $identity);
        abort_unless($payload !== null && (bool) $record->dispatch_intended, 409);
        return ImsReceipt::render($record, $payload);
    }

    private function scopedStatus(object $grant, string $column, string $key, ?string $originalDevice = null): array
    {
        return ImsReceipt::forRecord($this->scopedRecord($grant, $column, $key, $originalDevice));
    }

    private function scopedRecord(object $grant, string $column, string $key, ?string $originalDevice = null): object
    {
        $record = DB::table('connect_invoice_inbox')->where($column, $key)
            ->where('company_id', $grant->company_id)->where('branch_id', $grant->branch_id)
            ->where('environment', $grant->environment)->where('service', $grant->service)->first();
        abort_unless($record && (config('taxnest-connect.enabled') === true || (bool) $record->dispatch_intended), 404);

        if ($originalDevice !== null) {
            $source = FrozenInvoiceSource::read($record);
            if ($source && NativeCollectionBinding::isPayload($source)) {
                abort_unless(NativeCollectionBinding::deviceFor($record) === $originalDevice, 404);
                return $record;
            }
            $scope = ['company_id' => $record->company_id, 'branch_id' => $record->branch_id, 'environment' => $record->environment];
            abort_unless($record->dispatch_intended && Schema::hasTable('connect_ims_links') && Schema::hasTable('lab_ims_dispatch_links'), 404);
            $link = DB::table('connect_ims_links')->where($scope)->where('reference', $record->reference)->first();
            $original = $link ? DB::table('lab_ims_dispatch_links')->where($scope)->where('id', $link->dispatch_link_id)
                ->where('transaction_id', $link->transaction_id)->where('source_hash', hash('sha256', $record->reference))
                ->where('payload_hash', $link->frozen_digest)->first() : null;
            abort_unless($original && $original->device_uid === $originalDevice, 404);
        }

        return $record;
    }

    private function authorized(?string $token, callable $operation, bool $readOnly = false): array
    {
        $enabled = config('taxnest-connect.enabled') === true;
        abort_unless($enabled || ($readOnly && is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token)), 404);
        $denied = $enabled ? 401 : 404;
        abort_unless(Schema::hasTable('connect_api_grants') && Schema::hasTable('connect_invoice_inbox'), $enabled ? 503 : 404);
        abort_unless(is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token), 401);
        $hash = hash('sha256', $token);
        $initial = DB::table('connect_api_grants')->where('token_hash', $hash)->first();
        abort_unless($initial, $denied);

        return DB::transaction(function () use ($initial, $hash, $operation, $denied): array {
            // Same company-first lock order as issue/rotate/revoke and inbox.
            $company = Company::whereKey($initial->company_id)->lockForUpdate()->first();
            $grant = DB::table('connect_api_grants')->where('id', $initial->id)
                ->where('token_hash', $hash)->lockForUpdate()->first();
            abort_unless($grant && (int) $grant->generation > 0 && $company && (int) $grant->company_id === (int) $company->id
                && $grant->environment === 'sandbox' && $grant->service === 'fbr_pos'
                && $company->status === 'approved' && $company->isActive()
                && DB::table('branches')->where('company_id', $company->id)
                    ->where('id', $grant->branch_id)->where('is_active', true)->lockForUpdate()->first(['id']), $denied);
            return $operation($grant);
        }, 3);
    }
}
