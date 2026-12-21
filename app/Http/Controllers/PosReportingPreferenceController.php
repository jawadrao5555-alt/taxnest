<?php

namespace App\Http\Controllers;

use App\Models\AdminUser;
use App\Services\PosReportingPreference;
use Illuminate\Http\Request;

final class PosReportingPreferenceController extends Controller
{
    public function admin(Request $request, int $companyId, string $channel)
    {
        PosReportingPreference::change($request, AdminUser::requireSuperAdministrator(), $companyId, $channel);
        return redirect()->route('saas.admin.companies.show', $companyId)->with('success', 'Reporting preference saved.');
    }

    public function company(Request $request, string $channel)
    {
        $actor = auth('pos')->user();
        abort_unless($actor && $actor->is_active && $actor->isCompanyAdmin(), 403);
        abort_unless(is_string($request->input('_token')) && hash_equals($request->session()->token(), $request->input('_token')), 419);
        PosReportingPreference::change($request, $actor, (int) $actor->company_id, $channel);
        return redirect()->route($channel === 'pra' ? 'pos.pra-settings' : 'pos.tax-integrations.ims')
            ->with('success', 'Reporting preference saved.');
    }
}
