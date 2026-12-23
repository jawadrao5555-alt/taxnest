<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Services\HrDastakSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DastakSyncController extends Controller
{
    public function __invoke(Request $request, HrDastakSync $sync): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            abort_unless($request->isSecure() || app()->environment('testing')
                || (app()->environment('local') && in_array($request->ip(), ['127.0.0.1', '::1'], true)), 403);
            abort_unless($request->isJson() && !$request->getQueryString(), 422);
            $raw = $request->getContent();
            abort_if(strlen($raw) > 131072, 413);
            // Read the original bytes, without form trimming or query-string merging.
            $doc = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
            abort_unless(is_object($doc) && is_array($doc->events ?? null), 422);
            $data = (array) $doc;
            $data['events'] = array_map(static fn ($event) => is_object($event) ? (array) $event : null, $doc->events);
            $receipt = $sync->ingest($data, (string) $request->header('Authorization'));
            return response()->json($receipt, 200, $headers);
        } catch (JsonException) {
            return response()->json(['error' => 'Invalid JSON.'], 422, $headers);
        } catch (HttpExceptionInterface $error) {
            return response()->json(['error' => 'Batch not accepted.'], $error->getStatusCode(), $headers);
        }
    }
}
