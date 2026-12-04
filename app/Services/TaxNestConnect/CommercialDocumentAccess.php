<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\User;

final class CommercialDocumentAccess
{
    /** Apply the same reviewer/owner boundary on existing billing history and PDF routes. */
    public static function mayRead(int $company): bool
    {
        if (session()->has('impersonation') || session('impersonation.readonly')) {
            return false;
        }
        $name = (string) request()->route()?->getName();
        if (str_starts_with($name, 'saas.admin.')) {
            $admin = auth('admin')->user()?->fresh();

            return $admin instanceof AdminUser && $admin->canManageBilling();
        }
        $prefix = explode('.', $name)[0];
        $guard = in_array($prefix, ['health', 'fbrpos', 'pos', 'schoolerp'], true) ? $prefix : 'web';
        $owner = auth($guard)->user()?->fresh();

        return $owner instanceof User && $owner->role === 'company_admin' && $owner->is_active && (int) $owner->company_id === $company;
    }
}
