<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TaxNestConnect\ProductionOnboarding;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectProductionOnboardingController extends Controller
{
    public function __construct(private readonly ProductionOnboarding $onboarding) {}

    public function branches(Request $request): Response
    {
        return $this->onboarding->ownerWorkspace($this->actor($request), null, fn ($company) => $this->html('production-branches', [
            'branches' => $this->onboarding->branches($company),
        ]));
    }

    public function branch(Request $request, int $branch): Response
    {
        return $this->onboarding->ownerWorkspace($this->actor($request), $branch, fn ($company, $owner, $selected) => $this->html('production-branch', [
            'company' => $company->id, 'branch' => $selected,
        ] + $this->onboarding->summary((int) $company->id, $branch)));
    }

    public function propose(Request $request, int $branch): Response
    {
        $action = $request->post('action');
        $generation = $request->post('generation');
        abort_unless(is_string($action) && is_string($generation) && preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $generation), 422);
        $this->onboarding->ownerWorkspace($this->actor($request), $branch, function ($company, $owner) use ($request, $branch, $generation, $action) {
            $this->expectScope($request, (int) $company->id, $branch);
            $this->onboarding->request((int) $company->id, $branch, (int) $owner->id, (int) $generation, $action);
        });

        return $this->branch($request, $branch);
    }

    public function withdraw(Request $request, int $branch, string $id): Response
    {
        $this->onboarding->ownerWorkspace($this->actor($request), $branch, function ($company) use ($request, $branch, $id) {
            $this->expectScope($request, (int) $company->id, $branch);
            $this->onboarding->withdraw((int) $company->id, $branch, $id);
        });

        return $this->branch($request, $branch);
    }

    public function queue(): Response
    {
        return $this->html('production-review', ['requests' => $this->onboarding->queue()]);
    }

    public function review(Request $request, string $id, string $decision): Response
    {
        abort_if(app()->environment('production') && ! $request->isSecure(), 403);
        $secret = $this->onboarding->review($id, $decision, $request->request->all());

        return $this->html('production-result', ['secret' => $secret, 'decision' => $decision]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function expectScope(Request $request, int $company, int $branch): void
    {
        abort_unless($request->post('company') === (string) $company && $request->post('branch') === (string) $branch, 409);
    }

    private function html(string $view, array $data): Response
    {
        return response()->view('connect-developer.'.$view, $data, 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
