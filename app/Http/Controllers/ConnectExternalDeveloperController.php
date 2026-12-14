<?php

namespace App\Http\Controllers;

use App\Services\TaxNestConnect\DeveloperWorkspace;
use App\Services\TaxNestConnect\ExternalDeveloper;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

final class ConnectExternalDeveloperController extends Controller
{
    private const PATH = '/connect/developer/external';

    public function signIn(DeveloperWorkspace $workspace): Response
    {
        $workspace->gate();

        return $this->html('vendor-signin');
    }

    public function challenge(Request $request, ExternalDeveloper $vendors, DeveloperWorkspace $workspace): Response
    {
        $workspace->gate();
        $id = $request->post('workspace_id');
        $email = $request->post('developer_email');
        abort_unless(is_string($id) && Str::isUuid($id) && is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL), 422);
        $vendors->sendCode($id, $email);

        return $this->html('vendor-signin', ['notice' => 'If your invitation is eligible, a sign-in code will arrive at its verified address.']);
    }

    public function verify(Request $request, ExternalDeveloper $vendors, DeveloperWorkspace $workspace): Response
    {
        $workspace->gate();
        $id = $request->post('workspace_id');
        $code = $request->post('developer_code');
        abort_unless(is_string($id) && Str::isUuid($id) && is_string($code) && preg_match('/\A[0-9a-f]{48}\z/', $code), 422);
        $ticket = $vendors->verify($id, $code);

        return $this->html('vendor-enter')->withCookie(Cookie::create(ExternalDeveloper::COOKIE, $ticket, now()->addHours(8), self::PATH, null, $this->secure($request), true, false, 'strict'));
    }

    public function index(Request $request, ExternalDeveloper $vendors, DeveloperWorkspace $workspace): Response
    {
        $view = $vendors->session($request->cookie(ExternalDeveloper::COOKIE), fn ($v, $scope, $access, $company) => $workspace->overview($scope, null, false, $access, $company, $v->id));

        return $this->html('workspace', $view + ['panel' => 'external']);
    }

    public function propose(Request $request, ExternalDeveloper $vendors, DeveloperWorkspace $workspace): Response
    {
        $vendors->session($request->cookie(ExternalDeveloper::COOKIE), function ($v, $scope, $access, $company) use ($workspace, $request) {
            abort_unless($request->post('company') === (string) $scope['company_id'] && $request->post('branch') === (string) $scope['branch_id']
                && $request->post('access_id') === $v->id, 409);
            $action = $request->post('action');
            $gen = $request->post('generation');
            abort_unless(is_string($gen) && preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $gen) && is_string($action), 422);
            $workspace->propose($scope, null, false, $access, $company, $action, (int) $gen, $v->id);
        });

        return $this->index($request, $vendors, $workspace);
    }

    public function logout(Request $request, ExternalDeveloper $vendors): Response
    {
        $vendors->logout($request->cookie(ExternalDeveloper::COOKIE));

        return $this->html('vendor-signin', ['notice' => 'You signed out.'])
            ->withCookie(Cookie::create(ExternalDeveloper::COOKIE, null, 1, self::PATH, null, $this->secure($request), true, false, 'strict'));
    }

    public function review(Request $request, ExternalDeveloper $vendors, string $id, string $decision): Response
    {
        $vendors->review($id, $decision, $request->only(['company_id', 'branch_id', 'service', 'version']));

        return $this->html('vendor-result', ['decision' => $decision]);
    }

    private function secure(Request $request): bool
    {
        return ! app()->environment('local', 'testing') || $request->isSecure();
    }

    private function html(string $view, array $data = []): Response
    {
        return response()->view('connect-developer.'.$view,$data,200,['Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'"]);
    }
}
