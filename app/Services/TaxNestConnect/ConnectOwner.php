<?php

namespace App\Services\TaxNestConnect;

use App\Models\User;
use App\Services\BranchContextService;
use App\Services\ConsultantService;

/** Connect owner actions use the native installation role, including a POS role restricted to one branch. */
final class ConnectOwner
{
    /** A consultant switch uses the customer's web login until the consultant exits the client panel. */
    public static function delegatedSession(): bool
    {
        return session()->has('impersonation') || session()->has(ConsultantService::SESSION_KEY);
    }

    public static function account(?User $user, ?string $product = null): bool
    {
        if (! $user?->is_active || $user->role !== 'company_admin' || ! $user->company_id) {
            return false;
        }
        $product ??= $user->company?->product_type;
        if (! is_string($product)) {
            return false;
        }
        if (! in_array($product, ['fbrpos', 'pos'], true)) {
            return true;
        }
        // Company-wide audit/viewer roles have read visibility only. Owner and manager are different native POS capabilities.
        return in_array($user->pos_role, [null, '', 'admin', 'company_admin', 'owner', 'super_admin', 'pos_admin'], true)
            && ! $user->health_role && app(BranchContextService::class)->isOwner($user);
    }
}
