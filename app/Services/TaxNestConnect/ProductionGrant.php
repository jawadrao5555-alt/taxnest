<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The production bearer is valid only for a separately enabled Connect consumer. */
final class ProductionGrant
{
    public const SERVICE = 'fbr_di';

    public static function enabled(): bool
    {
        return config('connect-developer.production_management') === true
            && app()->environment('local', 'testing', 'staging', 'production');
    }

    public static function allowsIssuance(): bool
    {
        // Only disposable credentials until a dedicated production sender is approved.
        return self::enabled() && app()->environment('local', 'testing', 'staging');
    }

    public static function supports(Company $company): bool
    {
        return $company->status === 'approved' && $company->isActive()
            && $company->product_type === 'di' && $company->fbr_environment === 'production';
    }

    public static function scope(int $company, int $branch): array
    {
        return ['company_id' => $company, 'branch_id' => $branch, 'environment' => 'production', 'service' => self::SERVICE];
    }

    public static function branch(int $company, int $branch): Builder
    {
        return DB::table('branches')->where(['company_id' => $company, 'id' => $branch, 'is_active' => true]);
    }

    /** Run a local operation under company/grant/branch locks. Do not perform provider calls here. */
    public static function run(?string $token, string $service, callable $operation): mixed
    {
        abort_unless(self::enabled() && $service === self::SERVICE, 404);
        abort_unless(is_string($token) && preg_match('/\Atn_live_[a-f0-9]{64}\z/', $token), 401);
        abort_unless(Schema::hasTable('connect_api_grants'), 503);
        $hash = hash('sha256', $token);
        $candidate = DB::table('connect_api_grants')->where([
            'token_hash' => $hash, 'service' => $service, 'environment' => 'production',
        ])->first(['company_id', 'branch_id']);
        abort_unless($candidate, 401);

        return DB::transaction(function () use ($candidate, $hash, $operation) {
            $company = Company::whereKey($candidate->company_id)->lockForUpdate()->first();
            abort_unless($company && self::supports($company), 401);
            $scope = self::scope((int) $company->id, (int) $candidate->branch_id);
            $grant = DB::table('connect_api_grants')->where($scope)->where('token_hash', $hash)->lockForUpdate()->first();
            abort_unless($grant && (int) $grant->generation > 0
                && self::branch((int) $company->id, (int) $candidate->branch_id)->lockForUpdate()->first(['id']), 401);

            return $operation($grant, $company);
        }, 3);
    }
}
