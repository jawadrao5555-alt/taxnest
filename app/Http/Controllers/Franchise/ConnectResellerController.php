<?php

namespace App\Http\Controllers\Franchise;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Franchise;
use App\Services\TaxNestConnect\ResellerAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ConnectResellerController extends Controller
{
    public function adminIndex(ResellerAccess $access)
    {
        $access->admin(true);
        abort_unless(ResellerAccess::enabled() || ResellerAccess::hasProfiles(), 404);
        $rows = DB::table('franchises as f')->leftJoin('connect_reseller_profiles as p', fn ($join) => $join->on('p.franchise_id', '=', 'f.id')
            ->where('p.access_environment', ResellerAccess::accessEnvironment()))
            ->when(! ResellerAccess::enabled(), fn ($q) => $q->whereNotNull('p.franchise_id'))
            ->orderBy('f.name')->orderBy('f.id')->paginate(25, ['f.id', 'f.name', 'f.status', 'p.state', 'p.generation']);

        return $this->view('admin', ['rows' => $rows]);
    }

    public function adminShow(int $franchise, ResellerAccess $access)
    {
        $access->admin(true);
        $partner = Franchise::query()->select(['id', 'name', 'status'])->findOrFail($franchise);
        $profile = $access->profile($franchise);
        abort_unless(ResellerAccess::enabled() || $profile, 404);
        $companies = Company::withTrashed()->where('companies.franchise_id', $franchise)
            ->leftJoin('connect_reseller_assignments as a', fn ($j) => $j->on('a.company_id', '=', 'companies.id')
                ->on('a.franchise_id', '=', 'companies.franchise_id')->where('a.profile_generation', $profile?->generation ?? 0)
                ->whereNull('a.revoked_at'))
            ->where(function ($companies) {
                $companies->where(function ($eligible) {
                    $eligible->where('companies.product_type', 'fbrpos')->where('companies.fbr_pos_enabled', true)
                        ->where('companies.company_status', 'active')->where('companies.status', 'approved')
                        ->whereNull('companies.deleted_at');
                })->orWhereNotNull('a.assignment_key');
            })
            ->orderBy('companies.name')->orderBy('companies.id')->paginate(25, ['companies.id', 'companies.name', 'a.assignment_key']);

        return $this->view('manage', ['partner' => $partner, 'profile' => $profile, 'companies' => $companies, 'events' => $access->history($franchise)]);
    }

    public function transition(Request $r, int $franchise, string $action, ResellerAccess $access)
    {
        $access->admin($action === 'revoke');
        $v = $r->validate(['generation' => ['required', 'integer', 'min:0']]);
        $access->transition($franchise, $action, (int) $v['generation']);

        return redirect()->route('connect.reseller.manage', $franchise);
    }

    public function permission(Request $r, int $franchise, int $company, string $action, ResellerAccess $access)
    {
        $access->admin($action === 'revoke');
        $fields = ['generation' => ['required', 'integer', 'min:1']];
        if ($action === 'revoke') {
            $fields['assignment_key'] = ['required', 'uuid'];
        }
        $v = $r->validate($fields);
        $access->assign($franchise, $company, (int) $v['generation'], $action === 'revoke' ? $v['assignment_key'] : null);

        return redirect()->route('connect.reseller.manage', $franchise);
    }

    public function portal(ResellerAccess $access)
    {
        $franchise = $access->franchise();
        $profile = $access->profile($franchise->id);
        abort_unless($profile, 404);

        return $this->view('portal', ['profile' => $profile, 'companies' => $access->customers(), 'events' => $access->profileHistory()]);
    }

    public function accept(Request $r, ResellerAccess $access)
    {
        $franchise = $access->franchise();
        $v = $r->validate(['generation' => ['required', 'integer', 'min:1']]);
        $access->transition($franchise->id, 'accept', (int) $v['generation']);

        return redirect()->route('connect.reseller.portal');
    }

    public function customer(int $company, ResellerAccess $access)
    {
        [$name,$names] = $access->customer($company);

        return $this->view('customer', ['companyName' => $name, 'branches' => $names]);
    }

    private function view(string $template, array $data)
    {
        return response()->view('franchise.connect.reseller-'.$template, $data)
            ->header('Cache-Control', 'private, no-store');
    }
}
