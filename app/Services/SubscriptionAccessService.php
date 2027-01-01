<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Subscription;
use App\Models\Invoice;
use Carbon\Carbon;

/**
 * Decides whether a company is allowed to perform billable actions
 * (creating invoices, products, users, terminals).
 *
 * Logic order (first match wins):
 *   1. override_type = lifetime          -> ALLOW
 *   2. override_type = usage_free        -> ALLOW until invoice_count >= free_invoice_limit
 *   3. override_type = temporary | grace -> ALLOW while now < override_until
 *   4. ELSE                              -> normal subscription check (active + not expired)
 *
 * Returns: ['allowed' => bool, 'reason' => string, 'override' => string|null]
 */
class SubscriptionAccessService
{
    /**
     * Map the English denial reasons produced by hasAccess() to the viewer's
     * locale (pos.tl_reason_* keys). The service keeps returning English
     * (admin panels / logs rely on it); customer-facing surfaces call this.
     * Unknown strings fall through untranslated rather than breaking.
     */
    public static function localizedLockReason(string $reason): string
    {
        $m = [];
        return match (true) {
            str_starts_with($reason, 'No active subscription') => __('pos.tl_reason_no_sub'),
            str_starts_with($reason, 'Your subscription is inactive') => __('pos.tl_reason_inactive'),
            str_starts_with($reason, 'Your plan has expired') => __('pos.tl_reason_expired'),
            str_starts_with($reason, 'Your free trial has expired') => __('pos.tl_reason_trial_expired'),
            str_starts_with($reason, 'Free invoice limit not configured') => __('pos.tl_reason_limit_missing'),
            preg_match('/^Free trial invoice limit reached \((\d+)\/(\d+)\)/', $reason, $m) === 1 => __('pos.tl_reason_trial_limit', ['used' => $m[1], 'limit' => $m[2]]),
            preg_match('/^Free invoice limit reached \((\d+)\/(\d+)\)/', $reason, $m) === 1 => __('pos.tl_reason_free_limit', ['used' => $m[1], 'limit' => $m[2]]),
            preg_match('/^Temporary invoice allowance reached \((\d+)\/(\d+)\)/', $reason, $m) === 1 => __('pos.tl_reason_temp_limit', ['used' => $m[1], 'limit' => $m[2]]),
            // PlanLimitService quota reasons (monthly bill + team-account caps)
            preg_match('/^Monthly bill limit reached \((\d+)\/(\d+) bills this month on the (.+) plan\)/', $reason, $m) === 1 => __('pos.tl_reason_monthly_plan', ['used' => $m[1], 'limit' => $m[2], 'plan' => $m[3]]),
            preg_match('/^Monthly bill limit reached \((\d+)\/(\d+) this month\)/', $reason, $m) === 1 => __('pos.tl_reason_monthly_admin', ['used' => $m[1], 'limit' => $m[2]]),
            preg_match('/^Team account limit reached \((\d+)\/(\d+) on the (.+) plan\)/', $reason, $m) === 1 => __('pos.tl_reason_team_plan', ['used' => $m[1], 'limit' => $m[2], 'plan' => $m[3]]),
            preg_match('/^Team account limit reached \((\d+)\/(\d+)\)/', $reason, $m) === 1 => __('pos.tl_reason_team_admin', ['used' => $m[1], 'limit' => $m[2]]),
            // Branch quota (Task 1347): plan limit vs admin override — the POS
            // Branches page shows this to the shop owner, so it must localize.
            preg_match('/^Branch limit reached \((\d+)\/(\d+)\)\. Please contact admin/', $reason, $m) === 1 => __('pos.tl_reason_branch_admin', ['used' => $m[1], 'limit' => $m[2]]),
            // PRA POS: package ki branches khatam — agli branch paid add-on hai.
            preg_match('/^Branch limit reached \((\d+)\/(\d+)\)\. Buy an extra branch/', $reason, $m) === 1 => __('pos.tl_reason_branch_addon', ['used' => $m[1], 'limit' => $m[2], 'price' => number_format(\App\Services\BranchAddonService::PRICE_PER_YEAR)]),
            preg_match('/^Branch limit reached \((\d+)\/(\d+)\)/', $reason, $m) === 1 => __('pos.tl_reason_branch_plan', ['used' => $m[1], 'limit' => $m[2]]),
            default => $reason,
        };
    }

