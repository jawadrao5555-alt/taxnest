<?php

namespace App\Services;

use App\Models\HrOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Independently reviewed HR evidence; existing POS/DI subscription state supplies no authority. */
final class HrPaidAccess
{
    private const GATED_WRITES = ['employee.write', 'employee.invite', 'policy.write', 'dastak.write'];

    public function requireForProtectedWrite(HrOrganization $organization, string $capability): void
    {
        if (! (bool) $organization->getRawOriginal('paid_access_required')
            || ! in_array($capability, self::GATED_WRITES, true)) {
            return;
        }

        // Call from the workspace transaction while holding the organization row lock.
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $terms = DB::table('hr_paid_access_terms')
            ->where('organization_id', $organization->id)
            ->where('product', 'hr')
            ->where('enabled', true)
            ->where('starts_at_utc', '<=', $now)->where('ends_at_utc', '>', $now)
            ->where('reviewed_at_utc', '<=', $now)
            ->whereExists(fn ($reviewer) => $reviewer->selectRaw('1')->from('admin_users')
                ->whereColumn('admin_users.id', 'hr_paid_access_terms.reviewed_by')->where('role', 'super_admin'))
            ->orderBy('id')->limit(2)->get();
        $term = $terms->count() === 1 ? $terms->first() : null;

        if (! $term || ! preg_match('/^[a-f0-9]{64}$/D', $term->review_reference_hash)) {
            throw new AuthorizationException('This HR change needs an active, reviewed HR term.');
        }
    }
}
