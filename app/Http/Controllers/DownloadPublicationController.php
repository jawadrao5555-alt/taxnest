<?php

namespace App\Http\Controllers;

use App\Services\AndroidWebsiteRelease;
use App\Services\GitHubActionsOidcVerifier;
use App\Support\TaxNestDownloads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DownloadPublicationController extends Controller
{
    public function androidDownload(string $apk, AndroidWebsiteRelease $releases)
    {
        $app = collect(TaxNestDownloads::ANDROID)->search(fn ($item) => $item[1] === $apk);
        abort_if($app === false, 404);
        $release = $releases->current($app);
        abort_unless(is_file($release['path']), 404);

        return response()->download($release['path'], $apk, [
            'Cache-Control' => 'no-store',
            'Content-Type' => 'application/vnd.android.package-archive',
            'X-APK-Version' => $release['version'],
        ]);
    }

    public function androidPublish(Request $request, string $app, GitHubActionsOidcVerifier $oidc, AndroidWebsiteRelease $releases)
    {
        $oidc->verify($request, 'publish-android-website.yml');
        abort_unless(isset(TaxNestDownloads::ANDROID[$app]), 404);
        $input = Validator::make([
            'size' => $request->header('Content-Length'),
            'sha256' => $request->header('X-APK-SHA256'),
            'version' => $request->header('X-APK-Version'),
            'code' => $request->header('X-APK-Version-Code'),
        ], [
            'size' => ['required', 'integer', 'min:1', 'max:'.AndroidWebsiteRelease::MAX_BYTES],
            'sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'version' => ['required', 'regex:/^\d{1,2}\.\d+\.\d+$/D'],
            'code' => ['required', 'integer', 'min:1', 'max:2100000000'],
        ])->validate();
        abort_unless($request->header('Content-Type') === 'application/vnd.android.package-archive', 415);
        $body = $request->getContent(true);

        return response()->json($releases->publish(
            $app, $body, (int) $input['size'], $input['sha256'], $input['version'], (int) $input['code']
        ));
    }

    public function agentPublished(Request $request, GitHubActionsOidcVerifier $oidc)
    {
        $oidc->verify($request, 'refresh-agent-download.yml');
        $input = $request->validate(['version' => ['required', 'regex:/^\d{1,9}\.\d{1,9}\.\d{1,9}$/D']]);
        $release = AgentManagementController::refreshPublishedRelease($input['version']);
        $version = $release['version'] ?? null;
        $available = ($release['available'] ?? false) && version_compare((string) $version, $input['version'], '>=');

        return response()->json(['available' => $available, 'version' => $version], $available ? 200 : 503);
    }
}
