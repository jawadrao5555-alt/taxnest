<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** "0" is a Local Core namespace only. Business records retain NULL branch_id. */
final class AgentCoreHeadOffice
{
    public static function assertEligible(Company $company, User $user): void
    {
        if (!$company->agent_enabled || !$company->agent_core_enabled || $company->product_type !== 'pos'
            || $company->status !== 'approved' || $company->company_status !== 'active'
            || !$user->is_active || (int) $user->company_id !== (int) $company->id
            || !in_array($user->pos_role ?: $user->role, ['pos_admin','pos_manager','company_admin','pos_cashier'], true)
            || !PosFeatureService::planAllows($company, 'offline_enabled')
            || $user->default_branch_id !== null || !Schema::hasTable('branches')
            || !Schema::hasTable('branch_user')
            || DB::table('branch_user')->where('user_id', $user->id)->exists()
            || DB::table('branches')->where('company_id', $company->id)->exists()) {
            throw ValidationException::withMessages(['scope' => ['Head office authority unavailable. Reconcile this counter.']]);
        }
    }
}
