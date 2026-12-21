<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Services\FbrPosFiscalResult;
use App\Services\LabImsAcknowledgement;
use App\Services\LabImsOnboarding;
use App\Services\LabImsTransport;
use App\Services\LabIms\VendorFbrMirrorPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Queues reviewed sandbox Lab and third-party sale plans into the native IMS transport.
 * Caller must hold an authenticated grant inside the same transaction.
 * The existing paired Agent remains the sole fiscal dispatch owner.
 */
final class LabImsBridge
{
    public function enqueue(object $record): object
    {
        abort_unless(SandboxRuntime::permitsNewWork() && config('taxnest-connect.enabled') === true && $record->environment === 'sandbox' && $record->service === 'fbr_pos', 409);
        return DB::transaction(function () use ($record) {
            $company = Company::whereKey($record->company_id)->lockForUpdate()->firstOrFail();
            $stored = DB::table('connect_invoice_inbox')->where('reference', $record->reference)
                ->where('company_id', $company->id)->where('branch_id', $record->branch_id)
                ->where('environment', 'sandbox')->where('service', 'fbr_pos')->lockForUpdate()->first();
            abort_unless($stored, 409);
            $payload = FrozenInvoiceSource::read($stored);
            abort_unless($payload !== null, 409, 'Original invoice could not be verified.');
            $scope = ['company_id' => $company->id, 'branch_id' => $stored->branch_id, 'environment' => 'sandbox'];
            $existing = DB::table('connect_ims_links')->where($scope)->where('reference', $stored->reference)->first();
            if ($existing) {
                return $existing;
            }
            abort_unless((bool) $stored->dispatch_intended, 409, 'Original invoice was not authorized for dispatch.');
            $sale = ImsSaleProfile::reviewed($company, (int) $stored->branch_id);
            if ($sale !== null) {
                $plan = UniversalImsPlan::forSettledSale($stored->reference, $payload, $sale['items']);
                $source = ImsSaleProfile::SOURCE;
                $digest = InvoiceIdentity::digest(['invoice' => $payload, 'profile' => $sale]);
            } else {
                abort_unless(config('taxnest-connect.lab_ims_pilot') === true && LabImsOnboarding::eligible($company)
                    && self::exclusiveSandboxRoute((int) $company->id, (int) $stored->branch_id)
                    && LabImsOnboarding::canDispatch($company->id, $stored->branch_id, 'sandbox'), 409,
                    'Pilot requires an exclusive vendor route and reviewed IMS setup.');
                $map = self::serviceMap((int) $company->id, (int) $stored->branch_id);
                abort_unless($map !== [], 409, 'Approved pilot tax mapping required.');
                $plan = ($payload['schema_version'] ?? null) === 'connect-ims-v1'
                    ? UniversalImsPlan::forLabDispatch($stored->reference, $payload, $map)
                    : app(VendorFbrMirrorPlan::class)->fromInvoice($stored->reference, $payload, $map);
                $source = LabImsTransport::SOURCE_CONNECT;
                $digest = InvoiceIdentity::digest(['invoice' => $payload, 'mapping' => $map]);
            }
            $link = app(LabImsTransport::class)->queue((int) $company->id, (int) $stored->branch_id,
                'sandbox', $source, $stored->reference, $digest, $plan['transaction'], $plan['items']);
            $mirror = DB::table('fbr_pos_transactions')->where('company_id', $company->id)
                ->where('branch_id', $stored->branch_id)->where('id', $link->transaction_id)->first();
            abort_unless($mirror && $link->environment === 'sandbox', 409);
            DB::table('connect_ims_links')->insert($scope + [
                'reference' => $stored->reference, 'dispatch_link_id' => $link->id,
                'transaction_id' => $link->transaction_id, 'mirror_invoice_number' => $mirror->invoice_number,
                'frozen_digest' => $digest, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('connect_invoice_inbox')->where('id', $stored->id)->update(['status' => 'queued', 'updated_at' => now()]);
            return DB::table('connect_ims_links')->where('reference', $stored->reference)->first();
        }, 3);
    }

    public static function exclusiveSandboxRoute(int $companyId, int $branchId): bool
    {
        $scope = ['company_id' => $companyId, 'branch_id' => $branchId, 'environment' => 'sandbox'];

        return config('lab-ims-vendor.fiscal.sandbox_enabled') !== true
            && Schema::hasTable('lab_ims_fiscal_vendor_grants')
            && Schema::hasTable('lab_ims_fiscal_vendor_invoices')
            && ! DB::table('lab_ims_fiscal_vendor_grants')->where($scope)->exists()
            && ! DB::table('lab_ims_fiscal_vendor_invoices')->where($scope)->exists();
    }

    public static function serviceMap(int $companyId, int $branchId): array
    {
        $maps = config('taxnest-connect.lab_service_maps');
        $map = is_array($maps) ? ($maps[$companyId][$branchId] ?? null) : null;

        return is_array($map) ? $map : [];
    }

    public function status(object $record): ?array
    {
        $source = FrozenInvoiceSource::read($record);
        if ($source && NativeCollectionBinding::isPayload($source)) {
            return NativeCollectionBinding::status($record);
        }
        if (! Schema::hasTable('connect_ims_links') || ! Schema::hasTable('lab_ims_dispatch_links')) {
            return null;
        }
        $scope = ['company_id' => $record->company_id, 'branch_id' => $record->branch_id,
            'environment' => $record->environment];
        $link = DB::table('connect_ims_links')->where($scope)->where('reference', $record->reference)->first();
        if (! $link) {
            return null;
        }
        $dispatch = DB::table('lab_ims_dispatch_links')->where($scope)->where('id', $link->dispatch_link_id)
            ->whereIn('source', [LabImsTransport::SOURCE_CONNECT, ImsSaleProfile::SOURCE, 'vendor'])
            ->where('source_hash', hash('sha256', $record->reference))
            ->where('transaction_id', $link->transaction_id)->where('payload_hash', $link->frozen_digest)->first(['pos_id', 'device_uid', 'source']);
        if (! $dispatch || ! (bool) $record->dispatch_intended
            || !in_array($record->environment, ['production', 'sandbox'], true) || $record->service !== 'fbr_pos'
            || ($record->environment === 'production' && ($dispatch->source !== LabImsTransport::SOURCE_CONNECT
                || !$source || ($source['schema_version'] ?? null) !== 'connect-ims-v1'))) {
            return ['status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
                'central_verification' => 'unknown'];
        }
        $acknowledgement = app(LabImsAcknowledgement::class)->lookup((int) $record->company_id, (int) $record->branch_id,
            (int) $link->transaction_id, $link->mirror_invoice_number, $record->environment);

        // Receipt proof must match the original stored source, in addition to
        // the Agent acknowledgement and dispatch-link checks above.
        if ($acknowledgement['status'] === 'ims_local_accepted'
            && ! $this->confirmedOriginal($record, $link, $dispatch, $acknowledgement['fiscal_number'])) {
            return ['status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
                'central_verification' => 'unknown'];
        }

        return $acknowledgement;
    }

    private function confirmedOriginal(object $record, object $link, object $dispatch, mixed $number): bool
    {
        $source = FrozenInvoiceSource::read($record);
        if (! $source || ! is_string($number) || FbrPosFiscalResult::number($number) !== $number) {
            return false;
        }

        // The vendor, merchant, Connect and authority each own a separate identifier.
        $fold = static fn (string $id): string => strtoupper(preg_replace('/[^a-z0-9]/i', '', $id));
        $issued = $fold($number);
        foreach ([$source['external_invoice_id'], $link->mirror_invoice_number, $record->reference, $dispatch->pos_id] as $originalId) {
            if ($issued === $fold($originalId)) {
                return false;
            }
        }

        // Read the exact bill and any competing native claim in one DB snapshot.
        // The existing fiscal-number index covers both reads, including legacy bills.
        return DB::table('fbr_pos_transactions as original')->where('original.id', $link->transaction_id)
            ->where('original.company_id', $record->company_id)->where('original.branch_id', $record->branch_id)
            ->when($record->environment === 'production', fn ($q) => $q->where('original.fbr_response_code', '100'))
            ->where('original.fbr_invoice_number', $number)->where('original.fbr_pos_id_snapshot', $dispatch->pos_id)
            ->where('original.fbr_requested_environment_snapshot', $record->environment)
            ->where('original.fbr_device_uid_snapshot', $dispatch->device_uid)
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('fbr_pos_transactions as other')
                ->whereColumn('other.id', '!=', 'original.id')
                ->whereColumn('other.fbr_invoice_number', 'original.fbr_invoice_number')
                ->whereColumn('other.fbr_pos_id_snapshot', 'original.fbr_pos_id_snapshot')
                ->whereColumn('other.fbr_requested_environment_snapshot', 'original.fbr_requested_environment_snapshot'))
            ->exists();
    }
}
