<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\LabImsOnboarding;
use Illuminate\Http\Request;

final class LabImsOnboardingController extends Controller
{
    public function show(Company $company)
    {
        $branches = LabImsOnboarding::branches($company);

        return response()->view('saas-admin.lab-ims-onboarding', compact('company', 'branches'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Company $company)
    {
        LabImsOnboarding::authorize($company);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'setup_case' => ['required', 'regex:/\ALAB-[0-9]{1,16}\z/'],
        ]);
        LabImsOnboarding::recordIntent($company, (int) $data['branch_id'], $data['setup_case']);

        return redirect()->route('saas.admin.lab-ims-onboarding', $company)->with('status', 'Sandbox setup request saved. Fiscal reporting is still OFF.');
    }

    public function changeRoute(Request $request, Company $company)
    {
        LabImsOnboarding::authorize($company);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'route' => ['required', 'in:off,sandbox,production'],
            'pos_id' => ['required_if:route,sandbox,production', 'nullable', 'regex:/\A[1-9][0-9]{0,9}\z/'],
            'device_uid' => ['required_if:route,sandbox,production', 'nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._-]+\z/'],
        ]);
        LabImsOnboarding::exchangeRoute($company, (int) $data['branch_id'], $data['route'], $data['pos_id'] ?? null, $data['device_uid'] ?? null);

        return redirect()->route('saas.admin.lab-ims-onboarding', $company)->with('status',
            $data['route'] === 'off' ? 'New fiscal dispatch is OFF for this branch.' : 'Branch route configured for new eligible Lab invoices.');
    }
}