    public static function hasAccess(Company $company, bool $existingHospitalBill = false, ?Subscription $lockedSubscription = null): array
    {
        $subscription = $lockedSubscription ?? Subscription::where('company_id', $company->id)
            ->where('active', true)
            ->orderByDesc('id')
            ->first();

        // No subscription at all — fail closed (matches existing onboarding flow that requires a plan)
        if (!$subscription) {
            return ['allowed' => false, 'reason' => 'No active subscription. Please subscribe to a plan.', 'override' => null];
        }

        // Settling an existing hospital invoice consumes no new bill quota.
        // Expiry, missing subscriptions and other access restrictions still apply.
        $existingHospitalBill = $existingHospitalBill && $company->isHospitalCollectionPilot();
        if ($subscription->hasLifecycleSnapshot() && !ProspectiveSubscriptionPolicy::snapshot($subscription)) return ['allowed'=>false,'reason'=>'Subscription policy evidence requires review.','override'=>null];
        $type = $subscription->override_type ?? 'none';

        // 1. Lifetime
        if ($type === 'lifetime') {
            return ['allowed' => true, 'reason' => 'Lifetime free access.', 'override' => 'lifetime'];
        }

        // 2. Usage-free (cap by invoice count; NULL limit = unlimited free invoices)
        if ($type === 'usage_free') {
            if ($subscription->free_invoice_limit === null) {
                return ['allowed' => true, 'reason' => 'Unlimited free invoices.', 'override' => 'usage_free'];
            }
            $limit = (int) $subscription->free_invoice_limit;
            if ($limit <= 0) {
                return ['allowed' => false, 'reason' => 'Free invoice limit not configured.', 'override' => 'usage_free'];
            }
            $count = self::billableCount($company);
            if (!$existingHospitalBill && $count >= $limit) {
                return [
                    'allowed' => false,
                    'reason' => "Free invoice limit reached ({$count}/{$limit}). Please upgrade your plan.",
                    'override' => 'usage_free',
                ];
            }
            return [
                'allowed' => true,
                'reason' => "Usage-free: {$count}/{$limit} invoices used.",
                'override' => 'usage_free',
            ];
        }

        // 3. Temporary / grace
        if (in_array($type, ['temporary', 'grace'], true)) {
            $until = $subscription->override_until ? Carbon::parse($subscription->override_until) : null;
            if ($until && $until->isFuture()) {
                $until = $subscription->overrideDisplayDate();
                // Optional invoice allowance on temporary grants: only bills created
                // AFTER the grant count, so old history never eats the allowance.
                if ($subscription->free_invoice_limit !== null) {
                    $limit = (int) $subscription->free_invoice_limit;
                    $used = self::billableCount($company, $subscription->override_granted_at);
                    if (!$existingHospitalBill && $limit > 0 && $used >= $limit) {
                        return [
                            'allowed' => false,
                            'reason' => "Temporary invoice allowance reached ({$used}/{$limit}). Please subscribe to a plan.",
                            'override' => $type,
                        ];
                    }
                    return [
                        'allowed' => true,
                        'reason' => ucfirst($type) . " access until {$until->format('Y-m-d')} ({$used}/{$limit} invoices used).",
                        'override' => $type,
                    ];
                }
                return [
                    'allowed' => true,
                    'reason' => ucfirst($type) . " access until {$until->format('Y-m-d')}.",
                    'override' => $type,
                ];
            }
            // Override expired — fall through to normal subscription check below
        }

        // 4. Normal subscription check
        if (!$subscription->active) {
            return ['allowed' => false, 'reason' => 'Your subscription is inactive. Contact admin.', 'override' => null];
        }

        if ($policy=ProspectiveSubscriptionPolicy::display($subscription)) {
            return ['allowed'=>$policy['phase']!=='expired','reason'=>$policy['phase']==='expired'?'Your plan has expired. New billing is locked; history and receipts remain available.':'Prospective '.$policy['phase'].' access.','override'=>null];
        }

        if ($subscription->end_date && Carbon::parse($subscription->end_date)->isPast()) {
            return ['allowed' => false, 'reason' => 'Your plan has expired. Contact admin.', 'override' => null];
        }

        if ($subscription->isTrialExpired()) {
            return ['allowed' => false, 'reason' => 'Your free trial has expired. Please subscribe to a plan.', 'override' => null];
        }

        // Fail closed on a bare subscription row: no plan, no end date, no trial.
        // Such rows exist only as carriers for overrides (e.g. the payment-proof
        // instant-access grant). Without an active override they grant NOTHING —
        // otherwise a plan-less row would mean unlimited free access forever.
        if (!$subscription->pricing_plan_id && !$subscription->end_date && !$subscription->trial_ends_at) {
            return ['allowed' => false, 'reason' => 'No active subscription. Please subscribe to a plan.', 'override' => null];
        }

        // Free-trial invoice cap: days OR bills, whichever comes first. The
        // Trial plan row owns the bill number; -1 / 0 = no cap, only the day
        // limit (PRA POS runs uncapped since Aug 2026 — owner's call: a shop
        // that cannot bill freely never converts). DI / FBR POS keep theirs.
        $plan = $subscription->entitlementPlan();
        if ($plan && $plan->is_trial) {
            $limit = (int) ($plan->invoice_limit ?? 0);
            if ($limit > 0) {
                $count = self::billableCount($company);
                if (!$existingHospitalBill && $count >= $limit) {
                    return [
                        'allowed' => false,
                        'reason' => "Free trial invoice limit reached ({$count}/{$limit}). Please subscribe to a plan.",
                        'override' => null,
                    ];
                }
            }
        }

        return ['allowed' => true, 'reason' => 'Active subscription.', 'override' => null];
    }

