<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\HrOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Offline review evidence only. This service cannot purchase, activate, or opt a workspace in. */
final class HrReviewedTerms
{
    public function record(int $organizationId, array $attributes): int
    {
        $actor = AdminUser::requireSuperAdministrator();
        $data = validator(['review' => $attributes], [
            'review' => ['required', 'array:starts_at_utc,ends_at_utc,review_reference'],
            'review.starts_at_utc' => ['required', 'date_format:Y-m-d H:i:s'],
            'review.ends_at_utc' => ['required', 'date_format:Y-m-d H:i:s', 'after:review.starts_at_utc'],
            'review.review_reference' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]{11,99}$/D'],
        ])->validate()['review'];
        $digest = hash('sha256', $data['review_reference']);

        return DB::transaction(function () use ($organizationId, $actor, $data, $digest): int {
            abort_unless(AdminUser::query()->whereKey($actor->id)->where('role', 'super_admin')->lockForUpdate()->first(), 403);
            HrOrganization::query()->where('status', 'active')->lockForUpdate()->findOrFail($organizationId);
            $table = DB::table('hr_paid_access_terms');
            $inserted = $table->insertOrIgnore([
                'organization_id' => $organizationId,
                'product' => 'hr',
                'starts_at_utc' => $data['starts_at_utc'],
                'ends_at_utc' => $data['ends_at_utc'],
                'enabled' => false,
                'review_reference_hash' => $digest,
                'reviewed_by' => $actor->id,
                'reviewed_at_utc' => now('UTC')->format('Y-m-d H:i:s'),
            ]);
            $term = $table->where('review_reference_hash', $digest)->lockForUpdate()->first();
            if (! $term || (int) $term->organization_id !== $organizationId || $term->product !== 'hr'
                || $term->starts_at_utc !== $data['starts_at_utc'] || $term->ends_at_utc !== $data['ends_at_utc']) {
                throw ValidationException::withMessages(['review.review_reference' => 'This review reference is unavailable.']);
            }
            if ($inserted) {
                AdminAuditLog::log($actor->id, 'hr_term_evidence_recorded', 'HrOrganization', $organizationId,
                    ['term_id' => (int) $term->id, 'enabled' => false]);
            }

            return (int) $term->id;
        }, 3);
    }

    public function revoke(int $organizationId, int $termId): void
    {
        $actor = AdminUser::requireSuperAdministrator();
        DB::transaction(function () use ($organizationId, $termId, $actor): void {
            abort_unless(AdminUser::query()->whereKey($actor->id)->where('role', 'super_admin')->lockForUpdate()->first(), 403);
            HrOrganization::query()->lockForUpdate()->findOrFail($organizationId);
            $terms = DB::table('hr_paid_access_terms')->where('organization_id', $organizationId)
                ->where('product', 'hr')->where('id', $termId);
            $term = (clone $terms)->lockForUpdate()->first();
            abort_unless($term, 404);
            if (! (bool) $term->enabled) {
                return;
            }
            $terms->update(['enabled' => false]);
            AdminAuditLog::log($actor->id, 'hr_term_access_revoked', 'HrOrganization', $organizationId,
                ['term_id' => $termId]);
        }, 3);
    }
}
