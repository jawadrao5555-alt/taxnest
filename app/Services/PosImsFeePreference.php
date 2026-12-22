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

    /** One persisted preference. Never infer a decision from the company category. */
    public static function toolbar(Company $company, array $state): array
    {
        $grant = $state['activation'] ?? null;
        $finding = $state['finding'] ?? null;
        $on = null;
        $reason = null;
        if (!($state['activationAvailable'] ?? false) || config('pra_di_sandbox.reviewed_online_fee') === true) {
            $reason = 'Individual fee preference unavailable.';
        } elseif ($grant && (!$finding || $finding['applicable'] || $finding['fact_id'] !== (int) $grant->fact_id
            || $finding['binding_id'] !== (int) $grant->binding_id || $state['scope'] !== $grant->scope_hash
            || $state['posId'] !== $grant->production_pos_id || $state['outlet']['key'] !== (int) $grant->branch_id)) {
            $reason = 'Saved Off is inactive. Review the previous registration.';
            $on = ($finding['applicable'] ?? false) ? true : null;
        } elseif (!$finding) {
            $reason = 'Fee eligibility has not been verified for this production POS.';
        } elseif ($finding['applicable']) {
            $on = true;
            $reason = 'The verified registration requires the fee.';
        } else {
            $on = !$grant;
        }

        $revision = hash_hmac('sha256', json_encode([
            $company->id, $state['scope'] ?? null, $state['posId'] ?? null, $state['outlet']['key'] ?? null,
            $finding, $grant, $on, $reason,
        ], JSON_THROW_ON_ERROR), config('app.key'));

        return compact('on', 'reason', 'revision');
    }

    public static function toggle(Request $request, AdminUser $actor, int $companyId): ?string
    {
        abort_if(session()->has('impersonation') || (string) $request->input('company_id') !== (string) $companyId, 403);
        $input = $request->validate([
            'revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'action' => ['required', 'in:activate,stop,check'],
        ]);

        return DB::transaction(function () use ($actor, $companyId, $input) {
            $user = self::lockedActor($actor, $companyId);
            $company = Company::where('product_type', 'pos')->lockForUpdate()->findOrFail($companyId);
            $state = Schema::hasTable('pos_ims_profiles') ? self::describe($company, true) : [];
            $control = self::toolbar($company, $state);
            if ($control['reason'] !== null) {
                return $control['reason'];
            }
            if (!hash_equals($control['revision'], $input['revision'])
                || $input['action'] !== ($control['on'] ? 'activate' : 'stop')) {
                return 'Registration or preference changed. Reload before changing the fee.';
            }

            self::persist($user, $companyId, $state['outlet']['key'], $state['finding']['fact_id'], $state, [
                'action' => $input['action'], 'production_pos_id' => $state['posId'], 'expected_scope_hash' => $state['scope'],
            ]);

            return null;
        });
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
            $user = self::lockedActor($actor, $companyId);
            $company = Company::where('product_type', 'pos')->lockForUpdate()->findOrFail($companyId);
            $state = self::describe($company, true);
            self::persist($user, $companyId, $branchId, $factId, $state, $input);
        });
    }

    private static function lockedActor(AdminUser|User $actor, int $companyId): AdminUser|User
    {
        $admin = $actor instanceof AdminUser;
        $user = $actor->newQuery()->whereKey($actor->getKey())->lockForUpdate()->first();
        abort_unless($user && ($admin ? $user->isSuperAdmin()
            : ($user->isCompanyAdmin() && $user->is_active && (int) $user->company_id === $companyId)), 403);

        return $user;
    }

    private static function persist(AdminUser|User $user, int $companyId, int $branchId, int $factId, array $state, array $input): void
    {
        $admin = $user instanceof AdminUser;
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
    }
}