    /**
     * Lightweight trial summary used by the in-app reminder banner and the
     * email reminder command. Returns null when the company is NOT on an
     * active, still-allowed trial (locked / paid companies are handled by the
     * lock modal instead).
     *
     * @return array{on_trial: bool, days_left: ?int, invoices_left: ?int}|null
     */
    public static function trialStatus(Company $company): ?array
    {
        $subscription = Subscription::where('company_id', $company->id)
            ->where('active', true)
            ->orderByDesc('id')
            ->first();

        if (!$subscription) {
            return null;
        }

        $plan = $subscription->entitlementPlan();
        if (!$plan || !$plan->is_trial) {
            return null;
        }

        // An active admin override (lifetime / temporary / legacy grant) supersedes
        // the trial — no trial-ending banners or reminder emails while it's in force.
        if ($subscription->hasActiveOverride()) {
            return null;
        }

        // Already blocked? The lock modal owns the messaging — skip the reminder.
        $access = self::hasAccess($company);
        if (!($access['allowed'] ?? false)) {
            return null;
        }

        $daysLeft = null;
        $trialUntil = $subscription->trial_ends_at;
        if ($subscription->hasLifecycleSnapshot()) {
            $policyView = ProspectiveSubscriptionPolicy::display($subscription);
            $trialUntil = ($policyView['phase'] ?? null) === 'trial'
                ? Carbon::parse($policyView['trial_ends_at'])->setTimezone(config('app.timezone')) : null;
        }
        if ($trialUntil) {
            // Calendar-day diff (same formula as paidEndingReminder):
            // expiring later TODAY = 0 days left → banner says "ends today".
            $daysLeft = $trialUntil->isFuture()
                ? (int) now()->startOfDay()->diffInDays($trialUntil->copy()->startOfDay())
                : 0;
        }

        $invoicesLeft = null;
        $limit = (int) ($plan->invoice_limit ?? 0);
        if ($limit > 0) {
            $invoicesLeft = max(0, $limit - self::billableCount($company));
        }

        return [
            'on_trial' => true,
            'days_left' => $daysLeft,
            'invoices_left' => $invoicesLeft,
        ];
    }

