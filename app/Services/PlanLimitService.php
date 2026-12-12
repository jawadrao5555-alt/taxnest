<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\Invoice;
use App\Models\User;
use App\Models\Branch;

class PlanLimitService
{
    public static function getActiveSubscription(int $companyId): ?Subscription
    {
        return Subscription::where('company_id', $companyId)
            ->where('active', true)
            ->with('pricingPlan')
            ->first();
    }

    /**
     * A free-access grant waives payment, not its package's numeric limits.
     *
     * There is one deliberate historical escape hatch: grants carried by a
     * Trial row or a plan-less row have no real package to read. Those remain
     * fully open, matching PosFeatureService::planAllows(), so existing partner
     * and payment-proof grants do not lose access overnight.
     */
    public static function grantWaivesPackageLimits(?Subscription $subscription): bool
    {
        if (!$subscription || !$subscription->hasActiveOverride()) {
            return false;
        }

        $plan = $subscription->entitlementPlan();

        return (!$subscription->hasLifecycleSnapshot()) && (!$plan || (bool) $plan->is_trial);
    }

    /**
     * DI invoices that actually consume quota (Sep 2026 package restructure).
     *
     * Only an invoice that REACHED FBR counts. Drafts, validation failures and
     * failed submissions are free, so a shop can type, test and retry without
     * paying for it. 'production' is today's success status; 'submitted' is
     * legacy data from the older submission path and was a real submission too.
     */
    public const COUNTED_FBR_STATUSES = ['production', 'submitted'];

    /** Per-process probe: invoices.submitted_at can be missing on drifted prod boxes. */
    protected static ?bool $invoiceSubmittedAtColumn = null;

    protected static function invoiceSubmittedAtColumnExists(): bool
    {
        return self::$invoiceSubmittedAtColumn ??= \Illuminate\Support\Facades\Schema::hasColumn('invoices', 'submitted_at');
    }

    /** Tests rebuild the invoices table between cases; the probe must follow. */
    public static function forgetSchemaProbe(): void
    {
        self::$invoiceSubmittedAtColumn = null;
    }

    /**
     * Count DI invoices that consumed quota, optionally inside a window.
     * The window follows the SUBMISSION timestamp — a draft typed last month
     * and pushed to FBR today belongs to today's quota month.
     */
    public static function countedInvoices(int $companyId, $from = null, $to = null): int
    {
        $query = Invoice::withoutGlobalScope(\App\Models\Scopes\CompanyScope::class)
            ->where('company_id', $companyId)
            ->whereIn('fbr_status', self::COUNTED_FBR_STATUSES);

        $stamp = self::invoiceSubmittedAtColumnExists() ? 'COALESCE(submitted_at, created_at)' : 'created_at';

        if ($from) {
            $query->whereRaw("{$stamp} >= ?", [$from]);
        }
        if ($to) {
            $query->whereRaw("{$stamp} <= ?", [$to]);
        }

        return $query->count();
    }

    /** Counted invoices inside the CURRENT calendar month (same basis as POS). */
    public static function monthlyInvoiceCount(int $companyId): int
    {
        return self::countedInvoices($companyId, ProspectiveQuotaRetention::monthStart($companyId), now()->endOfMonth());
    }

    /** Human date the monthly quota rolls over on. */
    public static function quotaResetsOn(): string
    {
        return now()->startOfMonth()->addMonth()->format('d M Y');
    }

    /**
     * DI invoice quota — PER CALENDAR MONTH since the Sep 2026 restructure
     * (it used to be a lifetime count, which handed a renewing shop zero
     * invoices). A numeric admin override is read as invoices/month too,
     * exactly like the POS override.
     */
    public static function canCreateInvoice(int $companyId): array
    {
        $company = \App\Models\Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return ['allowed' => true, 'internal' => true];
        }

        if ($company && $company->invoice_limit_override !== null) {
            if ((int) $company->invoice_limit_override === -1) {
                return ['allowed' => true, 'unlimited' => true];
            }
            $count = self::monthlyInvoiceCount($companyId);
            $limit = (int) $company->invoice_limit_override;
            if ($count >= $limit) {
                $resets = self::quotaResetsOn();
                return ['allowed' => false, 'reason' => "Monthly invoice limit reached ({$count}/{$limit}). Quota resets on {$resets}. Please contact admin."];
            }
            return ['allowed' => true, 'remaining' => $limit - $count];
        }

