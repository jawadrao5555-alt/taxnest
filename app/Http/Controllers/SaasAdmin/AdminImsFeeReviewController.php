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
        $profiles = PosImsProfile::where('company_id', $companyId)->limit(2)->get();
        $profile = $profiles->count() === 1 ? $profiles->first() : null;
        $outlet = \App\Services\PosImsOutlet::inventory($companyId);
        $posId = (string) ($profile?->production_pos_id ?? '');
        $strn = (string) ($company->fbr_sales_tax_registration_number ?? '');
        $taxpayer = $strn !== '' ? 'STRN:'.$strn : 'NTN:'.($company->ntn ?? '');
        $scope = $outlet['key'] !== null && $profile?->enabled && $profile->environment === 'production'
            && $profile->production_confirmed_at && $company->status === 'approved' && $company->company_status === 'active'
            ? Evidence::productionScopeHash($companyId, $outlet['key'], $taxpayer, $posId) : null;
        $finding = $scope === null ? null
            : $evidence->currentFeeFinding($companyId, $outlet['key'], $taxpayer, $posId, 'retail_bill', now());

        $activationAvailable = Schema::hasTable('pos_ims_fee_activations') && Schema::hasTable('pos_ims_checkout_decisions');
        $activation = $activationAvailable ? DB::table('pos_ims_fee_activations')->where('company_id', $companyId)->first() : null;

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

        return response()->view('saas-admin.ims-fee-review', compact('company', 'outlet', 'posId', 'scope', 'finding', 'withdrawable', 'utcNow', 'activationAvailable', 'activation'))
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

    public function activation(Request $request, int $companyId, int $branchId, int $factId, Reviews $reviews): RedirectResponse
    {
        $this->authorizeReview();
        abort_unless(Schema::hasTable('pos_ims_fee_activations') && Schema::hasTable('pos_ims_checkout_decisions'), 503);
        $input = $request->validate([
            'expected_scope_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'action' => ['required', 'in:activate,stop'],
            'confirm_outlet' => ['accepted'],
            'production_pos_id' => ['required', 'string', 'max:64'],
        ]);
        $reviews->setOnlineActivation($companyId, $branchId, $factId, $input['expected_scope_hash'],
            $input['production_pos_id'], $input['action'] === 'activate');

        return redirect()->route('saas.admin.companies.ims-fee-review', $companyId)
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
