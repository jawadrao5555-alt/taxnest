<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use DomainException;

final class ApiGrant
{
    public static function serviceEnabled(Company $company, string $service): bool
    {
        if (! SandboxRuntime::permitsNewWork()) {
            return false;
        }

        return match ($service) {
            'fbr_di' => config('taxnest-connect.di_sandbox_intake') === true
                && $company->product_type === 'di' && $company->fbr_environment === 'sandbox',
            'pra_eims' => config('taxnest-connect.pra_cloud_sandbox') === true
                && $company->product_type === 'pos' && $company->pra_environment === 'sandbox',
            'fbr_pos' => true,
            default => false,
        };
    }

    public function change(int $companyId, int $branchId, string $environment, string $service, string $action): ?string
    {
        AdminUser::requireSuperAdministrator();
        abort_if(session()->has('impersonation') || session()->has(\App\Services\ConsultantService::SESSION_KEY), 403);
        new InvoiceIdentity($companyId, $branchId, $environment, $service, 'scope-validation');
        abort_unless(in_array($action, ['issue', 'rotate', 'revoke'], true), 422);
        return DB::transaction(function () use ($companyId, $branchId, $environment, $service, $action) {
            $company = Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            $scope = ['company_id' => $companyId, 'branch_id' => $branchId,
                'environment' => $environment, 'service' => $service];
            $query = DB::table('connect_api_grants')->where($scope);
            $grant = $query->lockForUpdate()->first();
            $active = $grant && $grant->token_hash !== null;
            if ($action === 'issue' ? $active : ! $active) {
                throw new DomainException('Credential state conflict.');
            }
            if ($action !== 'revoke') {
                abort_unless(self::serviceEnabled($company, $service), 403);
                abort_unless(config('taxnest-connect.enabled') === true
                    && $environment === 'sandbox'
                    && $company->status === 'approved' && $company->isActive()
                    && DB::table('branches')->where('company_id', $companyId)
                        ->where('id', $branchId)->where('is_active', true)->lockForUpdate()->first(['id']), 403);
            }
            $secret = $action === 'revoke' ? null : 'tn_sandbox_'.bin2hex(random_bytes(32));
            $values = ['token_hash' => $secret === null ? null : hash('sha256', $secret),
                'generation' => ($grant?->generation ?? 0) + 1, 'updated_at' => now()];
            if ($grant) {
                $query->update($values);
            } else {
                DB::table('connect_api_grants')->insert($scope + $values + ['created_at' => now()]);
            }
            return $secret;
        }, 3);
    }
}
