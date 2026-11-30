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
            ->orderBy('branches.name')->get(['branches.id', 'branches.name', 'setup.setup_case']);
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

    /** Future adapter seam. A setup request is never a dispatch grant. */
    public static function canDispatch(int $companyId, int $branchId, string $environment): bool
    {
        return false;
    }
}
