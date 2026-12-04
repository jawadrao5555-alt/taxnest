<?php

namespace App\Http\Controllers\TaxNestConnect;

use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\TaxNestConnect\PartnerArt;
use App\Services\TaxNestConnect\ReceiptBrand;
use App\Services\TaxNestConnect\ReceiptBrandLogo;
use App\Services\TaxNestConnect\ResellerAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PartnerArtController
{
    public function owner(Request $request, BranchContextService $branches, ?string $action = null)
    {
        abort_unless($action === 'revoke' || $action === null ? PartnerArt::installed() : PartnerArt::enabled(), 404);
        PartnerArt::actorGate();
        $actor = auth('fbrpos')->user();
        $branches->useGuard('fbrpos');
        $active = session(BranchContextService::SESSION_KEY);
        abort_unless($actor instanceof User && $actor->company_id && $active && ctype_digit((string) $active)
            && $branches->canAccess((int) $active), 403);

        return DB::transaction(function () use ($actor, $active, $action, $request, $branches) {
            $company = Company::whereKey($actor->company_id)->lockForUpdate()->firstOrFail();
            $owner = User::whereKey($actor->id)->where('company_id', $company->id)->lockForUpdate()->first();
            abort_unless(PartnerArt::ownerEligible($owner)
                && $company->product_type === 'fbrpos' && $company->fbr_pos_enabled, 403);
            $branch = DB::table('branches')->where('id', $active)->where('company_id', $company->id)
                ->where('is_active', true)->lockForUpdate()->first(['id', 'name']);
            abort_unless($branch, 404);
            $scope = DB::table(PartnerArt::TABLE)->where('company_id', $company->id)->where('branch_id', $branch->id)->whereNull('revoked_at');
            if ($action === null) {
                abort_unless(PartnerArt::enabled() || (clone $scope)->exists(), 404);
                $share = PartnerArt::share($company, $branch->id);
                $current = PartnerArt::current($company, $branch->id, $share);
                $records = $scope->latest('granted_at')->get(['id', 'franchise_id']);

                return $this->page('owner', compact('branch', 'share', 'current', 'records'));
            }
            abort_unless((string) $branch->id === (string) $request->post('selected_branch'), 409);
            $keys = $action === 'grant' ? ['assignment', 'consent_nonce'] : ['delegation'];
            abort_if(array_diff($request->keys(), ['_token', 'selected_branch', ...$keys]), 422);
            $form = $request->validate(array_fill_keys($keys, ['required', 'uuid']));
            if ($action === 'grant') {
                PartnerArt::grant($company, $branch->id, $owner, $form['assignment'], $form['consent_nonce']);
            } else {
                PartnerArt::revoke($company, $branch->id, $owner, $form['delegation']);
            }

            return redirect()->route('connect.receipt-brand.partner-owner')->with('status', 'Permission updated.');
        }, 3);
    }

    public function partner(Request $request, ResellerAccess $permissions, ?string $delegation = null)
    {
        abort_unless(PartnerArt::enabled(), 404);
        PartnerArt::actorGate();
        $actor = $permissions->franchise();
        if ($delegation === null) {
            $rows = PartnerArt::listFor($actor);

            return $this->page('list', compact('rows'));
        }
        // An untrusted URL can only select a delegation already owned by the current actor.
        $initial = DB::table(PartnerArt::TABLE)->where('id', $delegation)->where('franchise_id', $actor->id)->first(['company_id', 'branch_id']);
        abort_unless($initial, 404);

        return DB::transaction(function () use ($actor, $delegation, $initial, $request) {
            $d = PartnerArt::holder((int) $initial->company_id, (int) $initial->branch_id, $delegation);
            abort_unless($d && (int) $d->franchise_id === (int) $actor->id, 404);
            if ($request->isMethod('get')) {
                return $this->page('form', ['delegation' => $d->id]);
            }
            abort_if(array_diff($request->keys(), ['_token', 'display_name', 'accent', 'logo']), 422);
            $form = $request->validate(['display_name' => ['required', 'string', 'regex:/\A[^<>\p{C}]{1,80}\z/u'],
                'accent' => ['required', 'string', 'regex:/\A#[0-9A-Fa-f]{6}\z/'], 'logo' => ['required', 'file', 'max:256']]);
            ReceiptBrand::stage((int) $d->company_id, (int) $d->branch_id, null, $form['display_name'], $form['accent'],
                ReceiptBrandLogo::normalize($form['logo']), $d);
            $profile = DB::table('connect_reseller_profiles')->where('franchise_id', $actor->id)->value('generation');
            DB::table('connect_reseller_events')->insert(['franchise_id' => $actor->id, 'company_id' => $d->company_id,
                'profile_generation' => $profile, 'event' => 'branch_art_proposed', 'actor_type' => 'franchise',
                'actor_id' => $actor->id, 'created_at' => now()]);

            return redirect()->route('connect.reseller.art.index')->with('status', 'Artwork submitted for review.');
        }, 3);
    }

    private function page(string $mode, array $data)
    {
        return response()->view('connect-developer.partner-art', ['mode' => $mode] + $data)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }
}
