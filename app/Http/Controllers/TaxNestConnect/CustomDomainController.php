<?php

namespace App\Http\Controllers\TaxNestConnect;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\TaxNestConnect\CustomDomainEnrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class CustomDomainController extends Controller
{
    public function __construct(private CustomDomainEnrollment $domains) {}

    public function index(Request $request): Response
    {
        return $this->page($this->scope($request));
    }

    public function issue(Request $request): Response
    {
        $scope = $this->scope($request);
        $data = $request->validate(['hostname' => ['required', 'string', 'max:1024']]);
        $challenge = $this->domains->issue(...[...$scope, $data['hostname']]);

        return $this->page($scope, $challenge);
    }

    public function rotate(Request $request): Response
    {
        $scope = $this->scope($request);
        $challenge = $this->domains->rotate(...[...$scope, ...$this->target($request)]);

        return $this->page($scope, $challenge);
    }

    public function verify(Request $request): Response
    {
        $scope = $this->scope($request);
        $this->domains->verify(...[...$scope, ...$this->target($request)]);

        return $this->page($scope);
    }

    public function revoke(Request $request): Response
    {
        $scope = $this->scope($request);
        $this->domains->revoke(...[...$scope, ...$this->target($request)]);

        return $this->page($scope);
    }

    private function scope(Request $request): array
    {
        abort_unless(CustomDomainEnrollment::available(), 404);
        abort_if($request->session()->has('impersonation') || $request->session()->get('impersonation.readonly'), 403);
        $guard = explode('.', (string) $request->route()->getName())[0];
        $branch = (int) $request->route('branch');
        if ($guard === 'admin') {
            return [AdminUser::requireSuperAdministrator(), (int) $request->route('company'), $branch];
        }
        abort_unless(in_array($guard, ['web', 'pos', 'fbrpos', 'health', 'schoolerp'], true), 403);
        $actor = auth($guard)->user();
        abort_unless($actor instanceof User && $actor->company_id, 403);

        return [$actor, (int) $actor->company_id, $branch];
    }

    private function target(Request $request): array
    {
        $data = $request->validate(['generation' => ['required', 'integer', 'min:1']]);

        return [(int) $request->route('domain'), (int) $data['generation']];
    }

    private function page(array $scope, ?array $challenge = null): Response
    {
        [$actor, $company, $branch] = $scope;
        $operator = $actor instanceof AdminUser;
        $guard = explode('.', (string) request()->route()->getName())[0];
        $route = $guard.'.connect.domains.';
        $params = compact('branch') + ($operator ? compact('company') : []);
        $view = $this->domains->listing(...$scope) + compact('route', 'params', 'operator', 'challenge', 'company', 'branch');

        return response()->view('connect-developer.custom-domains', $view)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }
}
