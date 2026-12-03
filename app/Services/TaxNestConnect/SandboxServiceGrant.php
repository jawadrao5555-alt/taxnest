<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SandboxServiceGrant
{
    /** Sandbox service selection comes exclusively from the locked grant.
     * The caller gates new work separately so status survives pilot shutdown.
     * Never run network operations inside this transaction.
     */
    public function run(?string $token, string $service, callable $operation): mixed
    {
        abort_unless(in_array($service, ['fbr_di', 'pra_eims'], true), 404);
        abort_unless(is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token), 401);
        abort_unless(Schema::hasTable('connect_api_grants'), 503);
        $hash = hash('sha256', $token);
        $candidate = DB::table('connect_api_grants')->where('token_hash', $hash)
            ->where('service', $service)->where('environment', 'sandbox')->first(['id', 'company_id']);
        abort_unless($candidate, 401);

        return DB::transaction(function () use ($candidate, $service, $hash, $operation) {
            $company = Company::whereKey($candidate->company_id)->lockForUpdate()->first();
            $grant = DB::table('connect_api_grants')->where('id', $candidate->id)
                ->where('company_id', $candidate->company_id)->where('token_hash', $hash)
                ->where('service', $service)->where('environment', 'sandbox')->lockForUpdate()->first();
            abort_unless($grant && (int) $grant->generation > 0 && $company
                && $company->status === 'approved' && $company->isActive()
                && $company->product_type === ($service === 'fbr_di' ? 'di' : 'pos')
                && DB::table('branches')->where('id', $grant->branch_id)->where('company_id', $company->id)
                    ->where('is_active', true)->lockForUpdate()->first(['id']), 401);
            return $operation($grant);
        }, 3);
    }
}
