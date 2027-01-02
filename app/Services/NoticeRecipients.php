<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Existing panel authorization is always required. These filters can only narrow it. */
final class NoticeRecipients
{
    public static function available(): bool
    {
        return Schema::hasColumns('app_updates', ['recipient_role', 'windows_channel']);
    }

    private static function countersAvailable(): bool
    {
        return Schema::hasColumn('pos_agent_devices', 'notice_version_at')
            && Schema::hasTable('agent_core_scope_leases');
    }

    // Build channels only. Do not infer OS, use company.agent_version, or trust browser hints.
    private static function channel(object $device): string
    {
        if (!$device->notice_version_at) return 'unknown';
        $age = now()->getTimestamp() - \Illuminate\Support\Carbon::parse($device->notice_version_at)->getTimestamp();
        if ($age < 0 || $age >= 120) return 'stale';
        if (preg_match('/^1\.13\.\d+$/D', (string) $device->agent_version)) return 'modern';
        if (preg_match('/^7\.\d+\.\d+$/D', (string) $device->agent_version)) return 'legacy';
        return 'unknown';
    }

    private static function leases()
    {
        return DB::table('agent_core_scope_leases')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public static function localCore(Company $company): bool
    {
        return $company->agent_enabled && $company->agent_core_enabled && $company->company_status === 'active'
            && $company->status === 'approved' && PosFeatureService::planAllows($company, 'offline_enabled');
    }

    private static function sessionChannel(User $user, Company $company): ?string
    {
        $request = request();
        if (!$request->isSecure() || !$request->hasSession()) return null;
        $session = $request->session();
        $scope = $session->get('desktop_counter_resume_scope');
        if (!is_array($scope) || empty($scope['device_id']) || !isset($scope['branch_id'])
            || !array_key_exists('selection', $scope)
            || $scope['selection'] !== $session->get(BranchContextService::SESSION_KEY)
            || ($scope['user_id'] ?? null) !== (string) $user->id
            || ($scope['company_id'] ?? null) !== (string) $user->company_id
            || (string) $session->get(auth('pos')->getName()) !== (string) $user->id
            || !self::countersAvailable() || !self::localCore($company)) return null;

        $key = ['company_id' => $user->company_id, 'device_uid' => $scope['device_id']];
        $device = DB::table('pos_agent_devices')->where($key)->first(['device_uid', 'agent_version', 'notice_version_at']);
        if (!$device || $device->device_uid !== $scope['device_id']
            || !self::leases()->where($key + ['user_id' => $user->id, 'branch_id' => $scope['branch_id']])
                ->pluck('device_uid')->containsStrict($scope['device_id'])) return null;
        return self::channel($device);
    }

    public static function constrain($query, string $panel, Company $company, ?int $userId): void
    {
        $roles = ['eligible'];
        $channels = ['any'];
        $user = auth(['pra' => 'pos', 'fbr' => 'fbrpos', 'di' => 'web'][$panel])->user();
        if ($panel !== 'di' && $user && $userId === (int) $user->id
            && (int) $user->company_id === (int) $company->id && $user->is_active && $user->isPosAdmin()) {
            if ($user->isCompanyAdmin()) $roles[] = 'company_admin';
            $channel = $panel === 'pra' ? self::sessionChannel($user, $company) : null;
            if (in_array($channel, ['modern', 'legacy'], true)) $channels[] = $channel;
        }
        if (Schema::hasColumn('app_updates', 'recipient_role')) $query->whereIn('app_updates.recipient_role', $roles);
        if (Schema::hasColumn('app_updates', 'windows_channel')) {
            $query->where(fn ($q) => $q->where('app_updates.windows_channel', 'any')
                ->orWhere(fn ($q) => $q->where('app_updates.audience', 'pos')->whereIn('app_updates.windows_channel', $channels)));
        }
    }

    /** Potential companies, never an estimate of open tabs or a delivery receipt. */
    public static function candidates(string $role, string $channel): array
    {
        $eligible = [];
        $users = DB::table('users')->where('is_active', true)
            ->where(function ($q) use ($role) {
                $q->where('role', 'company_admin');
                if ($role === 'eligible') $q->orWhereIn('pos_role', ['pos_admin', 'pos_manager']);
            });
        if ($channel === 'any') return [$users->distinct()->pluck('company_id')->flip()->all(), []];
        if (!self::countersAvailable()) return [[], [], false];

        $leases = [];
        foreach (self::leases()->whereIn('user_id', $users->select('id'))
            ->join('users as u', 'u.id', '=', 'agent_core_scope_leases.user_id')
            ->whereColumn('u.company_id', 'agent_core_scope_leases.company_id')
            ->distinct()->get(['u.company_id', 'device_uid']) as $lease) {
            $leases[$lease->company_id][$lease->device_uid] = true;
        }
        $evidence = [];
        foreach (DB::table('pos_agent_devices')->whereIn('company_id', DB::table('companies')->where('product_type', 'pos')->select('id'))
            ->select(['company_id','device_uid','notice_version_at','agent_version'])->cursor() as $device) {
            $kind = self::channel($device);
            $id = $device->company_id;
            if (in_array($kind, ['unknown', 'stale'], true)) {
                $evidence[$id][$kind] = true;
                continue;
            }
            $evidence[$id][$kind] = true;
            if (!isset($leases[$id][$device->device_uid])) {
                $evidence[$id]['unbound'] = true;
            } elseif ($kind === $channel) {
                $eligible[$id] = true;
            }
        }
        return [$eligible, $evidence, true];
    }
}
