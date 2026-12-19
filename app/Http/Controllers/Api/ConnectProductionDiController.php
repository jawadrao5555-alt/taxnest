<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use App\Services\TaxNestConnect\DeveloperInvoiceDiagnostic;
use App\Services\TaxNestConnect\FrozenInvoiceSource;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\NativeDiSandboxBinding;
use App\Services\TaxNestConnect\OriginalDiProviderEvidence;
use App\Services\TaxNestConnect\ProductionDiSubmission;
use App\Services\TaxNestConnect\ProductionGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ConnectProductionDiController extends Controller
{
    public function capabilities(Request $request): JsonResponse
    {
        return ProductionGrant::run($request->bearerToken(), ProductionGrant::SERVICE, fn ($grant, $company) => $this->json([
            'service' => ProductionGrant::SERVICE,
            'environment' => 'production',
            'dispatch_enabled' => ProductionDiSubmission::canSubmit($grant, $company),
            'external_invoice_recovery_supported' => true,
        ]));
    }

    public function submit(Request $request, ProductionDiSubmission $submission): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 32768, 413);
        abort_unless(! $request->query->count() && $request->headers->all('x-connect-mode') === ['production-submit'], 422);
        $id = $submission->submit($request->bearerToken(), $request->json()->all(),
            $request->headers->all('x-connect-diagnostics') === ['1']);

        return $this->original($request, $id);
    }

    public function recover(Request $request): JsonResponse
    {
        $ids = $request->headers->all('x-connect-external-invoice-id');
        abort_unless(count($ids) === 1 && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $ids[0]), 422);

        return $this->original($request, $ids[0], $request->headers->all('x-connect-diagnostics') === ['1']);
    }

    private function original(Request $request, string $externalId, bool $diagnostics = false): JsonResponse
    {
        return ProductionGrant::run($request->bearerToken(), ProductionGrant::SERVICE, function ($grant) use ($externalId, $diagnostics) {
            $identity = new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id, 'production', ProductionGrant::SERVICE, $externalId);
            $inbox = DB::table('connect_invoice_inbox')
                ->where(ProductionGrant::scope($identity->companyId, $identity->branchId))
                ->where('identity_hash', $identity->key())->lockForUpdate()->first();
            abort_unless($inbox && FrozenInvoiceSource::read($inbox, $identity) !== null, 404);

            $result = [
                'reference' => $inbox->reference,
                'environment' => $identity->environment,
                'service' => $identity->service,
                'status' => $inbox->dispatch_intended ? 'verification_pending' : 'received',
                'fiscal_number' => null,
                'qr_payload' => null,
            ];
            if (! $inbox->dispatch_intended) {
                return $this->json(DeveloperInvoiceDiagnostic::include($result, $diagnostics));
            }

            $link = DB::table('connect_di_links')->where('inbox_id', $inbox->id)->lockForUpdate()->first();
            $native = $link ? Invoice::withoutGlobalScopes()->whereKey($link->native_invoice_id)
                ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
                ->where('source', NativeDiSandboxBinding::SOURCE)
                ->where('client_reference', NativeDiSandboxBinding::nativeReference($identity))
                ->where('di_api_request_hash', $inbox->payload_hash)
                ->where('fiscal_submission_environment', 'production')
                ->lockForUpdate()->first() : null;
            if ($native && $native->fiscal_submission_state === DiFiscalSubmissionState::REJECTED
                && $native->fiscal_submission_provenance === 'explicit_regulator_rejection'
                && $native->status === 'failed' && ! $native->fbr_invoice_number && ! $native->fbr_invoice_id) {
                $result['status'] = 'rejected';
            }
            if ($native && $native->fiscal_submission_state === DiFiscalSubmissionState::ACCEPTED
                && $native->fiscal_submission_provenance === 'fbr_authoritative_acknowledgement'
                && $native->status === 'locked' && $native->fbr_status === 'production'
                && $native->submitted_at && $native->fiscal_acknowledged_at && ! $native->is_fbr_processing
                && is_string($native->fbr_invoice_number) && trim($native->fbr_invoice_number) !== ''
                && $native->fbr_invoice_number === $native->fbr_invoice_id
                && OriginalDiProviderEvidence::matches($native)) {
                $result['status'] = 'accepted';
                $result['fiscal_number'] = $native->fbr_invoice_number;
                $result['qr_payload'] = $native->fbr_invoice_number;
            }

            return $this->json(DeveloperInvoiceDiagnostic::include($result, $diagnostics));
        });
    }

    private function json(array $result): JsonResponse
    {
        return response()->json($result)
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
