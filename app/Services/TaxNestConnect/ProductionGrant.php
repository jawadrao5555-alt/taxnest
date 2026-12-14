<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Services\LabImsOnboarding;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The production bearer is valid only for a separately enabled Connect consumer. */
final class ProductionGrant
{
    public const SERVICE = 'fbr_di';

    public const LABELS = ['fbr_di' => 'Digital Invoicing', 'fbr_pos' => 'Lab IMS', 'pra_eims' => 'PRA EIMS'];

    public static function enabled(): bool
    {
        return config('connect-developer.production_management') === true
            && app()->environment('local', 'testing', 'staging', 'production');
    }

    public static function serviceFor(Company $company): ?string
    {
        if ($company->status !== 'approved' || ! $company->isActive()) {
            return null;
        }

        return match (true) {
            LabImsOnboarding::eligible($company) => $company->fbr_pos_environment === 'production' ? 'fbr_pos' : null,
            $company->product_type === 'pos' && $company->pra_environment === 'production' => 'pra_eims',
            $company->product_type === 'di' && $company->fbr_environment === 'production' => self::SERVICE,
            default => null,
        };
    }

    public static function supports(Company $company, string $service = self::SERVICE): bool
    {
        return self::serviceFor($company) === $service;
    }

    public static function scope(int $company, int $branch, string $service = self::SERVICE): array
    {
        return ['company_id' => $company, 'branch_id' => $branch, 'environment' => 'production', 'service' => $service];
    }

    /** Call under run() for new submissions. Older originals remain recoverable. */
    public static function reviewed(object $grant): bool
    {
        if ($grant->environment !== 'production' || ! isset(self::LABELS[$grant->service])
            || (int) $grant->generation < 1 || ! Schema::hasTable('connect_production_key_requests')) {
            return false;
        }

        return DB::table('connect_production_key_requests')->where([
            'company_id' => $grant->company_id, 'branch_id' => $grant->branch_id,
            'service' => $grant->service, 'generation' => (int) $grant->generation - 1,
            'status' => 'approved',
        ])->whereIn('action', ['issue', 'rotate'])->where('reviewed_by', '>', 0)
            ->where('owner_id', '>', 0)->lockForUpdate()->first(['id']) !== null;
    }

    public static function branch(int $company, int $branch): Builder
    {
        return DB::table('branches')->where(['company_id' => $company, 'id' => $branch, 'is_active' => true]);
    }

    /** Run a local operation under company/grant/branch locks. Do not perform provider calls here. */
    public static function run(?string $token, string $service, callable $operation): mixed
    {
        abort_unless(self::enabled() && isset(self::LABELS[$service]), 404);
        abort_unless(is_string($token) && preg_match('/\Atn_live_[a-f0-9]{64}\z/', $token), 401);
        abort_unless(Schema::hasTable('connect_api_grants'), 503);
        $hash = hash('sha256', $token);
        $candidate = DB::table('connect_api_grants')->where([
            'token_hash' => $hash, 'service' => $service, 'environment' => 'production',
        ])->first(['company_id', 'branch_id']);
        abort_unless($candidate, 401);

        return DB::transaction(function () use ($candidate, $hash, $service, $operation) {
            $company = Company::whereKey($candidate->company_id)->lockForUpdate()->first();
            abort_unless($company && self::supports($company, $service), 401);
            $scope = self::scope((int) $company->id, (int) $candidate->branch_id, $service);
            $grant = DB::table('connect_api_grants')->where($scope)->where('token_hash', $hash)->lockForUpdate()->first();
            abort_unless($grant && (int) $grant->generation > 0
                && self::branch((int) $company->id, (int) $candidate->branch_id)->lockForUpdate()->first(['id']), 401);

            return $operation($grant, $company);
        }, 3);
    }
}
