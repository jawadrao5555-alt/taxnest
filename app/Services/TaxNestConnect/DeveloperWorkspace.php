<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use App\Services\HealthAccessService;
use App\Services\LabImsOnboarding;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeveloperWorkspace
{
    private const ACCESS = 'connect_developer_access';

    private const REQUESTS = 'connect_developer_requests';

    public const PANELS = ['health' => 'fbr_pos', 'fbrpos' => 'fbr_pos', 'web' => 'fbr_di', 'pos' => 'pra_eims'];

    public function gate(): void
    {
        abort_unless(config('connect-developer.sandbox_management') === true && app()->environment(['local', 'testing', 'staging']), 404);
        abort_if(session()->has('impersonation') || session()->has(ConsultantService::SESSION_KEY), 403);
    }

    private function panel(Company $company): ?string
    {
        return match (true) {
            LabImsOnboarding::eligible($company) && $company->fbr_pos_environment === 'sandbox' => 'health',
            $company->product_type === 'fbrpos' && (bool) $company->fbr_pos_enabled && $company->fbr_pos_environment === 'sandbox' => 'fbrpos',
            $company->product_type === 'di' && $company->fbr_environment === 'sandbox' => 'web',
            $company->product_type === 'pos' && $company->pra_environment === 'sandbox' => 'pos',
            default => null,
        };
    }

    private function isOwner(?User $user, Company $company, string $panel): bool
    {
        return $user && $user->is_active && (int) $user->company_id === (int) $company->id
            && ($panel === 'health' ? HealthAccessService::isOwner($user) : ConnectOwner::account($user, $company->product_type));
    }

    private function posted(?User $user, Company $company, int $branch, string $panel): bool
    {
        if (! $user || ! $user->is_active || (int) $user->company_id !== (int) $company->id
            || $this->isOwner($user, $company, $panel) || $user->role === 'super_admin'
            || ($panel === 'health' && ! HealthAccessService::roleFor($user))) {
            return false;
        }
        // Recheck the native posting at admission AND approval, even without the developer's session.
        if (app(BranchContextService::class)->effectiveRole($user) === 'manager') {
            $postings = DB::table('branch_user')->where('user_id', $user->id)->orderBy('branch_id')->lockForUpdate()->pluck('branch_id');
            if ($postings->isNotEmpty()) {
                return $postings->contains($branch);
            }
        }

        return (int) $user->default_branch_id === $branch;
    }

    /** Resolve from the exact authenticated panel, without accepting a tenant, service or environment selector. */
    public function run(string $panel, ?array $expected, Closure $operation): mixed
    {
        $this->gate();
        $actor = Auth::guard($panel)->user();
        abort_unless($actor instanceof User && $actor->company_id, 403);
        $branches = app(BranchContextService::class);
        $branch = session(BranchContextService::SESSION_KEY);
        abort_unless((is_int($branch) || (is_string($branch) && ctype_digit($branch))) && (int) $branch > 0, 403);
        $branch = (int) $branch;
        $branches->useGuard($panel);
        abort_unless($branches->canAccess($branch), 403);

        return DB::transaction(function () use ($panel, $actor, $branch, $operation, $expected) {
            $scope = ['company_id' => (int) $actor->company_id, 'branch_id' => $branch, 'service' => self::PANELS[$panel]];
            $company = $this->company($scope, $panel);
            $actor = User::whereKey($actor->id)->where('company_id', $company->id)->lockForUpdate()->first();
            abort_unless($actor?->is_active, 403);
            if ($expected !== null) {
                abort_unless((string) $scope['company_id'] === ($expected['company'] ?? null)
                    && (string) $branch === ($expected['branch'] ?? null), 409);
            }
            $owner = $this->isOwner($actor, $company, $panel);
            $access = $this->access($scope);
            if (! $owner) {
                $issuer = $access ? User::whereKey($access->owner_id)->lockForUpdate()->first() : null;
                abort_unless((int) ($access->developer_id ?? 0) === (int) $actor->id
                    && $this->isOwner($issuer, $company, $panel) && $this->posted($actor, $company, $branch, $panel), 403);
            }

            return $operation($scope, $actor, $owner, $access, $company, $panel);
        }, 3);
    }

    private function company(array $scope, ?string $expectedPanel = null): Company
    {
        $company = Company::whereKey($scope['company_id'])->lockForUpdate()->first();
        abort_unless($company && $company->status === 'approved' && $company->isActive(), 403);
        $panel = $this->panel($company);
        abort_unless($panel && (! $expectedPanel || $expectedPanel === $panel) && self::PANELS[$panel] === $scope['service'], 403);
        abort_unless(DB::table('branches')->where(['company_id' => $company->id, 'id' => $scope['branch_id'], 'is_active' => true])
            ->lockForUpdate()->first(['id']), 403);

        return $company;
    }

    /** Recheck the original owner and exact live sandbox scope on every external interaction. */
    public function vendorScope(object $access): array
    {
        $scope = ['company_id' => (int) $access->company_id, 'branch_id' => (int) $access->branch_id, 'service' => $access->service];
        $company = $this->company($scope);
        $current = $this->access($scope);
        abort_unless($current && (int) $access->id === (int) $current->id && (int) $access->version === (int) $current->version
            && $current->developer_id === null, 403);
        $owner = User::whereKey($current->owner_id)->lockForUpdate()->first();
        abort_unless($this->isOwner($owner, $company, $this->panel($company)), 403);

        return [$scope, $current, $company];
    }

    private function access(array $scope): ?object
    {
        return DB::table(self::ACCESS)->where($scope)->lockForUpdate()->first();
    }

    private function grant(array $scope): array
    {
        // Avoid loading the stored hash or any credentials into the portal.
        $row = DB::table('connect_api_grants')->where($scope + ['environment' => 'sandbox'])
            ->select('generation')->selectRaw('CASE WHEN token_hash IS NULL THEN 0 ELSE 1 END AS active')->lockForUpdate()->first();

        return ['generation' => (int) ($row->generation ?? 0), 'active' => (bool) ($row->active ?? false)];
    }

    public function overview(array $scope, ?User $actor, bool $owner, ?object $access, Company $company, ?string $vendorId = null): array
    {
        $queue = DB::table(self::REQUESTS)->where($scope);
        if (! $owner) {
            $actor ? $queue->where('requested_by', $actor->id) : $queue->where('vendor_id', $vendorId);
        }
        $requests = $queue->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get(['id', 'action', 'status', 'expires_at']);
        $now = now()->toDateTimeString();
        foreach ($requests as $request) {
            if (in_array($request->status, ['awaiting_owner', 'awaiting_admin'], true) && $request->expires_at <= $now) {
                $request->status = 'expired';
            }
        }

        return ['scope' => $scope, 'vendorId' => $vendorId, 'isOwner' => $owner, 'member' => $access?->developer_id,
            'vendor' => $owner && $access ? ExternalDeveloper::current($access)?->status : null,
            'brandSettings' => $owner && $scope['service'] === 'fbr_pos' && $this->panel($company) === 'health'
                && class_exists(ReceiptBrand::class) && ReceiptBrand::available() && ReceiptBrand::entitled($company),
            'version' => (int) ($access->version ?? 0), 'grant' => $this->grant($scope),
            'canIssue' => config('taxnest-connect.enabled') === true && ApiGrant::serviceEnabled($company, $scope['service']),
            'example' => DeveloperSandboxExample::invoice($scope['service']),
            'requests' => $requests];
    }

    public function assign(array $scope, User $owner, ?object $access, Company $company, string $panel, int $version, ?int $developer, ?string $vendorEmail = null): void
    {
        abort_unless($this->isOwner($owner, $company, $panel), 403);
        abort_unless($version === (int) ($access->version ?? 0), 409);
        abort_unless(($developer === null && $vendorEmail === null) || config('taxnest-connect.enabled') === true, 403);
        if ($developer !== null) {
            $recipient = User::whereKey($developer)->where('company_id', $company->id)->lockForUpdate()->first();
            abort_unless($this->posted($recipient, $company, $scope['branch_id'], $panel), 422);
        }
        $previousVendor = $access ? ExternalDeveloper::current($access) : null;
        abort_if(! $vendorEmail && ! $previousVendor && (int) ($access->developer_id ?? 0) === (int) $developer, 409);
        if ($previousVendor) {
            ExternalDeveloper::close($previousVendor->id);
        }
        DB::table(self::REQUESTS)->where($scope)->whereNotNull('access_version')->whereIn('status', ['awaiting_owner', 'awaiting_admin'])
            ->update(['status' => 'withdrawn', 'updated_at' => now()]);
        $values = ['owner_id' => $owner->id, 'developer_id' => $developer, 'version' => $version + 1, 'updated_at' => now()];
        if ($access) {
            $accessId = (int) $access->id;
            DB::table(self::ACCESS)->where('id', $accessId)->update($values);
        } else {
            $accessId = DB::table(self::ACCESS)->insertGetId($scope + $values + ['created_at' => now()]);
        }
        if ($vendorEmail !== null) {
            ExternalDeveloper::invite($accessId, $version + 1, $vendorEmail);
        }
        AuditLogService::log('connect_developer_access_changed', 'ConnectDeveloperAccess', $accessId,
            ['developer_id' => $access?->developer_id], ['developer_id' => $developer, 'branch_id' => $scope['branch_id'],
                'service' => $scope['service'], 'environment' => 'sandbox', 'version' => $version + 1],
            $company->id, $owner->id);
    }

    public function propose(array $scope, ?User $actor, bool $owner, ?object $access, Company $company, string $action, int $generation, ?string $vendorId = null): string
    {
        $this->checkAction($scope, $company, $action, $generation);
        // Serialize competing actors on the company row, like the authoritative grant engine.
        $pending = DB::table(self::REQUESTS)->where($scope)->whereIn('status', ['awaiting_owner', 'awaiting_admin']);
        (clone $pending)->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
        abort_if($pending->where('grant_generation', $generation)->exists(), 409);
        $id = (string) Str::uuid();
        DB::table(self::REQUESTS)->insert($scope + ['id' => $id, 'requested_by' => $actor?->id, 'vendor_id' => $vendorId,
            'owner_id' => $owner ? $actor->id : null, 'access_version' => $owner ? null : $access->version,
            'grant_generation' => $generation, 'action' => $action, 'status' => $owner ? 'awaiting_admin' : 'awaiting_owner',
            'expires_at' => now()->addHours(24), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function checkAction(array $scope, Company $company, string $action, int $expected): void
    {
        abort_unless(in_array($action, ['issue', 'rotate', 'revoke'], true), 422);
        $grant = $this->grant($scope);
        abort_unless($expected === $grant['generation'] && ($action === 'issue' ? ! $grant['active'] : $grant['active']), 409);
        abort_unless($action === 'revoke' || (config('taxnest-connect.enabled') === true && ApiGrant::serviceEnabled($company, $scope['service'])), 403);
    }

    public function ownerDecision(array $scope, User $actor, bool $owner, ?object $access, Company $company, string $id, string $decision): void
    {
        abort_unless($owner, 403);
        $row = DB::table(self::REQUESTS)->where($scope)->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        abort_unless(in_array($row->status, ['awaiting_owner', 'awaiting_admin'], true), 409);
        if ($decision === 'confirm') {
            abort_unless($row->status === 'awaiting_owner' && $row->expires_at > now()->toDateTimeString(), 409);
            $this->memberStillAuthorized($row, $access, $company, $scope, $actor);
            $this->checkAction($scope, $company, $row->action, (int) $row->grant_generation);
        }
        DB::table(self::REQUESTS)->where('id', $id)->update(['owner_id' => $actor->id,
            'status' => $decision === 'confirm' ? 'awaiting_admin' : 'withdrawn', 'updated_at' => now()]);
    }

    private function memberStillAuthorized(object $row, ?object $access, Company $company, array $scope, User $owner): void
    {
        abort_unless($access && (int) $access->version === (int) $row->access_version
            && (int) $access->owner_id === (int) $owner->id && (int) $access->developer_id === (int) $row->requested_by, 409);
        if ($row->vendor_id !== null) {
            $vendor = ExternalDeveloper::current($access);
            abort_unless($row->requested_by === null && $vendor?->id === $row->vendor_id && $vendor->status === 'active', 409);

            return;
        }
        $developer = User::whereKey($row->requested_by)->lockForUpdate()->first();
        abort_unless($this->posted($developer, $company, $scope['branch_id'], $this->panel($company)), 403);
    }

    public function reviewQueue()
    {
        $this->gate();
        AdminUser::requireSuperAdministrator();

        return DB::table(self::REQUESTS)->where('status', 'awaiting_admin')->where('expires_at', '>', now())
            ->orderBy('created_at')->orderBy('id')->paginate(25, ['id', 'company_id', 'branch_id', 'service', 'action', 'grant_generation', 'expires_at']);
    }

    /** The existing superadministrator grant authority is the only issuer. No secret is escrowed or replayable. */
    public function review(string $id, string $decision, array $expected): ?string
    {
        $this->gate();
        $admin = AdminUser::requireSuperAdministrator();
        $seed = DB::table(self::REQUESTS)->where('id', $id)->first(['company_id', 'branch_id', 'service']);
        abort_unless($seed, 404);
        $scope = ['company_id' => (int) $seed->company_id, 'branch_id' => (int) $seed->branch_id, 'service' => $seed->service];

        return DB::transaction(function () use ($scope, $admin, $decision, $expected, $id) {
            $company = $this->company($scope);
            $row = DB::table(self::REQUESTS)->where($scope)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->status === 'awaiting_admin' && $row->expires_at > now()->toDateTimeString(), 409);
            foreach (['company_id', 'branch_id', 'service', 'action', 'grant_generation'] as $key) {
                abort_unless((string) $row->$key === ($expected[$key] ?? null), 409);
            }
            $secret = null;
            if ($decision === 'approve') {
                $owner = User::whereKey($row->owner_id)->lockForUpdate()->first();
                abort_unless($this->isOwner($owner, $company, $this->panel($company)), 403);
                if ($row->access_version !== null) {
                    $this->memberStillAuthorized($row, $this->access($scope), $company, $scope, $owner);
                }
                $this->checkAction($scope, $company, $row->action, (int) $row->grant_generation);
                try {
                    $secret = app(ApiGrant::class)->change($scope['company_id'], $scope['branch_id'], 'sandbox', $scope['service'], $row->action);
                } catch (DomainException) {
                    abort(409, 'Credential state changed.');
                }
            }
            DB::table(self::REQUESTS)->where('id', $id)->update(['reviewed_by' => $admin->id,
                'status' => $decision === 'approve' ? 'approved' : 'declined', 'updated_at' => now()]);

            return $secret;
        }, 3);
    }
}
