<?php

namespace App\Http\Controllers;

use App\Services\GitHubActionsOidcVerifier;
use Illuminate\Http\Request;

class AgentDownloadRefreshController extends Controller
{
    public function __invoke(Request $request, GitHubActionsOidcVerifier $identity)
    {
        abort_unless(config('agent_download_refresh.enabled'), 404);
        $identity->verifyAgentDownloadRefresh($request);
        $input = $request->validate([
            'version' => ['required', 'string', 'regex:/^\d{1,9}\.\d{1,9}\.\d{1,9}$/D'],
            'source_sha' => ['required', 'string', 'regex:/^[a-f0-9]{40}$/D'],
        ]);

        $refreshed = AgentManagementController::refreshPublishedRelease($input['version'], $input['source_sha']);

        return response()->json(['refreshed' => $refreshed], $refreshed ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
