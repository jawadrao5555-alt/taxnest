<?php

namespace App\Http\Controllers;

use App\Models\AdminUser;
use App\Services\TaxNestConnect\ConnectOwner;
use App\Services\TaxNestConnect\ProductionGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ConnectPublicPortalController extends Controller
{
    public function index(): Response
    {
        return response()->view('connect-public.index', [
            'services' => ProductionGrant::LABELS,
            'ownerAccessEnabled' => ProductionGrant::enabled(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request): RedirectResponse
    {
        $input = $request->only(['email', 'service', 'consent']);
        $validator = Validator::make($input, [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'service' => ['required', Rule::in(array_keys(ProductionGrant::LABELS))],
            'consent' => ['accepted'],
        ]);

        if ($validator->fails()) {
            return redirect(route('connect.public.index').'#request', 303)
                ->withErrors($validator)
                ->withInput([
                    'email' => is_string($request->input('email')) ? mb_substr($request->input('email'), 0, 254) : null,
                    'service' => in_array($request->input('service'), array_keys(ProductionGrant::LABELS), true) ? $request->input('service') : null,
                    'consent' => $request->boolean('consent'),
                ]);
        }
        $validated = $validator->validated();

        // No company identifiers, credentials, invoice data or arbitrary notes are stored.
        $email = mb_strtolower($validated['email']);
        $service = $validated['service'];
        $now = now();
        DB::table('connect_public_access_requests')->insertOrIgnore([
            'fingerprint' => hash('sha256', $email.'|'.$service),
            'email' => $email,
            'service' => $service,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // A replay gives the same response and reveals nothing about earlier requests.
        return redirect(route('connect.public.index').'#request', 303)
            ->with('connect_access_received', true);
    }

    public function queue(): Response
    {
        $this->reviewer();
        $requests = DB::table('connect_public_access_requests')
            ->orderByDesc('id')->simplePaginate(30);

        return response()->view('admin.connect-public-access-requests', [
            'requests' => $requests,
            'services' => ProductionGrant::LABELS,
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function review(int $id, string $decision): RedirectResponse
    {
        $admin = $this->reviewer();
        $updated = DB::table('connect_public_access_requests')->where('id', $id)
            ->where('status', 'pending')->update([
                'status' => $decision,
                'reviewed_by' => $admin->getKey(),
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);
        abort_if($updated !== 1, 409);

        return redirect()->route('connect.public.admin.queue', [], 303)
            ->with('status', 'Developer request reviewed. No company access or API key was issued.');
    }

    private function reviewer(): AdminUser
    {
        $admin = AdminUser::requireSuperAdministrator();
        abort_if(ConnectOwner::delegatedSession(), 403);

        return $admin;
    }
}
