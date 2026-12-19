<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Company;
use App\Services\PosTaxIntegrationEndpoints;
use App\Services\TaxNestConnect\ProductionDiProfile;
use App\Services\TaxNestConnect\ProductionPurchaseAdmission;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectDiReadinessController extends Controller
{
    public function __invoke(Request $request, Company $company, ProductionDiProfile $profile): Response
    {
        AdminUser::requireSuperAdministrator();
        abort_if($request->session()->has('impersonation'), 403);
        abort_unless($company->product_type === 'di', 404);

        $officialUrl = PosTaxIntegrationEndpoints::url('di', 'production');
        $branches = $company->branches()->where('is_active', true)->orderBy('name')->get(['id', 'company_id', 'name', 'province', 'is_active']);
        $profileReady = $branches->mapWithKeys(fn ($branch) => [$branch->id => $profile->matches($company, $branch)])->all();
        $expiry = $company->token_expiry_date;
        $checks = [
            'Approved and active DI company' => $company->status === 'approved' && $company->isActive(),
            'Active branch available' => $branches->isNotEmpty(),
            'Native DI environment set to production' => $company->fbr_environment === 'production',
            'Official FBR production endpoint' => in_array($company->fbr_production_url, [null, '', $officialUrl], true),
            'FBR production credential on file' => filled($company->getRawOriginal('fbr_production_token')),
            'Saved token expiry has not passed' => $expiry !== null && $expiry->toDateString() >= now('Asia/Karachi')->toDateString(),
        ];

        $purchaseScopeEligible = ProductionPurchaseAdmission::permits($company, 'fbr_di');

        return response()->view('admin.connect-di-readiness', compact('company', 'branches', 'checks', 'profileReady', 'purchaseScopeEligible'))
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
