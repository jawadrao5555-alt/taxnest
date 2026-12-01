<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectDeveloperPortalController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // Do not publish a preview route on production even if config is mis-set.
        abort_unless(app()->environment('local', 'testing') && config('connect-developer.preview') === true, 404);
        abort_unless($request->user() !== null, 403);

        $examples = json_decode(
            file_get_contents(resource_path('connect-developer/examples.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        return response()->view('connect-developer.index', ['examples' => $examples])
            ->header('Cache-Control', 'private, no-store');
    }
}
