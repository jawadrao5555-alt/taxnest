<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\Franchise;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class ResellerAccess
{
    public const CAPABILITY = 'branch_names.read';

    private const P = 'connect_reseller_profiles';

    private const A = 'connect_reseller_assignments';

    private const E = 'connect_reseller_events';

    public static function installed(): bool
    {
        return (SandboxRuntime::permitsNewWork() || app()->isProduction())
            && Schema::hasColumn(self::P, 'access_environment') && Schema::hasTable(self::A) && Schema::hasTable(self::E)
            && Schema::hasColumn('connect_partner_branch_grants', 'reseller_assignment_key');
    }

    public static function enabled(): bool
    {
        $allowed = app()->isProduction()
            ? config('taxnest-connect-partner.reseller_production') === true
            : config('taxnest-connect-partner.enabled') === true && config('taxnest-connect-partner.reseller_sandbox') === true;

        return $allowed && config('taxnest-connect.enabled') === true && self::installed();
    }

    public static function accessEnvironment(): string
    {
        return app()->isProduction() ? 'production' : 'sandbox';
    }

    public static function hasProfiles(): bool
    {
        return self::installed() && DB::table(self::P)->where('access_environment', self::accessEnvironment())->exists();
    }

    public static function recordedAssignments(int $company): Builder
    {
        return DB::table(self::A.' as a')->join(self::P.' as p', fn ($join) => $join->on('p.franchise_id', '=', 'a.franchise_id')
            ->on('p.generation', '=', 'a.profile_generation'))
            ->where('a.company_id', $company)->where('p.access_environment', self::accessEnvironment());
    }

    private function gates(bool $revocation = false): void
    {
        $canManage = $revocation && self::installed() && (! app()->isProduction() || self::hasProfiles());
        abort_unless($canManage || self::enabled(), 404);
        abort_if(session()->has('impersonation') || session('impersonation.readonly'), 403);
    }

    public function admin(bool $safety = false): AdminUser
    {
        $this->gates($safety);

        return AdminUser::requireSuperAdministrator();
    }

    public function franchise(): Franchise
    {
        $this->gates();
        $actor = auth('franchise')->user();
        $current = $actor instanceof Franchise ? $actor->fresh() : null;
        abort_unless($current && $current->isActive(), 403);

        return $current;
    }

    public function profile(int $id): ?object
    {
        return DB::table(self::P)->where('franchise_id', $id)->where('access_environment', self::accessEnvironment())->first();
    }

    public function history(int $id): Collection
    {
        return DB::table(self::E)->where('franchise_id', $id)->latest('id')->limit(30)
            ->get(['event', 'profile_generation', 'actor_type', 'created_at', 'company_id']);
    }

    public function transition(int $id, string $action, int $generation): void
    {
        abort_unless(in_array($action, ['invite', 'accept', 'approve', 'revoke'], true), 404);
        $isFranchise = $action === 'accept';
        $actor = $isFranchise ? $this->franchise() : $this->admin($action === 'revoke');
        abort_if($isFranchise && (int) $actor->id !== $id, 403);
        DB::transaction(function () use ($id, $action, $generation, $actor, $isFranchise): void {
            $franchise = Franchise::query()->lockForUpdate()->findOrFail($id);
            abort_if($action !== 'revoke' && ! $franchise->isActive(), 409);
            $stored = DB::table(self::P)->where('franchise_id', $id)->lockForUpdate()->first();
            $environment = self::accessEnvironment();
            $p = $stored?->access_environment === $environment ? $stored : null;
            abort_if((int) ($p->generation ?? 0) !== $generation, 409, 'Refresh this invitation.');
            $old = $p->state ?? null;
            $states = ['invite' => 'invited', 'accept' => 'accepted', 'approve' => 'approved', 'revoke' => 'revoked'];
            if ($old === $states[$action]) {
                return;
            }
            abort_unless(match ($action) {
                'invite' => in_array($old, [null, 'revoked'], true),
                'accept' => $old === 'invited', 'approve' => $old === 'accepted',
                'revoke' => in_array($old, ['invited', 'accepted', 'approved'], true),
            }, 409);
            $next = $action === 'invite' ? (int) ($stored->generation ?? 0) + 1 : $generation;
            DB::table(self::P)->updateOrInsert(['franchise_id' => $id], ['generation' => $next, 'state' => $states[$action],
                'access_environment' => $environment, 'updated_at' => now()] + ($stored ? [] : ['created_at' => now()]));
            if ($action === 'revoke' || ($stored && ! $p)) {
                DB::table(self::A)->where('franchise_id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                DB::table('connect_partner_branch_grants')->where('franchise_id', $id)->whereNotNull('reseller_assignment_key')
                    ->whereNull('revoked_at')->update(['revoked_at' => now()]);
            }
            $this->event($id, null, $next, 'profile_'.$states[$action], $isFranchise ? 'franchise' : 'admin', (int) $actor->id);
        }, 3);
    }

    public function assign(int $fid, int $cid, int $generation, ?string $revokeKey = null): void
    {
        $actor = $this->admin($revokeKey !== null);
        DB::transaction(function () use ($actor, $fid, $cid, $generation, $revokeKey): void {
            $company = Company::withTrashed()->lockForUpdate()->findOrFail($cid);
            $franchise = Franchise::query()->lockForUpdate()->findOrFail($fid);
            $profile = DB::table(self::P)->where('franchise_id', $fid)
                ->where('access_environment', self::accessEnvironment())->lockForUpdate()->first();
            abort_unless($profile && (int) $profile->generation === $generation, 409);
            $q = DB::table(self::A)->where('company_id', $cid);
            $a = (clone $q)->lockForUpdate()->first();
            if ($revokeKey !== null) {
                abort_unless($a && (int) $a->franchise_id === $fid && (int) $a->profile_generation === $generation
                    && hash_equals($a->assignment_key, $revokeKey), 409);
                if ($a->revoked_at !== null) {
                    return;
                }
                $q->update(['revoked_at' => now()]);
                DB::table('connect_partner_branch_grants')->where('company_id', $cid)->where('franchise_id', $fid)
                    ->where('reseller_assignment_key', $revokeKey)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            } else {
                abort_unless(! $company->trashed() && $franchise->isActive() && $profile->state === 'approved'
                    && (int) $company->franchise_id === $fid && $company->status === 'approved'
                    && $company->isActive() && $company->product_type === 'fbrpos' && $company->fbr_pos_enabled, 409);
                if ($a && $a->revoked_at === null) {
                    abort_unless((int) $a->franchise_id === $fid && (int) $a->profile_generation === $generation && $a->capability === self::CAPABILITY, 409);

                    return;
                }
                DB::table(self::A)->updateOrInsert(['company_id' => $cid], ['franchise_id' => $fid, 'profile_generation' => $generation,
                    'assignment_key' => (string) Str::uuid(), 'capability' => self::CAPABILITY, 'granted_at' => now(), 'revoked_at' => null]);
            }
            $this->event($fid, $cid, $generation, $revokeKey === null ? 'permission_granted' : 'permission_revoked', 'admin', $actor->id);
        }, 3);
    }

    /** Joined current state is the authorization, regardless of stale browser or cached session objects. */
    private function active(int $fid)
    {
        return DB::table(self::A.' as a')->join(self::P.' as p', fn ($j) => $j->on('p.franchise_id', '=', 'a.franchise_id')
            ->on('p.generation', '=', 'a.profile_generation'))->join('franchises as f', 'f.id', '=', 'p.franchise_id')
            ->join('companies as c', fn ($j) => $j->on('c.id', '=', 'a.company_id')->on('c.franchise_id', '=', 'a.franchise_id'))
            ->where('a.franchise_id', $fid)->whereNull('a.revoked_at')->where('a.capability', self::CAPABILITY)->where('p.state', 'approved')
            ->where('p.access_environment', self::accessEnvironment())
            ->where('f.status', 'active')->where('c.status', 'approved')->where('c.company_status', 'active')->where('c.product_type', 'fbrpos')
            ->where('c.fbr_pos_enabled', true)->whereNull('c.deleted_at');
    }

    public function assignmentKey(Company $company): ?string
    {
        if (! self::enabled() || ! $company->franchise_id) {
            return null;
        }

        return $this->currentAssignment($company)?->assignment_key;
    }

    public function currentAssignment(Company $company, bool $lock = false): ?object
    {
        if (! self::enabled() || ! $company->franchise_id) {
            return null;
        }

        return $this->active((int) $company->franchise_id)->where('a.company_id', $company->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['a.assignment_key', 'f.name as partner_name']);
    }

    public function currentActorAssignments()
    {
        return $this->active((int) $this->franchise()->id);
    }

    public function profileHistory(): Collection
    {
        $actor = $this->franchise();

        return DB::table(self::E)->where('franchise_id', $actor->id)->whereNull('company_id')
            ->when(app()->isProduction(), fn (Builder $query) => $query->where('profile_generation', $this->profile($actor->id)?->generation))
            ->latest('id')->limit(20)->get(['event', 'created_at']);
    }

    public function customers(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $franchise = $this->franchise();

        return $this->active($franchise->id)->orderBy('c.name')->orderBy('c.id')->paginate(30, ['c.id', 'c.name']);
    }

    public function customer(int $id): array
    {
        $actor = $this->franchise();
        $rows = $this->active($actor->id)->where('c.id', $id)
            ->leftJoin('connect_partner_branch_grants as g', fn ($j) => $j->on('g.company_id', '=', 'a.company_id')
                ->on('g.franchise_id', '=', 'a.franchise_id')->on('g.reseller_assignment_key', '=', 'a.assignment_key')
                ->whereNull('g.revoked_at'))
            ->leftJoin('branches as b', fn ($j) => $j->on('b.id', '=', 'g.branch_id')->on('b.company_id', '=', 'c.id')
                ->where('b.is_active', true))
            ->orderBy('b.name')->orderBy('b.id')->get(['c.name as company_name', 'b.name as branch_name']);
        abort_if($rows->isEmpty(), 404);

        return [$rows->first()->company_name, $rows->pluck('branch_name')->filter(fn ($name) => $name !== null)->values()];
    }

    private function event(int $fid, ?int $cid, int $generation, string $event, string $type, int $id): void
    {
        DB::table(self::E)->insert(['franchise_id' => $fid, 'company_id' => $cid, 'profile_generation' => $generation,
            'event' => $event, 'actor_type' => $type, 'actor_id' => $id, 'created_at' => now()]);
    }
}
