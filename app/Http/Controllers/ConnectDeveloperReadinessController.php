<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use App\Services\HealthAccessService;
use App\Support\HealthPanel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ConnectDeveloperReadinessController extends Controller
{
    public function __invoke(Request $request, BranchContextService $branches): Response
    {
        $user = Auth::guard(HealthPanel::GUARD)->user();
        abort_unless($user && HealthAccessService::roleFor($user) === HealthAccessService::ROLE_OWNER, 403);
        abort_if($request->session()->has('impersonation') || $request->session()->has(ConsultantService::SESSION_KEY), 403);

        $company = Company::find($user->company_id);
        abort_unless($company && $company->health_org_type === 'lab'
            && $company->status === 'approved' && $company->isActive(), 403);

        $branchId = $branches->getActiveBranchId();
        $branch = $branchId !== null && $branchId > 0 && $branches->canAccess($branchId)
            ? $company->branches()->whereKey($branchId)->where('is_active', true)->first(['id', 'name'])
            : null;
        abort_unless($branch, 403, 'Select an active branch for this lab.');

        $credentialActive = config('taxnest-connect.enabled') === true
            && Schema::hasTable('connect_api_grants')
            && Schema::hasTable('connect_invoice_inbox')
            && DB::table('connect_api_grants')->where('company_id', $company->id)
                ->where('branch_id', $branch->id)->where('environment', 'sandbox')
                ->where('service', 'fbr_pos')->whereNotNull('token_hash')->exists();

        return response()->view('connect-developer.readiness', [
            'branchName' => $branch->name,
            'credentialActive' => $credentialActive,
            'intakeOnlyReady' => $credentialActive && config('taxnest-connect.lab_ims_pilot') === false,
        ])->header('Cache-Control', 'private, no-store');
    }
}
