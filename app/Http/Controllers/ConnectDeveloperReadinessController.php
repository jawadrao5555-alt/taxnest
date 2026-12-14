<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use App\Services\HealthAccessService;
use App\Services\LabImsOnboarding;
use App\Services\TaxNestConnect\ImsReceipt;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Support\HealthPanel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ConnectDeveloperReadinessController extends Controller
{
    public function __invoke(Request $request, BranchContextService $branches): Response
    {
        return $this->page($request, $branches, false);
    }

    /** Reads a single original. Its ID is supplied in the form body, outside the URL. */
    public function lookup(Request $request, BranchContextService $branches): Response
    {
        return $this->page($request, $branches, true);
    }

    private function page(Request $request, BranchContextService $branches, bool $lookup): Response
    {
        try {
            abort_if($request->session()->has('impersonation') || $request->session()->has(ConsultantService::SESSION_KEY), 403);
            $actor = Auth::guard(HealthPanel::GUARD)->user();
            abort_unless($actor instanceof User && $actor->company_id, 403);

            $view = DB::transaction(function () use ($actor, $request, $branches, $lookup): array {
                // Serialize reads with administrative grant revocation. No token is loaded.
                $company = Company::whereKey($actor->company_id)->lockForUpdate()->first();
                abort_unless($company && LabImsOnboarding::eligible($company) && $company->status === 'approved' && $company->isActive(), 403);
                $owner = User::whereKey($actor->id)->where('company_id', $company->id)->lockForUpdate()->first();
                abort_unless($owner?->is_active && HealthAccessService::isOwner($owner), 403);
                $branchId = $branches->getActiveBranchId();
                $branch = $branchId && $branchId > 0 && $branches->canAccess($branchId)
                    ? $company->branches()->whereKey($branchId)->where('is_active', true)->lockForUpdate()->first(['id', 'name']) : null;
                abort_unless($branch, 403);
                $scope = ['company_id' => $company->id, 'branch_id' => $branch->id, 'environment' => 'sandbox', 'service' => 'fbr_pos'];
                $enabled = config('taxnest-connect.enabled') === true;
                $grant = Schema::hasTable('connect_api_grants') && Schema::hasTable('connect_invoice_inbox')
                    ? DB::table('connect_api_grants')->where($scope)->whereNotNull('token_hash')->lockForUpdate()
                        ->first(Schema::hasColumn('connect_api_grants', 'generation') ? ['id', 'generation'] : ['id']) : null;
                $receipt = null;
                if ($lookup) {
                    abort_unless($grant, 404);
                    // An old tab must not silently switch to a different branch's original.
                    abort_unless((string) $branch->id === $request->post('selected_branch'), 409);
                    $id = $request->post('external_invoice_id');
                    abort_unless(is_string($id) && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $id), 422);
                    $identity = new InvoiceIdentity((int) $company->id, (int) $branch->id, 'sandbox', 'fbr_pos', $id);
                    $record = DB::table('connect_invoice_inbox')->where($scope)->where('identity_hash', $identity->key())->first();
                    abort_unless($record && ($enabled || $record->dispatch_intended), 404);
                    $receipt = ImsReceipt::forRecord($record);
                }

                return ['branchId' => $branch->id, 'branchName' => $branch->name,
                    'credentialActive' => $enabled && $grant !== null, 'credentialGeneration' => $grant->generation ?? null,
                    'lookupAvailable' => $grant !== null, 'intakeOnlyReady' => $enabled && $grant && config('taxnest-connect.lab_ims_pilot') === false,
                    'receipt' => $receipt];
            }, 3);
            $response = response()->view('connect-developer.readiness', $view);
        } catch (HttpExceptionInterface $error) {
            $response = response(match ($error->getStatusCode()) {
                409 => 'Branch selection changed. Open the current branch and look up the invoice again.',
                422 => 'Enter a valid original invoice ID.',
                404 => 'No original was found in this branch.',
                default => 'Access denied.',
            }, $error->getStatusCode());
        }

        return $response->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
