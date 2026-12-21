<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Services\TaxNestConnect\ProductionPurchaseAdmission;
use App\Services\TaxNestConnect\ConnectOwner;
use App\Services\TaxNestConnect\ProductionGrant;
use App\Services\TaxNestConnect\ProductionOnboarding;
use App\Models\AdminUser;
use App\Models\Company;
use App\Services\LabIms\VendorFbrMirrorPlan;
use App\Services\LabImsOnboarding;
use App\Services\TaxNestConnect\LabImsBridge;
use App\Services\TaxNestConnect\ApiGrant;
use App\Services\TaxNestConnect\CommercialRehearsal;
use App\Services\TaxNestConnect\CustomDomainEnrollment;
use App\Services\TaxNestConnect\ReceiptBrand;
use App\Services\TaxNestConnect\ResellerAccess;
use App\Services\TaxNestConnect\SandboxRuntime;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

final class ConnectOverviewController extends Controller
{
    public function __invoke(Request $request): Response
    {
        AdminUser::requireSuperAdministrator();
        abort_if(ConnectOwner::delegatedSession(), 403);
        $live = app()->environment('production');
        $production = $live && ProductionGrant::enabled();
        if ($live && ! $production) {
            return response()->view('admin.connect-public-overview')
                ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }
        abort_unless($production || config('taxnest-connect.enabled') === true, 404);

        $input = $request->validate([
            'company' => ['nullable', 'required_with:branch', 'integer', 'min:1'],
            'branch' => ['nullable', 'integer', 'min:1'],
        ]);
        $ready = Schema::hasTable('connect_api_grants') && Schema::hasTable('connect_invoice_inbox');
        if ($production) {
            $company = isset($input['company']) ? Company::findOrFail($input['company']) : null;
            $summary = null;
            if (isset($input['branch'])) {
                abort_unless($company && ProductionGrant::serviceFor($company)
                    && ProductionGrant::branch($company->id, $input['branch'])->exists(), 404);
                abort_unless($ready && Schema::hasTable('connect_production_key_requests'), 503);
                $summary = DB::transaction(fn () => app(ProductionOnboarding::class)->summary(
                    Company::whereKey($company->id)->lockForUpdate()->firstOrFail(), (int) $input['branch']
                ), 3);
            }

            return response()->view('admin.connect-production', [
                'input' => $input, 'summary' => $summary, 'company' => $company,
                'workspaces' => $ready ? $this->workspaces($input) : [],
            ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }
        $grantCounts = collect();
        $inboxCounts = collect();

        if ($ready) {
            $grantCounts = $this->scope('connect_api_grants', $input)
                ->select('records.service')->selectRaw('COUNT(*) AS grant_count')
                ->selectRaw('COUNT(records.token_hash) AS active_count')
                ->groupBy('records.service')->orderBy('records.service')->get();
            $inboxCounts = $this->scope('connect_invoice_inbox', $input)
                ->select('records.service', 'records.status')->selectRaw('COUNT(*) AS invoice_count')
                ->groupBy('records.service', 'records.status')
                ->orderBy('records.service')->orderBy('records.status')->get();
        }

        $workspaces = $ready ? $this->workspaces($input) : [];
        $credentialActions = $this->credentialActions($ready, $input);
        $fiscalActions = [];
        if (Route::has('connect.admin.service-credential')) {
            foreach (['fbr_di', 'pra_eims'] as $service) {
                $actions = $this->credentialActions($ready, $input, $service);
                if ($actions !== []) {
                    $fiscalActions[$service] = $actions;
                }
            }
        }
        $labPilotCheck = $ready ? $this->labPilotCheck($input) : null;

        return response()->view('admin.connect-overview', compact(
            'ready', 'grantCounts', 'inboxCounts', 'input', 'credentialActions', 'fiscalActions', 'labPilotCheck', 'workspaces',
        ))
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** Only expose links that can be used in this sandbox and selected tenant scope. */
    private function workspaces(array $input): array
    {
        if (! SandboxRuntime::permitsNewWork()) {
            $company = ! empty($input['company']) ? Company::find($input['company']) : null;
            if ($company && ProductionPurchaseAdmission::permits($company, ProductionPurchaseAdmission::module($company) ?? '')
                && (empty($input['branch']) || DB::table('branches')->where('company_id', $company->id)
                    ->where('id', $input['branch'])->where('is_active', true)->exists())) {
                return ['Negotiated quotes and purchase review' => route('admin.connect.billing.quotes.manage', $company->id)];
            }

            return [];
        }
        $links = [];
        if (config('connect-developer.sandbox_management') === true && Schema::hasTable('connect_developer_requests')) {
            $links['Developer access requests'] = route('connect.developer.workspace.admin.index');
        }
        if (ResellerAccess::enabled()) {
            $links['Reseller onboarding and permissions'] = route('connect.reseller.admin');
        }
        if (empty($input['company'])) {
            return $links;
        }
        $company = Company::query()->find($input['company']);
        if (! $company || $company->status !== 'approved' || ! $company->isActive()) {
            return $links;
        }
        $branch = $input['branch'] ?? null;
        if ($branch !== null && ! DB::table('branches')->where('id', $branch)
            ->where('company_id', $company->id)->where('is_active', true)->exists()) {
            return $links;
        }
        if (CommercialRehearsal::enabled()) {
            $links['Negotiated quotes and purchase review'] = route('admin.connect.billing.quotes.manage', $company->id);
        }
        if ($branch !== null) {
            if (CustomDomainEnrollment::available()) {
                $links['Custom domain enrollment'] = route('admin.connect.domains.index', [$company->id, $branch]);
            }
            if (ReceiptBrand::available() && ReceiptBrand::entitled($company)) {
                $links['Review receipt logos'] = route('connect.receipt-brand.admin.review', [$company->id, $branch]);
            }
        }

        return $links;
    }

    private function credentialActions(bool $ready, array $input, string $service = 'fbr_pos'): array
    {
        if (!$ready || !Route::has('connect.admin.credential') || !isset($input['company'], $input['branch'])) {
            return [];
        }

        $company = Company::query()->find($input['company']);
        $branch = DB::table('branches')->where('company_id', $input['company'])
            ->where('id', $input['branch'])->first(['is_active']);
        if (!$company || !$branch) {
            return [];
        }

        // Read only; action permissions and key lifecycle belong to #501.
        $active = $this->scope('connect_api_grants', $input)
            ->where('records.service', $service)->whereNotNull('records.token_hash')->exists();
        if ($company->status !== 'approved' || !$company->isActive() || !$branch->is_active || !ApiGrant::serviceEnabled($company, $service)) {
            return $active ? ['revoke'] : [];
        }

        return $active ? ['rotate', 'revoke'] : ['issue'];
    }

    private function labPilotCheck(array $input): ?string
    {
        if (!isset($input['company'], $input['branch'])) {
            return null;
        }
        $company = Company::query()->find($input['company']);
        $branch = (int) $input['branch'];
        if (!$company || !LabImsOnboarding::eligible($company) || !DB::table('branches')
            ->where('company_id', $company->id)->where('id', $branch)->where('is_active', true)->exists()) {
            return null;
        }
        if (config('taxnest-connect.lab_ims_pilot') !== true) {
            return 'Connect Lab IMS pilot is OFF.';
        }

        if (! config('lab-ims.sandbox_enabled')) {
            return 'No reviewed Lab IMS sandbox transport for this branch. Lab sandbox transport is OFF.';
        }
        if ($company->status !== 'approved' || ! $company->isActive()) {
            return 'The Lab company must be approved and active.';
        }
        if (! $company->agent_enabled || ! $company->agent_api_key) {
            return 'No enabled Desktop Agent is paired for this Lab company. Standard POS pairing does not onboard a Lab ERP company.';
        }
        if (! LabImsOnboarding::canDispatch((int) $company->id, $branch, 'sandbox')) {
            return 'No reviewed Lab IMS sandbox transport for this branch. Check the sandbox POS ID, branch route and reviewed device proof.';
        }
        if (! LabImsBridge::exclusiveSandboxRoute((int) $company->id, $branch)) {
            return 'The Connect pilot needs an exclusive Lab vendor sandbox route. Check existing vendor setup and migration state.';
        }
        $map = LabImsBridge::serviceMap((int) $company->id, $branch);
        if ($map === [] || ! collect($map)->every(fn ($mapping) => VendorFbrMirrorPlan::hasApprovedMappingShape($mapping))) {
            return 'No approved service mapping is configured for this Lab branch.';
        }
        if (! DB::table('connect_api_grants')->where('company_id', $company->id)->where('branch_id', $branch)
            ->where('environment', 'sandbox')->where('service', 'fbr_pos')->whereNotNull('token_hash')->exists()) {
            return 'The Lab route is set up. Issue a scoped Connect sandbox key before testing.';
        }

        return 'Reviewed sandbox transport found. This does not authorize Connect dispatch or prove fiscal acceptance.';
    }

    private function scope(string $table, array $input): Builder
    {
        return DB::table($table.' as records')
            ->join('branches', function ($join) {
                $join->on('branches.id', '=', 'records.branch_id')
                    ->on('branches.company_id', '=', 'records.company_id');
            })
            ->join('companies', 'companies.id', '=', 'records.company_id')
            ->where('records.environment', 'sandbox')
            ->when(isset($input['company']), fn ($query) => $query->where('records.company_id', $input['company']))
            ->when(isset($input['branch']), fn ($query) => $query->where('records.branch_id', $input['branch']));
    }
}