    /**
     * Reminder data for an active TEMPORARY (or legacy grace) override:
     * how long the granted free access lasts and how many invoices remain.
     * Lifetime overrides return null (no banner — permanent access).
     * Returns null once hasAccess() denies (the lock modal owns messaging then).
     */
    /**
     * Paid (non-trial, non-override) subscription ending within 2 days.
     * Owner request (1 Aug 2026): warn 2 days ahead so shops renew in time.
     * Returns null unless an active standard subscription's end_date is
     * today..+2 days.
     */
    public static function paidEndingReminder(Company $company): ?array
    {
        $subscription = Subscription::where('company_id', $company->id)
            ->where('active', true)
            ->orderByDesc('id')
            ->first();

        if (!$subscription
            || $subscription->override_type !== 'none'
            || !$subscription->end_date
            || !$subscription->entitlementPlan()
            || $subscription->entitlementPlan()->is_trial) {
            return null;
        }

        $end = Carbon::parse($subscription->end_date)->endOfDay();
        if ($end->isPast()) {
            return null;
        }

        $daysLeft = (int) now()->startOfDay()->diffInDays($end->copy()->startOfDay());
        if ($daysLeft > 2) {
            return null;
        }

        return [
            'until' => $end->format('Y-m-d'),
            'days_left' => $daysLeft,
        ];
    }

    public static function overrideReminder(Company $company): ?array
    {
        $subscription = Subscription::where('company_id', $company->id)
            ->where('active', true)
            ->orderByDesc('id')
            ->first();

        if (!$subscription || !in_array($subscription->override_type, ['temporary', 'grace'], true)) {
            return null;
        }

        $until = $subscription->override_until;
        if (!$until || !$until->isFuture()) {
            return null;
        }

        $access = self::hasAccess($company);
        if (!($access['allowed'] ?? false)) {
            return null;
        }

        // Calendar-day diff (same formula as paidEndingReminder):
        // expiring later TODAY = 0 days left → banner says "ends today".
        $until = $subscription->overrideDisplayDate();
        $daysLeft = (int) now()->startOfDay()->diffInDays($until->copy()->startOfDay());

        $invoicesLeft = null;
        if ($subscription->free_invoice_limit !== null) {
            $invoicesLeft = max(0, (int) $subscription->free_invoice_limit - self::billableCount($company, $subscription->override_granted_at));
        }

        return [
            'until' => $until->format('Y-m-d'),
            'days_left' => $daysLeft,
            'invoices_left' => $invoicesLeft,
            ...($subscription->override_type === 'temporary' ? [
                'full_day' => $until->lt($subscription->override_until),
                'cutoff_pkt' => $subscription->override_until->copy()->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'),
            ] : []),
            'type' => $subscription->override_type,
        ];
    }

