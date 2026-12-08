<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Company;
use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use App\Services\CredentialLedgerService;

class FbrPosAuthController extends Controller
{
    /** FBR POS portal home — every signed-in FBR user lands here. */
    private const PORTAL = '/fbr-pos/create';

    public function showLogin()
    {
        if (Auth::guard('fbrpos')->check()) {
            return $this->redirectToPortal();
        }
        $target = \App\Support\TaxNestDownloads::posLoginTarget('/fbr-pos/login');
        if ($target !== null) {
            return redirect()->away($target, 302, ['Cache-Control' => 'no-store, private']);
        }

        return view('fbr-pos.auth.login');
    }

    /**
     * PHASE 3 — Login Isolation (FBR POS panel)
     * 1) Admin first (universal) → /admin/dashboard
     * 2) FBR POS guard ONLY for users whose company.product_type === 'fbrpos'
     * 3) Generic "Invalid credentials" otherwise — no info leak, no cross-redirect
     */
    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string',
            'password' => 'required|string',
        ]);

        $throttleKey = Str::transliterate(Str::lower($request->input('login')) . '|fbrpos|' . $request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return back()->withErrors([
                'login' => "Too many login attempts. Please try again in {$seconds} seconds.",
            ])->withInput($request->only('login'));
        }

        $login = trim($request->login);
        $password = $request->password;
        $remember = $request->boolean('remember');

        // ═══ STEP 1 — Admin attempt (universal) ═══
        if (filter_var($login, FILTER_VALIDATE_EMAIL)) {
            $admin = AdminUser::where('email', $login)->first();
            if ($admin && Hash::check($password, $admin->password)) {
                RateLimiter::clear($throttleKey);
                Auth::guard('admin')->login($admin, $remember);
                $request->session()->regenerate();
                return redirect('/admin/dashboard');
            }
        }

        // ═══ STEP 2 — FBR POS user lookup (strict isolation) ═══
        $user = null;
        if (filter_var($login, FILTER_VALIDATE_EMAIL)) {
            // Identity is per product (5 Sep 2026) — the same email may also
            // hold a PRA POS or DI account, so stay inside this panel.
            $user = \App\Support\IdentityScope::findUserByEmail($login, 'fbrpos');
        } elseif (preg_match('/^\d{7,13}$/', preg_replace('/\D/', '', $login))) {
            // 7–8 digits = a real Pakistani NTN (task 433) — company lookup only.
            // 10–13 digits keep phone-first precedence, then NTN/CNIC fallback.
            $phone = preg_replace('/\D/', '', $login);
            if (strlen($phone) >= 10) {
                $user = \App\Support\IdentityScope::findUserByPhone($phone, 'fbrpos');
            }
            if (!$user) {
                // Frost & Brew (Aug 2026): NTN/CNIC typed WITH dashes must still
                // match — DB stores plain digits, so compare BOTH the raw input
                // and the digit-only form.
                // Task 579: panel-aware pick — if the same NTN/CNIC exists on
                // companies of different products (legacy admin-set dupes),
                // prefer THIS panel's company; otherwise the post-password
                // product check turns a valid login into a failure. Dashed
                // legacy CNICs are matched via the REPLACE digit-compare.
                $matches = Company::where(function ($q) use ($login, $phone) {
                    $q->where('ntn', $login)->orWhere('cnic', $login)
                      ->orWhere('ntn', $phone)->orWhere('cnic', $phone)
                      ->orWhereRaw("REPLACE(REPLACE(cnic, '-', ''), ' ', '') = ?", [$phone]);
                })->get();
                // The same NTN/CNIC may legitimately sit on this person's PRA
                // POS or DI company too (identity is per product, 5 Sep 2026).
                // This panel only accepts an 'fbrpos' company — never fall
                // back to another product's row.
                $company = $matches->firstWhere('product_type', 'fbrpos');
                if ($company) {
                    $user = User::where('company_id', $company->id)->where('role', 'company_admin')->orderBy('id')->first();
                }
            }
        } else {
            // Username login (owner report 10 Aug 2026): username column first,
            // then email local-part fallback ("cashier1" → cashier1@gmail.com),
            // scoped to FBR-POS-panel companies. Ambiguity = clear error, never
            // a guess into the wrong account.
            $resolved = \App\Services\LoginIdentifierResolver::resolveUsername($login, ['fbrpos']);
            if ($resolved['ambiguous']) {
                RateLimiter::hit($throttleKey);
                return back()->withErrors([
                    'login' => __('pos.auth_username_ambiguous'),
                ])->withInput($request->only('login'));
            }
            $user = $resolved['user'];
        }

        if ($user && Hash::check($password, $user->password)) {
            $company = $user->company_id ? Company::find($user->company_id) : null;

            if ($company && $company->product_type === 'fbrpos' && $company->fbr_pos_enabled) {
                RateLimiter::clear($throttleKey);
                Auth::guard('fbrpos')->login($user, $remember);
                $request->session()->regenerate();
                $request->session()->forget('url.intended');
                return $this->redirectToPortal();
            }
            // Wrong panel / FBR not enabled → fall through to generic failure (no info leak)
        }

        // ═══ STEP 3 — Generic failure ═══
        RateLimiter::hit($throttleKey);

        return back()->withErrors([
            'login' => 'Invalid credentials.',
        ])->withInput($request->only('login'));
    }

    public function showRegister()
    {
        if (Auth::guard('fbrpos')->check()) {
            return $this->redirectToPortal();
        }
        \App\Services\AgentReferralService::rememberFromRequest(request());

        // Task 1483/1484: the landing's comparison table sends the shop here
        // with ?plan=<package name>, so the page can name the column it clicked
        // AND the form can carry it back on submit (register() re-resolves it,
        // so an unknown or missing name simply records nothing).
        $picked = \App\Services\RequestedPackageService::resolvePlan(request('plan'), 'fbrpos');

        return view('fbr-pos.auth.register', ['pickedPlanName' => $picked?->name,
            'registrationPlans' => \App\Services\FbrPosPlanComparisonService::plans()]);
    }

    public function register(Request $request)
    {
        $request->validate([
            'product_type' => 'nullable|string|in:fbrpos',
            'business_category' => 'nullable|string|same:pos_type',
            'requested_plan' => 'nullable|string|max:255',
            'billing_cycle' => 'nullable|string|in:monthly,quarterly,semi_annual,annual',
            // Older forms send an ID; validate it within this product, never as an entitlement.
            'pricing_plan_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('pricing_plans', 'id')->where('product_type', 'fbrpos')->where('is_trial', 0)],
            'company_name' => 'required|string|max:255',
            // Unique INSIDE the FBR POS line only (owner ruling, 5 Sep 2026):
            // the same NTN legitimately runs a hotel on PRA POS and a Tier-1
            // outlet here.
            'company_ntn' => ['required', 'string', 'max:50', \App\Support\IdentityScope::uniqueNtn('fbrpos')],
            // Task 579: optional owner CNIC — becomes a login identifier.
            'company_cnic' => \App\Services\LoginIdentifierResolver::cnicRules(null, 'fbrpos'),
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'email', 'max:255', \App\Support\IdentityScope::uniqueEmail('fbrpos')],
            'phone' => 'nullable|string|max:20',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // Shared category catalogue, including the local-only School / Education pilot.
            'pos_type' => 'required|in:' . implode(',', array_merge(\App\Services\PosFeatureService::categories('fbr'), ['general'])),
            'distributor_reference_code' => 'nullable|string|max:30',
        ], \App\Services\LoginIdentifierResolver::cnicMessages('company_cnic'));

        $distributor = \App\Services\AgentReferralService::agentFromSignup($request);

        // Anti free-trial-abuse: block re-use of any previously-registered credential.
        if ($usedType = CredentialLedgerService::firstUsed([
            'email' => $request->email,
            'phone' => $request->phone,
            'ntn' => $request->company_ntn,
        ], 'fbrpos')) {
            [$field, $message] = CredentialLedgerService::rejectionFor($usedType);
            throw ValidationException::withMessages([$field => $message]);
        }

        $posType = $request->pos_type ?? 'general';

        // Store Slip ON by default for new FBR shops (Task 1403). Existing shops
        // got the same through a one-time backfill migration. This only pre-sets
        // the shop's own switch — auto printing still needs auto_print_kot and the
        // package gate still decides whether the feature runs at all.
        // hasColumn-guarded: signup must never 500 on a deployment (or a minimal
        // test schema) where the column has not landed yet.
        $storeSlipDefault = \Illuminate\Support\Facades\Schema::hasColumn('companies', 'kitchen_printer_enabled')
            ? ['kitchen_printer_enabled' => !in_array($posType, ['education', 'clinic', 'hospital'], true)]
            : [];

        // The optional selected package is validated against this product.
        // Missing selection remains compatible; a nonempty invalid choice must
        // not silently create a different package/trial account.
        $selectedPlan = \App\Services\RequestedPackageService::resolvePlan($request->input('requested_plan'), 'fbrpos');
        if ($request->filled('requested_plan') && !$selectedPlan) {
            throw ValidationException::withMessages(['requested_plan' => 'Select an available FBR POS package.']);
        }
        if ($request->filled('pricing_plan_id')) {
            $legacyPlan = \App\Models\PricingPlan::find($request->integer('pricing_plan_id'));
            if (!$legacyPlan || \App\Services\PlanSellabilityService::isRetired($legacyPlan)
                || ($selectedPlan && (int) $selectedPlan->id !== (int) $legacyPlan->id)) {
                throw ValidationException::withMessages(['pricing_plan_id' => 'Select a matching available FBR POS package.']);
            }
            $selectedPlan ??= $legacyPlan;
        }
        \App\Services\ProspectiveSubscriptionPolicy::requireSelection($selectedPlan);
        $requestedPackage = \App\Services\RequestedPackageService::companyAttributes($selectedPlan, $request->input('billing_cycle'));

        // Company, owner, credential ledger and zero-price trial are one unit.
        // Never sign in or consume the referral session after a partial signup.
        $user = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $posType, $distributor, $storeSlipDefault, $requestedPackage, $selectedPlan) {
            $company = Company::create([
                'name' => $request->company_name,
                'ntn' => $request->company_ntn,
                'cnic' => \App\Services\LoginIdentifierResolver::normalizeCnic($request->company_cnic),
                'email' => $request->email,
                'phone' => $request->phone,
                'company_status' => 'pending',
                // Keep BOTH status columns coherent: the admin panel's Approve button
                // and the CheckCompanyApproval view-only gate key off `status`.
                'status' => 'pending',
                'product_type' => 'fbrpos',
                'pos_type' => $posType,
                'fbr_pos_enabled' => true,
                'fbr_pos_environment' => 'sandbox',
                // Optional FBR integration (Sep 2026): a new shop starts WITHOUT
                // FBR reporting — nothing is configured yet, so ON would only make
                // every first bill fail as config_error. The owner is asked once
                // (decision card) and can turn it ON from FBR Settings any time.
                'fbr_reporting_enabled' => false,
            ]
                // Same rule as the PRA panel: the business type chosen here is the
                // shop's category, and it arrives with its own modules already
                // switched on (a pharmacy gets prescriptions and batch/expiry, a
                // grocery gets barcodes and weight) instead of an empty POS.
                + \App\Services\PosFeatureService::registrationAttributes($posType)
                + ($distributor ? ['agent_id' => $distributor->id] : []) + $storeSlipDefault + $requestedPackage);

            $userData = [
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),
                'company_id' => $company->id,
                'role' => 'company_admin',
                'is_active' => true,
            ];
            // Guest language picker on the register page: keep the language the
            // user chose before signing up. hasColumn = PROD schema-drift guard.
            $guestLang = $request->session()->get(\App\Support\PosLocale::SESSION_KEY);
            if (\App\Support\PosLocale::isValid($guestLang)
                && \Illuminate\Support\Facades\Schema::hasColumn('users', 'language')) {
                $userData['language'] = $guestLang;
            }
            $user = User::create($userData);

            CredentialLedgerService::record([
                'email' => $request->email,
                'phone' => $request->phone,
                'ntn' => $request->company_ntn,
            ], $company->id, 'fbrpos');

            if (\App\Services\ProspectiveSubscriptionPolicy::available()) \App\Services\TrialSubscriptionService::ensureSelectedTrial($company->id,'fbrpos',$selectedPlan->id, true);
            else $this->startTrial($company->id, 'fbrpos');

            return $user;
        });
        $request->session()->forget(\App\Services\AgentReferralService::SESSION_KEY);

        Auth::guard('fbrpos')->login($user);

        return $this->redirectToPortal();
    }

    /**
     * Keep every post-login / post-registration redirect PATH-RELATIVE. The
     * live app forces HTTPS URLs, but the development preview reaches Laravel
     * through a local HTTP bridge — an absolute forced-HTTPS Location would
     * point the browser at TLS on the local PHP server port and block an FBR
     * POS user right after a valid sign-in. Browsers resolve a relative
     * Location against the current request, so live behaviour is unchanged.
     */
    private function redirectToPortal(): \Illuminate\Http\RedirectResponse
    {
        $company = Auth::guard('fbrpos')->user()?->company;
        return redirect()->away($company?->isSchoolFeePilot() ? '/fbr-pos/school-fees'
            : ($company?->isHospitalCollectionPilot() ? '/fbr-pos/hospital' : self::PORTAL));
    }

    /**
     * Give a freshly-registered company a 3-day / 10-invoice free trial by
     * attaching the product's trial pricing plan. Mirrors the DI flow.
     */
    private function startTrial(int $companyId, string $productType): void
    {
        // Always attaches a subscription row, even if the trial plan seed is
        // missing (plan-less row still carries trial_ends_at).
        \App\Services\TrialSubscriptionService::ensureTrial($companyId, $productType);
    }

    public function logout(Request $request)
    {
        // Task 558 (Live Activity): logout par is user ki sab khuli session
        // rows band karo — warna shop 6 minute tak online dikhta rehta.
        try {
            $u = Auth::guard('fbrpos')->user();
            if ($u) {
                \Illuminate\Support\Facades\DB::table('pos_user_sessions')
                    ->where('user_id', $u->id)
                    ->whereNull('logout_at')
                    ->update(['logout_at' => now(), 'last_activity_at' => now(), 'updated_at' => now()]);
            }
        } catch (\Throwable $e) {
            // Table not migrated yet — ignore.
        }

        Auth::guard('fbrpos')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/fbr-pos-landing');
    }
}
