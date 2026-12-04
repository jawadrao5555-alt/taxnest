<?php

namespace App\Http\Controllers\Franchise;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Franchise;
use App\Models\User;
use App\Services\TaxNestConnect\PartnerBranchConsent;
use App\Services\TaxNestConnect\ResellerAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ConnectPartnerConsentController extends Controller
{
    public function index(Request $request, PartnerBranchConsent $consent): Response
    {
        $owner = $this->owner($request, true);
        $company = Company::query()->findOrFail($owner->company_id);
        $partner = $company->franchise_id
            ? Franchise::query()->whereKey($company->franchise_id)->where('status', 'active')->first(['id', 'name'])
            : null;

        $assignmentKey = app(ResellerAccess::class)->assignmentKey($company);

        return response()->view('franchise.connect.consent', [
            'assignmentKey' => $assignmentKey,
            'effective' => $assignmentKey === null ? collect() : DB::table('connect_partner_branch_grants')
                ->where('company_id', $company->id)->where('franchise_id', $company->franchise_id)->where('reseller_assignment_key', $assignmentKey)
                ->whereNull('revoked_at')->pluck('branch_id'),
            'partner' => $partner,
            'branches' => $consent->branchesForOwner($company),
            'shares' => $consent->currentShares($company),
            'activity' => $consent->recentActivity($company),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function share(Request $request, int $branchId, PartnerBranchConsent $consent): RedirectResponse
    {
        $owner = $this->owner($request);
        $fields = $request->validate(['partner_id' => ['required', 'integer', 'min:1'], 'assignment_key' => ['sometimes', 'uuid']]);
        $consent->change($owner, $branchId, (int) $fields['partner_id'], $fields['assignment_key'] ?? null);

        return redirect()->route('fbrpos.connect-partner.consent')->with('status', isset($fields['assignment_key']) ? 'Branch name shared with the selected sandbox reseller.' : 'Branch consent recorded. Partner visibility is still off.');
    }

    public function revoke(Request $request, int $branchId, PartnerBranchConsent $consent): RedirectResponse
    {
        $consent->change($this->owner($request, true), $branchId, null);

        return redirect()->route('fbrpos.connect-partner.consent')->with('status', 'Branch consent revoked.');
    }

    private function owner(Request $request, bool $reviewOrRevoke = false): User
    {

        abort_if($request->session()->has('impersonation'), 403);

        $owner = auth('fbrpos')->user()?->fresh();
        abort_unless($owner instanceof User && $owner->is_active
            && $owner->role === 'company_admin' && $owner->company_id, 403);

        $on = config('taxnest-connect-partner.enabled') === true;
        abort_unless($on || ($reviewOrRevoke && ResellerAccess::installed() && DB::table('connect_partner_branch_grants')
            ->where('company_id', $owner->company_id)->whereNotNull('reseller_assignment_key')->exists()), 404);

        return $owner;
    }
}
