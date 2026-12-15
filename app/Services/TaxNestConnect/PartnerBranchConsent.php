<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\Franchise;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PartnerBranchConsent
{
    private const TABLE = 'connect_partner_branch_grants';

    public static function enabled(): bool
    {
        return SandboxRuntime::permitsNewWork() && config('taxnest-connect-partner.enabled') === true;
    }

    public static function disclosureEnabled(): bool
    {
        return app()->isProduction() ? ResellerAccess::enabled() : self::enabled();
    }

    public function canReview(Company $company): bool
    {
        return self::disclosureEnabled() || (ResellerAccess::installed()
            && $this->companyGrants($company)->whereNotNull('reseller_assignment_key')->exists());
    }

    private function companyGrants(Company $company): Builder
    {
        return DB::table(self::TABLE)->where('company_id', $company->id)
            ->when(app()->isProduction(), fn (Builder $query) => $query->whereIn('reseller_assignment_key',
                ResellerAccess::recordedAssignments((int) $company->id)->select('a.assignment_key')));
    }

    public function branchesForOwner(Company $company): Collection
    {
        return DB::table('branches')->where('company_id', $company->id)
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'is_active']);
    }

    public function currentShares(Company $company): Collection
    {
        return $this->companyGrants($company)->whereNull('revoked_at')
            ->pluck('franchise_id', 'branch_id');
    }

    /**
     * Owner-only activity. Never pass raw audit rows or payloads to the view.
     */
    public function recentActivity(Company $company): Collection
    {
        return \App\Models\AuditLog::query()
            ->where('company_id', $company->id)
            ->where('entity_type', 'ConnectPartnerBranchGrant')
            ->whereIn('action', ['connect_partner_branch_consent_recorded', 'connect_partner_branch_consent_revoked'])
            ->when(app()->isProduction(), fn ($query) => $query->where('new_values->scope', 'production_branch_name_read'))
            ->orderByDesc('id')->limit(25)->get(['id', 'action', 'new_values', 'created_at'])
            ->map(static fn ($event) => [
                'recorded' => $event->action === 'connect_partner_branch_consent_recorded',
                'branch_id' => (int) ($event->new_values['branch_id'] ?? 0),
                'partner_id' => (int) ($event->new_values['franchise_id'] ?? 0),
                'at' => $event->created_at,
            ]);
    }

    public function change(User $actor, int $branchId, ?int $expectedPartnerId, ?string $expectedAssignmentKey = null): void
    {
        $mayRevoke = $expectedPartnerId === null && (SandboxRuntime::permitsNewWork() || ResellerAccess::installed());
        abort_unless($mayRevoke || self::disclosureEnabled(), 404);
        DB::transaction(function () use ($actor, $branchId, $expectedPartnerId, $expectedAssignmentKey): void {
            $owner = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless(ConnectOwner::account($owner, 'fbrpos') && $owner->company_id === $actor->company_id, 403);
            $company = Company::query()->lockForUpdate()->findOrFail($owner->company_id);
            abort_unless($company->product_type === 'fbrpos' && $company->fbr_pos_enabled
                && $company->status === 'approved' && $company->company_status === 'active', 403);

            $branch = DB::table('branches')->where('company_id', $company->id)->where('id', $branchId)
                ->lockForUpdate()->first(['id', 'is_active']);
            abort_unless($branch, 404);

            $scoped = DB::table(self::TABLE)->where('company_id', $company->id)->where('branch_id', $branchId);
            if ($expectedPartnerId === null) {
                $active = $this->companyGrants($company)->where('branch_id', $branchId)->whereNull('revoked_at');
                foreach ((clone $active)->get(['id', 'franchise_id']) as $grant) {
                    DB::table(self::TABLE)->where('id', $grant->id)->update(['revoked_at' => now()]);
                    $this->audit($company, $owner, (int) $grant->id, $branchId, (int) $grant->franchise_id, false);
                }

                return;
            }

            abort_unless($branch->is_active, 409, 'Only active branches can be included.');
            abort_unless((int) $company->franchise_id === $expectedPartnerId, 409, 'The assigned partner changed. Reopen consent settings and review the current assignment.');
            $franchise = Franchise::query()->lockForUpdate()->find($company->franchise_id);
            abort_unless($franchise?->isActive(), 409, 'The assigned partner is not active.');

            $key = app(ResellerAccess::class)->assignmentKey($company);
            abort_unless($expectedAssignmentKey === $key && (! app()->isProduction() || $key !== null),
                409, 'The reseller assignment changed. Review the current permission before sharing.');
            $existing = (clone $scoped)->where('franchise_id', $franchise->id)->lockForUpdate()->first();
            if ($existing && $existing->revoked_at === null && ($key === null || ($existing->reseller_assignment_key ?? null) === $key)
                && ($key === null || ! PartnerArt::enabled() || ($existing->art_consent_nonce ?? null) !== null)) {
                return;
            }
            // A new share explicitly replaces any earlier consent to a different partner.
            foreach ((clone $scoped)->where('franchise_id', '!=', $franchise->id)->whereNull('revoked_at')
                ->get(['id', 'franchise_id']) as $prior) {
                DB::table(self::TABLE)->where('id', $prior->id)->update(['revoked_at' => now()]);
                $this->audit($company, $owner, (int) $prior->id, $branchId, (int) $prior->franchise_id, false);
            }

            $data = ['granted_at' => now(), 'revoked_at' => null];
            if ($key !== null) {
                $data['reseller_assignment_key'] = $key;
                if (\Illuminate\Support\Facades\Schema::hasColumn(self::TABLE, 'art_consent_nonce')) {
                    // Every re-consent, even for the same assignment, invalidates all prior artwork permissions.
                    $data['art_consent_nonce'] = PartnerArt::enabled() ? (string) \Illuminate\Support\Str::uuid() : null;
                }
            } elseif ($existing && isset($existing->reseller_assignment_key)) {
                $data['reseller_assignment_key'] = null;
            }
            if ($existing) {
                DB::table(self::TABLE)->where('id', $existing->id)->update($data);
                $id = (int) $existing->id;
            } else {
                $id = DB::table(self::TABLE)->insertGetId($data + [
                    'company_id' => $company->id, 'branch_id' => $branchId, 'franchise_id' => $franchise->id,
                ]);
            }

            $this->audit($company, $owner, $id, $branchId, (int) $franchise->id, true);
        });
    }

    private function audit(Company $company, User $owner, int $id, int $branchId, int $franchiseId, bool $shared): void
    {
        AuditLogService::log(
            $shared ? 'connect_partner_branch_consent_recorded' : 'connect_partner_branch_consent_revoked',
            'ConnectPartnerBranchGrant',
            $id,
            null,
            ['branch_id' => $branchId, 'franchise_id' => $franchiseId,
                'scope' => app()->isProduction() ? 'production_branch_name_read' : 'sandbox_branch_name_read'],
            (int) $company->id,
            (int) $owner->id,
        );
    }
}
