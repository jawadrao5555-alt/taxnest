<?php

namespace App\Http\Controllers;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\User;
use App\Services\TaxNestConnect\ConnectOwner;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use App\Services\HealthAccessService;
use App\Support\SchoolErpPanel;
use App\Services\TaxNestConnect\ReceiptBrand;
use App\Services\TaxNestConnect\ReceiptBrandLogo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class ConnectReceiptBrandController extends Controller
{
    public function owner(Request $request, BranchContextService $branches, string $panel)
    {
        $environment = $this->environment($request);
        $actor = Auth::guard($panel)->user();
        abort_unless($actor instanceof User && $actor->company_id, 403);
        $branches->useGuard($panel);
        $active = session(BranchContextService::SESSION_KEY);
        abort_unless((is_int($active) || (is_string($active) && ctype_digit($active)))
            && (int) $active > 0 && $branches->canAccess((int) $active), 403);

        return $this->ownerArea($request, $actor, (int) $active, $panel, $environment, $branches);
    }

    public function schoolCampus(Request $request, int $campus)
    {
        $environment = $this->environment($request);
        $actor = $request->attributes->get('schoolErpUser');
        abort_unless($actor instanceof User && $actor->is_active && $actor->isCompanyAdmin(), 403);
        return $this->ownerArea($request, $actor, $campus, SchoolErpPanel::GUARD, $environment);
    }

    private function ownerArea(Request $request, User $actor, int $active, string $panel, string $environment, ?BranchContextService $branches = null)
    {
        return DB::transaction(function () use ($request, $actor, $active, $panel, $environment, $branches) {
            [$company, $branch] = $this->scope($actor->company_id, $active, $environment);
            abort_if($panel === 'web' && $company->product_type !== 'di', 403);
            $owner = User::whereKey($actor->id)->where('company_id', $company->id)->lockForUpdate()->first();
            abort_unless($owner?->is_active && match ($panel) {
                'health' => HealthAccessService::isOwner($owner),
                SchoolErpPanel::GUARD => SchoolErpPanel::ownsCompany($company) && $owner->isCompanyAdmin(),
                default => ConnectOwner::account($owner, $company->product_type) && $branches?->isOwner($owner),
            }, 403);
            if ($request->isMethod('post')) {
                abort_unless((string) $branch->id === $request->post('selected_branch'), 409, 'Active branch changed.');
                abort_if(array_diff($request->keys(), ['_token', 'selected_branch', 'display_name', 'accent', 'logo']) !== [], 422);
                $data = $request->validate([
                    'display_name' => ['required', 'string', 'regex:/\A[^<>\p{C}]{1,80}\z/u'],
                    'accent' => ['required', 'string', 'regex:/\A#[0-9A-Fa-f]{6}\z/'],
                    'logo' => ['required', 'file', 'max:256'],
                ]);
                ReceiptBrand::stage($company->id, $branch->id, $owner->id, $data['display_name'], $data['accent'],
                    ReceiptBrandLogo::normalize($data['logo']), environment: $environment);

                return redirect()->route('connect.receipt-brand.'.$panel.'.owner', $panel === SchoolErpPanel::GUARD ? [$active] : [])
                    ->with('status', 'Submitted for review.');
            }
            return $this->page($company, $branch, $panel, $environment);
        }, 3);
    }

    public function admin(Request $request, int $company, int $branch, ?string $version = null, ?string $decision = null)
    {
        $environment = $this->environment($request);
        $admin = AdminUser::requireSuperAdministrator();
        return DB::transaction(function () use ($company, $branch, $admin, $version, $decision, $environment) {
            [$company, $branch] = $this->scope($company, $branch, $environment);
            if ($version !== null && $decision !== null) {
                ReceiptBrand::review($company->id, $branch->id, $admin->id, $version, $decision, $environment);
                return redirect()->route('connect.receipt-brand.admin.review', [$company->id, $branch->id])
                    ->with('status', 'Review saved.');
            }
            return $this->page($company, $branch, 'admin', $environment);
        }, 3);
    }

    private function environment(Request $request): string
    {
        $environment = ReceiptBrand::workspaceEnvironment();
        abort_unless($environment, 404);
        abort_if($request->session()->has('impersonation') || $request->session()->has(ConsultantService::SESSION_KEY), 403);

        return $environment;
    }

    private function scope(int $company, int $branch, string $environment): array
    {
        $company = Company::whereKey($company)->lockForUpdate()->first();
        abort_unless($company && $company->status === 'approved' && $company->isActive() && ReceiptBrand::workspaceEntitled($company, $environment), 403);
        $branch = $company->branches()->whereKey($branch)->where('is_active', true)->lockForUpdate()->first(['id', 'name']);
        abort_unless($branch, 404);
        return [$company, $branch];
    }

    private function page(Company $company, $branch, string $panel, string $environment)
    {
        $versions = ReceiptBrand::versions($company->id, $branch->id, $environment)->whereIn('state', ['staged', 'approved'])
            ->orderByDesc('created_at')->get()->map(fn ($row) => [
                'id' => $row->id, 'state' => $row->state, 'partner' => ($row->partner_delegation_id ?? null) !== null, 'brand' => ReceiptBrand::project($row),
            ]);
        return response()->view('connect-developer.receipt-brand-review', compact('company', 'branch', 'panel', 'versions', 'environment'))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }
}
