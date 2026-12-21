<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\{AdminUser, Company};
use App\Services\{FbrPosSandboxProbe, PosFederalAddonAccess};
use App\Support\PraDiSandboxGate;
use Illuminate\Http\{RedirectResponse, Request, Response};

final class FbrPosSandboxProbeController extends Controller
{
    private function company(int $companyId): Company
    {
        abort_unless(PraDiSandboxGate::setupAvailable(), 404);
        return Company::where('product_type', 'pos')->where('status', 'approved')
            ->where('company_status', 'active')->findOrFail($companyId);
    }

    public function show(int $companyId, FbrPosSandboxProbe $probe): Response
    {
        AdminUser::requireSuperAdministrator();
        abort_if(session()->has('impersonation'), 403);
        $company = $this->company($companyId);
        $result = $probe->evidence($companyId);
        $profile = $probe->profile($companyId);
        $pos = $profile?->sandbox_pos_id;
        $ready = $probe->ready($profile) && PosFederalAddonAccess::allows($company, 'federal_ims');
        return response()->view('saas-admin.fbr-pos-sandbox-probe', compact('company', 'result', 'pos', 'ready'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, int $companyId, FbrPosSandboxProbe $probe): RedirectResponse
    {
        $actor = AdminUser::requireSuperAdministrator();
        abort_if(session()->has('impersonation'), 403);
        $company = $this->company($companyId);
        abort_if(array_diff(array_keys($request->all()), ['_token', 'confirm', 'pos_id']), 422);
        $data = $request->validate(['confirm' => ['accepted'], 'pos_id' => ['required', 'string', 'regex:/^[1-9][0-9]{0,8}$/D']]);
        $probe->send($company, $actor->id, $data['pos_id']);
        return redirect()->route('saas.admin.companies.fbr-pos-sandbox', $companyId, 303);
    }
}
