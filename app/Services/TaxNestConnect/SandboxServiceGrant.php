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

        return $this->authenticated($token, $service, $operation);
    }

    /** For read-only issuance on the canonical HTTPS origin; never use for fiscal dispatch. */
    public function runReceiptCredential(?string $token, string $service, callable $read): mixed
    {
        abort_unless(in_array($service, ['fbr_di', 'pra_eims', 'fbr_pos'], true), 404);

        return $this->authenticated($token, $service, $read);
    }

    private function authenticated(?string $token, string $service, callable $operation): mixed
    {
        abort_unless(is_string($token) && preg_match('/\Atn_sandbox_[a-f0-9]{64}\z/', $token), 401);
        abort_unless(Schema::hasTable('connect_api_grants'), 503);
        $hash = hash('sha256', $token);
        $candidate = DB::table('connect_api_grants')->where('token_hash', $hash)
            ->where('service', $service)->where('environment', 'sandbox')->first(['id', 'company_id']);
        abort_unless($candidate, 401);

        return $this->locked((int) $candidate->id, (int) $candidate->company_id, $hash, $service, $operation);
    }

    /** Receipt-only caller must first authenticate its sealed, short-lived grant reference. */
    public function runReceiptReference(int $id, int $companyId, int $branchId, int $generation,
        string $hash, string $service, callable $read): mixed
    {
        abort_unless(in_array($service, ['fbr_di', 'pra_eims', 'fbr_pos'], true)
            && preg_match('/\A[a-f0-9]{64}\z/', $hash) && Schema::hasTable('connect_api_grants'), 401);

        return $this->locked($id, $companyId, $hash, $service, function ($grant) use ($branchId, $generation, $read) {
            abort_unless((int) $grant->branch_id === $branchId && (int) $grant->generation === $generation, 401);

            return $read($grant);
        });
    }

    private function locked(int $id, int $companyId, string $hash, string $service, callable $operation): mixed
    {
        return DB::transaction(function () use ($id, $companyId, $service, $hash, $operation) {
            $company = Company::whereKey($companyId)->lockForUpdate()->first();
            $grant = DB::table('connect_api_grants')->where('id', $id)
                ->where('company_id', $companyId)->where('token_hash', $hash)
                ->where('service', $service)->where('environment', 'sandbox')->lockForUpdate()->first();
            abort_unless($grant && (int) $grant->generation > 0 && $company
                && $company->status === 'approved' && $company->isActive()
                && ($service === 'fbr_pos' || $company->product_type === ($service === 'fbr_di' ? 'di' : 'pos'))
                && DB::table('branches')->where('id', $grant->branch_id)->where('company_id', $company->id)
                    ->where('is_active', true)->lockForUpdate()->first(['id']), 401);

            return $operation($grant);
        }, 3);
    }
}
