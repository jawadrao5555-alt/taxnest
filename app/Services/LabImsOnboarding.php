<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\Company;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LabImsOnboarding
{
    public static function eligible(Company $company): bool
    {
        return HealthPlatformService::isHealthcareCompany($company)
            && $company->health_org_type === 'lab';
    }

    public static function authorize(Company $company): AdminUser
    {
        $actor = auth('admin')->user()?->fresh();
        abort_unless($actor instanceof AdminUser && $actor->isSuperAdmin() && ! session('impersonation.readonly'), 403);
        abort_unless(self::eligible($company), 404);

        return $actor;
    }

    public static function branches(Company $company): Collection
    {
        self::authorize($company);

        return DB::table('branches')
            ->leftJoin('lab_ims_onboarding_requests as setup', function ($join) {
                $join->on('setup.branch_id', '=', 'branches.id')->on('setup.company_id', '=', 'branches.company_id');
            })
            ->where('branches.company_id', $company->id)->where('branches.is_active', true)
            ->orderBy('branches.name')->get(['branches.id', 'branches.name', 'setup.setup_case', 'setup.authorized_environment']);
    }

    public static function recordIntent(Company $company, int $branch, string $case): void
    {
        DB::transaction(function () use ($company, $branch, $case) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $actor = self::authorize($company);
            $target = DB::table('branches')->where('company_id', $company->id)
                ->where('id', $branch)->where('is_active', true)->lockForUpdate()->first();
            abort_unless($target, 404);

            $changes = DB::table('lab_ims_onboarding_requests')->where('company_id', $company->id)->where('branch_id', $branch);
            $existing = $changes->first();
            if ($existing?->setup_case === $case) {
                return;
            }
            if ($existing) {
                $changes->update(['setup_case' => $case, 'updated_at' => now()]);
            } else {
                DB::table('lab_ims_onboarding_requests')->insert([
                    'company_id' => $company->id, 'branch_id' => $branch,
                    'setup_case' => $case, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            AdminAuditLog::log($actor->id, 'Lab IMS sandbox onboarding intent recorded', 'Company', $company->id,
                ['branch_id' => $branch, 'route' => 'ims', 'environment' => 'sandbox', 'dispatch_allowed' => false]);
        }, 3);
    }

    public static function exchangeRoute(Company $company, int $branch, string $route, ?string $posId, ?string $deviceUid): void
    {
        DB::transaction(function () use ($company, $branch, $route, $posId, $deviceUid) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $actor = self::authorize($company);
            $scope = DB::table('lab_ims_onboarding_requests')->where('company_id', $company->id)->where('branch_id', $branch);
            abort_unless($scope->lockForUpdate()->first(), 404);
            if ($route === 'off') {
                $scope->update(['authorized_environment' => null, 'updated_at' => now()]);
                if (! DB::table('lab_ims_onboarding_requests')->where('company_id', $company->id)->whereNotNull('authorized_environment')->exists()) {
                    $company->fbr_reporting_enabled = false;
                    $company->save();
                }
            } else {
                abort_unless(in_array($route, ['sandbox', 'production'], true) && config("lab-ims.{$route}_enabled")
                    && $company->status === 'approved' && $company->isActive() && $company->agent_enabled, 409,
                    'The company or this deployment environment is not approved for Lab IMS.');
                abort_unless($posId && $deviceUid && DB::table('branches')->where('company_id', $company->id)
                    ->where('id', $branch)->where('is_active', true)->exists(), 409, 'An active branch and assigned device are required.');
                $device = DB::table('pos_agent_devices')->where('company_id', $company->id)->where('device_uid', $deviceUid)->first();
                abort_unless($device && $device->device_uid === $deviceUid
                    && ReviewedDeviceProof::reviewedProof($company->id, $deviceUid, $posId, $route), 409,
                    'Review the matched IMS POS ID and device for the selected environment before activation.');
                abort_if(DB::table('lab_ims_onboarding_requests')->where('company_id', $company->id)
                    ->where('branch_id', '!=', $branch)->whereNotNull('authorized_environment')
                    ->where('authorized_environment', '!=', $route)->exists(), 409,
                    'Disable the other branch environment before changing this company’s Agent route.');
                abort_if(DB::table('fbr_pos_identities')->where('company_id', $company->id)->where('pos_id', $posId)
                    ->where('branch_id', '!=', $branch)->exists(), 409, 'This IMS POS ID belongs to another scope.');
                $identity = DB::table('fbr_pos_identities')->where('company_id', $company->id)
                    ->where('branch_id', $branch)->where('terminal_id', 0);
                $values = ['pos_id' => $posId, 'device_uid' => $deviceUid, 'updated_at' => now()];
                if ($identity->exists()) {
                    $identity->update($values);
                } else {
                    DB::table('fbr_pos_identities')->insert($values + [
                        'company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0, 'created_at' => now(),
                    ]);
                }
                $scope->update(['authorized_environment' => $route, 'updated_at' => now()]);
                $company->forceFill([
                    'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => true,
                    'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => $route,
                ])->save();
            }

            AdminAuditLog::log($actor->id, 'Lab IMS branch route changed', 'Company', $company->id,
                ['branch_id' => $branch, 'route' => $route, 'historical_submission' => false]);
        }, 3);
    }

    /** A setup request alone is never a dispatch grant. */
    public static function canDispatch(int $companyId, int $branchId, string $environment): bool
    {
        $company = Company::find($companyId);

        return $company !== null && LabImsTransport::profile($company, $branchId, $environment) !== null;
    }
}
