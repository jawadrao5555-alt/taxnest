<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\FbrService;
use App\Services\HealthAccessService;
use App\Services\LabImsTransport;
use Closure;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class ProductionOnboarding
{
    private const REQUESTS = 'connect_production_key_requests';

    public function __construct(private readonly PaidAdmission $admission) {}

    private function gate(): void
    {
        abort_unless(ProductionGrant::enabled(), 404);
        abort_if(ConnectOwner::delegatedSession(), 403);
        abort_unless(Schema::hasTable(self::REQUESTS) && Schema::hasTable('connect_api_grants'), 503);
    }

    private function owner(Company $company, int $userId): User
    {
        $owner = User::whereKey($userId)->where('company_id', $company->id)->lockForUpdate()->first();
        abort_unless($owner?->is_active && (ProductionGrant::serviceFor($company) === 'fbr_pos'
            ? HealthAccessService::isOwner($owner)
            : ConnectOwner::account($owner, $company->product_type)), 403);

        return $owner;
    }

    public function ownerWorkspace(User $actor, ?int $branch, Closure $operation, string $panel): mixed
    {
        $this->gate();
        abort_unless($actor->company_id, 403);

        return DB::transaction(function () use ($actor, $branch, $operation, $panel) {
            $company = Company::whereKey($actor->company_id)->lockForUpdate()->first();
            abort_unless($company && ProductionGrant::supports($company, DeveloperWorkspace::PANELS[$panel]), 403);
            $owner = $this->owner($company, (int) $actor->id);
            $selected = $branch !== null
                ? ProductionGrant::branch((int) $company->id, $branch)->lockForUpdate()->first(['id', 'name'])
                : null;
            abort_if($branch !== null && ! $selected, 404);

            return $operation($company, $owner, $selected);
        }, 3);
    }

    public function branches(Company $company)
    {
        return DB::table('branches')->where(['company_id' => $company->id, 'is_active' => true])
            ->orderBy('name')->orderBy('id')->get(['id', 'name']);
    }

    private function grant(Company $company, int $branch): Builder
    {
        return DB::table('connect_api_grants')->where(ProductionGrant::scope($company->id, $branch, ProductionGrant::serviceFor($company)));
    }

    private function requests(Company $company, int $branch): Builder
    {
        return DB::table(self::REQUESTS)->where(['company_id' => $company->id, 'branch_id' => $branch, 'service' => ProductionGrant::serviceFor($company)]);
    }

    private function grantState(Company $company, int $branch): array
    {
        $row = $this->grant($company, $branch)->select('generation')
            ->selectRaw('CASE WHEN token_hash IS NULL THEN 0 ELSE 1 END AS active')->lockForUpdate()->first();

        return [(int) ($row->generation ?? 0), (bool) ($row->active ?? false)];
    }

    private function hasPaidTerm(Company $company, int $branch): bool
    {
        try {
            $this->admission->verifiedTerm(new InvoiceIdentity($company->id, $branch, 'production', ProductionGrant::serviceFor($company), 'key-onboarding'));
        } catch (DomainException) {
            return false;
        }

        return true;
    }

    private function allowsIssuance(Company $company, int $branch): bool
    {
        if (app()->environment('production') && ! ProductionPurchaseAdmission::usageEnabled($company->id)) {
            return false;
        }

        return match (ProductionGrant::serviceFor($company)) {
            'fbr_pos' => LabImsTransport::profile($company, $branch, 'production') !== null
                && ProductionImsDispatch::mapped($company->id, $branch),
            'pra_eims' => app()->environment('production') && config('taxnest-connect.pra_cloud_production') === true
                && ProductionPraDispatch::profileReady($company, $branch),
            'fbr_di' => ! app()->environment('production') || (
                config('taxnest-connect.di_production_dispatch') === true
                && SystemSetting::get('demo_mode', 'false') !== 'true'
                && preg_match('/\A[!-~]{8,512}\z/', app(FbrService::class)->resolveDiToken($company, 'production'))
                && ($row = Branch::where('company_id', $company->id)->find($branch))
                && app(ProductionDiProfile::class)->matches($company, $row)
            ),
            default => false,
        };
    }

    private function pairing(?Company $company, int $branch): ?array
    {
        if (! $company || ! ProductionGrant::supports($company, 'fbr_pos')
            || ! ($pair = LabImsTransport::profile($company, $branch, 'production'))) {
            return null;
        }
        $device = DB::table('pos_agent_devices')->where('company_id', $company->id)
            ->where('device_uid', $pair->device_uid)->first(['name', 'device_uid', 'last_seen_at']);
        if (! $device || $device->device_uid !== $pair->device_uid) {
            return null;
        }

        return ['pos' => $pair->pos_id, 'agent' => $device->name ?: 'Desktop Agent',
            'suffix' => substr($pair->device_uid, -6), 'heartbeat' => $device->last_seen_at];
    }

    public function summary(Company $company, int $branch): array
    {
        [$generation, $active] = $this->grantState($company, $branch);
        $eligible = $this->hasPaidTerm($company, $branch);
        $history = $this->requests($company, $branch)->orderByDesc('created_at')->orderByDesc('id')->limit(20)
            ->get(['id', 'action', 'status', 'expires_at']);
        $now = now()->toDateTimeString();
        foreach ($history as $row) {
            if ($row->status === 'pending' && $row->expires_at <= $now) {
                $row->status = 'expired';
            }
        }
        $actions = $active ? ['revoke'] : [];
        $allowsIssuance = $this->allowsIssuance($company, $branch);
        if ($eligible && $allowsIssuance) {
            array_unshift($actions, $active ? 'rotate' : 'issue');
        }

        return ['service' => ProductionGrant::serviceFor($company), 'pairing' => $this->pairing($company, $branch),
            'generation' => $generation, 'active' => $active, 'eligible' => $eligible, 'allowsIssuance' => $allowsIssuance,
            'history' => $history, 'actions' => $history->contains('status', 'pending') ? [] : $actions];
    }

    private function validateAction(Company $company, int $branch, int $expectedGeneration, string $action): void
    {
        [$generation, $active] = $this->grantState($company, $branch);
        abort_unless($generation === $expectedGeneration && ($action === 'issue' ? ! $active : $active), 409);
        abort_unless($action === 'revoke' || $this->allowsIssuance($company, $branch), 403, 'Production key issuance is paused.');
        abort_unless($action === 'revoke' || $this->hasPaidTerm($company, $branch), 409, 'A verified active Connect term is required.');
    }

    public function request(Company $company, int $branch, int $owner, int $generation, string $action): void
    {
        abort_unless(in_array($action, ['issue', 'rotate', 'revoke'], true), 422);
        $this->validateAction($company, $branch, $generation, $action);
        $pending = $this->requests($company, $branch)->where('status', 'pending');
        (clone $pending)->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
        abort_if($pending->exists(), 409);
        DB::table(self::REQUESTS)->insert(['id' => (string) Str::uuid(), 'company_id' => $company->id,
            'branch_id' => $branch, 'service' => ProductionGrant::serviceFor($company), 'owner_id' => $owner,
            'generation' => $generation, 'action' => $action, 'status' => 'pending',
            'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function withdraw(Company $company, int $branch, string $id): void
    {
        abort_unless($this->requests($company, $branch)->where('id', $id)->where('status', 'pending')
            ->where('expires_at', '>', now())->update(['status' => 'withdrawn', 'updated_at' => now()]) === 1, 409);
    }

    public function queue()
    {
        $this->gate();
        AdminUser::requireSuperAdministrator();

        $requests = DB::table(self::REQUESTS)->whereIn('service', array_keys(ProductionGrant::LABELS))->where('status', 'pending')
            ->where('expires_at', '>', now())->orderBy('created_at')->orderBy('id')->simplePaginate(25);
        foreach ($requests as $item) {
            if ($item->service === 'fbr_pos') {
                $item->pairing = $this->pairing(Company::find($item->company_id), $item->branch_id);
            }
        }

        return $requests;
    }

    public function review(string $id, string $decision, array $expected): ?string
    {
        $this->gate();
        $admin = AdminUser::requireSuperAdministrator();
        $seed = DB::table(self::REQUESTS)->where('id', $id)->whereIn('service', array_keys(ProductionGrant::LABELS))->first(['company_id', 'branch_id']);
        abort_unless($seed, 404);

        return DB::transaction(function () use ($seed, $id, $decision, $expected, $admin) {
            $companyId = (int) $seed->company_id;
            $branch = (int) $seed->branch_id;
            $company = Company::whereKey($companyId)->lockForUpdate()->first();
            $row = DB::table(self::REQUESTS)->where(['company_id' => $companyId, 'branch_id' => $branch, 'id' => $id])
                ->lockForUpdate()->first();
            abort_unless($row && $row->status === 'pending' && $row->expires_at > now()->toDateTimeString(), 409);
            foreach (['company_id', 'branch_id', 'service', 'generation', 'action'] as $field) {
                abort_unless((string) $row->$field === ($expected[$field] ?? null), 409);
            }
            $secret = null;
            if ($decision === 'approve') {
                abort_unless($company && ProductionGrant::supports($company, $row->service)
                    && ProductionGrant::branch($companyId, $branch)->lockForUpdate()->first(['id']), 403);
                $this->owner($company, (int) $row->owner_id);
                $this->validateAction($company, $branch, (int) $row->generation, $row->action);
                $secret = $row->action === 'revoke' ? null : 'tn_live_'.bin2hex(random_bytes(32));
                DB::table('connect_api_grants')->upsert([ProductionGrant::scope($companyId, $branch, $row->service) + [
                    'token_hash' => $secret === null ? null : hash('sha256', $secret),
                    'generation' => (int) $row->generation + 1, 'created_at' => now(), 'updated_at' => now(),
                ]], ['company_id', 'branch_id', 'environment', 'service'], ['token_hash', 'generation', 'updated_at']);
            }
            DB::table(self::REQUESTS)->where('id', $id)->update(['reviewed_by' => $admin->id,
                'status' => $decision === 'approve' ? 'approved' : 'declined', 'updated_at' => now()]);

            return $secret;
        }, 3);
    }
}
