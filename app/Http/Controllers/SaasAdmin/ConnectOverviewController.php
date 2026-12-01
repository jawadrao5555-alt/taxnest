<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Company;
use App\Services\LabImsOnboarding;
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
        abort_if($request->session()->has('impersonation'), 403);
        abort_unless(config('taxnest-connect.enabled') === true, 404);

        $input = $request->validate([
            'company' => ['nullable', 'required_with:branch', 'integer', 'min:1'],
            'branch' => ['nullable', 'integer', 'min:1'],
        ]);
        $ready = Schema::hasTable('connect_api_grants') && Schema::hasTable('connect_invoice_inbox');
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

        $credentialActions = $this->credentialActions($ready, $input);
        $labPilotCheck = $ready ? $this->labPilotCheck($input) : null;

        return response()->view('admin.connect-overview', compact(
            'ready', 'grantCounts', 'inboxCounts', 'input', 'credentialActions', 'labPilotCheck',
        ))
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function credentialActions(bool $ready, array $input): array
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
            ->where('records.service', 'fbr_pos')->whereNotNull('records.token_hash')->exists();
        if ($company->status !== 'approved' || !$company->isActive() || !$branch->is_active) {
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

        return LabImsOnboarding::canDispatch((int) $company->id, $branch, 'sandbox')
            ? 'Reviewed sandbox transport found. This does not authorize Connect dispatch.'
            : 'No reviewed Lab IMS sandbox transport for this branch.';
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
