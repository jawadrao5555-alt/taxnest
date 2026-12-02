<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Company;
use App\Services\TaxNestConnect\BrandingPreview;
use Illuminate\Http\Request;

final class ConnectBrandingPreviewController extends Controller
{
    public function show(Request $request, int $company, BrandingPreview $branding)
    {
        $this->authorizePreview($request);
        $company = Company::query()->findOrFail($company);
        $settings = $branding->stored($company);
        $preview = $branding->preview($settings);

        return response()->view('saas-admin.taxnest-connect.branding-preview', compact('company', 'settings', 'preview'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function sample(Request $request, int $company, BrandingPreview $branding)
    {
        $this->authorizePreview($request);
        $company = Company::query()->findOrFail($company);
        $preview = $branding->preview($branding->stored($company));

        return $this->sampleResponse($preview, false);
    }

    public function sampleDraft(Request $request, int $company, BrandingPreview $branding)
    {
        $this->authorizePreview($request);
        Company::query()->findOrFail($company);
        $settings = $this->validatedSettings($request);
        $settings['enabled'] = (bool) $settings['enabled'];

        return $this->sampleResponse($branding->preview($settings), true);
    }

    private function sampleResponse(array $preview, bool $unsaved)
    {
        return response()->view('saas-admin.taxnest-connect.branding-sample', compact('preview', 'unsaved'))
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function update(Request $request, int $company, BrandingPreview $branding)
    {
        $actor = $this->authorizePreview($request);
        $company = Company::query()->findOrFail($company);
        $branding->save($company, $actor, $this->validatedSettings($request));

        return redirect()->route('saas.admin.connect-branding.preview', ['company' => $company->getKey()])
            ->with('status', 'Branding preview saved.')
            ->header('Cache-Control', 'private, no-store');
    }

    public function reset(Request $request, int $company, BrandingPreview $branding)
    {
        $actor = $this->authorizePreview($request);
        $company = Company::query()->findOrFail($company);
        $request->validate(['confirm_reset' => ['accepted']]);
        $branding->reset($company, $actor);

        return redirect()->route('saas.admin.connect-branding.preview', ['company' => $company->getKey()])
            ->with('status', 'Branding preview restored to defaults.')
            ->header('Cache-Control', 'private, no-store');
    }

    private function validatedSettings(Request $request): array
    {
        return $request->validate([
            'enabled' => ['required', 'boolean'],
            'display_name' => ['required', 'string', 'max:80', 'not_regex:/[<>[:cntrl:]]/u'],
            'accent' => ['required', 'string', 'regex:/\\A#[0-9A-Fa-f]{6}\\z/'],
        ]);
    }

    private function authorizePreview(Request $request): AdminUser
    {
        abort_unless(BrandingPreview::available(), 404);
        abort_if($request->session()->has('impersonation') || $request->session()->get('impersonation.readonly'), 403);

        return AdminUser::requireSuperAdministrator();
    }
}
