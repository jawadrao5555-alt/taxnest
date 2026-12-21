<?php

namespace App\Support;

use App\Models\PosImsProfile;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Best-effort counter-level evidence only; never stores a credential, invoice or raw error. */
final class PosImsClaimObservation
{
    private const REASONS = [
        'reading_queue', 'checking_older_original', 'no_current_route_bill', 'no_eligible_bill',
        'soap_support_missing', 'checking_queued_bill', 'writing_claim', 'claim_saved',
    ];

    public static function read(PosImsProfile $profile): ?array
    {
        try {
            $sample = Cache::get(self::key($profile));
            return is_array($sample) && in_array($sample['reason'] ?? null, self::REASONS, true)
                && is_string($sample['at'] ?? null) ? $sample : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function record(PosImsProfile $profile, string $reason): void
    {
        if (! in_array($reason, self::REASONS, true)) return;
        try {
            $sample = ['at' => now()->utc()->format('Y-m-d H:i'), 'reason' => $reason];
            if (Cache::get(self::key($profile)) !== $sample) {
                Cache::put(self::key($profile), $sample, now()->addMinutes(10));
            }
        } catch (Throwable) {
            // Diagnostics must not alter successful claims or mask dispatch exceptions.
        }
    }

    private static function key(PosImsProfile $profile): string
    {
        $scope = [(int) $profile->company_id, (string) $profile->environment, (string) $profile->connection_mode,
            (string) $profile->device_uid, (string) $profile->local_ims_url, (int) $profile->{$profile->environment.'_pos_id'}];
        return 'pos-ims:last-claim:'.hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }
}
