<?php

namespace App\Services;

use App\Models\{AdminAuditLog, AdminUser, AuditLog, Company, PosImsProfile, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};

/** Both settings screens use the same verified registration and preference. */
final class PosImsFeePreference
{
    public static function describe(Company $company, bool $lock = false): array
    {
        $id = (int) $company->id;
        $outlet = PosImsOutlet::inventory($id, $lock);
        $profiles = PosImsProfile::where('company_id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        $profile = $profiles->count() === 1 ? $profiles->first() : null;
        $posId = (string) ($profile?->production_pos_id ?? '');
        $taxpayer = PosImsOutlet::taxpayer($company);
        $identityType = str_starts_with($taxpayer, 'STRN:') ? 'STRN' : 'NTN';
        $scopeChecks = [
            'approved' => $company->status === 'approved',
            'active' => $company->company_status === 'active',
            'unique_profile' => $profile !== null,
            'enabled' => $profile ? (bool) $profile->enabled : null,
            'production' => $profile ? $profile->environment === 'production' : null,
            'confirmed' => $profile ? (bool) $profile->production_confirmed_at : null,
        ] + PosImsRegistrationEvidence::productionScopeChecks(
            $id, $outlet['key'], $taxpayer, $profile ? $posId : null);
        $scope = !in_array(false, $scopeChecks, true) && !in_array(null, $scopeChecks, true)
            ? PosImsRegistrationEvidence::productionScopeHash($id, $outlet['key'], $taxpayer, $posId) : null;
        $finding = $scope === null ? null : app(PosImsRegistrationEvidence::class)->currentFeeFinding(
            $id, $outlet['key'], $taxpayer, $posId, 'retail_bill', now()->utc());
        $activationAvailable = Schema::hasTable('pos_ims_fee_activations') && Schema::hasTable('pos_ims_checkout_decisions');
        $activation = $activationAvailable ? DB::table('pos_ims_fee_activations')->where('company_id', $id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first() : null;

        return compact('outlet', 'scope', 'posId', 'finding', 'activationAvailable', 'activation', 'scopeChecks', 'identityType');
    }

    public static function change(Request $request, AdminUser|User $actor, int $companyId, int $branchId, int $factId): void
    {
        abort_if(session()->has('impersonation'), 403);
        abort_if($request->has('company_id') && (string) $request->input('company_id') !== (string) $companyId, 403);
        $input = $request->validate([
            'expected_scope_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'action' => ['required', 'in:activate,stop'],
            'confirm_outlet' => ['accepted'],
            'production_pos_id' => ['required', 'string', 'max:64'],
        ]);
        DB::transaction(function () use ($input, $actor, $companyId, $branchId, $factId) {
            $admin = $actor instanceof AdminUser;
            $user = $actor->newQuery()->whereKey($actor->getKey())->lockForUpdate()->first();
            abort_unless($user && ($admin ? $user->isSuperAdmin()
                : ($user->isCompanyAdmin() && $user->is_active && (int) $user->company_id === $companyId)), 403);
            $company = Company::where('product_type', 'pos')->lockForUpdate()->findOrFail($companyId);
            $state = self::describe($company, true);
            abort_unless($state['activationAvailable'], 503);
            $key = ['company_id' => $companyId, 'branch_id' => $branchId, 'fact_id' => $factId,
                'scope_hash' => $input['expected_scope_hash'], 'production_pos_id' => $input['production_pos_id']];
            $enable = $input['action'] === 'activate';
            if ($enable) {
                abort_if(config('pra_di_sandbox.reviewed_online_fee') === true, 409, 'Global checkout review is already enabled.');
                $finding = $state['finding'];
                abort_unless($state['outlet']['key'] === $branchId && $state['scope'] === $key['scope_hash']
                    && $state['posId'] === $key['production_pos_id'] && $finding
                    && $finding['fact_id'] === $factId && $finding['applicable'] === false,
                    409, 'Select a current, independently verified production registration that does not require this fee.');
                abort_if($state['activation'], 409, 'Remove the prior outlet activation first.');
                DB::table('pos_ims_fee_activations')->insert($key + [
                    'binding_id' => $finding['binding_id'], 'activated_by' => $user->id,
                    'actor_type' => $admin ? 'admin' : 'pos', 'activated_at_utc' => now()->utc(),
                ]);
            } else {
                // A company can stop its old preference even if the route changed.
                abort_unless(DB::table('pos_ims_fee_activations')->where($key)->delete() === 1, 409);
            }
            $action = $enable ? 'ims_fee_outlet_activated' : 'ims_fee_outlet_stopped';
            if ($admin) {
                AdminAuditLog::log($user->id, $action, 'Company', $companyId, $key);
            } else {
                AuditLog::create(['company_id' => $companyId, 'user_id' => $user->id, 'action' => $action,
                    'entity_type' => 'Company', 'entity_id' => $companyId, 'new_values' => $key, 'ip_address' => request()->ip()]);
            }
        });
    }
}
