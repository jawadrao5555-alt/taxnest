<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\{AdminUser, Company, PosImsProfile};
use App\Services\{PosImsRegistrationEvidence as Evidence, ReviewPosImsRegistrationEvidence as Reviews};
use Illuminate\Http\{RedirectResponse, Request, Response};
use Illuminate\Support\Facades\{DB, Schema};

final class AdminImsFeeReviewController extends Controller
{
    private function authorizeReview(): void
    {
        AdminUser::requireSuperAdministrator();
        abort_if(session()->has('impersonation'), 403);
        foreach (['pos_ims_registration_bindings', 'pos_ims_registration_facts', 'pos_ims_registration_fact_revocations'] as $table) {
            abort_unless(Schema::hasTable($table), 503, 'Fee review storage is not available.');
        }
    }

    public function show(int $companyId, Evidence $evidence): Response
    {
        $this->authorizeReview();
        $company = Company::where('product_type', 'pos')->findOrFail($companyId);
        $profile = PosImsProfile::where('company_id', $companyId)->first();
        $outlets = DB::table('branches')->where('company_id', $companyId)->where('is_active', true)->limit(2)->get();
        $outlet = $outlets->count() === 1 ? $outlets->first() : null;
        $posId = (string) ($profile?->production_pos_id ?? '');
        $strn = (string) ($company->fbr_sales_tax_registration_number ?? '');
        $taxpayer = $strn !== '' ? 'STRN:'.$strn : 'NTN:'.($company->ntn ?? '');
        $scope = $outlet && $profile?->enabled && $profile->environment === 'production'
            && $profile->production_confirmed_at && $company->status === 'approved' && $company->company_status === 'active'
            ? Evidence::productionScopeHash($companyId, (int) $outlet->id, $taxpayer, $posId) : null;
        $finding = $scope === null ? null
            : $evidence->currentFeeFinding($companyId, (int) $outlet->id, $taxpayer, $posId, 'retail_bill', now());

        return response()->view('saas-admin.ims-fee-review', compact('company', 'outlet', 'posId', 'scope', 'finding'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function record(Request $request, int $companyId, int $branchId, Reviews $reviews): RedirectResponse
    {
        $this->authorizeReview();
        $input = $request->only([
            'expected_scope_hash', 'evidence_reference', 'evidence_sha256', 'review_note', 'independent_evidence_reviewed',
            'finding', 'authority_reference', 'effective_from_utc', 'effective_until_utc', 'fee_amount', 'fbr_service_charge',
        ]);
        $reviews->recordRetailFee($companyId, $branchId, $input);

        return redirect()->route('saas.admin.companies.ims-fee-review', $companyId)
            ->with('success', 'Fee finding recorded. Checkout and IMS reporting were not changed.');
    }

    public function withdraw(Request $request, int $companyId, int $branchId, int $bindingId, int $factId, Reviews $reviews): RedirectResponse
    {
        $this->authorizeReview();
        abort_unless(DB::table('pos_ims_registration_facts')->where('id', $factId)
            ->where('binding_id', $bindingId)->where('fact', Evidence::TIER1_POS_FEE)
            ->where('invoice_scope', 'retail_bill')->exists(), 404);
        $reviews->revokeFact($companyId, $branchId, $bindingId, $factId, $request->only([
            'expected_scope_hash', 'evidence_reference', 'evidence_sha256', 'review_note',
            'independent_evidence_reviewed', 'effective_at_utc', 'fee_amount', 'fbr_service_charge',
        ]));

        return redirect()->route('saas.admin.companies.ims-fee-review', $companyId)
            ->with('success', 'Fee finding withdrawal recorded. Existing invoices were not changed.');
    }
}
