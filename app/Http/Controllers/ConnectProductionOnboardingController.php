<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TaxNestConnect\ProductionGrant;
use App\Services\TaxNestConnect\ProductionOnboarding;
use App\Services\TaxNestConnect\ProductionPurchaseAdmission;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConnectProductionOnboardingController extends Controller
{
    public function __construct(private readonly ProductionOnboarding $onboarding) {}

    /** Stateless, read-only guide. Do not reuse an ERP session or sandbox invitation. */
    public function guide(Request $request, string $service): Response
    {
        abort_if(app()->environment('production') && ! $request->isSecure(), 403);
        abort_if($request->query->count() || $request->getContent() !== '', 422);

        return ProductionGrant::run($request->bearerToken(), $service, function ($grant) {
            abort_unless(ProductionGrant::reviewed($grant), 403);

            return $this->html('production-vendor', [
                'company' => $grant->company_id, 'branch' => $grant->branch_id, 'service' => $grant->service,
            ]);
        });
    }

    public function branches(Request $request): Response
    {
        return $this->onboarding->ownerWorkspace($this->actor($request), null, fn ($company) => $this->html('production-branches', [
            'branches' => $this->onboarding->branches($company),
            'service' => ProductionGrant::serviceFor($company),
            'billingAvailable' => ProductionPurchaseAdmission::enrolled($company->id),
        ]), $this->panel($request));
    }

    public function branch(Request $request, int $branch): Response
    {
        return $this->onboarding->ownerWorkspace($this->actor($request), $branch, fn ($company, $owner, $selected) => $this->html('production-branch', [
            'company' => $company->id, 'branch' => $selected,
        ] + $this->onboarding->summary($company, $branch)), $this->panel($request));
    }

    public function propose(Request $request, int $branch): Response
    {
        $action = $request->post('action');
        $generation = $request->post('generation');
        abort_unless(is_string($action) && is_string($generation) && preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $generation), 422);
        $this->onboarding->ownerWorkspace($this->actor($request), $branch, function ($company, $owner) use ($request, $branch, $generation, $action) {
            $this->expectScope($request, (int) $company->id, $branch);
            $this->onboarding->request($company, $branch, (int) $owner->id, (int) $generation, $action);
        }, $this->panel($request));

        return $this->branch($request, $branch);
    }

    public function withdraw(Request $request, int $branch, string $id): Response
    {
        $this->onboarding->ownerWorkspace($this->actor($request), $branch, function ($company) use ($request, $branch, $id) {
            $this->expectScope($request, (int) $company->id, $branch);
            $this->onboarding->withdraw($company, $branch, $id);
        }, $this->panel($request));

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

    private function panel(Request $request): string
    {
        return match (true) {
            $request->routeIs('connect.developer.production.health.*') => 'health',
            $request->routeIs('connect.developer.production.pos.*') => 'pos',
            default => 'web',
        };
    }

    private function actor(Request $request): User
    {
        $actor = $request->user($this->panel($request));
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function expectScope(Request $request, int $company, int $branch): void
    {
        abort_unless($request->post('company') === (string) $company && $request->post('branch') === (string) $branch, 409);
    }

    private function html(string $view, array $data): Response
    {
        $panel = $this->panel(request());
        $data['panel'] = $panel;
        $data['prefix'] = 'connect.developer.production.'.($panel === 'web' ? '' : $panel.'.');
        $data['labels'] = ProductionGrant::LABELS;

        return response()->view('connect-developer.'.$view, $data, 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
