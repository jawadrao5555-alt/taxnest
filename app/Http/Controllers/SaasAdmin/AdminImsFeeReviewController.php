<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\{AdminUser, Company};
use App\Services\PosImsFeePreference;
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

    public function selectCompany(Request $request): RedirectResponse
    {
        $this->authorizeReview();
        $selection = $request->validate(['company_id' => ['required', 'integer', 'min:1']]);

        return redirect()->route('saas.admin.companies.ims-fee-review', $selection['company_id']);
    }

    public function show(int $companyId): Response
    {
        $this->authorizeReview();
        $company = Company::where('product_type', 'pos')->findOrFail($companyId);
        $companies = Company::where('product_type', 'pos')->orderBy('id')->get(
            Schema::hasColumn('companies', 'name') ? ['id', 'name'] : ['id']);
        $preference = PosImsFeePreference::describe($company);

        // Active status still comes from the current route. Withdrawal must
        // also survive a future start or a change of the production route.
        $utcNow = now()->utc()->format('Y-m-d H:i:s');
        $withdrawable = DB::table('pos_ims_registration_bindings as binding')
            ->join('pos_ims_registration_facts as fact', 'fact.binding_id', '=', 'binding.id')
            ->where('binding.company_id', $companyId)
            ->where('fact.fact', Evidence::TIER1_POS_FEE)
            ->where('fact.invoice_scope', 'retail_bill')
            ->where(fn ($query) => $query->whereNull('fact.effective_until_utc')
                ->orWhere('fact.effective_until_utc', '>', $utcNow))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('pos_ims_registration_fact_revocations as withdrawal')
                ->whereColumn('withdrawal.fact_id', 'fact.id'))
            ->orderBy('fact.effective_from_utc')->orderBy('fact.id')
            ->simplePaginate(20, [
                'binding.id as binding_id', 'binding.branch_id', 'binding.scope_hash',
                'fact.id as fact_id', 'fact.applicable', 'fact.effective_from_utc',
                'fact.effective_until_utc', 'fact.authority_reference', 'fact.evidence_reference',
            ], 'finding_page');

        return response()->view('saas-admin.ims-fee-review', compact('company', 'companies', 'withdrawable', 'utcNow') + $preference)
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
            ->with('success', 'Fee finding recorded. Only eligible future online sales can use this finding. IMS reporting stays independent.');
    }

    public function toggle(Request $request, int $companyId): \Illuminate\Http\JsonResponse
    {
        $this->authorizeReview();
        abort_unless(is_string($request->input('_token')) && hash_equals($request->session()->token(), $request->input('_token')), 419);
        $reason = PosImsFeePreference::toggle($request, AdminUser::requireSuperAdministrator(), $companyId);

        return $reason === null ? response()->json(['saved' => true]) : response()->json(['reason' => $reason], 409);
    }

    public function activation(Request $request, int $companyId, int $branchId, int $factId): RedirectResponse
    {
        $this->authorizeReview();
        PosImsFeePreference::change($request, AdminUser::requireSuperAdministrator(), $companyId, $branchId, $factId);

        return redirect()->route($request->boolean('from_details') ? 'saas.admin.companies.show' : 'saas.admin.companies.ims-fee-review', $companyId)
            ->with('success', 'Outlet activation updated for future cloud checkout. Existing receipts and reporting are unchanged.');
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
