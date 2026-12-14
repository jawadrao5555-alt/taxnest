<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectDeveloperPortalController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless($request->user() !== null, 403);

        return response()->view('connect-developer.index', ['examples' => $this->examples()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $example): Response
    {
        abort_unless($request->user() !== null, 403);

        $key = match ($example) {
            'intake-request' => 'invoice',
            'intake-response' => 'intake_response',
            'recovery-pending-response' => 'recovery_pending_response',
            default => abort(404),
        };

        return response(json_encode($this->examples()[$key], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n")
            ->header('Content-Type', 'application/json')
            ->header('Content-Disposition', 'attachment; filename="connect-'.$example.'.json"')
            ->header('Cache-Control', 'private, no-store');
    }

    private function examples(): array
    {
        return json_decode(
            file_get_contents(resource_path('connect-developer/examples.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }
}
