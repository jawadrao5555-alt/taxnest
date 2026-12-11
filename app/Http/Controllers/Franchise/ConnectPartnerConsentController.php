<?php

namespace App\Http\Controllers\Franchise;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Franchise;
use App\Models\User;
use App\Services\TaxNestConnect\PartnerBranchConsent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectPartnerConsentController extends Controller
{
    public function index(Request $request, PartnerBranchConsent $consent): Response
    {
        $owner = $this->owner($request);
        $company = Company::query()->findOrFail($owner->company_id);
        $partner = $company->franchise_id
            ? Franchise::query()->whereKey($company->franchise_id)->where('status', 'active')->first(['id', 'name'])
            : null;

        return response()->view('franchise.connect.consent', [
            'partner' => $partner,
            'branches' => $consent->branchesForOwner($company),
            'shares' => $consent->currentShares($company),
            'activity' => $consent->recentActivity($company),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function share(Request $request, int $branchId, PartnerBranchConsent $consent): RedirectResponse
    {
        $owner = $this->owner($request);
        $fields = $request->validate(['partner_id' => ['required', 'integer', 'min:1']]);
        $consent->change($owner, $branchId, (int) $fields['partner_id']);

        return redirect()->route('fbrpos.connect-partner.consent')->with('status', 'Branch consent recorded. Partner visibility is still off.');
    }

    public function revoke(Request $request, int $branchId, PartnerBranchConsent $consent): RedirectResponse
    {
        $consent->change($this->owner($request), $branchId, null);

        return redirect()->route('fbrpos.connect-partner.consent')->with('status', 'Branch consent revoked.');
    }

    private function owner(Request $request): User
    {
        abort_unless(config('taxnest-connect-partner.enabled') === true, 404);
        abort_if($request->session()->has('impersonation'), 403);

        $owner = auth('fbrpos')->user()?->fresh();
        abort_unless($owner instanceof User && $owner->is_active
            && $owner->role === 'company_admin' && $owner->company_id, 403);

        return $owner;
    }
}
