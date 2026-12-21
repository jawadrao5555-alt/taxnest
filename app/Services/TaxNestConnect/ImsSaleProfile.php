<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Models\FbrPosTransactionItem;
use App\Services\FbrService;
use App\Services\FbrPosSubmissionEvidenceService;
use App\Services\LabIms\VendorFbrMirrorPlan;
use App\Services\ReviewedDeviceProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Sandbox enrollment for a reviewed third-party, fully settled walk-in sale. */
final class ImsSaleProfile
{
    public const MODE = 'connect';

    public const SOURCE = 'connect_sale';

    public static function branches(int $company): array
    {
        $all = config('taxnest-connect.ims_sale_profiles', []);

        return SandboxRuntime::permitsNewWork() && config('taxnest-connect.enabled') === true && is_array($all) && is_array($all[$company] ?? null)
            ? $all[$company] : [];
    }

    public static function reviewed(Company $company, int $branch): ?array
    {
        $profile = self::branches((int) $company->id)[$branch] ?? null;
        if (!is_array($profile) || ($profile['event'] ?? null) !== 'settled_walk_in_sale'
            || !is_string($profile['approval_reference'] ?? null) || trim($profile['approval_reference']) === ''
            || !is_int($profile['reviewed_device_proof_id'] ?? null)
            || !is_string($profile['pos_id'] ?? null) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $profile['pos_id'])
            || !is_string($profile['device_uid'] ?? null) || $profile['device_uid'] === ''
            || !is_array($profile['items'] ?? null) || !$profile['items']
            || $company->product_type !== 'fbrpos' || $company->isLocalCollectionPilot()
            || $company->status !== 'approved' || !$company->isActive() || !$company->agent_enabled
            || !$company->fbr_reporting_enabled || !$company->agentServesFbr() || $company->fbr_pos_environment !== 'sandbox') {
            return null;
        }
        foreach ($profile['items'] as $item) {
            if (!VendorFbrMirrorPlan::hasApprovedMappingShape($item) || !in_array($item['type'] ?? null, ['goods', 'service'], true)) {
                return null;
            }
        }
        if (!Schema::hasTable('fbr_pos_identities') || !Schema::hasTable('pos_agent_devices')
            || !Schema::hasTable('connect_ims_links') || !Schema::hasTable('lab_ims_dispatch_links')
            || !Schema::hasColumn(FbrPosSubmissionEvidenceService::TABLE, 'reviewed_device_proof_id')
            || !DB::table('branches')->where(['company_id' => $company->id, 'id' => $branch, 'is_active' => true])->exists()) {
            return null;
        }
        $binding = DB::table('fbr_pos_identities')->where(['company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0])->first();
        if ($binding?->pos_id !== $profile['pos_id'] || $binding->device_uid !== $profile['device_uid']
            || DB::table('pos_agent_devices')->where('company_id', $company->id)->where('device_uid', $binding->device_uid)->value('device_uid') !== $binding->device_uid
            || (int) ReviewedDeviceProof::reviewedProof($company->id, $binding->device_uid, $binding->pos_id, 'sandbox')?->id !== $profile['reviewed_device_proof_id']
            || $profile['reviewed_device_proof_id'] < 1) {
            return null;
        }

        return $profile;
    }

    /** Under the company lock, verify the original before handing the mirror to its paired Agent. */
    public static function canClaim(Company $company, FbrPosTransaction $bill, object $dispatch): bool
    {
        $profile = self::reviewed($company, (int) $bill->branch_id);
        if (!$profile || $dispatch->source !== self::SOURCE || $dispatch->environment !== 'sandbox'
            || $dispatch->device_uid !== $profile['device_uid'] || $dispatch->pos_id !== $profile['pos_id']
            || DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('transaction_id', $bill->id)->exists()) {
            return false;
        }
        $scope = ['company_id' => $company->id, 'branch_id' => $bill->branch_id, 'environment' => 'sandbox'];
        $link = DB::table('connect_ims_links')->where($scope)->where('transaction_id', $bill->id)
            ->where('dispatch_link_id', $dispatch->id)->first();
        if (!$link || $bill->invoice_number !== $link->mirror_invoice_number
            || !hash_equals($dispatch->source_hash, hash('sha256', $link->reference))
            || !hash_equals($dispatch->payload_hash, $link->frozen_digest)) {
            return false;
        }
        $row = DB::table('connect_invoice_inbox')->where($scope)->where('reference', $link->reference)
            ->where('service', 'fbr_pos')->where('dispatch_intended', true)->where('status', 'queued')->first();
        $original = $row ? FrozenInvoiceSource::read($row) : null;

        if (!$original || !hash_equals($link->frozen_digest, InvoiceIdentity::digest(['invoice' => $original, 'profile' => $profile]))) {
            return false;
        }
        $plan = UniversalImsPlan::forSettledSale($link->reference, $original, $profile['items']);
        return self::matchesPlan($bill, $plan, $profile['pos_id']);
    }

    public static function matchesPlan(FbrPosTransaction $bill, array $plan, string $posId): bool
    {
        $expected = new FbrPosTransaction();
        $expected->forceFill(array_replace($plan['transaction'], ['invoice_number' => $bill->invoice_number]));
        $expected->setRelation('items', collect($plan['items'])->map(fn (array $line) => new FbrPosTransactionItem($line)));
        $serializer = app(FbrService::class);

        return $serializer->serializeFbrPosPayload($expected, $posId)
            === $serializer->serializeFbrPosPayload($bill, $posId);
    }
}
