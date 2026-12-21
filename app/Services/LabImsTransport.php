<?php

namespace App\Services;

use App\Models\Company;
use App\Services\TaxNestConnect\ProductionImsDispatch;
use App\Services\TaxNestConnect\ImsSaleProfile;
use App\Models\FbrPosTransaction;
use App\Models\FbrPosTransactionItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Internal seam for a trusted, already validated mapping. Never pass the raw
 * HTTP request here. The existing Desktop Agent owns dispatch and callback.
 */
final class LabImsTransport
{
    public const SOURCE_CONNECT = 'connect';

    public static function profile(Company $company, int $branch, string $environment): ?object
    {
        if (! in_array($environment, ['sandbox', 'production'], true)
            || ! config("lab-ims.{$environment}_enabled")
            || ! LabImsOnboarding::eligible($company)
            || $company->status !== 'approved' || ! $company->isActive()
            || ! $company->fbr_reporting_enabled || ! $company->agent_enabled
            || ! $company->agentServesFbr() || $company->fbr_pos_environment !== $environment
            || ! Schema::hasColumn('lab_ims_onboarding_requests', 'authorized_environment')
            || ! Schema::hasTable('fbr_pos_identities')
            || ! DB::table('branches')->where('company_id', $company->id)->where('id', $branch)->where('is_active', true)->exists()
            || ! DB::table('lab_ims_onboarding_requests')->where('company_id', $company->id)->where('branch_id', $branch)
                ->where('authorized_environment', $environment)->exists()) {
            return null;
        }

        $profile = DB::table('fbr_pos_identities')->where('company_id', $company->id)->where('branch_id', $branch)
            ->where('terminal_id', 0)->first();
        if (! $profile || ! preg_match('/\A[1-9][0-9]{0,9}\z/', $profile->pos_id)
            || ! DB::table('pos_agent_devices')->where('company_id', $company->id)->where('device_uid', $profile->device_uid)->exists()
            || ! ReviewedDeviceProof::reviewedProof($company->id, $profile->device_uid, $profile->pos_id, $environment)) {
            return null;
        }

        return $profile;
    }