    /**
     * Count a company's billable documents by product type.
     * DI uses the invoices table; PRA POS uses pos_transactions;
     * FBR POS uses its own fbr_pos_transactions table.
     */
    protected static function billableCount(Company $company, $since = null): int
    {
        // FBR POS bills live in their own table (fbr_pos_transactions).
        if ($company->isHospitalCollectionPilot()) {
            return \Illuminate\Support\Facades\DB::table('hospital_invoices')
                ->where('company_id', $company->id)
                ->when($since, fn ($q) => $q->where('created_at', '>=', $since))->count();
        }
        if ($company->isSchoolFeePilot()) {
            return \Illuminate\Support\Facades\DB::table('school_fee_receipts')
                ->where('company_id', $company->id)
                ->when($since, fn ($q) => $q->where('created_at', '>=', $since))->count();
        }
        if ($company->product_type === 'fbrpos') {
            return \App\Models\FbrPosTransaction::where('company_id', $company->id)
                ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
                ->count();
        }

        // PRA POS bills live in pos_transactions (archived rows hidden by a global scope).
        if ($company->product_type === 'pos') {
            return \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
                ->where('company_id', $company->id)
                ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
                ->count();
        }

        // Nest ERPS counts through its VERTICAL's own registry entry (Task
        // 1568). Without this arm an ERPS company would be measured by the
        // Digital Invoice fallback below — a table it never writes to, so a
        // usage-capped grant would read 0 forever and never expire.
        if (\App\Support\NestErps::isProductType($company->product_type)) {
            return \App\Support\NestErps::billableCount($company, $since);
        }

        // Digital Invoice uses the invoices table. Since the Sep 2026 package
        // restructure only invoices that REACHED FBR are billable — drafts and
        // failed submissions never eat a grant allowance or a trial.
        return PlanLimitService::countedInvoices($company->id, $since);
    }

    /**
     * Grant-status reconciliation. When a DATE-based grant (temporary / grace)
     * has passed its override_until, the company that was unlocked by that grant
     * must fall back to 'pending' (view-only) — mirroring a freshly registered
     * company — and the spent grant is cleared so it can never re-trigger nor
     * fight a later manual re-approval.
     *
     * NOT touched here:
     *   - lifetime  : never expires.
     *   - usage_free: capped by invoice count (handled in hasAccess), not by date.
     *   - suspended / rejected companies: left exactly as an admin set them.
     *   - companies that have SINCE gained valid access (paid plan / lifetime):
     *     confirmed via hasAccess() so a paying customer is never locked out.
     *
     * Idempotent — safe to call on every admin list load and from the daily job.
     *
     * @return int number of companies flipped back to pending
     */
    public static function reconcileExpiredGrants(): int
    {
        // Every subscription whose DATE-based grant (temporary / grace) has lapsed.
        $expired = fn () => Subscription::whereIn('override_type', ['temporary', 'grace'])
            ->whereNotNull('override_until')
            ->where('override_until', '<', now());

        $companyIds = $expired()->where('active', true)->distinct()->pluck('company_id');

        $flipped = 0;
        if ($companyIds->isNotEmpty()) {
            $companies = Company::whereIn('id', $companyIds)
                ->where('company_status', 'active')
                ->whereNotIn('status', ['suspended', 'rejected'])
                ->get();

            foreach ($companies as $company) {
                // A company that has SINCE gained valid access (paid plan, active
                // trial, lifetime) keeps working — only lock those whose effective
                // access is now gone.
                if (self::hasAccess($company)['allowed'] ?? false) {
                    continue;
                }
                $company->update(['status' => 'pending', 'company_status' => 'pending']);
                $flipped++;
            }
        }

        // Clear EVERY spent grant — flipped, still-valid, or suspended alike — so
        // it is never re-scanned and a stale expired grant can never silently
        // demote a company whose paid plan lapses later. hasAccess() already
        // treats an expired temporary/grace grant identically to 'none', so this
        // clears no access that still mattered.
        $clear = ['override_type' => 'none', 'override_until' => null, 'override_granted_at' => null, 'free_invoice_limit' => null];
        if (\Illuminate\Support\Facades\Schema::hasColumn('subscriptions', 'temporary_grant_basis')) {
            $clear['temporary_grant_basis'] = null;
        }
        $expired()->update($clear);

        return $flipped;
    }
}
