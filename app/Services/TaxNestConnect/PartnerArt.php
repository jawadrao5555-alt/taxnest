<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class PartnerArt
{
    public const TABLE = 'connect_partner_art_delegations';

    public static function installed(): bool
    {
        return app()->environment(['local', 'testing', 'staging']) && Schema::hasTable(self::TABLE)
            && Schema::hasColumn('connect_partner_branch_grants', 'art_consent_nonce')
            && Schema::hasColumn(ReceiptBrand::TABLE, 'partner_delegation_id');
    }

    public static function enabled(): bool
    {
        return config('taxnest-connect-partner.artwork_sandbox') === true && ReceiptBrand::available()
            && ResellerAccess::enabled() && self::installed();
    }

    public static function actorGate(): void
    {
        abort_if(session()->has('impersonation') || session()->has(ConsultantService::SESSION_KEY), 403);
    }

    /** Owner/branch locks are held. Only current approved native assignments with owner branch-name consent qualify. */
    public static function share(Company $company, int $branch): ?object
    {
        if (! self::enabled() || ! ReceiptBrand::entitled($company) || ! $company->franchise_id) {
            return null;
        }
        $match = app(ResellerAccess::class)->currentAssignment($company, lock: true);
        if (! $match) {
            return null;
        }
        $share = DB::table('connect_partner_branch_grants')->where('company_id', $company->id)
            ->where('branch_id', $branch)->where('franchise_id', $company->franchise_id)
            ->where('reseller_assignment_key', $match->assignment_key)->whereNotNull('art_consent_nonce')
            ->whereNull('revoked_at')->lockForUpdate()->first();
        if ($share) {
            $share->partner_name = $match->partner_name;
        }

        return $share;
    }

    public static function current(Company $company, int $branch, ?object $share): ?object
    {
        if (! $share) {
            return null;
        }
        $d = DB::table(self::TABLE)->where('company_id', $company->id)->where('branch_id', $branch)
            ->where('franchise_id', $share->franchise_id)->where('assignment_key', $share->reseller_assignment_key)
            ->where('consent_id', $share->id)->where('consent_nonce', $share->art_consent_nonce)
            ->whereNull('revoked_at')->lockForUpdate()->first();
        if (! $d) {
            return null;
        }
        $owner = User::whereKey($d->owner_id)->where('company_id', $company->id)->lockForUpdate()->first();

        return self::ownerEligible($owner) ? $d : null;
    }

    public static function ownerEligible(?User $owner): bool
    {
        return $owner?->is_active && $owner->role === 'company_admin'
            && in_array($owner->pos_role, [null, '', 'admin', 'company_admin', 'owner', 'super_admin', 'pos_admin'], true)
            && ! $owner->health_role && app(BranchContextService::class)->isOwner($owner);
    }

    /** Only call after rechecking the authenticated native owner and active branch under lock. */
    public static function grant(Company $company, int $branch, User $owner, string $assignment, string $nonce): void
    {
        $share = self::share($company, $branch);
        abort_unless($share && hash_equals($share->reseller_assignment_key, $assignment)
            && hash_equals($share->art_consent_nonce, $nonce), 409, 'Refresh the current branch consent.');
        if (self::current($company, $branch, $share)) {
            return;
        }
        // A newly authorized owner must never inherit an inactive predecessor's permission.
        DB::table(self::TABLE)->where('company_id', $company->id)->where('branch_id', $branch)
            ->where('consent_nonce', $nonce)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert(['id' => $id, 'company_id' => $company->id, 'branch_id' => $branch,
            'franchise_id' => $share->franchise_id, 'assignment_key' => $assignment, 'consent_nonce' => $nonce,
            'consent_id' => $share->id, 'owner_id' => $owner->id, 'granted_at' => now()]);
        self::audit($company, $branch, $owner, (int) $share->franchise_id, true);
    }

    /** Revocation remains possible with all sandbox opt-ins disabled. */
    public static function revoke(Company $company, int $branch, User $owner, string $id): void
    {
        $d = DB::table(self::TABLE)->where('company_id', $company->id)->where('branch_id', $branch)
            ->where('id', $id)->lockForUpdate()->first();
        abort_unless($d, 404);
        if ($d->revoked_at !== null) {
            return;
        }
        DB::table(self::TABLE)->where('id', $id)->update(['revoked_at' => now()]);
        DB::table('connect_partner_branch_grants')->where('id', $d->consent_id)->where('art_consent_nonce', $d->consent_nonce)
            ->update(['art_consent_nonce' => (string) Str::uuid()]);
        self::audit($company, $branch, $owner, (int) $d->franchise_id, false);
    }

    private static function audit(Company $company, int $branch, User $owner, int $fid, bool $grant): void
    {
        AuditLogService::log($grant ? 'connect_partner_art_granted' : 'connect_partner_art_revoked', 'ConnectPartnerArtDelegation',
            $branch, null, ['branch_id' => $branch, 'franchise_id' => $fid], $company->id, $owner->id);
    }

    /** A current branch read, reseller approval or owner affiliation alone never implies permission to stage artwork. */
    public static function holder(int $companyId, int $branchId, string $id): ?object
    {
        if (! self::enabled()) {
            return null;
        }
        $company = Company::query()->whereKey($companyId)->lockForUpdate()->first();
        if (! $company || ! DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)
            ->where('is_active', true)->lockForUpdate()->first(['id'])) {
            return null;
        }
        $current = self::current($company, $branchId, self::share($company, $branchId));

        return $current && hash_equals($current->id, $id) ? $current : null;
    }

    public static function usable(object $version): bool
    {
        if (($version->partner_delegation_id ?? null) === null) {
            return ($version->staged_by_franchise ?? null) === null;
        }
        $d = self::holder((int) $version->company_id, (int) $version->branch_id, $version->partner_delegation_id);

        return $d && $version->staged_by === null && (int) $d->franchise_id === (int) $version->staged_by_franchise;
    }

    /** Private reseller projection. Paginated keys are scoped to this actor, with current consent checked at read time. */
    public static function listFor(Franchise $actor)
    {
        $now = now()->timestamp;

        return app(ResellerAccess::class)->currentActorAssignments()
            ->join(self::TABLE.' as d', fn ($j) => $j->on('d.assignment_key', '=', 'a.assignment_key')->on('d.company_id', '=', 'c.id')
                ->on('d.franchise_id', '=', 'a.franchise_id')->whereNull('d.revoked_at'))
            ->join('branches as b', fn ($j) => $j->on('b.id', '=', 'd.branch_id')->on('b.company_id', '=', 'c.id')->where('b.is_active', true))
            ->join('users as u', fn ($j) => $j->on('u.id', '=', 'd.owner_id')->on('u.company_id', '=', 'c.id')
                ->where('u.role', 'company_admin')->where('u.is_active', true)
                ->where(fn ($r) => $r->whereNull('u.pos_role')->orWhereIn('u.pos_role', ['', 'admin', 'company_admin', 'owner', 'super_admin', 'pos_admin']))
                ->where(fn ($r) => $r->whereNull('u.health_role')->orWhere('u.health_role', '')))
            ->join('connect_partner_branch_grants as s', fn ($j) => $j->on('s.id', '=', 'd.consent_id')
                ->on('s.reseller_assignment_key', '=', 'a.assignment_key')->on('s.art_consent_nonce', '=', 'd.consent_nonce')
                ->on('s.branch_id', '=', 'b.id')->on('s.company_id', '=', 'c.id')->on('s.franchise_id', '=', 'a.franchise_id')->whereNull('s.revoked_at'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('scoped_product_entitlements as e')->whereColumn('e.scope_id', 'c.id')
                ->where('e.scope_type', 'company_installation')->where('e.product_key', 'taxnest_connect')->where('e.module_key', 'white_label')
                ->where('e.starts_at_epoch', '<=', $now)->where('e.ends_at_epoch', '>', $now)
                ->where(fn ($expiry) => $expiry->whereNull('e.revoked_at_epoch')->orWhere('e.revoked_at_epoch', '>', $now)))
            ->where('d.franchise_id', $actor->id)->orderBy('b.name')->orderBy('d.id')
            ->simplePaginate(25, ['d.id', 'c.name as company_name', 'b.name as branch_name']);
    }
}
