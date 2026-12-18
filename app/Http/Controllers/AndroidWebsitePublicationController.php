<?php

namespace App\Http\Controllers;

use App\Services\AndroidWebsiteRelease;
use App\Services\GitHubActionsOidcVerifier;
use App\Support\TaxNestDownloads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AndroidWebsitePublicationController extends Controller
{
    private function authorizePublisher(Request $request, GitHubActionsOidcVerifier $oidc): void
    {
        abort_unless(config('android_website.publication_enabled'), 404);
        $claims = $oidc->verify($request, 'publish-android-website.yml');
        abort_unless(($claims['sub'] ?? null) === 'repo:'.config('deployment_approval.repository').':environment:android-website-publish', 403);
    }

    public function stage(Request $request, string $app, AndroidWebsiteRelease $releases, GitHubActionsOidcVerifier $oidc)
    {
        $this->authorizePublisher($request, $oidc);
        abort_unless($request->header('Content-Type') === 'application/vnd.android.package-archive', 415);
        $data = Validator::make([
            'size' => $request->header('Content-Length'), 'sha256' => $request->header('X-APK-SHA256'),
            'version' => $request->header('X-APK-Version'), 'code' => $request->header('X-APK-Version-Code'),
        ], [
            'size' => ['required', 'integer', 'min:1', 'max:'.AndroidWebsiteRelease::MAX_BYTES],
            'sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'version' => ['required', 'regex:/^\d{1,2}\.\d+\.\d+$/D'],
            'code' => ['required', 'integer', 'min:1', 'max:2100000000'],
        ])->validate();
        $data['size'] = (int) $data['size'];
        $data['code'] = (int) $data['code'];

        return response()->json($releases->stage($app, $request->getContent(true), $data));
    }

    public function activate(Request $request, AndroidWebsiteRelease $releases, GitHubActionsOidcVerifier $oidc)
    {
        $this->authorizePublisher($request, $oidc);
        $data = $request->validate([
            'source_sha' => ['required', 'regex:/^[a-f0-9]{40}$/D'],
            'build_run_id' => ['required', 'integer', 'min:1'],
            'apps' => ['required', 'array', 'size:7'],
            'apps.*' => ['required', 'array:sha256,version,code,size'],
            'apps.*.sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'apps.*.version' => ['required', 'regex:/^\d{1,2}\.\d+\.\d+$/D'],
            'apps.*.code' => ['required', 'integer', 'min:1', 'max:2100000000'],
            'apps.*.size' => ['required', 'integer', 'min:1', 'max:'.AndroidWebsiteRelease::MAX_BYTES],
        ]);
        foreach ($data['apps'] as &$entry) {
            $entry['code'] = (int) $entry['code'];
            $entry['size'] = (int) $entry['size'];
        }
        unset($entry);

        return response()->json($releases->activate($data['source_sha'], (int) $data['build_run_id'], $data['apps']));
    }

    public function download(Request $request, string $apk, AndroidWebsiteRelease $releases)
    {
        $app = array_search($apk, array_map(static fn ($spec) => $spec[1], TaxNestDownloads::ANDROID), true);
        abort_if($app === false, 404);
        $batch = $request->query('batch');
        abort_unless($batch === null || (is_string($batch) && preg_match('/^[a-f0-9]{64}$/D', $batch)), 404);
        try {
            $snapshot = $releases->snapshot($batch);
        } catch (NotFoundHttpException $exception) {
            if ($batch === null) {
                throw $exception;
            }

            // Pinned APK clients need a terminal 404, not the HTML fallback redirect.
            return response('', 404, ['Cache-Control' => 'no-store']);
        }
        $release = $releases->resolved($app, $snapshot);
        abort_unless(is_file($release['path']), 404);
        $headers = [
            'Cache-Control' => 'no-store',
            'Content-Type' => 'application/vnd.android.package-archive',
            'X-APK-Version' => $release['version'],
        ];
        if ($snapshot !== null) {
            $headers['X-APK-SHA256'] = $release['sha256'];
            $headers['X-Android-Batch'] = $snapshot['batch'];
        }
        $response = response()->download($release['path'], $apk, $headers);

        return $snapshot === null ? $response : $response->setEtag($release['sha256']);
    }
}