        $sub = self::getActiveSubscription($companyId);

        if (self::grantWaivesPackageLimits($sub)) {
            return ['allowed' => true, 'unlimited' => true, 'blanket_grant' => true];
        }

        if (!$sub) {
            return ['allowed' => false, 'reason' => 'No active subscription. Please subscribe to a plan.'];
        }

        if ($sub->isExpired() && !$sub->isTrialActive()) {
            return ['allowed' => false, 'reason' => 'Your subscription has expired. Please renew your plan.'];
        }

        if ($sub->entitlementPlan()->is_trial && $sub->isTrialExpired()) {
            return ['allowed' => false, 'reason' => 'Your free trial has expired. Please subscribe to a plan.'];
        }

        $limit = $sub->entitlementPlan()->invoice_limit;
        if ($limit === -1) {
            return ['allowed' => true];
        }

        $count = self::monthlyInvoiceCount($companyId);
        if ($count >= $limit) {
            $resets = self::quotaResetsOn();
            return ['allowed' => false, 'reason' => "Monthly invoice limit reached ({$count}/{$limit}). Quota resets on {$resets}. Please upgrade your plan."];
        }

        return ['allowed' => true, 'remaining' => $limit - $count];
    }

    /**
     * PRA POS monthly bill quota (package restructure, Jul 2026).
     *
     * Plans store invoice_limit as bills-per-CALENDAR-MONTH for POS:
     *   Starter 500 / Business 2000 / Pro -1 (unlimited).
     *
     * Counted: FINAL bills only — status='completed' and invoice_mode != 'local'
     * (deliberate provisionals don't consume quota until promoted to PRA).
     * Archived rows still count (they were real sales this month).
     * Trial plans are excluded — the 20-bill total trial cap lives in
     * SubscriptionAccessService::hasAccess and stays untouched.
     */
    public static function canCreatePosBill(int $companyId): array
    {
        $company = \App\Models\Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return ['allowed' => true, 'internal' => true];
        }

        $monthlyCount = function () use ($companyId): int {
            $liveQuery = \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
                ->where('company_id', $companyId)
                ->where('status', 'completed')
                ->where(function ($q) {
                    $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', 'local');
                })
                ->whereBetween('created_at', [ProspectiveQuotaRetention::monthStart($companyId), now()->endOfMonth()]);
            // Returns/credit notes (Task 570) never consume bill quota — they
            // reverse a sale that already paid for its slot.
            if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'transaction_type')) {
                $liveQuery->where(function ($q) {
                    $q->whereNull('transaction_type')->orWhere('transaction_type', '!=', 'return');
                });
            }
            $live = $liveQuery->count();
            if (ProspectiveQuotaRetention::policy($companyId)) {
                return $live + ProspectiveQuotaRetention::deletedCount($companyId);
            }

            // Reporting-OFF finals hard-deleted by the day-close DELETE policy would
            // otherwise vanish from this count (quota bypass) — add back the counts
            // persisted on that month's day-close reports. try/catch: column may not
            // exist yet on a prod box mid-deploy (schema-drift self-heal pattern).
            $deletedFinals = 0;
            try {
                $deletedFinals = (int) \App\Models\PosDayCloseReport::where('company_id', $companyId)
                    ->where('report_date', '>=', now()->startOfMonth()->toDateString())
                    ->where('report_date', '<', now()->startOfMonth()->addMonth()->toDateString())
                    ->sum('deleted_final_count');
            } catch (\Throwable $e) {
                // column missing pre-migration — quota falls back to live count only
            }

            // Same contract for the Customize POS → Local Billing "clear archived
            // local bills" action (Task 1358): it hard-deletes ARCHIVED
            // reporting-OFF finals, which ARE part of the live count above
            // (archived rows still count). Without this add-back, clearing would
            // hand the shop free bill quota. Table/Schema-guarded for prod drift.
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('pos_local_series_resets')) {
                    $deletedFinals += (int) \App\Models\PosLocalSeriesReset::where('company_id', $companyId)
                        ->where('reset_date', '>=', now()->startOfMonth()->toDateString())
                        ->where('reset_date', '<', now()->startOfMonth()->addMonth()->toDateString())
                        ->sum('deleted_final_count');
                }
            } catch (\Throwable $e) {
                // table missing pre-migration — quota falls back to the counts above
            }

            // ...and for the one-by-one admin delete on a bill page (Task 1372),
            // which hard-deletes a single quota-consuming final with no report
            // and no reset to hang a count on. pos_bill_deletions holds one row
            // per such bill, anchored on the bill's OWN created_at (sold_at) —
            // the same basis as the live count above, so a previous month's
            // delete never inflates this one. Table/Schema-guarded for prod drift.
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('pos_bill_deletions')) {
                    $deletedFinals += \App\Models\PosBillDeletion::where('company_id', $companyId)
                        ->whereBetween('sold_at', [now()->startOfMonth(), now()->endOfMonth()])
                        ->count();
                }
            } catch (\Throwable $e) {
                // table missing pre-migration — quota falls back to the counts above
            }

            return $live + $deletedFinals;
        };

        // Admin override wins (interpreted as bills/month for POS companies).
        if ($company && $company->invoice_limit_override !== null) {
            if ((int) $company->invoice_limit_override === -1) {
                return ['allowed' => true, 'unlimited' => true];
            }
            $limit = (int) $company->invoice_limit_override;
            $count = $monthlyCount();
            if ($count >= $limit) {
                return ['allowed' => false, 'reason' => "Monthly bill limit reached ({$count}/{$limit} this month). Please contact admin."];
            }
            return ['allowed' => true, 'remaining' => $limit - $count];
        }

        $sub = self::getActiveSubscription($companyId);
        if (self::grantWaivesPackageLimits($sub)) {
            return ['allowed' => true, 'unlimited' => true, 'blanket_grant' => true];
        }
        if (!$sub || !$sub->entitlementPlan()) {
            // Access/subscription gating is owned by SubscriptionAccessService —
            // don't double-block here.
            return ['allowed' => true];
        }

        $plan = $sub->entitlementPlan();
        if ($plan->is_trial) {
            return ['allowed' => true]; // trial cap handled by SubscriptionAccessService
        }

        $limit = (int) ($plan->invoice_limit ?? -1);
        if ($limit === -1 || $limit <= 0) {
            return ['allowed' => true];
        }

        $count = $monthlyCount();
        if ($count >= $limit) {
            return ['allowed' => false, 'reason' => "Monthly bill limit reached ({$count}/{$limit} bills this month on the {$plan->name} plan). Please upgrade your plan to keep billing."];
        }

        return ['allowed' => true, 'remaining' => $limit - $count];
    }

    /**
     * FBR POS monthly bill quota (strict plan mapping, Aug 2026). Counts
     * fbr_pos_transactions rows at CREATION time regardless of invoice_mode
     * (provisional 'local' rows included — the day-close/finalize sweep and
     * F10 promote then consume NO extra quota, exactly as documented on
     * finalizeFbrProvisionalsAtDayClose). Returns are never counted and are
     * never blocked (refunds must always work).
     */
    public static function canCreateFbrPosBill(int $companyId): array
    {
        $company = \App\Models\Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return ['allowed' => true, 'internal' => true];
        }

        $monthlyCount = function () use ($companyId, $company): int {
            if ($company?->isHospitalCollectionPilot()) {
                $period = [ProspectiveQuotaRetention::monthStart($companyId), now()->endOfMonth()];
                $active = \Illuminate\Support\Facades\DB::table('hospital_invoices')
                    ->where('company_id', $companyId)->whereBetween('created_at', $period)->count();
                $voided = \Illuminate\Support\Facades\Schema::hasTable('hospital_invoice_corrections')
                    ? \Illuminate\Support\Facades\DB::table('hospital_invoice_corrections')->where('company_id', $companyId)
                        ->where('action', 'void')->whereBetween('invoice_created_at', $period)->count()
                    : 0;

                return $active + $voided;
            }
            if ($company?->isSchoolFeePilot()) {
                return \Illuminate\Support\Facades\DB::table('school_fee_receipts')
                    ->where('company_id', $companyId)
                    ->whereBetween('created_at', [ProspectiveQuotaRetention::monthStart($companyId), now()->endOfMonth()])->count();
            }
            $live = FbrProspectiveQuotaRetention::liveSales($companyId, ProspectiveQuotaRetention::monthStart($companyId))->count();
            return $live + FbrProspectiveQuotaRetention::deletedCount($companyId);
        };

        // Admin override wins (interpreted as bills/month, same as PRA POS).
        if ($company && $company->invoice_limit_override !== null) {
            if ((int) $company->invoice_limit_override === -1) {
                return ['allowed' => true, 'unlimited' => true];
            }
            $limit = (int) $company->invoice_limit_override;
            $count = $monthlyCount();
            if ($count >= $limit) {
                return ['allowed' => false, 'reason' => "Monthly bill limit reached ({$count}/{$limit} this month). Please contact admin."];
            }
            return ['allowed' => true, 'remaining' => $limit - $count];
        }

        $sub = self::getActiveSubscription($companyId);
        if (self::grantWaivesPackageLimits($sub)) {
            return ['allowed' => true, 'unlimited' => true, 'blanket_grant' => true];
        }
        if (!$sub || !$sub->entitlementPlan()) {
            // Access/subscription gating is owned by SubscriptionAccessService —
            // don't double-block here.
            return ['allowed' => true];
        }

        $plan = $sub->entitlementPlan();
        if ($plan->is_trial) {
            return ['allowed' => true]; // trial cap handled by SubscriptionAccessService
        }

        $limit = (int) ($plan->invoice_limit ?? -1);
        if ($limit === -1 || $limit <= 0) {
            return ['allowed' => true];
        }

        $count = $monthlyCount();
        if ($count >= $limit) {
            return ['allowed' => false, 'reason' => "Monthly bill limit reached ({$count}/{$limit} bills this month on the {$plan->name} plan). Please upgrade your plan to keep billing."];
        }

        return ['allowed' => true, 'remaining' => $limit - $count];
    }

    /**
     * THE team-account number for a plan — one column, one answer (Task 1350).
     *
     * pricing_plans looks like it carries two candidates: user_limit (what POS
     * + FBR POS actually enforce) and max_users. Only user_limit is a POS
     * number — max_users belongs to the DI panel's plan.limit:users middleware,
     * which guards exactly one route (POST /company/users, web guard) and
     * counts differently (every user incl. owner and inactive, no company
     * override). It is deliberately NOT mirrored: copying a POS seat count into
     * it would hand DI a stricter cap than it has today.
     *
     * Everything that shows or enforces a POS team-account number goes through
     * this resolver, and scripts/plan-gate-check.php fails the deploy if the
     * comparison table ever computes its own instead.
     *
     * @return int|null  null = unlimited (NULL or any negative value)
     */
    public static function teamAccountLimit(?\App\Models\PricingPlan $plan): ?int
    {
        if (!$plan) {
            return null;
        }
        $limit = $plan->user_limit;

        return ($limit === null || (int) $limit < 0) ? null : (int) $limit;
    }

    /**
     * PRA POS team-account quota: user_limit counts active cashiers and
     * additional managers. The owner and one manager assigned to each active
     * company branch do not consume team seats. Kitchen/waiter/rider are
     * limit-exempt confined roles; read-only portal
     * accounts (local_viewer / archive_viewer) are super-admin provisioned
     * and never consume the quota. Delivery Manager IDs are also excluded.
     */
    public static function canAddPosUser(int $companyId, ?string $newRole = null, ?int $newBranchId = null): array
    {
        $company = \App\Models\Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return ['allowed' => true, 'internal' => true];
        }

        $branchSeatsReady = \Illuminate\Support\Facades\Schema::hasTable('branches')
            && \Illuminate\Support\Facades\Schema::hasColumn('users', 'default_branch_id');
        $team = User::where('company_id', $companyId)->where('is_active', true)
            ->whereIn('pos_role', ['pos_manager', 'pos_cashier'])
            ->orderBy('id')->get($branchSeatsReady ? ['id', 'pos_role', 'default_branch_id'] : ['id', 'pos_role']);
        // One active, branch-assigned manager per real branch is included with
        // that branch. A second manager there consumes a regular team seat.
        // Legacy managers without a branch remain regular team accounts.
        $realBranches = $branchSeatsReady ? \Illuminate\Support\Facades\DB::table('branches')->where('company_id', $companyId)
            ->where(function ($q) { $q->where('is_active', true)->orWhereNull('is_active'); })
            ->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $included = [];
        $count = 0;
        foreach ($team as $member) {
            $branch = (int) $member->default_branch_id;
            if ($member->pos_role === 'pos_manager' && $branch
                && in_array($branch, $realBranches, true) && !isset($included[$branch])) {
                $included[$branch] = true;
                continue;
            }
            $count++;
        }
        $includedManager = $newRole === 'pos_manager' && $newBranchId
            && in_array($newBranchId, $realBranches, true) && !isset($included[$newBranchId]);
        if ($includedManager) return ['allowed' => true, 'branch_manager_included' => true];

        if ($company && $company->user_limit_override !== null) {
            if ((int) $company->user_limit_override === -1) {
                return ['allowed' => true, 'unlimited' => true];
            }
            $limit = (int) $company->user_limit_override;
            if ($count >= $limit) {
                return ['allowed' => false, 'reason' => "Team account limit reached ({$count}/{$limit}). Please contact admin."];
            }
            return ['allowed' => true, 'remaining' => $limit - $count];
        }

        $sub = self::getActiveSubscription($companyId);
        if (self::grantWaivesPackageLimits($sub)) {
            return ['allowed' => true, 'unlimited' => true, 'blanket_grant' => true];
        }
        if (!$sub || !$sub->entitlementPlan()) {
            return ['allowed' => true];
        }

        $limit = self::teamAccountLimit($sub->entitlementPlan());
        if ($limit === null) {
            return ['allowed' => true];
        }

        if ($count >= (int) $limit) {
            return ['allowed' => false, 'reason' => "Team account limit reached ({$count}/{$limit} on the {$sub->entitlementPlan()->name} plan). Please upgrade your plan to add more accounts."];
        }

        return ['allowed' => true, 'remaining' => (int) $limit - $count];
    }

    public static function canAddUser(int $companyId): array
    {
        $company = \App\Models\Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return ['allowed' => true, 'internal' => true];
        }

        if ($company && $company->user_limit_override !== null) {
            if ($company->user_limit_override === -1) {
                return ['allowed' => true, 'unlimited' => true];
            }
            $count = User::where('company_id', $companyId)->where('is_active', true)->count();
            $limit = $company->user_limit_override;
            if ($count >= $limit) {
                return ['allowed' => false, 'reason' => "User limit reached ({$count}/{$limit}). Please contact admin."];
            }
            return ['allowed' => true, 'remaining' => $limit - $count];
        }

        $sub = self::getActiveSubscription($companyId);

        if (self::grantWaivesPackageLimits($sub)) {
            return ['allowed' => true, 'unlimited' => true, 'blanket_grant' => true];
        }

        if (!$sub) {
            return ['allowed' => false, 'reason' => 'No active subscription.'];
        }

        $limit = $sub->entitlementPlan()?->user_limit;
        if ($limit === null || $limit === -1) {
            return ['allowed' => true];
        }

        $count = User::where('company_id', $companyId)->where('is_active', true)->count();
        if ($count >= $limit) {
            return ['allowed' => false, 'reason' => "User limit reached ({$count}/{$limit}). Please upgrade your plan."];
        }

        return ['allowed' => true, 'remaining' => $limit - $count];
    }

    /**
     * FBR POS counter (terminal) quota — active FbrPosTerminal rows vs plan
     * max_terminals. The plan.limit:terminals route middleware guards CREATE;
     * this covers the REACTIVATION path (toggle), which would otherwise
     * bypass the cap via deactivate → create → reactivate.
     * NULL / negative limit = unlimited (platform convention).
     */
    public static function canAddFbrTerminal(int $companyId): array
    {
        $company = \App\Models\Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return ['allowed' => true, 'internal' => true];
        }

        $sub = self::getActiveSubscription($companyId);
        if (!$sub || !$sub->entitlementPlan()) {
            return ['allowed' => true];
        }
        if (self::grantWaivesPackageLimits($sub)) {
            return ['allowed' => true, 'unlimited' => true, 'blanket_grant' => true];
        }

        $limit = $sub->entitlementPlan()->max_terminals;
        if ($limit === null || (int) $limit < 0) {
            return ['allowed' => true];
        }

        $count = \App\Models\FbrPosTerminal::where('company_id', $companyId)
            ->where('is_active', true)->count();
        if ($count >= (int) $limit) {
            return ['allowed' => false, 'reason' => "Counter limit reached ({$count}/{$limit}). Please upgrade your package."];
        }
        return ['allowed' => true, 'remaining' => (int) $limit - $count];
    }

    public static function canAddBranch(int $companyId): array
    {
        $company = \App\Models\Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return ['allowed' => true, 'internal' => true];
        }

        if ($company && $company->branch_limit_override !== null) {
            if ($company->branch_limit_override === -1) {
                return ['allowed' => true, 'unlimited' => true];
            }
            $count = Branch::where('company_id', $companyId)->count();
            $limit = $company->branch_limit_override;
            if ($count >= $limit) {
                return ['allowed' => false, 'reason' => "Branch limit reached ({$count}/{$limit}). Please contact admin."];
            }
            return ['allowed' => true, 'remaining' => $limit - $count];
        }

        $sub = self::getActiveSubscription($companyId);

        if (self::grantWaivesPackageLimits($sub)) {
            return ['allowed' => true, 'unlimited' => true, 'blanket_grant' => true];
        }

        if (!$sub) {
            return ['allowed' => false, 'reason' => 'No active subscription.'];
        }

        $included = $sub->entitlementPlan()?->branch_limit;
        if ($included === null || $included === -1) {
            return ['allowed' => true];
        }

        // Paid extra-branch slots (Rs 10,000/branch/year add-on, Aug 2026) ride
        // ON TOP of the branches the package already includes. Admin override
        // above still wins outright; internal accounts never get here.
        //
        // applicableSlots(), NOT slots(): this method also gates FBR POS / DI
        // companies, and the add-on is PRA-POS-only — a stored slot count must
        // never widen a limit it was never sold for.
        $slots = \App\Services\BranchAddonService::applicableSlots($company, $sub);
        $limit = (int) $included + $slots;

        $count = Branch::where('company_id', $companyId)->count();
        if ($count >= $limit) {
            // PRA POS shops can buy their way past this — point them at the
            // add-on instead of a package upgrade (own localized string).
            $reason = \App\Services\BranchAddonService::supportsPlan($sub->entitlementPlan())
                ? "Branch limit reached ({$count}/{$limit}). Buy an extra branch to add more."
                : "Branch limit reached ({$count}/{$limit}). Please upgrade your plan.";

            return [
                'allowed' => false,
                'reason' => $reason,
                'included' => (int) $included,
                'slots' => $slots,
            ];
        }

        return [
            'allowed' => true,
            'remaining' => $limit - $count,
            'included' => (int) $included,
            'slots' => $slots,
        ];
    }

    /**
     * Remaining product-creation allowance for bulk import (Task: Excel import
     * must not blow past the plan's product cap). Mirrors CheckPlanLimit's
     * 'products'/'pos_products' semantics exactly:
     *   - lifetime/temporary/grace overrides → unlimited (middleware bypass)
     *   - no active subscription / no plan   → unlimited (middleware passes)
     *   - max_products NULL or negative      → unlimited (-1 convention)
     *   - else limit − current ACTIVE count (floored at 0)
     * $catalog: 'pos' counts pos_products, 'fbr' counts products.
     * Returns null = unlimited, otherwise remaining creates allowed.
     */
    public static function remainingProductAllowance(int $companyId, string $catalog): ?int
    {
        $status = self::productLimitStatus($companyId, $catalog);
        if ($status === null) {
            return null;
        }
        return max(0, $status['limit'] - $status['used']);
    }

    /**
     * Full product usage-vs-cap status for banners + create-path gates
     * (Task: shops over their cap after a downgrade need visibility and
     * consistent enforcement). Same semantics as remainingProductAllowance:
     * null = unlimited (override / no plan / negative-or-NULL max_products);
     * otherwise ['limit' => cap, 'used' => active count, 'over' => used > cap].
     * $catalog: 'pos' counts pos_products, 'fbr' counts products.
     */
    public static function productLimitStatus(int $companyId, string $catalog): ?array
    {
        // Narrow schema-compat guard ONLY (minimal test schemas without plan
        // tables). Any real evaluation failure below propagates — fail closed,
        // never a silent "unlimited".
        if (!\Illuminate\Support\Facades\Schema::hasTable('subscriptions')
            || !\Illuminate\Support\Facades\Schema::hasTable('pricing_plans')) {
            return null;
        }

        $sub = self::getActiveSubscription($companyId);
        if (self::grantWaivesPackageLimits($sub)) {
            return null;
        }
        $plan = $sub?->entitlementPlan();
        if (!$plan || $plan->max_products === null || (int) $plan->max_products < 0) {
            return null;
        }

        $current = $catalog === 'pos'
            ? \App\Models\PosProduct::where('company_id', $companyId)->where('is_active', true)->count()
            : \App\Models\Product::where('company_id', $companyId)->where('is_active', true)->count();

        return [
            'limit' => (int) $plan->max_products,
            'used'  => $current,
            'over'  => $current > (int) $plan->max_products,
        ];
    }

    public static function getEffectiveLimits(int $companyId): array
    {
        $company = \App\Models\Company::find($companyId);
        $sub = self::getActiveSubscription($companyId);
        $plan = $sub?->entitlementPlan();
        $blanketGrant = self::grantWaivesPackageLimits($sub);

        $invoiceLimit = $company?->invoice_limit_override
            ?? ($blanketGrant ? -1 : $plan?->invoice_limit ?? 0);
        $userLimit = $company?->user_limit_override
            ?? ($blanketGrant ? -1 : $plan?->user_limit ?? 0);

        // Branch limit = package ki shamil branches + khareede hue paid slots
        // (admin override, jaisa hamesha, sab par bhaari). Reported limit must
        // match what canAddBranch() actually enforces, so the same PRA-POS-only
        // gate applies here — never the raw stored count.
        $branchSlots = \App\Services\BranchAddonService::applicableSlots($company, $sub);
        $planBranches = $plan?->branch_limit ?? 0;
        $branchLimit = $company?->branch_limit_override
            ?? ($blanketGrant ? -1 : (((int) $planBranches === -1) ? -1 : (int) $planBranches + $branchSlots));

        $invoiceCount = Invoice::where('company_id', $companyId)
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('invoices', 'source'),
                fn ($q) => $q->where(fn ($scope) => $scope->whereNull('source')
                    ->orWhere('source', '!=', \App\Services\TaxNestConnect\NativeDiSandboxBinding::SOURCE)))
            ->count();
        $userCount = User::where('company_id', $companyId)->where('is_active', true)->count();
        $branchCount = Branch::where('company_id', $companyId)->count();

        return [
            'invoice' => [
                'limit' => $invoiceLimit,
                'used' => $invoiceCount,
                'source' => $company?->invoice_limit_override !== null ? 'admin_override' : ($blanketGrant ? 'blanket_grant' : 'plan'),
                'display' => $invoiceLimit === -1 ? 'Unlimited' : $invoiceLimit,
            ],
            'user' => [
                'limit' => $userLimit,
                'used' => $userCount,
                'source' => $company?->user_limit_override !== null ? 'admin_override' : ($blanketGrant ? 'blanket_grant' : 'plan'),
                'display' => $userLimit === -1 ? 'Unlimited' : $userLimit,
            ],
            'branch' => [
                'limit' => $branchLimit,
                'used' => $branchCount,
                'source' => $company?->branch_limit_override !== null ? 'admin_override' : ($blanketGrant ? 'blanket_grant' : 'plan'),
                'display' => $branchLimit === -1 ? 'Unlimited' : $branchLimit,
                'extra_slots' => $branchSlots,
            ],
        ];
    }
}