    /** Returns the existing dispatch for same input, even if dispatch was subsequently turned OFF. */
    public function queue(
        int $companyId, int $branch, string $environment, string $source, string $sourceId,
        string $frozenDigest, array $header, array $items,
    ): object {
        if (! in_array($source, ['vendor', 'native', self::SOURCE_CONNECT, ImsSaleProfile::SOURCE], true) || $sourceId === '' || strlen($sourceId) > 128
            || ! preg_match('/\A[a-f0-9]{64}\z/', $frozenDigest) || empty($items)) {
            throw ValidationException::withMessages(['invoice' => 'A finalized source invoice and its validated lines are required.']);
        }

        return DB::transaction(function () use ($companyId, $branch, $environment, $source, $sourceId, $frozenDigest, $header, $items) {
            $company = Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            $sale = $source === ImsSaleProfile::SOURCE;
            abort_unless($sale ? $environment === 'sandbox' : LabImsOnboarding::eligible($company), 404);
            $scope = ['company_id' => $companyId, 'branch_id' => $branch, 'source' => $source, 'source_hash' => hash('sha256', $sourceId)];
            $original = DB::table('lab_ims_dispatch_links')->where($scope)->first();
            if ($original) {
                abort_unless(hash_equals($original->payload_hash, $frozenDigest) && $original->environment === $environment, 409,
                    'Original invoice already has a different payload or route; reconcile it by status.');

                return $original;
            }
            $profile = $sale ? ImsSaleProfile::reviewed($company, $branch) : self::profile($company, $branch, $environment);
            if (is_array($profile)) {
                $profile = (object) $profile;
            }
            abort_unless($profile, 409, 'IMS reporting is not authorized for this company, branch and environment.');

            $bill = new FbrPosTransaction(array_intersect_key($header, array_flip([
                'subtotal', 'tax_amount', 'discount_amount', 'total_amount', 'payment_method', 'cash_received',
            ])) + [
                'company_id' => $companyId, 'branch_id' => $branch, 'invoice_number' => ($sale ? 'CIMS-' : 'LAB-').Str::uuid(),
                'invoice_mode' => $sale ? ImsSaleProfile::MODE : 'fbr', 'status' => 'completed', 'transaction_type' => 'sale', 'fbr_status' => 'pending',
            ]);
            if (isset($header['created_at'])) {
                $bill->created_at = $header['created_at'];
            }
            $bill->save();
            abort_unless($bill->fbr_requested_environment_snapshot === $environment
                && (string) $bill->fbr_pos_id_snapshot === $profile->pos_id
                && $bill->fbr_device_uid_snapshot === $profile->device_uid, 409, 'The original IMS identity changed during setup.');

            foreach ($items as $item) {
                FbrPosTransactionItem::create(array_intersect_key($item, array_flip([
                    'item_name', 'hs_code', 'uom', 'quantity', 'unit_price', 'item_discount',
                    'tax_rate', 'tax_amount', 'subtotal', 'total', 'is_tax_exempt',
                ])) + ['transaction_id' => $bill->id]);
            }
            $id = DB::table('lab_ims_dispatch_links')->insertGetId($scope + [
                'environment' => $environment, 'payload_hash' => $frozenDigest,
                'pos_id' => $profile->pos_id, 'device_uid' => $profile->device_uid,
                'transaction_id' => $bill->id, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('lab_ims_dispatch_links')->find($id);
        }, 3);
    }

    /** Exclude paused Connect work before the Agent poll limit and recheck at claim. */
    public static function restrictAgentDispatch(Builder $links): Builder
    {
        $sandbox = \App\Services\TaxNestConnect\SandboxRuntime::permitsNewWork()
            && config('taxnest-connect.enabled') === true
            && config('taxnest-connect.lab_ims_pilot') === true;
        $hasConnectLinks = Schema::hasTable('connect_ims_links');
        $mirror = static fn (Builder $connect) => $connect->selectRaw('1')->from('connect_ims_links')
            ->whereColumn('connect_ims_links.company_id', 'lab_ims_dispatch_links.company_id')
            ->whereColumn('connect_ims_links.branch_id', 'lab_ims_dispatch_links.branch_id')
            ->whereColumn('connect_ims_links.transaction_id', 'lab_ims_dispatch_links.transaction_id');

        return $links->where(function (Builder $available) use ($sandbox, $hasConnectLinks, $mirror) {
            $native = function (Builder $query) use ($hasConnectLinks, $mirror) {
                $query->where('lab_ims_dispatch_links.source', '!=', self::SOURCE_CONNECT);
                if ($hasConnectLinks) {
                    // Earlier Connect drafts used the shared vendor source.
                    $query->whereNotExists($mirror);
                }
            };

            if ($hasConnectLinks && ProductionImsDispatch::enabled()) {
                $available->where(function (Builder $production) use ($mirror) {
                    $production->where('lab_ims_dispatch_links.environment', 'production')
                        ->where('lab_ims_dispatch_links.source', self::SOURCE_CONNECT)
                        ->whereExists(fn (Builder $connect) => $mirror($connect)
                            ->where('connect_ims_links.environment', 'production')
                            ->whereColumn('connect_ims_links.dispatch_link_id', 'lab_ims_dispatch_links.id'));
                });
            }
            if (! $sandbox) {
                $available->orWhere($native);

                return;
            }

            // A sandbox pilot must never authorize a production Connect claim.
            $available->orWhere(function (Builder $pilot) use ($hasConnectLinks, $mirror) {
                $pilot->where('lab_ims_dispatch_links.environment', 'sandbox');
                if ($hasConnectLinks) {
                    $pilot->whereNotExists(fn (Builder $connect) => $mirror($connect)
                        ->where('connect_ims_links.environment', '!=', 'sandbox'));
                }
            })->orWhere($native);
        });
    }

    public static function allowedAgentBill(Company $company, FbrPosTransaction $bill, ?string $deviceUid): bool
    {
        $link = self::link($company, $bill);
        if ($bill->invoice_mode === ImsSaleProfile::MODE) {
            return $link && $deviceUid && $link->device_uid === $deviceUid && ImsSaleProfile::canClaim($company, $bill, $link);
        }
        $profile = $link && $deviceUid && $link->device_uid === $deviceUid
            && self::restrictAgentDispatch(DB::table('lab_ims_dispatch_links')->where('id', $link->id))->exists()
            ? self::profile($company, (int) $bill->branch_id, $link->environment) : null;

        return $profile && $profile->pos_id === $link->pos_id && $profile->device_uid === $link->device_uid
            && ($link->source !== self::SOURCE_CONNECT || $link->environment !== 'production'
                || ProductionImsDispatch::canClaim($bill, $link));
    }

    public static function link(Company $company, FbrPosTransaction $bill): ?object
    {
        if (! Schema::hasTable('lab_ims_dispatch_links') || !in_array($bill->invoice_mode, ['fbr', ImsSaleProfile::MODE], true)) {
            return null;
        }
        $link = DB::table('lab_ims_dispatch_links')->where('company_id', $company->id)
            ->where('branch_id', $bill->branch_id)->where('transaction_id', $bill->id)->first();

        return $link && ($link->source === ImsSaleProfile::SOURCE) === ($bill->invoice_mode === ImsSaleProfile::MODE)
            && $link->environment === $bill->fbr_requested_environment_snapshot
            && $link->pos_id === (string) $bill->fbr_pos_id_snapshot
            && $link->device_uid === $bill->fbr_device_uid_snapshot ? $link : null;
    }
}
