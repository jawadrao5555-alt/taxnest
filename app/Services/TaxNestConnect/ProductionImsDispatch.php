<?php

namespace App\Services\TaxNestConnect;

use App\Models\FbrPosTransaction;
use App\Services\FbrPosSubmissionEvidenceService;
use App\Models\SystemSetting;
use App\Services\LabImsTransport;
use App\Services\LabIms\VendorFbrMirrorPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ProductionGrant holds the same company lock as the native VendorFiscal intake. */
final class ProductionImsDispatch
{
    public static function enabled(): bool
    {
        return app()->environment('production') && ProductionGrant::enabled()
            && config('taxnest-connect.ims_production_dispatch') === true;
    }

    private static function map(int $company, int $branch): array
    {
        $map = config('lab-ims-vendor.fiscal.service_maps')['production'][$company][$branch] ?? null;

        return is_array($map) ? $map : [];
    }

    public static function mapped(int $company, int $branch): bool
    {
        $map = self::map($company, $branch);
        if (!$map || !self::enabled() || SystemSetting::get('demo_mode', 'false') === 'true') {
            return false;
        }
        foreach ($map as $item) {
            if (!VendorFbrMirrorPlan::hasApprovedMappingShape($item)) {
                return false;
            }
        }

        return Schema::hasTable('connect_ims_links')
            && Schema::hasTable('lab_ims_fiscal_vendor_grants')
            && Schema::hasTable('lab_ims_fiscal_vendor_invoices')
            && !DB::table('lab_ims_fiscal_vendor_grants')->where([
                'company_id' => $company, 'branch_id' => $branch, 'environment' => 'production',
            ])->whereNotNull('token_hash')->lockForUpdate()->first();
    }

    private static function identity(object $grant, string $external): InvoiceIdentity
    {
        return new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id, 'production', 'fbr_pos', $external);
    }

    public static function original(object $grant, string $external): ?object
    {
        $identity = self::identity($grant, $external);
        $row = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first();
        if ($row) {
            abort_unless($row->dispatch_intended && FrozenInvoiceSource::read($row, $identity), 409);
        }

        return $row;
    }

    public static function submit(object $grant, array $payload): array
    {
        $external = $payload['external_invoice_id'];
        if ($existing = self::original($grant, $external)) {
            InvoiceIdentity::assertReplay($existing->payload_hash, InvoiceIdentity::digest($payload));

            return [$existing, false];
        }
        $company = (int) $grant->company_id;
        $branch = (int) $grant->branch_id;
        abort_unless(ProductionGrant::reviewed($grant) && self::mapped($company, $branch), 409);
        $scope = ['company_id' => $company, 'branch_id' => $branch, 'environment' => 'production'];
        // Never infer that a previously dispatched native bill was unsuccessful.
        abort_if(DB::table('lab_ims_fiscal_vendor_invoices')->where($scope)
            ->where('external_id_hash', hash('sha256', $external))->lockForUpdate()->first(), 409,
            'Reconcile the original Lab dispatch. No new invoice was created.');
        $row = app(PaidInvoiceUsage::class)->admit(self::identity($grant, $external), $payload, $grant->id, $grant->generation);
        $map = self::map($company, $branch);
        $plan = UniversalImsPlan::forLabDispatch($row->reference, $payload, $map);
        $digest = InvoiceIdentity::digest(['invoice' => $payload, 'mapping' => $map]);
        $link = app(LabImsTransport::class)->queue($company, $branch, 'production', LabImsTransport::SOURCE_CONNECT,
            $row->reference, $digest, $plan['transaction'], $plan['items']);
        $bill = DB::table('fbr_pos_transactions')->where('company_id', $company)->where('branch_id', $branch)
            ->where('id', $link->transaction_id)->first();
        abort_unless($bill, 409);
        DB::table('connect_ims_links')->insert($scope + [
            'reference' => $row->reference, 'dispatch_link_id' => $link->id, 'transaction_id' => $bill->id,
            'mirror_invoice_number' => $bill->invoice_number, 'frozen_digest' => $digest,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('connect_invoice_inbox')->where('id', $row->id)->update(['status' => 'queued', 'updated_at' => now()]);
        $row->status = 'queued';

        return [$row, true];
    }

    public static function canClaim(FbrPosTransaction $bill, object $dispatch): bool
    {
        $company = (int) $bill->company_id;
        $branch = (int) $bill->branch_id;
        if (!self::mapped($company, $branch) || DB::table(FbrPosSubmissionEvidenceService::TABLE)
            ->where('transaction_id', $bill->id)->exists()) {
            return false;
        }
        $scope = ProductionGrant::scope($company, $branch, 'fbr_pos');
        $grant = DB::table('connect_api_grants')->where($scope)->whereNotNull('token_hash')->lockForUpdate()->first();
        $link = DB::table('connect_ims_links')->where('dispatch_link_id', $dispatch->id)
            ->where('transaction_id', $bill->id)->where('company_id', $company)->where('branch_id', $branch)
            ->where('environment', 'production')->first();
        if (!$grant || !ProductionGrant::reviewed($grant) || !$link || $link->mirror_invoice_number !== $bill->invoice_number
            || !hash_equals($dispatch->source_hash, hash('sha256', $link->reference))
            || !hash_equals($dispatch->payload_hash, $link->frozen_digest)) {
            return false;
        }
        $row = DB::table('connect_invoice_inbox')->where($scope)->where('reference', $link->reference)
            ->where('dispatch_intended', true)->where('status', 'queued')->first();
        $payload = $row ? FrozenInvoiceSource::read($row) : null;
        $map = self::map($company, $branch);
        if (!$payload || !hash_equals($link->frozen_digest, InvoiceIdentity::digest(['invoice' => $payload, 'mapping' => $map]))) {
            return false;
        }
        $term = app(PaidAdmission::class)->resolve(self::identity($grant, $payload['external_invoice_id']), $grant->id, $grant->generation);
        if (!DB::table('connect_invoice_admissions')->where('inbox_id', $row->id)->where('identity_hash', $row->identity_hash)
            ->where('entitlement_id', $term['entitlement_id'])->where('quote_hash', $term['quote_hash'])->exists()) {
            return false;
        }
        $plan = UniversalImsPlan::forLabDispatch($row->reference, $payload, $map);

        // The serializer recomputes totals from items. Verify the stored header independently.
        foreach (['transaction_type', 'payment_method', 'subtotal', 'discount_amount', 'tax_amount', 'total_amount'] as $field) {
            if ((string) $bill->{$field} !== (string) $plan['transaction'][$field]) {
                return false;
            }
        }

        return ImsSaleProfile::matchesPlan($bill, $plan, $dispatch->pos_id);
    }

    public static function verifiedNumber(object $inbox): ?string
    {
        return ImsCentralReview::verifiedNumber($inbox);
    }
}
