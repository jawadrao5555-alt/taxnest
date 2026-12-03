<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Services\LabImsAcknowledgement;
use App\Services\LabImsOnboarding;
use App\Services\LabImsTransport;
use App\Services\LabIms\VendorFbrMirrorPlan;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Internal lab-only pilot. Never use for retail or other industries.
 * Caller must hold an authenticated grant inside the same transaction.
 * The existing paired Agent remains the sole fiscal dispatch owner.
 */
final class LabImsBridge
{
    public function enqueue(object $record): object
    {
        abort_unless(config('taxnest-connect.lab_ims_pilot') === true
            && $record->environment === 'sandbox' && $record->service === 'fbr_pos', 409);
        return DB::transaction(function () use ($record) {
            $company = Company::whereKey($record->company_id)->lockForUpdate()->firstOrFail();
            $stored = DB::table('connect_invoice_inbox')->where('reference', $record->reference)
                ->where('company_id', $company->id)->where('branch_id', $record->branch_id)
                ->where('environment', 'sandbox')->where('service', 'fbr_pos')->lockForUpdate()->first();
            abort_unless($stored && LabImsOnboarding::eligible($company), 409);
            $scope = ['company_id' => $company->id, 'branch_id' => $stored->branch_id, 'environment' => 'sandbox'];
            $existing = DB::table('connect_ims_links')->where($scope)->where('reference', $stored->reference)->first();
            if ($existing) {
                return $existing;
            }
            abort_unless((bool) $stored->dispatch_intended, 409, 'Original invoice was not authorized for dispatch.');
            // Do not run two vendor intake surfaces for the same pilot scope.
            // This is an additional guard, not a replacement for rollout review.
            abort_unless(self::exclusiveSandboxRoute((int) $company->id, (int) $stored->branch_id)
                && LabImsOnboarding::canDispatch($company->id, $stored->branch_id, 'sandbox'), 409,
                'Pilot requires an exclusive vendor route and reviewed IMS setup.');
            $map = self::serviceMap((int) $company->id, (int) $stored->branch_id);
            abort_unless($map !== [], 409, 'Approved pilot tax mapping required.');
            $payload = json_decode(Crypt::decryptString($stored->payload_encrypted), true, 512, JSON_THROW_ON_ERROR);
            abort_unless(hash_equals($stored->payload_hash, InvoiceIdentity::digest($payload)), 409);
            $plan = ($payload['schema_version'] ?? null) === 'connect-ims-v1'
                ? UniversalImsPlan::forLabDispatch($stored->reference, $payload, $map)
                : app(VendorFbrMirrorPlan::class)->fromInvoice($stored->reference, $payload, $map);
            $digest = InvoiceIdentity::digest(['invoice' => $payload, 'mapping' => $map]);
            $link = app(LabImsTransport::class)->queue((int) $company->id, (int) $stored->branch_id,
                'sandbox', LabImsTransport::SOURCE_CONNECT, $stored->reference, $digest, $plan['transaction'], $plan['items']);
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
        if (! Schema::hasTable('connect_ims_links') || ! Schema::hasTable('lab_ims_dispatch_links')) {
            return null;
        }
        $scope = ['company_id' => $record->company_id, 'branch_id' => $record->branch_id,
            'environment' => $record->environment];
        $link = DB::table('connect_ims_links')->where($scope)->where('reference', $record->reference)->first();
        if (! $link) {
            return null;
        }
        $verified = DB::table('lab_ims_dispatch_links')->where($scope)->where('id', $link->dispatch_link_id)
            ->whereIn('source', [LabImsTransport::SOURCE_CONNECT, 'vendor'])
            ->where('source_hash', hash('sha256', $record->reference))
            ->where('transaction_id', $link->transaction_id)->where('payload_hash', $link->frozen_digest)->exists();
        if (! $verified || ! (bool) $record->dispatch_intended
            || $record->environment !== 'sandbox' || $record->service !== 'fbr_pos') {
            return ['status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
                'central_verification' => 'unknown'];
        }
        $acknowledgement = app(LabImsAcknowledgement::class)->lookup((int) $record->company_id, (int) $record->branch_id,
            (int) $link->transaction_id, $link->mirror_invoice_number, $record->environment);

        // Receipt proof must match the original stored source, in addition to
        // the Agent acknowledgement and dispatch-link checks above.
        if ($acknowledgement['status'] === 'ims_local_accepted' && ! $this->matchesOriginalInvoice($record)) {
            return ['status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
                'central_verification' => 'unknown'];
        }

        return $acknowledgement;
    }

    private function matchesOriginalInvoice(object $record): bool
    {
        try {
            $payload = json_decode(Crypt::decryptString($record->payload_encrypted), true, 512, JSON_THROW_ON_ERROR);
            $externalId = $payload['external_invoice_id'] ?? null;
            if (! is_string($externalId) || ! hash_equals($record->payload_hash, InvoiceIdentity::digest($payload))) {
                return false;
            }
            $identity = new InvoiceIdentity((int) $record->company_id, (int) $record->branch_id,
                $record->environment, $record->service, $externalId);

            return hash_equals($record->identity_hash, $identity->key());
        } catch (DecryptException | \JsonException | \InvalidArgumentException) {
            return false;
        }
    }
}
