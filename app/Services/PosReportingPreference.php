<?php

namespace App\Services;

use App\Models\{AdminAuditLog, AdminUser, AuditLog, Company, PosDiSandboxProfile, PosFederalRule, PosImsProfile, User};
use App\Support\PraDiSandboxGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};

/** Change a single existing reporting setting. Never replace a registration or credential here. */
final class PosReportingPreference
{
    public static function state(Company $company, string $channel, bool $lock = false): array
    {
        $id = (int) $company->id;
        $reason = null;
        $profile = null;
        $pos = '';
        $environment = (string) $company->pra_environment;
        $enabled = (bool) $company->pra_reporting_enabled;
        $identity = [$company->pra_pos_id, $company->pra_connection_mode, $company->ntn];
        if ($channel === 'pra') {
            if (($company->pos_integration_mode ?? 'pra') === 'standalone') {
                $reason = 'Standalone edition has no PRA route.';
            } elseif (!$enabled && (blank($company->ntn) || blank($company->pra_pos_id))) {
                $reason = 'Complete the NTN and PRA POS setup before enabling reporting.';
            } elseif (!$enabled && $environment === 'production' &&
                ($company->pra_connection_mode === 'fiscal_device'
                    ? !$company->agent_enabled || !$company->agent_submits_pra
                    : blank($company->pra_production_token))) {
                $reason = 'Finish the production PRA connection in PRA settings.';
            }
            $pos = (string) $company->pra_pos_id;
        } else {
            abort_unless($channel === 'ims', 404);
            $enabled = false;
            $environment = '';
            $identity = [];
            if (Schema::hasTable('pos_ims_profiles')) {
                $profiles = PosImsProfile::where('company_id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->limit(2)->get();
                $profile = $profiles->count() === 1 ? $profiles->first() : null;
            }
            if (!$profile || !in_array($profile->environment, ['sandbox','production'], true)) {
                $reason = 'Select one configured IMS registration in Tax Integrations.';
            } else {
                $environment = $profile->environment;
                $enabled = (bool) $profile->enabled;
                $pos = (string) $profile->{$environment.'_pos_id'};
                $identity = [$profile->id, app(PosFederalAutomation::class)->connectionHash('ims', $profile),
                    $profile->getRawOriginal('updated_at'), PosImsOutlet::taxpayer($company)];
                if (!PraDiSandboxGate::setupAvailable() || !PosFederalAddonAccess::allows($company, 'federal_ims')) {
                    $reason = 'IMS setup and an eligible subscription are required.';
                } elseif (!$enabled && (!Schema::hasTable('pos_di_sandbox_profiles') ||
                    PosDiSandboxProfile::where('company_id', $id)->where('enabled', true)->exists())) {
                    $reason = 'Review channel selection in Tax Integrations. This switch cannot replace DI.';
                } elseif (!$enabled && (!preg_match('/^[1-9][0-9]{0,8}$/D', $pos)
                    || ($environment === 'production' && (!$profile->production_confirmed_at || !config('pra_di_sandbox.production_enabled'))))) {
                    $reason = 'Complete IMS setup and confirm the registration first.';
                } elseif (!$enabled && !self::connectionReady($company, $profile)) {
                    $reason = 'Finish the IMS credential or agent setup first.';
                } elseif (!$enabled && (!app(PosFederalAutomation::class)->available() ||
                    !PosFederalRule::where('company_id', $id)->where('channel', 'ims')->where('environment', $environment)->where('enabled', true)->exists())) {
                    $reason = 'Review the automatic reporting mapping in Tax Integrations first.';
                } elseif ($enabled && $environment === 'production') {
                    $outlet = PosImsOutlet::inventory($id, $lock)['key'];
                    $facts = $outlet === null || !Schema::hasTable('pos_ims_registration_fact_revocations') ? [] : app(PosImsRegistrationEvidence::class)->factsForReviewedRoute(
                        $id, $outlet, PosImsOutlet::taxpayer($company), $pos, 'retail_bill', now()->utc());
                    if (($facts['income_tax_reporting'] ?? null) !== false || ($facts['tier1_pos_fee'] ?? null) !== false) {
                        $reason = 'Production IMS cannot be switched off while reporting or fee obligations are required or unresolved.';
                    }
                }
            }
        }
        if ($company->status !== 'approved' || $company->company_status !== 'active' || $company->deleted_at) {
            $reason = 'An active approved company is required.';
        }
        $revision = hash('sha256', json_encode([$id, $channel, $enabled, $environment, $identity], JSON_THROW_ON_ERROR));
        return compact('enabled', 'pos', 'environment', 'reason', 'revision', 'profile');
    }

    private static function connectionReady(Company $company, PosImsProfile $profile): bool
    {
        if ($profile->connection_mode === 'cloud') {
            return filled($profile->{$profile->environment.'_token'}) && filled($profile->{$profile->environment.'_url'});
        }
        $url = (string) $profile->local_ims_url;
        $port = (int) parse_url($url, PHP_URL_PORT);
        return $profile->connection_mode === 'fiscal_device' && $company->agent_enabled && filled($profile->device_uid)
            && $port >= 1024 && $port <= 65535
            && preg_match('~^http://(?:localhost|127\.0\.0\.1):[0-9]{4,5}/(?:api/IMSFiscal/GetInvoiceNumberByModel|TcpService/IMSHttp)$~D', $url);
    }

    /** Both the full setup and the narrow switch persist the same profile field. */
    public static function saveIms(Company $company, PosImsProfile $profile, bool $enabled): void
    {
        // Both callers hold company + profile locks. Setup can already have
        // filled new attributes in memory. Evaluate the persisted route.
        abort_unless(DB::transactionLevel() > 0 && (int) $profile->company_id === (int) $company->id, 409);
        if ($profile->exists && $profile->getRawOriginal('enabled')
            && $profile->getRawOriginal('environment') === 'production'
            && (!$enabled || $profile->environment !== 'production'
                || (string) $profile->production_pos_id !== (string) $profile->getRawOriginal('production_pos_id'))) {
            $original = self::state($company, 'ims', true);
            abort_unless($original['enabled'] && $original['profile']?->is($profile) && !$original['reason'],
                409, $original['reason'] ?? 'Reload the original IMS registration before changing it.');
        }
        $profile->enabled = $enabled;
        $profile->saveOrFail();
    }

    public static function change(Request $request, AdminUser|User $actor, int $companyId, string $channel): void
    {
        abort_if(session()->has('impersonation'), 403);
        $input = $request->validate(['company_id' => 'required|integer', 'enabled' => 'required|boolean',
            'revision' => 'required|string|size:64', 'confirm_reporting' => 'accepted']);
        abort_unless((int) $input['company_id'] === $companyId, 403);
        DB::transaction(function () use ($actor, $companyId, $channel, $input) {
            $admin = $actor instanceof AdminUser;
            $user = $actor->newQuery()->whereKey($actor->getKey())->lockForUpdate()->first();
            abort_unless($user && ($admin ? $user->isSuperAdmin() :
                ($user->is_active && $user->isCompanyAdmin() && (int) $user->company_id === $companyId)), 403);
            $company = Company::where('product_type', 'pos')->lockForUpdate()->findOrFail($companyId);
            $state = self::state($company, $channel, true);
            abort_if($state['reason'] !== null, 409, $state['reason'] ?? '');
            $next = (bool) $input['enabled'];
            abort_unless(hash_equals($state['revision'], $input['revision']) && $state['enabled'] !== $next,
                409, 'Reporting settings changed. Reload before confirming.');
            if ($channel === 'pra') {
                $company->pra_reporting_enabled = $next;
                $company->saveOrFail();
            } else {
                self::saveIms($company, $state['profile'], $next);
            }
            $values = ['channel' => $channel, 'before' => $state['enabled'], 'enabled' => $next,
                'environment' => $state['environment'], 'pos_id' => $state['pos']];
            if ($admin) {
                AdminAuditLog::log($user->id, 'pos_reporting_changed', 'Company', $companyId, $values);
            } else {
                AuditLog::create(['company_id' => $companyId, 'user_id' => $user->id, 'action' => 'pos_reporting_changed',
                    'entity_type' => 'Company', 'entity_id' => $companyId, 'new_values' => $values, 'ip_address' => request()->ip()]);
            }
        });
    }
}
