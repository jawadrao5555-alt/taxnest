<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TaxNestConnect\SandboxIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TaxNestConnectController extends Controller
{
    public function changeGrant(int $company, int $branch, string $action, \App\Services\TaxNestConnect\ApiGrant $grants): JsonResponse
    {
        try {
            $token = $grants->change($company, $branch, 'sandbox', 'fbr_pos', $action);
        } catch (\DomainException $e) {
            abort(409, $e->getMessage());
        }
        return response()->json(['status' => $action === 'revoke' ? 'revoked' : 'issued', 'token' => $token])
            ->header('Cache-Control', 'private, no-store');
    }

    public function capabilities(Request $request, SandboxIntake $intake): JsonResponse
    {
        return response()->json($intake->capabilities($request->bearerToken()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, SandboxIntake $intake): JsonResponse
    {
        abort_unless(config('taxnest-connect.enabled') === true, 404);
        abort_unless($request->isJson(), 415);
        abort_unless(strlen($request->getContent()) <= 32768, 413);
        abort_unless(in_array($request->header('X-Connect-Mode'), [null, 'intake-only', 'ims-preview'], true), 422);
        if ($request->header('X-Connect-Mode') === 'ims-preview') {
            return response()->json($intake->previewIms($request->bearerToken(), $request->json()->all()))
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json($intake->submit($request->bearerToken(), $request->json()->all(),
            $request->header('X-Connect-Mode') === 'intake-only'), 202)
            ->header('Cache-Control', 'private, no-store');
    }

    public function recover(Request $request, SandboxIntake $intake): JsonResponse
    {
        try {
            $response = response()->json($intake->recover($request->bearerToken(),
                $request->headers->all('x-connect-external-invoice-id')));
        } catch (HttpExceptionInterface $e) {
            $response = response()->json(['error' => match ($e->getStatusCode()) {
                401 => 'Unauthorized.',
                404 => 'Resource not found.',
                422 => 'A single valid external invoice ID header is required.',
                default => 'Recovery unavailable.',
            }], $e->getStatusCode(), $e->getHeaders());
        }

        return $response->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $reference, SandboxIntake $intake): JsonResponse
    {
        return response()->json($intake->lookup($request->bearerToken(), $reference))
            ->header('Cache-Control', 'private, no-store');
    }
}
