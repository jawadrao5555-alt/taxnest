<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Company;
use App\Models\AdminUser;
use App\Models\PricingPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use App\Services\CredentialLedgerService;
use App\Services\PosPlanComparisonService;

class PosAuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::guard('pos')->check()) {
            return $this->redirectToPortal(Auth::guard('pos')->user());
        }
        $target = \App\Support\TaxNestDownloads::posLoginTarget('/pos/login');
        if ($target !== null) {
            return redirect()->away($target, 302, ['Cache-Control' => 'no-store, private']);
        }

        return view('pos.auth.login');
    }

    /**
     * PHASE 3 — Login Isolation (POS panel)
     * 1) Admin first (universal) → /admin/dashboard
     * 2) POS guard ONLY for users whose company.product_type === 'pos'
     * 3) Generic "Invalid credentials" otherwise — no info leak, no cross-redirect
     */
    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string',
            'password' => 'required|string',
        ]);

        $throttleKey = Str::transliterate(Str::lower($request->input('login')) . '|pos|' . $request->ip());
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

        // ═══ STEP 2 — POS user lookup (strict isolation) ═══
        $user = null;
        if (filter_var($login, FILTER_VALIDATE_EMAIL)) {
            // Identity is per product (5 Sep 2026): the same email may also
            // hold an FBR POS or DI account, so the lookup must stay inside
            // this panel or a shop owner would be handed the wrong account's
            // "invalid credentials".
            $user = \App\Support\IdentityScope::findUserByEmail($login, 'pos');
        } elseif (preg_match('/^\d{7,13}$/', preg_replace('/\D/', '', $login))) {
            // 7–8 digits = a real Pakistani NTN (task 433) — company lookup only.
            // 10–13 digits keep phone-first precedence, then NTN/CNIC fallback.
            $phone = preg_replace('/\D/', '', $login);
            if (strlen($phone) >= 10) {
                $user = \App\Support\IdentityScope::findUserByPhone($phone, 'pos');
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
                // The SAME NTN/CNIC may now legitimately sit on this person's
                // FBR POS or DI company too (identity is per product, 5 Sep
                // 2026). This panel only ever accepts a 'pos' company, so
                // never fall back to another product's row.
                $company = $matches->firstWhere('product_type', 'pos');
                if ($company) {
                    $user = User::where('company_id', $company->id)->where('role', 'company_admin')->orderBy('id')->first();
                }
            }
        } else {
            // Username login (owner report 10 Aug 2026): username column first,
            // then email local-part fallback ("cashier1" → cashier1@gmail.com),
            // scoped to POS-panel companies. Ambiguity = clear error, never a
            // guess into the wrong account.
            $resolved = \App\Services\LoginIdentifierResolver::resolveUsername($login, ['pos']);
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

            if ($company && $company->product_type === 'pos') {
                RateLimiter::clear($throttleKey);
                Auth::guard('pos')->login($user, $remember);
                $request->session()->regenerate();
                $request->session()->forget('url.intended');
                // Task 705: khufia-mode flags NEVER carry into a fresh login —
                // local-check mode and the identity-switch memory reset here
                // (regenerate() keeps session data, so clear explicitly).
                $request->session()->forget(['pos_local_check', 'pos_identity_original_id']);

                // Every POS staff account lands on its own portal — the confined
                // roles are auto-detected by pos_role on this same /pos/login URL
                // and PosAuth keeps each one inside its portal from there.
                return $this->redirectToPortal($user);
            }
            // Wrong panel → fall through to generic failure (no info leak)
        }

        // ═══ STEP 3 — Generic failure ═══
        RateLimiter::hit($throttleKey);

        return back()->withErrors([
            'login' => 'Invalid credentials.',
        ])->withInput($request->only('login'));
    }

    public function showRegister()
    {
        if (Auth::guard('pos')->check()) {
            return $this->redirectToPortal(Auth::guard('pos')->user());
        }
        \App\Services\AgentReferralService::rememberFromRequest(request());
        // Package picker (owner rule Jul 2026): the shop chooses its plan at
        // sign-up; the admin sees it at approval and approves exactly that plan.
        $plans = PosPlanComparisonService::plans();

        // Task 1483: the landing's comparison table sends the shop here with
        // ?plan=<package name>, so the column it clicked arrives already
        // ticked. An unknown or missing name simply leaves the picker empty —
        // register() still validates whatever is finally posted.
        $requested = trim((string) request('plan'));
        $preselected = $requested === ''
            ? null
            : $plans->first(fn ($plan) => mb_strtolower($plan->name) === mb_strtolower($requested));

        // The public add-on picker carries only allow-listed feature codes and
        // a cycle. Amounts are deliberately absent: the billing/proof flow
        // quotes current server-managed prices after the shop becomes eligible.
        $requestedAddonQuote = \App\Services\PosAddonService::quoteForPlan(
            (array) request()->query('addons', []),
            (string) request()->query('addon_cycle', 'annual'),
            $preselected
        );

        // Annual-only since 23 Aug 2026 (owner): the picker is gone and every
        // figure still comes from computePrice(), so the signup quote can never
        // disagree with what approval actually charges.
        $planPrices = [];
        foreach ($plans as $plan) {
            foreach (\App\Services\SubscriptionAssignmentService::cyclesForPlan($plan) as $cycle) {
                $planPrices[$plan->id][$cycle] = (float) \App\Services\SubscriptionAssignmentService::computePrice($plan, $cycle)['final_price'];
            }
        }

        return view('pos.auth.register', [
            'plans' => $plans,
            'preselectedPlanId' => $preselected?->id,
            'requestedAddonQuote' => $requestedAddonQuote,
            'planPrices' => $planPrices,
            'cycleOptions' => collect($planPrices)->flatMap(fn ($prices) => array_keys($prices))->unique()->mapWithKeys(fn ($cycle) => [$cycle => __('pos.cycle_'.$cycle)])->all(),
            'cyclePerLabels' => [
                'monthly' => __('pos.cycle_monthly'),
                'quarterly' => __('pos.cycle_quarterly'),
                'semi_annual' => __('pos.cycle_semi_annual'),
                'annual' => __('pos.auth_per_year'),
            ],
        ]);
    }

    public function register(Request $request)
    {
        $request->validate([
            'product_type' => 'nullable|string|in:pos',
            'business_category' => 'nullable|string|same:pos_type',
            'requested_plan' => 'nullable|string|max:255',
            'company_name' => 'required|string|max:255',
            // Unique INSIDE the PRA POS line only (owner ruling, 5 Sep 2026):
            // one taxpayer may run a hotel here and an outlet on FBR POS under
            // the same NTN, email and phone.
            'company_ntn' => ['nullable', 'string', 'max:50', \App\Support\IdentityScope::uniqueNtn('pos')],
            // Task 579: optional owner CNIC — becomes a login identifier.
            'company_cnic' => \App\Services\LoginIdentifierResolver::cnicRules(null, 'pos'),
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'email', 'max:255', \App\Support\IdentityScope::uniqueEmail('pos')],
            'phone' => 'nullable|string|max:20',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // PRA taxes SERVICES only (Punjab Sales Tax on Services Act 2012,
            // s.2(38): a service is "anything which is not goods"). Goods
            // sellers are federal cases and register on the FBR panel, whose
            // own list keeps the retail categories. Do NOT re-add them here.
            // PRA panel = service businesses only (see PosFeatureService::PANEL_CATEGORIES),
            // plus the 'general' catch-all for a service that fits none of them.
            'pos_type' => 'required|in:' . implode(',', array_merge(\App\Services\PosFeatureService::categories('pra'), ['general'])),
            'pricing_plan_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('pricing_plans', 'id')
                ->where('product_type', 'pos')->where('is_trial', 0)],
            // Optional: a shop that skips the cycle picker (or posts a bad one)
            // is charged annually — see RequestedPackageService::cycleForPlan().
            'billing_cycle' => 'nullable|string|max:20',
            // Unknown public codes/cycles are harmlessly dropped/normalised by
            // PosAddonService::quote() below. Validate shape and size here, but
            // do not make a tampered optional field block account creation.
            'requested_addons' => 'nullable|array|max:12',
            'requested_addons.*' => 'required|string|max:64',
            'requested_addon_cycle' => 'nullable|string|max:20',
            'federal_signup_addon' => 'nullable|string|in:'.implode(',', \App\Services\PosFederalAddonAccess::CODES),
            'signup_extra_branch_slots' => 'nullable|integer|min:0|max:'.\App\Services\BranchAddonService::MAX_QTY,
            'distributor_reference_code' => 'nullable|string|max:30',
        ], \App\Services\LoginIdentifierResolver::cnicMessages('company_cnic'));

        $distributor = \App\Services\AgentReferralService::agentFromSignup($request);

        // The selected package must be a real, non-trial POS plan — the admin
        // approves exactly this plan for 1 year (owner rule Jul 2026).
        $selectedPlan = PosPlanComparisonService::plans()
            ->first(fn ($plan) => (int) $plan->id === (int) $request->pricing_plan_id);
        if (!$selectedPlan) {
            throw ValidationException::withMessages([
                'pricing_plan_id' => 'Please select a valid NestPOS package.',
            ]);
        }

        // Anti free-trial-abuse: block re-use of any previously-registered credential.
        if ($usedType = CredentialLedgerService::firstUsed([
            'email' => $request->email,
            'phone' => $request->phone,
            'ntn' => $request->company_ntn,
        ], 'pos')) {
            [$field, $message] = CredentialLedgerService::rejectionFor($usedType);
            throw ValidationException::withMessages([$field => $message]);
        }

        $posType = $request->pos_type ?? 'general';
        // Standalone edition retired (Jul 2026) — every new POS company is PRA.
        $integrationMode = 'pra';

        $companyData = [
            'name' => $request->company_name,
            'ntn' => $request->company_ntn,
            'cnic' => \App\Services\LoginIdentifierResolver::normalizeCnic($request->company_cnic),
            'email' => $request->email,
            'phone' => $request->phone,
            'company_status' => 'pending',
            // Keep BOTH status columns coherent: the admin panel's Approve button
            // and the CheckCompanyApproval view-only gate key off `status`.
            'status' => 'pending',
            'product_type' => 'pos',
            'pos_type' => $posType,
            'pra_reporting_enabled' => false,
            'pra_environment' => 'sandbox',
        ];
        // The business type is now chosen ONCE, here, and is read-only on the
        // shop's own Customize page. Registration used to write pos_type only,
        // which left every shop resolving to the restaurant preset and starting
        // with no modules switched on at all, so the category's own preset is
        // applied to the company right here. restaurant_mode rides the kitchen
        // switches (PosFeatureService::restaurantModeFrom) instead of being
        // welded to "you registered as a restaurant" — a hotel or marquee gets a
        // kitchen, a gym does not, and any of them can change it afterwards.
        $companyData += \App\Services\PosFeatureService::registrationAttributes($posType);
        if ($distributor) {
            $companyData['agent_id'] = $distributor->id;
        }
        // PROD schema-drift guard: if the migration hasn't landed yet, register
        // must still work (defaults to PRA behaviour) instead of 500ing.
        if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_integration_mode')) {
            $companyData['pos_integration_mode'] = $integrationMode;
        }
        // Package + how often the shop wants to pay. Both columns are written by
        // RequestedPackageService (hasColumn-guarded there) so signup, admin
        // approval and the price quote can never disagree about the cycle. A
        // tampered or missing cycle falls back to annual, never to the dearest.
        $companyData += \App\Services\RequestedPackageService::companyAttributes(
            $selectedPlan,
            $request->input('billing_cycle')
        );

        $federal = $request->input('federal_signup_addon');
        $extraSlots = $request->integer('signup_extra_branch_slots');
        $hasSignupBundle = filled($federal) || $extraSlots > 0;

        // Company, owner, credential ledger and zero-price trial are one unit.
        // Never sign in or consume the referral session after a partial signup.
        $user = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $companyData, $selectedPlan, $hasSignupBundle, $federal, $extraSlots) {
            $company = Company::create($companyData);

            $userData = [
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),
                'company_id' => $company->id,
                'role' => 'company_admin',
                'pos_role' => 'pos_admin',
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
            ], $company->id, 'pos');

            if ($hasSignupBundle) {
                if (!\App\Services\PosSignupBundle::available()) {
                    throw ValidationException::withMessages(['pra_signup_bundle' => 'Signup add-ons are temporarily unavailable.']);
                }
                $plan = PricingPlan::whereKey($selectedPlan->id)->lockForUpdate()->firstOrFail();
                \App\Models\SignupPackageRequest::capture($company, $plan, 'signup', $federal ?: null, $extraSlots);
            }

            if (\App\Services\ProspectiveSubscriptionPolicy::available()) \App\Services\TrialSubscriptionService::ensureSelectedTrial($company->id,'pos',$selectedPlan->id, true);
            else $this->startTrial($company->id, 'pos');

            return $user;
        });
        $request->session()->forget(\App\Services\AgentReferralService::SESSION_KEY);

        Auth::guard('pos')->login($user);

        // Keep the visitor's add-on quote ready for the real authenticated
        // purchase box. A trial/Starter account cannot buy yet; once Business+
        // is active, billing() intersects this with the live purchasable list.
        $requestedAddonQuote = \App\Services\PosAddonService::quoteForPlan(
            (array) $request->input('requested_addons', []),
            (string) $request->input('requested_addon_cycle', 'annual'),
            $selectedPlan
        );
        if (!empty($requestedAddonQuote['codes'])) {
            $request->session()->put(\App\Services\PosAddonService::SIGNUP_SESSION_KEY, [
                'codes' => $requestedAddonQuote['codes'],
                'cycle' => $requestedAddonQuote['cycle'],
            ]);
        } else {
            $request->session()->forget(\App\Services\PosAddonService::SIGNUP_SESSION_KEY);
        }

        return $hasSignupBundle ? redirect()->route('pos.package-checkout') : $this->redirectToPortal($user);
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

    /**
     * Post-login home for a POS staff account, by pos_role.
     *
     * Every confined role signs in on the same /pos/login URL and is then held
     * inside its own portal by the PosAuth middleware, so login must land it
     * exactly there. POS admin/cashier never see those accounts.
     */
    private function portalPathFor(?\Illuminate\Contracts\Auth\Authenticatable $user): string
    {
        return match ($user->pos_role ?? null) {
            // Read-only Archive Portal.
            'archive_viewer' => '/pos/archive',
            // Read-only Local Bills Portal.
            'local_viewer'   => '/pos/local-bills',
            // Kitchen Display (P5, F4).
            'pos_kitchen'    => '/pos/restaurant/kds',
            // Rider portal — today's own deliveries only (Jul 2026).
            'pos_rider'      => '/pos/rider',
            // Delivery Manager board (owner, 20 Jul 2026).
            'pos_delivery'   => '/pos/deliveries',
            // Waiter Tablet (P7, F6).
            'pos_waiter'     => '/pos/waiter',
            // POS UNIFICATION: every other POS user (restaurant or retail) bills
            // on the single universal sale screen; restaurant behavior is driven
            // by features. Hotel / Guest House with rooms ON lands on the desk.
            default          => \App\Services\HotelShell::postLoginPath($user),
        };
    }

    /**
     * Keep every post-login redirect relative. The development preview reaches
     * Laravel through a local HTTP bridge while production forces HTTPS URLs;
     * an absolute forced-HTTPS redirect would otherwise send the browser to
     * TLS on the local PHP server port after a successful login.
     */
    private function redirectToPortal(?\Illuminate\Contracts\Auth\Authenticatable $user): \Illuminate\Http\RedirectResponse
    {
        return redirect()->away($this->portalPathFor($user));
    }

    public function logout(Request $request)
    {
        // Staff Hazri (owner batch, 26 Jul 2026): logout par is user ki SAB
        // khuli session rows band karo (multi-tab/stale rows bhi) — report
        // mein "Logout" waqt sahi dikhe. Failure kabhi logout na roke.
        try {
            $u = Auth::guard('pos')->user();
            if ($u) {
                // Task 705: agar station khufia identity-switch mein hai to
                // asal (original) local cashier hi ja raha hai — USI ki rows
                // band karo. Current PRA counterpart ki rows ko haath na lagao:
                // woh doosre PC par apne asli login se kaam kar raha ho sakta hai.
                // Task 1157: pos_hazri_user_id (set at real login, never at a
                // switch login) is the authoritative owner of this station's
                // hazri row — first priority. pos_identity_original_id stays as
                // a legacy fallback for sessions created before this key was
                // introduced. This order also fixes forward-after-reverse: when
                // local→PRA switch sets pos_identity_original_id = local->id,
                // pos_hazri_user_id = pra->id (real login) still wins.
                $hazriUserId = (int) (session('pos_hazri_user_id') ?: session('pos_identity_original_id') ?: $u->id);
                \Illuminate\Support\Facades\DB::table('pos_user_sessions')
                    ->where('user_id', $hazriUserId)
                    ->whereNull('logout_at')
                    ->update(['logout_at' => now(), 'last_activity_at' => now(), 'updated_at' => now()]);
            }
        } catch (\Throwable $e) {
            // Table not migrated yet — ignore.
        }

        Auth::guard('pos')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/pos');
    }
}
