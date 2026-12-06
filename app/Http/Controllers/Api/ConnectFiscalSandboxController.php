<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TaxNestConnect\{ApiGrant, DiSandboxIntake, NativePraSandboxAttempt, NativePraSandboxDispatch, SandboxServiceGrant};
use DomainException;
use Illuminate\Http\{JsonResponse, Request, Response};

final class ConnectFiscalSandboxController extends Controller
{
    public function changeGrant(int $company, int $branch, string $service, string $action, ApiGrant $grants): JsonResponse
    {
        try {
            $token = $grants->change($company, $branch, 'sandbox', $service, $action);
        } catch (DomainException) {
            abort(409, 'Credential state conflict.');
        }
        return $this->json(['service' => $service, 'environment' => 'sandbox',
            'status' => $action === 'revoke' ? 'revoked' : 'issued', 'token' => $token]);
    }

    public function submit(string $service, Request $request, SandboxServiceGrant $grants): JsonResponse
    {
        abort_unless(config('taxnest-connect.enabled') === true, 404);
        abort_unless(config('taxnest-connect.'.($service === 'fbr_di' ? 'di_sandbox_intake' : 'pra_cloud_sandbox')) === true, 404);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 32768, 413);
        $modes = $request->headers->all('x-connect-mode');
        abort_unless($modes === ['sandbox-submit'] || ($service === 'fbr_di' && $modes === ['intake-only']), 422);
        $token = $request->bearerToken();
        $input = $request->json()->all();
        try {
            $result = $service === 'fbr_di'
                ? $grants->run($token, $service, fn ($grant) => app(DiSandboxIntake::class)->submit($grant, $input, $modes === ['intake-only']))
                : app(NativePraSandboxDispatch::class)->submit($token, $input);
        } catch (DomainException) {
            abort(409, 'Invoice or sandbox configuration conflict.');
        }
        return $this->json($result, 202);
    }

    public function recover(string $service, Request $request, SandboxServiceGrant $grants): JsonResponse
    {
        $ids = $request->headers->all('x-connect-external-invoice-id');
        abort_unless(count($ids) === 1 && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $ids[0]), 422);
        $token = $request->bearerToken();
        $result = $service === 'fbr_di'
            ? $grants->run($token, $service, fn ($grant) => app(DiSandboxIntake::class)->recover($grant, $ids[0]))
            : app(NativePraSandboxAttempt::class)->recover($token, $ids[0]);
        return $this->json($result);
    }

    public function diReceipt(Request $request, SandboxServiceGrant $grants, DiSandboxIntake $intake): Response
    {
        $ids = $request->headers->all('x-connect-external-invoice-id');
        abort_unless(count($ids) === 1 && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $ids[0]), 422);
        return $this->receiptResponse($grants->run($request->bearerToken(), 'fbr_di',
            fn ($grant) => $intake->receiptHtml($grant, $ids[0])));
    }

    public function praReceipt(Request $request, NativePraSandboxAttempt $attempts): Response
    {
        $ids = $request->headers->all('x-connect-external-invoice-id');
        abort_unless(count($ids) === 1 && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $ids[0]), 422);
        return $this->receiptResponse($attempts->receiptHtml($request->bearerToken(), $ids[0]));
    }

    private function receiptResponse(string $html): Response
    {
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        ]);
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store');
    }
}
