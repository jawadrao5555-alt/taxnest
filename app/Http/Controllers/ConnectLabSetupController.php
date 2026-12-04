<?php

namespace App\Http\Controllers;

use App\Services\TaxNestConnect\LabSandboxEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectLabSetupController extends Controller
{
    public function index(LabSandboxEnrollment $setup): Response
    {
        $device = $setup->reviewedDevice();

        return $this->page($device['id'], ['name' => $device['name'], 'seenAt' => $device['setup_seen_at'] ?? null]);
    }

    public function begin(Request $request, LabSandboxEnrollment $setup): Response
    {
        $device = $this->field($request, 'device_uid');

        return $this->page($device, ['nonce' => $setup->begin($device)]);
    }

    public function confirm(Request $request, LabSandboxEnrollment $setup): Response
    {
        $device = $this->field($request, 'device_uid');

        return $this->page($device, ['credential' => $setup->confirm($device, $this->field($request, 'nonce'))]);
    }

    public function revoke(Request $request, LabSandboxEnrollment $setup): Response
    {
        $device = $this->field($request, 'device_uid');
        $setup->revoke($device);

        return $this->page($device, ['revoked' => true]);
    }

    public function heartbeat(Request $request, LabSandboxEnrollment $setup): JsonResponse
    {
        abort_unless($request->isJson() && strlen($request->getContent()) <= 512 && ! $request->getQueryString(), 400);
        if (app()->environment('staging')) {
            abort_unless(array_keys($request->json()->all()) === ['device_uid'] && !$request->headers->has('origin')
                && !$request->headers->has('cookie') && !$request->cookies->count(), 400);
        }
        $device = $request->json('device_uid');
        abort_unless(is_string($device), 401);

        return response()->json($setup->heartbeat($device, $request->bearerToken() ?? ''))
            ->header('Cache-Control', 'private, no-store');
    }

    private function field(Request $request, string $name): string
    {
        // Only accept the form body. A setup proof must never be passed in a URL or flashed on validation errors.
        $value = $request->request->all()[$name] ?? null;
        abort_unless(! $request->getQueryString() && is_string($value), 422);

        return $value;
    }

    private function page(string $device, array $values): Response
    {
        return response()->view('connect-developer.lab-setup', ['device' => $device] + $values)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    }
}
