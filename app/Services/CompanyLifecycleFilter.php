<?php

namespace App\Services;

use App\Models\{Company, Subscription};
use Illuminate\Database\Eloquent\Builder;

/** Operational date queues only. No access decision or invoice balance is inferred. */
final class CompanyLifecycleFilter
{
    public const OPTIONS = [
        'renewal' => 'Paid end within 2 calendar days',
        'overdue' => 'Paid term expired (past grace)',
        'grace' => 'Paid grace period',
        'grant' => 'Grant ends within 2 calendar days',
        'temporary' => 'Dated grant',
        'lifetime' => 'Lifetime grant',
        'trial' => 'Current trial period',
        'expired_trial' => 'Trial period ended',
        'suspended' => 'Suspended',
        'unknown' => 'Missing or unverified term',
    ];

    public static function apply(Builder $query, mixed $filter): void
    {
        if (!is_string($filter) || !isset(self::OPTIONS[$filter])) return;

        // Resolve the same newest active record as CompanyAccountOverview.
        // Batch validated snapshots rather than guessing policy phases from JSON in SQL.
        $ids = [];
        (clone $query)->withoutEagerLoads()->select(['id','status','company_status','deleted_at'])
            ->whereNull('deleted_at')->chunkById(500, function ($companies) use (&$ids, $filter) {
                $latest = Subscription::query()->whereIn('company_id', $companies->modelKeys())
                    ->where('active', true)->selectRaw('MAX(id)')->groupBy('company_id');
                $current = Subscription::with('pricingPlan')->whereIn('id', $latest)->get()->keyBy('company_id');
                foreach ($companies as $company) {
                    if (self::matches($company, $current->get($company->id), $filter)) $ids[] = $company->id;
                }
            });
        $query->whereIntegerInRaw('companies.id', $ids);
    }

    public static function matches(Company $company, ?Subscription $sub, string $filter): bool
    {
        $state = CompanyAccountOverview::control($company);
        if ($state === 'suspended') return $filter === 'suspended';
        if ($state !== 'active') return false;
        if (!$sub || !$sub->active) return $filter === 'unknown';
        $policy = ProspectiveSubscriptionPolicy::display($sub);
        if ($sub->hasLifecycleSnapshot() && !$policy) return $filter === 'unknown';
        $until = now()->addDays(2)->endOfDay();
        if ($sub->override_type === 'lifetime') return $filter === 'lifetime';
        if ($sub->override_type === 'usage_free') return false;
        if (in_array($sub->override_type, ['temporary','grace'], true)) {
            if (!$sub->override_until) return $filter === 'unknown';
            if ($sub->override_until->isFuture()) {
                return $filter === 'temporary' || ($filter === 'grant' && $sub->override_until->lte($until));
            }
        }
        if ($policy) {
            return match ($policy['phase']) {
                'trial' => $filter === 'trial',
                'grace' => $filter === 'grace',
                'expired' => $filter === (empty($policy['paid_ends_at']) ? 'expired_trial' : 'overdue'),
                'paid' => $filter === 'renewal' && \Carbon\CarbonImmutable::parse($policy['paid_ends_at'])->lte($until),
                default => $filter === 'unknown',
            };
        }
        $plan = $sub->entitlementPlan();
        if (!$plan) return $filter === 'unknown';
        if ($plan->is_trial) {
            $end = $sub->trial_ends_at ?? $sub->end_date;
            return $filter === (!$end ? 'unknown' : ($end->isPast() ? 'expired_trial' : 'trial'));
        }
        if (!$sub->end_date) return $filter === 'unknown';
        // Legacy date-only terms use the access service's actual expiry boundary.
        if ($sub->end_date->isPast()) return $filter === 'overdue';
        return $filter === 'renewal' && $sub->end_date->lte($until);
    }
}
