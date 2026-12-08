<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\ScopedProductEntitlementService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CustomDomainEnrollment
{
    private const TABLE = 'connect_custom_domains';

    public function __construct(private ScopedProductEntitlementService $rights, private CustomDomainTxt $txt) {}

    public static function available(): bool
    {
        return app()->environment(['local', 'testing', 'staging']) && config('taxnest-connect.enabled') === true
            && config('taxnest-connect-domains.enabled') === true && Schema::hasTable(self::TABLE)
            && Schema::hasTable('scoped_product_entitlements');
    }

    /** For an already authorized scope only. Never discovers the tenant or returns branding or permissions. */
    public function matches(Company $company, int $branchId, string $host): bool
    {
        return $this->verified($company, $branchId, $host) !== null;
    }

    /** Exact existing scope only. Provides a generation for a receipt proof without tenant discovery. */
    public function verified(Company $company, int $branchId, string $host): ?object
    {
        if (! self::available() || ! $company->exists || ! ($hostname = CustomDomainHost::canonical($host))) {
            return null;
        }

        return DB::transaction(function () use ($company, $branchId, $hostname) {
            $current = Company::query()->whereKey($company->id)->lockForUpdate()->first();
            if (! $current || $current->status !== 'approved' || ! $current->isActive()
                || ! $this->rights->allows($current, 'taxnest_connect', 'white_label', currentRead: true)
                || ! DB::table('branches')->where('company_id', $current->id)->where('id', $branchId)
                    ->where('is_active', true)->lockForUpdate()->first(['id'])) {
                return null;
            }

            return DB::table(self::TABLE)->where('company_id', $current->id)->where('branch_id', $branchId)
                ->where('hostname', $hostname)->where('verified_host', $hostname)->where('state', 'verified')
                ->where('verified_until_epoch', '>', now()->timestamp)->lockForUpdate()->first(['id', 'generation', 'hostname']);
        }, 3);
    }

    public function listing(User|AdminUser $actor, int $companyId, int $branchId): array
    {
        return $this->authorized($actor, $companyId, $branchId, fn ($scope, $company, $branch) => [
            'domains' => $scope->orderBy('hostname')->get(['id', 'hostname', 'generation', 'state', 'expires_epoch', 'verified_until_epoch'])->all(),
            'canEnroll' => $branch->is_active && $this->rights->allows($company, 'taxnest_connect', 'white_label', currentRead: true),
        ], readOrRevoke: true);
    }

    /** Returns the one-time publishable TXT only to the authenticated actor. Stored as a digest. */
    public function issue(User|AdminUser $actor, int $companyId, int $branchId, string $rawHost): array
    {
        return $this->authorized($actor, $companyId, $branchId, function ($scope) use ($actor, $companyId, $branchId, $rawHost) {
            $host = CustomDomainHost::canonical($rawHost);
            abort_unless($host !== null, 422, 'Enter a registrable DNS hostname outside the platform domains.');
            $existing = (clone $scope)->where('hostname', $host)->lockForUpdate()->first(['id']);
            abort_if($existing, 409, 'Use a fresh challenge on the existing enrollment.');
            $value = $this->newChallenge();
            $id = DB::table(self::TABLE)->insertGetId(['company_id' => $companyId, 'branch_id' => $branchId,
                'hostname' => $host, 'generation' => 1, 'state' => 'pending', 'challenge_hash' => hash('sha256', $value),
                'expires_epoch' => now()->addDay()->timestamp, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($actor, $companyId, $branchId, $id, 'issued', 1);

            return ['name' => CustomDomainHost::PREFIX.$host.'.', 'value' => $value];
        });
    }

    public function rotate(User|AdminUser $actor, int $companyId, int $branchId, int $id, int $generation): array
    {
        return $this->authorized($actor, $companyId, $branchId, function ($scope) use ($actor, $companyId, $branchId, $id, $generation) {
            $row = $this->original($scope, $id, $generation);
            abort_unless(CustomDomainHost::canonical($row->hostname) === $row->hostname, 409);
            $value = $this->newChallenge();
            (clone $scope)->where('id', $id)->update(['state' => 'pending', 'challenge_hash' => hash('sha256', $value),
                'expires_epoch' => now()->addDay()->timestamp, 'verified_host' => null, 'verified_until_epoch' => null,
                'generation' => $generation + 1, 'updated_at' => now()]);
            $this->audit($actor, $companyId, $branchId, $id, 'rotated', $generation + 1);

            return ['name' => CustomDomainHost::PREFIX.$row->hostname.'.', 'value' => $value];
        });
    }

    public function verify(User|AdminUser $actor, int $companyId, int $branchId, int $id, int $generation): void
    {
        abort_unless($actor instanceof AdminUser, 403);
        $snapshot = $this->authorized($actor, $companyId, $branchId, function ($scope) use ($id, $generation) {
            $row = $this->original($scope, $id, $generation);
            $this->canVerify($row);

            return $row;
        });
        // DNS can take seconds. No DB lock is held while talking to the resolver.
        abort_unless($this->txt->matches($snapshot->hostname, $snapshot->challenge_hash), 409, 'Exact TXT proof not found.');
        try {
            $this->authorized($actor, $companyId, $branchId, function ($scope) use ($actor, $companyId, $branchId, $id, $generation, $snapshot) {
                $row = $this->original($scope, $id, $generation);
                $this->canVerify($row);
                abort_unless(hash_equals($row->challenge_hash, $snapshot->challenge_hash) && $row->hostname === $snapshot->hostname, 409);
                $other = DB::table(self::TABLE)->where('verified_host', $row->hostname)->lockForUpdate()->first();
                if ($other) {
                    abort_unless($other->state === 'verified' && $other->verified_until_epoch !== null
                        && $other->verified_until_epoch <= now()->timestamp, 409, 'Hostname not available.');
                    DB::table(self::TABLE)->where('id', $other->id)->update(['state' => 'expired', 'verified_host' => null, 'updated_at' => now()]);
                }
                (clone $scope)->where('id', $id)->update(['state' => 'verified', 'challenge_hash' => null,
                    'expires_epoch' => null, 'verified_host' => $row->hostname,
                    'verified_until_epoch' => now()->addDays(30)->timestamp, 'updated_at' => now()]);
                $this->audit($actor, $companyId, $branchId, $id, 'verified', $generation);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Hostname not available.');
        }
    }

    public function revoke(User|AdminUser $actor, int $companyId, int $branchId, int $id, int $generation): void
    {
        $this->authorized($actor, $companyId, $branchId, function ($scope) use ($actor, $companyId, $branchId, $id, $generation) {
            $row = $this->original($scope, $id, $generation);
            if ($row->state === 'revoked') {
                return;
            }
            (clone $scope)->where('id', $id)->update(['state' => 'revoked', 'verified_host' => null,
                'challenge_hash' => null, 'expires_epoch' => null, 'verified_until_epoch' => null,
                'generation' => $generation + 1, 'updated_at' => now()]);
            $this->audit($actor, $companyId, $branchId, $id, 'revoked', $generation + 1);
        }, readOrRevoke: true);
    }

    private function canVerify(object $row): void
    {
        abort_unless($row->state === 'pending' && $row->expires_epoch > now()->timestamp
            && is_string($row->challenge_hash) && CustomDomainHost::canonical($row->hostname) === $row->hostname, 409,
            'A current challenge is required.');
    }

    private function original($scope, int $id, int $generation): object
    {
        $row = (clone $scope)->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        abort_unless((int) $row->generation === $generation, 409, 'Enrollment changed. Refresh before continuing.');

        return $row;
    }

    private function newChallenge(): string
    {
        return 'taxnest-connect='.bin2hex(random_bytes(32));
    }

    private function authorized(User|AdminUser $actor, int $companyId, int $branchId, callable $operation, bool $readOrRevoke = false): mixed
    {
        abort_unless(self::available(), 404);
        abort_if(ConnectOwner::delegatedSession(), 403);

        return DB::transaction(function () use ($actor, $companyId, $branchId, $operation, $readOrRevoke) {
            $company = Company::query()->whereKey($companyId)->lockForUpdate()->first();
            abort_unless($company, 404);
            if ($actor instanceof User) {
                $owner = User::query()->whereKey($actor->id)->where('company_id', $companyId)->lockForUpdate()->first();
                abort_unless(ConnectOwner::account($owner, $company->product_type), 403);
            } else {
                abort_unless(AdminUser::query()->whereKey($actor->id)->lockForUpdate()->first()?->isSuperAdmin(), 403);
            }
            $branch = DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)->lockForUpdate()->first();
            abort_unless($branch, 404);
            abort_unless($readOrRevoke || ($branch->is_active && $company->status === 'approved' && $company->isActive()
                && $this->rights->allows($company, 'taxnest_connect', 'white_label', currentRead: true)), 403);

            return $operation(DB::table(self::TABLE)->where('company_id', $companyId)->where('branch_id', $branchId), $company, $branch);
        }, 3);
    }

    private function audit(User|AdminUser $actor, int $company, int $branch, int $id, string $verb, int $generation): void
    {
        $action = 'connect_domain_'.$verb;
        $metadata = ['company_id' => $company, 'branch_id' => $branch, 'generation' => $generation];
        if ($actor instanceof AdminUser) {
            AdminAuditLog::log($actor->id, $action, 'ConnectCustomDomain', $id, $metadata);
        } else {
            AuditLogService::log($action, 'ConnectCustomDomain', $id, null, $metadata, $company, $actor->id);
        }
    }
}
