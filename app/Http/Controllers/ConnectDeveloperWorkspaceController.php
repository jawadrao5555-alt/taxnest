<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TaxNestConnect\DeveloperWorkspace;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectDeveloperWorkspaceController extends Controller
{
    private function panel(Request $request): string
    {
        return explode('.', $request->route()->getName())[3];
    }

    public function index(Request $request, DeveloperWorkspace $workspace): Response
    {
        $panel = $this->panel($request);
        $view = $workspace->run($panel, null, fn ($s, $a, $o, $g, $c) => $workspace->overview($s, $a, $o, $g, $c));

        return $this->html('workspace', $view + ['panel' => $panel]);
    }

    public function member(Request $request, DeveloperWorkspace $workspace): Response
    {
        $workspace->run($this->panel($request), $request->only(['company', 'branch']),
            function ($scope, $actor, $owner, $access, $company, $panel) use ($workspace, $request) {
                abort_unless($owner, 403);
                $id = null;
                $vendorEmail = null;
                if ($request->post('decision') === 'assign') {
                    $email = $request->post('developer_email');
                    abort_unless(is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL), 422);
                    $ids = User::query()->where('company_id', $company->id)->where('is_active', true)->where('email', $email)->limit(2)->pluck('id');
                    abort_unless($ids->count() === 1, 422);
                    $id = (int) $ids->first();
                } elseif ($request->post('decision') === 'invite') {
                    $vendorEmail = $request->post('developer_email');
                    abort_unless(is_string($vendorEmail) && strlen($vendorEmail) <= 254 && filter_var($vendorEmail, FILTER_VALIDATE_EMAIL), 422);
                } else {
                    abort_unless($request->post('decision') === 'revoke', 422);
                }
                $workspace->assign($scope, $actor, $access, $company, $panel, $this->number($request, 'version'), $id, $vendorEmail);
            });

        return $this->index($request, $workspace);
    }

    public function propose(Request $request, DeveloperWorkspace $workspace): Response
    {
        $workspace->run($this->panel($request), $request->only(['company', 'branch']),
            function ($scope, $actor, $owner, $access, $company) use ($workspace, $request) {
                $action = $request->post('action');
                abort_unless(is_string($action), 422);
                $workspace->propose($scope, $actor, $owner, $access, $company, $action, $this->number($request, 'generation'));
            });

        return $this->index($request, $workspace);
    }

    public function decision(Request $request, DeveloperWorkspace $workspace, string $id, string $decision): Response
    {
        $workspace->run($this->panel($request), $request->only(['company', 'branch']),
            fn ($s, $a, $o, $g, $c) => $workspace->ownerDecision($s, $a, $o, $g, $c, $id, $decision));

        return $this->index($request, $workspace);
    }

    public function queue(DeveloperWorkspace $workspace): Response
    {
        return $this->html('review', ['requests' => $workspace->reviewQueue(), 'invitations' => \App\Services\TaxNestConnect\ExternalDeveloper::pending()]);
    }

    public function review(Request $request, DeveloperWorkspace $workspace, string $id, string $decision): Response
    {
        $secret = $workspace->review($id, $decision, $request->only(['company_id', 'branch_id', 'service', 'action', 'grant_generation']));

        return $this->html('review-result', ['secret' => $secret, 'decision' => $decision]);
    }

    private function number(Request $request, string $key): int
    {
        $raw = $request->post($key);
        abort_unless(is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $raw), 422);

        return (int) $raw;
    }

    private function html(string $view, array $data): Response
    {
        return response()->view('connect-developer.'.$view, $data, 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
