<?php

namespace App\Services;

use App\Models\{Company, PosImsProfile, PosTransaction};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** Only new, server-finalized online sales. The original reporting gate always runs first. */
final class PosImsOnlineFee
{
    private const TABLE = 'pos_ims_checkout_decisions';

    public static function enabled(): bool
    {
        return config('pra_di_sandbox.reviewed_online_fee') === true && Schema::hasTable(self::TABLE);
    }

    private static function candidate(Company $company): bool
    {
        return self::enabled() || (Schema::hasTable('pos_ims_fee_activations')
            && Schema::hasTable(self::TABLE)
            && (DB::table('pos_ims_fee_activations')->where('company_id', $company->id)->exists()
                || (Schema::hasTable('pos_ims_fee_preferences') && DB::table('pos_ims_fee_preferences')
                    ->where('company_id', $company->id)->where('fee_on', false)->exists())));
    }

    public static function preview(Company $company): ?array
    {
        if (!self::candidate($company) || PosImsFee::quote((int) $company->id) !== 1.0) {
            return null;
        }
        $decision = self::resolve($company, false);
        return $decision ? ['fee' => $decision['fee_rupees'], 'revision' => self::revision($decision)] : null;
    }

    // Called only after the company lock and idempotency check.
    public static function finalize(Company $company, Request $request, bool $fiscal, ?int $orderBranch = null): ?array
    {
        if (!$fiscal || $request->filled('offline_queued_at')
            || $request->attributes->has('agent_core_sale_branch_id')) {
            return null;
        }
        $decision = null;
        if (self::candidate($company) && PosImsFee::quote((int) $company->id) === 1.0) {
            $decision = self::resolve($company, true);
            if ($decision && (($orderBranch !== null && $orderBranch !== $decision['branch_id'])
                || $request->filled('offline_branch_id'))) {
                $decision = null;
            }
        }
        if ($request->filled('ims_fee_revision') &&
            (!$decision || !is_string($request->input('ims_fee_revision')) || !hash_equals(self::revision($decision), (string) $request->input('ims_fee_revision')))) {
            throw ValidationException::withMessages(['fbr_service_charge' => 'The IMS outlet or review changed. Refresh and check the payment total.']);
        }
        return $decision;
    }

    private static function revision(array $decision): string
    {
        unset($decision['decided_at_utc']);
        return hash('sha256', json_encode($decision, JSON_THROW_ON_ERROR));
    }

    private static function resolve(Company $company, bool $lock): ?array
    {
        $id = (int) $company->id;
        $actor = auth('pos')->user();
        if (!$actor || (int) $actor->company_id !== $id || !$actor->is_active) {
            return null;
        }
        $context = app(BranchContextService::class);
        $outlet = PosImsOutlet::inventory($id, $lock)['key'];
        if ($outlet === null || $context->isAllBranches()
            || $context->getActiveBranchId() !== ($outlet === PosImsOutlet::COMPANY_DEFAULT ? null : $outlet)) {
            return null;
        }
        $profiles = PosImsProfile::where('company_id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        $profile = $profiles->count() === 1 ? $profiles->first() : null;
        if (!$profile || !$profile->enabled || $profile->environment !== 'production' || !$profile->production_confirmed_at) {
            return null;
        }
        $pos = (string) $profile->production_pos_id;
        $identity = PosImsOutlet::taxpayer($company);
        $scope = PosImsRegistrationEvidence::productionScopeHash($id, $outlet, $identity, $pos);
        if (!$scope) {
            return null;
        }
        $at = now()->utc();
        $finding = app(PosImsRegistrationEvidence::class)->currentFeeFinding($id, $outlet, $identity, $pos, 'retail_bill', $at);
        $owner = false;
        if (!self::enabled()) {
            if ($company->status !== 'approved' || $company->company_status !== 'active' || $company->product_type !== 'pos') {
                return null;
            }
            $saved = Schema::hasTable('pos_ims_fee_preferences') ? PosImsFeePreference::saved($id, $lock) : null;
            if ($saved && !$saved->fee_on) {
                if ((int) $saved->branch_id !== $outlet || $saved->production_pos_id !== $pos
                    || !hash_equals($scope, $saved->scope_hash)) {
                    return null;
                }
                $owner = true;
            } else {
                // Older reviewed activations remain pinned to their exact finding.
                if (!$finding || $finding['applicable'] !== false) {
                    return null;
                }
                $grant = DB::table('pos_ims_fee_activations')
                    ->where('company_id', $id)->where('branch_id', $outlet)
                    ->where('fact_id', $finding['fact_id'])->where('binding_id', $finding['binding_id'])
                    ->when($lock, fn ($q) => $q->lockForUpdate())->first();
                if (!$grant || !hash_equals($scope, $grant->scope_hash) || $grant->production_pos_id !== $pos
                    || (int) $grant->activated_by < 1 || $grant->activated_at_utc > $at->format('Y-m-d H:i:s')) {
                    return null;
                }
            }
        }
        $charge = $owner ? PosImsFeePreference::billingOverride($company, $pos, $finding) !== null : ($finding['applicable'] ?? true);
        return [
            'company_id' => $id,
            'branch_id' => $outlet === PosImsOutlet::COMPANY_DEFAULT ? null : $outlet,
            'outlet_kind' => $outlet === PosImsOutlet::COMPANY_DEFAULT ? 'company_default' : 'branch',
            'production_pos_id' => $pos,
            'connection_hash' => app(PosFederalAutomation::class)->connectionHash('ims', $profile),
            'scope_hash' => $scope,
            'policy_revision' => $owner ? 'ims_owner_preference_v1' : PosImsFeeDecisionPreview::POLICY_REVISION,
            'binding_id' => $finding['binding_id'] ?? null,
            'fact_id' => $finding['fact_id'] ?? null,
            'finding' => !$finding ? 'unknown' : ($finding['applicable'] ? 'applicable' : 'not_applicable'),
            'fee_rupees' => $charge ? 1 : 0,
            'decided_at_utc' => $at->format('Y-m-d H:i:s'),
        ];
    }

    public static function freeze(?array $decision, PosTransaction $sale): void
    {
        if (!$decision) {
            return;
        }
        abort_unless(DB::transactionLevel() > 0 && (int) $sale->company_id === $decision['company_id']
            && ($sale->branch_id === null ? null : (int) $sale->branch_id) === $decision['branch_id']
            && (float) $sale->fbr_service_charge === (float) $decision['fee_rupees'], 409, 'Checkout outlet changed.');
        DB::table(self::TABLE)->insert($decision + [
            'transaction_id' => $sale->id,
            'original_total' => $sale->total_amount,
            'sale_hash' => hash('sha256', json_encode([$sale->company_id, $sale->id, $sale->invoice_number,
                $sale->offline_uuid, $sale->total_amount, $sale->fbr_service_charge], JSON_THROW_ON_ERROR)),
        ]);
    }

    public static function assertOriginalRoute(Company $company, int $saleId, PosImsProfile $profile): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        $saved = DB::table(self::TABLE)->where('company_id', $company->id)->where('transaction_id', $saleId)->first();
        if (!$saved) {
            return;
        }
        $scope = PosImsRegistrationEvidence::productionScopeHash((int) $company->id, (int) $saved->branch_id,
            PosImsOutlet::taxpayer($company), (string) $profile->production_pos_id);
        abort_unless($scope && hash_equals($saved->scope_hash, $scope)
            && hash_equals($saved->connection_hash, app(PosFederalAutomation::class)->connectionHash('ims', $profile)),
            409, 'Reconcile the original IMS registration before continuing.');
    }
}
