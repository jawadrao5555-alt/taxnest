<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\FbrDayCloseReport;
use App\Models\FbrPosLog;
use App\Models\FbrPosTransaction;
use App\Models\FbrPosTransactionItem;
use App\Models\Product;
use App\Models\User;
use App\Services\FbrReportArchiveScope;
use App\Services\FbrService;
use App\Services\PosSaleReplay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FbrPosController extends Controller
{
    use \App\Http\Controllers\Concerns\FbrPlanGate;

    // 🎯 VALUE MODE — UoM gating: only measure-based UoMs allow value(Rs) → qty derivation
    // Per FBR PRAL spec: weight/volume/length UoMs accept decimal qty; piece-based UoMs do not.
    /**
     * Measure units (decimal qty + Rs value-mode). Read from the ONE unit
     * catalogue so a unit added there (LB, SQFT, KM, HR…) is a measure unit
     * here too — never a second hand-written list.
     */
    const VALUE_MODE_UOMS = \App\Services\PosUnitCatalog::MEASURE_CODES;

    // 💊 Pharmacy Mode (Task 1558) — how many catalogue rows the sale screen is
    // allowed to bake into its x-data. Beyond this the screen serves lookups
    // from /fbr-pos/api/products/search and keeps only this many rows as the
    // instant/OFFLINE fallback (a 10,000-medicine pharmacy otherwise spends
    // seconds parsing JSON before the counter can take its first sale).
    const PRODUCT_BAKE_CAP = 800;

    // ═══════════════════════════════════════════════════════════════════
    // 🎯 Universal Header API — Local (Provisional) Bills + Failed Bills
    // Powers the F10 / F11 header shortcuts available on every FBR POS page
    // ═══════════════════════════════════════════════════════════════════
    public function apiProvisionalBills(Request $request)
    {
        $companyId = Auth::guard('fbrpos')->user()->company_id ?? app('currentCompanyId');
        // 🔒 CONFIDENTIAL PIN GATE — local (provisional) bills are PIN-protected,
        // same rule as transactions?tab=local. 30-min verified-session window.
        $pinCompany = Company::find($companyId);
        if (!empty($pinCompany?->confidential_pin) && !$this->isPinSessionValid()) {
            return response()->json(['success' => false, 'pin_required' => true, 'message' => __('pos.pin_verification_required')], 403);
        }
        // Pending Deliveries panel (Task 122 — FBR port of PRA Task 114): the
        // sale screen needs business_date / order_type / rider context to show
        // "aaj ke pending deliveries". fbr_pos_transactions may not have these
        // columns (no riders on FBR POS; business_date arrives with the FBR
        // business-day work) — hasColumn guards + created_at fallback keep the
        // API shape identical to PRA's PosController::apiProvisionalBills.
        $hasBizDate   = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'business_date');
        $hasOrderType = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'order_type');
        $hasAddress   = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'delivery_address');
        $hasRiderCols = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'rider_id');
        $hasDelStatus = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'delivery_status');
        $hasSettleCol = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'rider_settlement_id');
        $bills = \App\Models\FbrPosTransaction::where('company_id', $companyId)
            ->where('invoice_mode', 'local')
            ->where('fbr_status', 'local')
            ->withCount('items')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'invoice_number', 'total_amount', 'created_at', 'customer_name', 'customer_phone', 'payment_method',
                   ...($hasBizDate ? ['business_date'] : []),
                   ...($hasOrderType ? ['order_type'] : []),
                   ...($hasAddress ? ['delivery_address'] : []),
                   ...($hasRiderCols ? ['rider_id'] : []),
                   ...($hasSettleCol ? ['rider_settlement_id'] : [])])
            ->map(function ($b) use ($companyId, $hasBizDate, $hasOrderType, $hasAddress, $hasRiderCols, $hasSettleCol) {
                return [
                    'id' => $b->id,
                    'invoice_number' => $b->invoice_number,
                    'total_amount' => (float) $b->total_amount,
                    'customer_name' => $b->customer_name ?? 'Walk-in',
                    'customer_phone' => $b->customer_phone,
                    'payment_method' => $b->payment_method,
                    'items_count' => (int) ($b->items_count ?? 0),
                    'created_human' => $b->created_at?->diffForHumans(),
                    'created_at' => optional($b->created_at)->format('d M, h:i A'),
                    'created_time' => $b->created_at?->format('h:i A'),
                    // No business_date column yet → derive from created_at via
                    // PosBusinessDay so the fallback uses the SAME cutoff rule
                    // as business_today below (a 01:00 bill must never mismatch
                    // the badge's date filter) and the panel stays scoped to
                    // TODAY (never floods with old confidential provisionals).
                    'business_date' => ($hasBizDate && $b->business_date)
                        ? (string) $b->business_date
                        : ($b->created_at ? \App\Services\PosBusinessDay::forMomentFbr((int) $companyId, $b->created_at) : null),
                    'order_type' => $hasOrderType ? $b->order_type : null,
                    'delivery_address' => $hasAddress ? $b->delivery_address : null,
                    // Task 984: provisional delivery bills CAN carry a rider now
                    // (popup dropdown assigns before Final) — expose the real
                    // rider_id so the assigned-rider chip renders; rider_name is
                    // filled from the batch lookup below. Khata figures stay 0 —
                    // khata math only applies to finals.
                    'rider_name' => null,
                    'rider_unsettled' => (bool) ($hasRiderCols && $hasSettleCol && $b->rider_id && empty($b->rider_settlement_id) && $b->payment_method === 'cash'),
                    'rider_id' => ($hasRiderCols && $b->rider_id) ? (int) $b->rider_id : null,
                    'rider_open_count' => 0,
                    'rider_open_amount' => 0,
                    'kot_pending' => false,
                ];
            });
        // Task 517 (FBR port of PRA Task 513): UNASSIGNED final delivery bills
        // in the Pending Deliveries popup — cashier rider yahin se assign kare,
        // Deliveries board kholne ki zaroorat na rahe. Same 7-din window as the
        // PRA popup / board pending tab (purane pre-feature delivery bills popup
        // ko flood na karein). Display + assign ONLY — promote (Final Cash/Card)
        // in par KABHI nahi chalta (bill pehle se final hai).
        // ($hasRiderCols / $hasDelStatus / $hasSettleCol upar declare ho chuke —
        // Task 984: provisional select bhi rider columns uthata hai.)
        // Task 521 (FBR port of PRA parity): the popup now ALSO lists assigned/
        // dispatched final bills and delivered-CASH bills still on the rider's
        // unsettled khata — Delivered mark + whole-khata Settle happen right in
        // the popup (PRA Tasks 123/513 port), Deliveries board na kholna pare.
        // Current business day (00:00–05:59 counts in yesterday). The badge's
        // client-side date filter uses it, and Task 524 stamps purani unassigned
        // bills server-side against the same authoritative date.
        $bizToday = \App\Services\PosBusinessDay::currentFbr($companyId);
        $finalData = collect();
        if ($hasRiderCols && $hasDelStatus && $hasSettleCol && $hasOrderType) {
            $finalBills = \App\Models\FbrPosTransaction::where('company_id', $companyId)
                ->where('status', 'completed')
                // NOT a provisional (local+local pair = FBR provisional definition).
                ->whereNot(function ($q) {
                    $q->where('invoice_mode', 'local')->where('fbr_status', 'local');
                })
                ->where(function ($q) {
                    $q->where(function ($qa) {
                        $qa->whereNotNull('rider_id')
                            // Settled bills kabhi popup mein na aayen — settle_all
                            // assigned/dispatched cash bills ko bhi settle karta hai
                            // (Task 522 review): settlement stamp = popup se bahar.
                            ->whereNull('rider_settlement_id')
                            ->where(function ($qb) {
                                // Abhi raste mein…
                                $qb->whereIn('delivery_status', ['assigned', 'dispatched'])
                                    // …ya deliver ho gaya par cash abhi rider ke paas.
                                    ->orWhere(function ($q2) {
                                        $q2->where('delivery_status', 'delivered')
                                           ->where('payment_method', 'cash')
                                           ->whereNull('rider_settlement_id');
                                    });
                            });
                    })
                    // Task 517: UNASSIGNED delivery bills (rider NULL, status NULL,
                    // unsettled) — cashier rider yahin se assign kare. Same 7-din
                    // window as the board pending tab (purane bills flood na karein).
                    ->orWhere(function ($qu) {
                        $qu->whereNull('rider_id')
                            ->whereNull('delivery_status')
                            ->whereNull('rider_settlement_id')
                            ->where('order_type', 'delivery')
                            ->where('created_at', '>=', now()->subDays(7));
                    });
                })
                ->withCount('items')
                ->orderByDesc('id')
                ->limit(50)
                ->get(['id', 'invoice_number', 'customer_name', 'customer_phone', 'order_type',
                       'total_amount', 'payment_method', 'created_at',
                       'rider_id', 'rider_settlement_id', 'delivery_status',
                       ...($hasAddress ? ['delivery_address'] : []),
                       ...($hasBizDate ? ['business_date'] : [])]);

            // Rider names + open-khata summary — one batch lookup (PRA Task 123
            // port). Settle button settles the rider's ENTIRE khata (all dates),
            // same scope as FbrPosRiderController::settle with settle_all — show
            // the cashier the real count+amount so "poore rider ka settle" is clear.
            $riderNames = [];
            $riderOpen  = []; // rider_id => ['count' => n, 'amount' => rs]
            // Task 984: provisional rows can carry a rider too — include their
            // ids so the assigned-rider chip gets a name on provisional bills.
            $riderIds = $finalBills->pluck('rider_id')->merge($bills->pluck('rider_id'))->filter()->unique();
            if ($riderIds->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('pos_riders')) {
                $riderNames = DB::table('pos_riders')
                    ->where('company_id', $companyId)
                    ->whereIn('id', $riderIds)
                    ->pluck('name', 'id')
                    ->all();
                $riderOpen = \App\Models\FbrPosTransaction::where('company_id', $companyId)
                    ->whereIn('rider_id', $riderIds)
                    ->where('payment_method', 'cash')
                    ->whereNull('rider_settlement_id')
                    ->where(function ($q) {
                        $q->whereNull('delivery_status')->orWhere('delivery_status', '!=', 'returned');
                    })
                    ->selectRaw('rider_id, COUNT(*) as c, COALESCE(SUM(' . \App\Models\PosRider::remainingExpr('fbr_pos_transactions') . '),0) as amt')
                    ->groupBy('rider_id')
                    ->get()
                    ->mapWithKeys(fn ($r) => [$r->rider_id => ['count' => (int) $r->c, 'amount' => (float) $r->amt]])
                    ->all();
            }

            // Task 984: fill rider_name on provisional rows (chip on the popup).
            if (!empty($riderNames)) {
                $bills = $bills->map(function ($row) use ($riderNames) {
                    if (!empty($row['rider_id'])) {
                        $row['rider_name'] = $riderNames[$row['rider_id']] ?? null;
                    }
                    return $row;
                });
            }

            $finalData = $finalBills
                ->map(function ($b) use ($companyId, $hasBizDate, $bizToday, $hasAddress, $riderNames, $riderOpen) {
                    // Task 524 (FBR mirror): purana (pichhle business day ka)
                    // UNASSIGNED bill — popup ise alag collapsed "Purani
                    // deliveries" group mein dikhata hai aur badge ki ginti se
                    // bahar rakhta hai. Flag SERVER par banta hai.
                    $billDay = ($hasBizDate && $b->business_date)
                        ? (string) $b->business_date
                        : ($b->created_at ? \App\Services\PosBusinessDay::forMomentFbr((int) $companyId, $b->created_at) : null);
                    return [
                        'id'               => $b->id,
                        'is_final'         => true,
                        'invoice_number'   => $b->invoice_number,
                        'customer_name'    => $b->customer_name,
                        'customer_phone'   => $b->customer_phone,
                        'order_type'       => $b->order_type,
                        'delivery_address' => $hasAddress ? $b->delivery_address : null,
                        'total_amount'     => (float) $b->total_amount,
                        'payment_method'   => $b->payment_method,
                        'items_count'      => (int) ($b->items_count ?? 0),
                        'created_human'    => $b->created_at?->diffForHumans(),
                        'created_time'     => $b->created_at?->format('h:i A'),
                        'business_date'    => $billDay,
                        'delivery_status'  => $b->delivery_status,
                        'rider_id'         => $b->rider_id ? (int) $b->rider_id : null,
                        'rider_name'       => $b->rider_id ? ($riderNames[$b->rider_id] ?? null) : null,
                        // Cash bill jo rider ke khaate par hai (card bills khata par nahi hote).
                        'rider_unsettled'  => (bool) ($b->rider_id && empty($b->rider_settlement_id) && $b->payment_method === 'cash' && $b->delivery_status !== 'returned'),
                        'rider_open_count' => $b->rider_id ? ($riderOpen[$b->rider_id]['count'] ?? 0) : 0,
                        'rider_open_amount'=> $b->rider_id ? ($riderOpen[$b->rider_id]['amount'] ?? 0) : 0,
                        // Task 524: purani unassigned = collapsed group + badge se bahar.
                        'is_stale_unassigned' => (bool) ($bizToday && $billDay && !$b->rider_id
                            && !$b->delivery_status && $billDay < $bizToday),
                    ];
                })
                ->values();
        }

        // Task 517: active riders list + assign permission — the popup renders a
        // rider dropdown on UNASSIGNED bills (POST fbrpos.deliveries.assign, same
        // backend as the board). Plan gate (riders_enabled) + Delivery feature
        // toggle mirror FbrPosRiderController::deliveryGate(); custom-access
        // 'deliveries' verdict mirrors the PRA popup's gating (deliveriesFallback
        // included via customAllows).
        // try/catch fail-closed: plan/feature lookups touch subscriptions —
        // if that ever fails the popup simply hides the dropdown (board stays).
        try {
            $canAssignRider = \App\Services\PosFeatureService::planAllows($pinCompany, 'riders_enabled')
                && !empty(\App\Services\PosFeatureService::forCompany($pinCompany)->delivery)
                && \App\Services\PosAccessService::customAllows(Auth::guard('fbrpos')->user(), 'deliveries') !== false;
        } catch (\Throwable $e) {
            $canAssignRider = false;
        }
        $assignRiders = [];
        if ($canAssignRider && $hasRiderCols && \Illuminate\Support\Facades\Schema::hasTable('pos_riders')) {
            // Task 1132/1138: ship last_battery_pct (+ on_duty) so the popup
            // dropdown can flag a rider whose phone may die mid-delivery
            // (🪫 ≤20%, on-duty, last heartbeat ≤6 h). hasColumn-guarded —
            // PROD drift rule; old APKs report NULL. Task 1138: freshness gate
            // via last_located_at (same 6-hour window as the distance hint);
            // a frozen reading from hours ago suppressed rather than shown stale.
            $riderCols = ['id', 'name'];
            $hasBatteryPct = \Illuminate\Support\Facades\Schema::hasColumn('pos_riders', 'last_battery_pct')
                && \Illuminate\Support\Facades\Schema::hasColumn('pos_riders', 'on_duty');
            $hasBatteryLocatedAt = $hasBatteryPct
                && \Illuminate\Support\Facades\Schema::hasColumn('pos_riders', 'last_located_at');
            if ($hasBatteryPct) {
                $riderCols[] = 'last_battery_pct';
                $riderCols[] = 'on_duty';
            }
            if ($hasBatteryLocatedAt) {
                $riderCols[] = 'last_located_at';
            }
            $assignRiders = DB::table('pos_riders')
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get($riderCols)
                ->map(function ($r) use ($hasBatteryPct, $hasBatteryLocatedAt) {
                    $batteryFresh = $hasBatteryLocatedAt
                        && !empty($r->last_located_at)
                        && abs(\Carbon\Carbon::parse($r->last_located_at)->diffInMinutes(now())) <= 360;
                    return [
                        'id' => (int) $r->id,
                        'name' => $r->name,
                        'battery_pct' => ($hasBatteryPct && $batteryFresh
                            && $r->last_battery_pct !== null && $r->on_duty)
                            ? (int) $r->last_battery_pct : null,
                    ];
                })
                ->values()
                ->all();
        }

        return response()->json([
            'success' => true,
            'bills' => $bills,
            'count' => $bills->count(),
            'final_deliveries' => $finalData,
            'riders' => $assignRiders,
            'can_assign_rider' => $canAssignRider,
            // Current business day for the badge's client-side date filter.
            // PosBusinessDay is company-cutoff based (00:00–05:59 counts in
            // yesterday); the Fbr variant reads fbr_day_close_reports for the
            // "already closed" check (Task 492).
            'business_today' => $bizToday,
        ]);
    }

    public function apiDeleteProvisional(Request $request, $id)
    {
        $companyId = Auth::guard('fbrpos')->user()->company_id ?? app('currentCompanyId');
        // 🔒 CONFIDENTIAL PIN GATE — mirrors apiProvisionalBills.
        $pinCompany = Company::find($companyId);
        if (!empty($pinCompany?->confidential_pin) && !$this->isPinSessionValid()) {
            return response()->json(['success' => false, 'pin_required' => true, 'message' => __('pos.pin_verification_required')], 403);
        }
        $bill = \App\Models\FbrPosTransaction::where('company_id', $companyId)
            ->where('id', $id)
            ->where('invoice_mode', 'local')
            ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                    ->where('status', 'completed')
                    ->when(\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type'),
                        fn ($q) => $q->where(fn ($w) => $w->whereNull('transaction_type')->orWhere('transaction_type', 'sale')))
            ->first();
        if (!$bill) {
            return response()->json(['success' => false, 'message' => __('pos.provisional_bill_not_found')], 404);
        }
        $prospectiveQuota = \App\Services\ProspectiveSubscriptionPolicy::available()
            && (\App\Services\PlanLimitService::getActiveSubscription($companyId)?->hasLifecycleSnapshot() ?? false);
        try {
            \DB::transaction(function () use ($bill, $companyId, $prospectiveQuota) {
                if ($prospectiveQuota) Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
                $locked = \App\Models\FbrPosTransaction::where('company_id', $companyId)
                    ->where('id', $bill->id)
                    ->where('invoice_mode', 'local')
                    ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                    ->where('status', 'completed')
                    ->when(\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type'),
                        fn ($q) => $q->where(fn ($w) => $w->whereNull('transaction_type')->orWhere('transaction_type', 'sale')))
                    ->lockForUpdate()
                    ->firstOrFail();
                $items = \App\Models\FbrPosTransactionItem::where('transaction_id', $locked->id)
                    ->lockForUpdate()->get();
                \App\Services\FbrProspectiveQuotaRetention::capture(collect([$locked]), 'single-delete');
                app(\App\Services\OptionalLocalBillArchive::class)->capture($locked, 'fbrpos', $items);
                \App\Services\InventoryService::restoreFbrTransaction(
                    (int) $companyId,
                    $items,
                    (int) $locked->id,
                    'fbr_pos_void',
                    (int) $locked->id,
                    (string) $locked->invoice_number,
                    $locked->branch_id !== null ? (int) $locked->branch_id : null,
                    Auth::guard('fbrpos')->id()
                );
                \App\Models\FbrPosTransactionItem::where('transaction_id', $locked->id)->delete();
                $locked->delete();
            });
        } catch (\Throwable $e) {
            Log::error('FBR provisional deletion stock restoration failed', [
                'company_id' => $companyId, 'transaction_id' => $bill->id, 'error' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => __('pos.setting_save_failed') . ': stock restoration failed',
            ], 500);
        }
        return response()->json(['success' => true]);
    }

    public function apiPromoteProvisional(Request $request, $id)
    {
        $companyId = Auth::guard('fbrpos')->user()->company_id ?? app('currentCompanyId');
        // 🔒 CONFIDENTIAL PIN GATE — mirrors apiProvisionalBills.
        $pinCompany = Company::find($companyId);
        if (!empty($pinCompany?->confidential_pin) && !$this->isPinSessionValid()) {
            return response()->json(['success' => false, 'pin_required' => true, 'message' => __('pos.pin_verification_required')], 403);
        }
        // Reporting-OFF Finals Invariant — mirrors PosController::apiPromoteProvisional:
        // reporting-ON promote → fbr/'pending' (queued for submission);
        // reporting-OFF promote → fbr/NULL (FINAL, no submission — NEVER leave 'pending',
        // it would sit forever in the fail-queue/agent lists with reporting disabled).
        $reportingOn = (bool) (($pinCompany ?? Company::find($companyId))?->fbr_reporting_enabled ?? false);
        // Pending Deliveries quick-final (Task 122): cashier picks the settlement
        // method AT promote time (Cash/Card). Amounts are NEVER re-derived on
        // FBR POS (stored subtotal/tax are authoritative) — only the payment
        // method label updates. 'card' normalizes to 'debit_card' (card bucket
        // convention). Missing/invalid method → stored value stays untouched.
        $method = $request->input('payment_method');
        if ($method === 'card') {
            $method = 'debit_card';
        }
        if (!in_array($method, ['cash', 'debit_card', 'credit_card', 'qr_payment'], true)) {
            $method = null;
        }
        // 🔒 Race-safe atomic claim: only flips if still local — prevents double-promote
        $affected = \App\Models\FbrPosTransaction::where('id', $id)
            ->where('company_id', $companyId)
            ->where('invoice_mode', 'local')
            ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                    ->where('status', 'completed')
                    ->when(\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type'),
                        fn ($q) => $q->where(fn ($w) => $w->whereNull('transaction_type')->orWhere('transaction_type', 'sale')))
            ->update([
                'invoice_mode' => 'fbr',
                'fbr_status' => $reportingOn ? 'pending' : null,
                ...($method ? ['payment_method' => $method] : []),
                'updated_at' => now(),
            ]);
        if ($affected === 0) {
            return response()->json(['success' => false, 'message' => __('pos.bill_not_found_or_promoted')], 409);
        }
        if (!$reportingOn) {
            return response()->json([
                'success'   => true,
                'submitted' => false,
                'message'   => __('pos.bill_now_final_fbr_off'),
                'id'        => $id,
            ]);
        }
        return response()->json(['success' => true, 'redirect' => route('fbrpos.failQueue')]);
    }

    private function fbrDealChoiceTablesReady(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_choice_groups')
            && \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_choice_options');
    }

    /**
     * Turn a submitted one-product-per-group selection into FBR component
     * inputs. It is called only with the current, locked deal row, therefore
     * neither a crafted browser id nor a stale cached picker can invoice an
     * unconfigured product.
     */
    private function fbrDealChoiceComponents(\App\Models\FbrPosDeal $deal, mixed $postedChoices): array
    {
        if (!$this->fbrDealChoiceTablesReady()) {
            return [];
        }
        $activeOptionIds = Product::where('company_id', $deal->company_id)->where('is_active', true)
            ->whereIn('id', $deal->choiceGroups->flatMap(fn ($group) => $group->options->pluck('product_id'))->unique())
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $groups = $deal->choiceGroups->map(function ($group) use ($activeOptionIds) {
            $group->setRelation('options', $group->options->filter(
                fn ($option) => in_array((int) $option->product_id, $activeOptionIds, true)
            )->values());
            return $group;
        })->values();
        if ($groups->contains(fn ($group) => $group->options->isEmpty())) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'items' => [__('pos.deal_unavailable_line', ['name' => (string) $deal->name])],
            ]);
        }
        $postedChoices = is_array($postedChoices) ? array_values($postedChoices) : [];
        if ($groups->isEmpty()) {
            if (!empty($postedChoices)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => [__('pos.deal_unavailable_line', ['name' => (string) $deal->name])],
                ]);
            }
            return [];
        }

        $byGroup = [];
        foreach ($postedChoices as $choice) {
            $gid = (int) (is_array($choice) ? ($choice['group_id'] ?? 0) : 0);
            $pid = (int) (is_array($choice) ? ($choice['product_id'] ?? 0) : 0);
            if ($gid <= 0 || $pid <= 0 || isset($byGroup[$gid])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => [__('pos.deal_unavailable_line', ['name' => (string) $deal->name])],
                ]);
            }
            $byGroup[$gid] = $pid;
        }
        if (count($byGroup) !== $groups->count()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'items' => [__('pos.deal_unavailable_line', ['name' => (string) $deal->name])],
            ]);
        }

        $components = [];
        foreach ($groups as $group) {
            $gid = (int) $group->id;
            $pid = $byGroup[$gid] ?? 0;
            $eligible = $group->options->pluck('product_id')->map(fn ($id) => (int) $id)->all();
            if ($pid <= 0 || !in_array($pid, $eligible, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => [__('pos.deal_unavailable_line', ['name' => (string) $deal->name])],
                ]);
            }
            $components[] = (object) [
                'product_id' => $pid,
                'quantity' => (int) $group->quantity,
                'choice_group_id' => $gid,
                'choice_group_label' => (string) $group->label,
            ];
        }
        return $components;
    }

    /**
     * Day-close page → persist "auto day-close next morning" (Task 676 — FBR
     * mirror of PosController::toggleAutoDayclose). Same company flag
     * (pos_auto_dayclose_24h); the hourly fbrpos:auto-dayclose command reads it.
     */
    public function toggleAutoDayclose(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || $user->posCashierBlocked()) {
            return response()->json(['success' => false, 'message' => __('pos.only_admin_change_setting')], 403);
        }
        $company = Company::find(app('currentCompanyId'));
        $company->pos_auto_dayclose_24h = $request->boolean('enabled');
        $company->save();

        return response()->json([
            'success' => true,
            'enabled' => (bool) $company->pos_auto_dayclose_24h,
            'message' => $company->pos_auto_dayclose_24h ? __('pos.auto_dayclose_enabled') : __('pos.auto_dayclose_disabled'),
        ]);
    }

    /**
     * Persist FBR POS's independent auto day-close clock. The business-day
     * cutoff remains controlled by updateDaycloseCutoff().
     */
    public function updateAutoDaycloseTime(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || $user->posCashierBlocked()) {
            return response()->json(['success' => false, 'message' => __('pos.only_admin_change_setting')], 403);
        }

        $time = (string) $request->input('time', '');
        if (!preg_match('/^([01]\d):(00|30)$/', $time) || $time >= '12:00') {
            return response()->json(['success' => false, 'message' => __('pos.dayclose_time_range')], 422);
        }

        $company = Company::find(app('currentCompanyId'));
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_auto_dayclose_time')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_try_later')], 503);
        }
        if ($time < \App\Services\PosBusinessDay::cutoffFor($company->id)) {
            return response()->json(['success' => false, 'message' => __('pos.auto_dayclose_time_after_cutoff')], 422);
        }

        $company->pos_auto_dayclose_time = $time;
        $company->save();
        \App\Services\PosBusinessDay::forgetAutoCloseTime($company->id);

        return response()->json([
            'success' => true,
            'time' => $company->pos_auto_dayclose_time,
            'message' => __('pos.auto_dayclose_time_saved'),
        ]);
    }

    /**
     * FBR POS mirror of the shared company-level delivery day-close policy.
     */
    public function updateUnassignedDeliveryDayclose(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || $user->posCashierBlocked()) {
            return response()->json(['success' => false, 'message' => __('pos.only_admin_change_setting')], 403);
        }

        $validated = $request->validate([
            'action' => 'required|in:allow,block',
        ]);

        $company = Company::find(app('currentCompanyId'));
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_dayclose_unassigned_delivery_action')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_try_later')], 503);
        }

        $company->pos_dayclose_unassigned_delivery_action = $validated['action'];
        $company->save();

        return response()->json([
            'success' => true,
            'action' => $company->pos_dayclose_unassigned_delivery_action,
            'message' => __('pos.unassigned_delivery_dayclose_saved'),
        ]);
    }

    /**
     * Day-close page → persist the trading-day cutoff (Task 676 — FBR mirror of
     * PosController::updateDaycloseCutoff). Same shared company column
     * (pos_business_day_cutoff) that PosBusinessDay::cutoffFor reads.
     */
    public function updateDaycloseCutoff(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || $user->posCashierBlocked()) {
            return response()->json(['success' => false, 'message' => __('pos.only_admin_change_setting')], 403);
        }

        $cutoff = (string) $request->input('cutoff', '');
        if (!preg_match('/^([01]\d):(00|30)$/', $cutoff) || $cutoff >= '12:00') {
            return response()->json(['success' => false, 'message' => __('pos.dayclose_time_range')], 422);
        }

        $company = Company::find(app('currentCompanyId'));
        if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_business_day_cutoff')) {
            $company->pos_business_day_cutoff = $cutoff;
            $company->save();
            \App\Services\PosBusinessDay::forgetCutoff($company->id);
        } else {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_try_later')], 503);
        }

        return response()->json([
            'success' => true,
            'cutoff' => $cutoff,
            'message' => __('pos.dayclose_time_saved', ['time' => \Carbon\Carbon::createFromFormat('H:i', $cutoff)->format('g:i A')]),
        ]);
    }

    public function updateTheme(Request $request)
    {
        $theme = $request->input('theme', 'blue');
        $allowed = ['purple', 'blue', 'emerald', 'orange', 'midnight', 'rose'];
        if (!in_array($theme, $allowed)) {
            return response()->json(['success' => false, 'message' => __('pos.invalid_theme')], 422);
        }
        // Prod schema drift guard — never answer "saved" for a column the live
        // database never got; the Customize switch now believes this answer.
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_theme')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_yet')], 503);
        }
        $companyId = Auth::guard('fbrpos')->user()->company_id ?? app('currentCompanyId');
        Company::where('id', $companyId)->update(['pos_theme' => $theme]);
        return response()->json(['success' => true, 'theme' => $theme]);
    }

    public function updateDashboardStyle(Request $request)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_change_dashboard_style')], 403);
        }
        $style = $request->json('style') ?? $request->input('style', 'default');
        $allowed = ['default', 'toast', 'lightspeed', 'clover', 'oscar', 'shopify'];
        if (!in_array($style, $allowed)) {
            return response()->json(['success' => false, 'message' => __('pos.invalid_style')], 422);
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_dashboard_style')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_yet')], 503);
        }
        $companyId = app('currentCompanyId');
        Company::where('id', $companyId)->update(['pos_dashboard_style' => $style]);
        return response()->json(['success' => true, 'style' => $style]);
    }

    public function dashboard()
    {
        if (Company::find(app('currentCompanyId'))?->isSchoolFeePilot()) {
            return app(FbrPosSchoolFeeController::class)->dashboard();
        }
        if (Company::find(app('currentCompanyId'))?->isHospitalCollectionPilot()) {
            return app(FbrPosHospitalController::class)->dashboard();
        }
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $branchSvc = app(\App\Services\BranchContextService::class);
        $branchScope = fn ($q) => $branchSvc->applyToQuery($q);

        // Task 492: dashboard "today" = current TRADING day (business_date via
        // the PosBusinessDay cutoff rule), so a 1 AM sale of a late-night shop
        // stays in yesterday's figures until that day is closed.
        $bizToday = $this->fbrBizToday($companyId);
        // Return / credit-note netting (Task 591 — FBR mirror of PRA Task 578):
        // money figures are SIGNED (returns subtract), bill counts stay
        // SALES-only (a credit note is not a bill). Schema-guarded for prod
        // drift — pre-migration boxes fall back to the old unsigned sums.
        [$dashSignExpr, $dashSaleRowExpr] = $this->fbrReturnNettingExprs();
        $todayStats = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->tap(fn ($q) => $this->whereBizDate($q, $bizToday))
            ->selectRaw("COALESCE(SUM({$dashSaleRowExpr}),0) as count, COALESCE(SUM(({$dashSignExpr}) * total_amount),0) as revenue, COALESCE(SUM(({$dashSignExpr}) * tax_amount),0) as tax")
            ->first();

        $monthStats = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->whereYear('created_at', now()->year)
            ->whereMonth('created_at', now()->month)
            ->selectRaw("COALESCE(SUM({$dashSaleRowExpr}),0) as count, COALESCE(SUM(({$dashSignExpr}) * total_amount),0) as revenue, COALESCE(SUM(({$dashSignExpr}) * tax_amount),0) as tax")
            ->first();

        $fbrSubmitted = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->where('invoice_mode', 'fbr')
            ->whereNotNull('fbr_invoice_number')
            ->count();

        $fbrPending = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->where('invoice_mode', 'fbr')
            ->where('fbr_status', 'pending')
            ->count();

        $recentTransactions = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->where(function ($q) {
                $q->where('invoice_mode', 'fbr')->orWhereNull('invoice_mode');
            })
            ->with('creator')
            ->latest()
            ->take(10)
            ->get();

        $fbrReportingStatus = (bool) $company->fbr_reporting_enabled;

        // Task 112: Pending Bills tile (mirrors PRA dashboard, Task 109) —
        // provisional bills of the current day that are still not FINAL.
        // Triple-filter per pos-provisional rules: completed + invoice_mode='local'
        // + fbr_status='local'. "Current day" = current trading day (Task 492).
        $pendingProvisional = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->where('status', 'completed')
            ->where('invoice_mode', 'local')
            ->where('fbr_status', 'local')
            ->tap(fn ($q) => $this->whereBizDate($q, $bizToday))
            ->count();

        // Same admin/manager rule as PRA dashboard tile (admin-only surface).
        $user = Auth::guard('fbrpos')->user();
        $isAdmin = in_array($user->pos_role ?? $user->role ?? '', ['pos_admin', 'pos_manager', 'company_admin']);

        // Stranded-day warning (Task 479 — FBR mirror of PRA Task 466): prior
        // days with bills but no day-close report. Compact echo on the
        // dashboard — everyone lands here. dayCloseAllowed decides whether the
        // link is actionable (cashiers without day-close rights get info-only
        // text, not a dead-end link).
        $unclosedPriorDays = $this->unclosedPriorBusinessDays($companyId);
        $canDayClose = \App\Services\PosAccessService::dayCloseAllowed($user, $company);

        $allowedStyles = ['default', 'toast', 'lightspeed', 'clover', 'oscar', 'shopify'];
        $dashboardStyle = in_array($company->pos_dashboard_style, $allowedStyles) ? $company->pos_dashboard_style : 'default';

        $notifications = \App\Models\Notification::forPosDashboard($company);

        // 💊 Pharmacy: "Expire ho rahi hain" tile — pharmacy mode + batch
        // tracking only, manager/owner only, branch-scoped like the report,
        // and served from the same cached summary the layout alert reads.
        $pharmacyExpiry = null;
        if ($isAdmin && \App\Services\PharmacyExpirySummaryService::enabledFor($company)) {
            $pharmacyExpiry = \App\Services\PharmacyExpirySummaryService::summary(
                $company,
                \App\Services\BranchStockService::viewBranchId($companyId)
            );
        }

        return view('fbr-pos.dashboard', compact(
            'company', 'todayStats', 'monthStats',
            'fbrSubmitted', 'fbrPending', 'recentTransactions', 'fbrReportingStatus',
            'dashboardStyle', 'notifications', 'pendingProvisional', 'isAdmin',
            'unclosedPriorDays', 'canDayClose', 'pharmacyExpiry'
        ));
    }

    /**
     * Dismiss (mark read) a single in-app notification — mirrors
     * DashboardController::dismissNotification. NEVER deletes rows:
     * SendTrialReminders dedupes on row existence.
     */
    public function dismissNotification($id)
    {
        $companyId = app('currentCompanyId');

        \App\Models\Notification::where('company_id', $companyId)
            ->where('id', $id)
            ->update(['read' => true]);

        return back();
    }

    public function dismissAllNotifications()
    {
        $companyId = app('currentCompanyId');

        \App\Models\Notification::where('company_id', $companyId)
            ->where('read', false)
            ->update(['read' => true]);

        return back();
    }

    /**
     * 🧮 Detect dates that have sales but no Day Close report (EXCLUDES today).
     * Used by smart "pending day close" modal on /create — auto-closes pending days
     * when cashier opens POS after a rush/holiday with unclosed shifts.
     *
     * Timezone-safe: uses `created_at < startOfToday` (range query) instead of
     * `whereDate(< $today)` so app TZ ↔ DB TZ midnight edge is consistent and
     * the query can use a composite index on (company_id, created_at).
     */
    private function getPendingDayCloses(int $companyId, int $limit = 10): array
    {
        $closedDates = FbrDayCloseReport::where('company_id', $companyId)
            ->pluck('report_date')
            ->map(fn($d) => $d instanceof \Carbon\Carbon ? $d->format('Y-m-d') : (string) $d)
            ->all();

        // Task 492: days key on business_date (trading day), "prior" = before
        // the current OPEN trading day — a late-night shop's 1 AM bills belong
        // to the still-open yesterday and are never offered for auto-close.
        $bizToday = $this->fbrBizToday($companyId);
        $expr = $this->hasBizDate() ? 'business_date' : 'DATE(created_at)';
        // Return / credit-note netting (Task 607 — FBR mirror of the PRA
        // day-close netting): totals SIGNED (returns subtract), counts
        // SALES-only (a credit note is not a bill).
        [$signExpr, $saleRowExpr] = $this->fbrReturnNettingExprs();
        $rows = \DB::table('fbr_pos_transactions')
            ->select(
                \DB::raw($expr . ' as d'),
                \DB::raw("COALESCE(SUM({$saleRowExpr}),0) as cnt"),
                \DB::raw("COALESCE(SUM(({$signExpr}) * total_amount),0) as total")
            )
            ->where('company_id', $companyId)
            ->when($this->hasBizDate(),
                fn ($q) => $q->where('business_date', '<', $bizToday),
                fn ($q) => $q->where('created_at', '<', now()->startOfDay()))
            ->when(!empty($closedDates), fn($q) => $q->whereNotIn(\DB::raw($expr), $closedDates))
            ->groupBy('d')
            ->orderBy('d', 'desc')
            ->limit($limit)
            ->get();

        return $rows->map(fn($r) => [
            'date' => $r->d,
            'count' => (int) $r->cnt,
            'total' => (float) $r->total,
            'date_display' => \Carbon\Carbon::parse($r->d)->format('d M Y, D'),
        ])->all();
    }

    /**
     * Result of the last auto-finalize sweep run by performDayClose (this request
     * only) — closeDayReport reads it to enrich the success flash.
     * @var array{finalized:int,queued:int,submitted:int,failed:int,skipped:int}|null
     */
    private ?array $lastFinalizeSweep = null;

    /**
     * Provisionals permanently deleted by the per-close 'delete' override in
     * performDayClose (this request only) — closeDayReport reads it for the flash.
     */
    private int $lastWashDeleted = 0;

    /**
     * Provisionals SPARED from the per-close 'delete' by the rider-khata guard
     * (unsettled rider-cash bills stay Local — Task 690). closeDayReport reads
     * it for the flash so the cashier knows WHY the deleted count looks short.
     */
    private int $lastWashGuarded = 0;

    /**
     * IDs of the guarded rows above (this close only). Task 694: FBR guarded
     * bills STAY Local (no archive), so a multi-day bulk run re-selects the
     * SAME bill on every later day's ≤date wash — the bulk flash must union
     * these IDs across days or it would count one spared bill many times.
     */
    private array $lastWashGuardedIds = [];

    /**
     * AUTO-FINALIZE SWEEP ('finalize' pending-bill policy — FBR mirror of the PRA
     * 'Khud Final' option, Aug 2026). Promotes every pending provisional bill
     * (invoice_mode='local' + fbr_status='local', created on or before the close
     * date) through the EXACT race-safe atomic claim the F10 Make Final path
     * (apiPromoteProvisional) uses:
     *   - reporting-ON  → fbr/'pending' (queued for submission)
     *   - reporting-OFF → fbr/NULL (FINAL, no submission — Reporting-OFF Finals
     *     Invariant: NEVER leave 'pending' with reporting disabled)
     * Submission after the flip mirrors the store() path:
     *   - Fiscal Device (agent) mode: bill stays 'pending' — desktop agent polls it.
     *   - Cloud mode: submitFbrPosTransaction; failure/offline leaves the bill
     *     'pending'/'failed' — retryable from the Fail Queue, NEVER lost.
     * QUOTA: FBR POS quota (billableCount / free_invoice_limit) counts rows at
     * CREATION time regardless of mode, so promoting an existing provisional
     * consumes no extra quota — same as a manual F10 promote.
     * MONTH GATE (owner rule Jul 2026, mirrored from PRA): previous-month
     * provisionals are closed — never submitted late; they are skipped/carried.
     * NO receipt print — the sweep runs server-side without a customer present.
     */
    private function finalizeFbrProvisionalsAtDayClose(int $companyId, Company $company, string $date, ?array $onlyIds = null, array $excludeIds = []): array
    {
        $sweep = ['finalized' => 0, 'queued' => 0, 'submitted' => 0, 'failed' => 0, 'skipped' => 0];

        $reportingOn = (bool) ($company->fbr_reporting_enabled ?? false);
        $agentMode = $company->agentServesFbr() && $company->agent_enabled;
        $fbrService = null;

        // Task 492: sweep keys on business_date so an after-midnight provisional
        // (created 00:30, business_date = the close date) is finalized with its
        // trading day. The MONTH GATE below stays on real created_at (FBR truth).
        // Task 687 (bill-by-bill, FBR mirror of PRA Task 677): $onlyIds limits
        // the sweep to explicitly-picked bills; $excludeIds keeps bills the
        // admin marked save/delete OUT of a whole-set finalize (they must
        // follow their own pick, not promote).
        $rows = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn ($q) => $this->whereBizDate($q, $date, '<='))
            ->where('invoice_mode', 'local')
            ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('id', $onlyIds))
            ->when(!empty($excludeIds), fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            // MONTH GATE: previous-month locals stay provisional (carried forward).
            if ($row->created_at && $row->created_at->lt(now()->startOfMonth())) {
                $sweep['skipped']++;
                continue;
            }
            // 🔒 Race-safe atomic claim — identical to apiPromoteProvisional: only
            // flips if still local, so a concurrent F10 promote can never double-fire.
            $affected = FbrPosTransaction::where('id', $row->id)
                ->where('company_id', $companyId)
                ->where('invoice_mode', 'local')
                ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                ->update([
                    'invoice_mode' => 'fbr',
                    'fbr_status' => $reportingOn ? 'pending' : null,
                    'updated_at' => now(),
                ]);
            if ($affected === 0) {
                $sweep['skipped']++; // raced with a manual promote/delete — carry on
                continue;
            }
            $sweep['finalized']++;

            if (!$reportingOn) {
                continue; // reporting-OFF: bill is FINAL (fbr + NULL), nothing to send
            }
            if ($agentMode) {
                $sweep['queued']++; // Fiscal Device: desktop agent polls 'pending' bills
                continue;
            }
            // Cloud mode: submit now, mirroring store(). Any failure leaves the bill
            // retryable ('pending'/'failed' both surface in the Fail Queue) — never lost.
            try {
                $tx = FbrPosTransaction::where('company_id', $companyId)->find($row->id);
                if (!$tx) {
                    continue;
                }
                $tx->load(['items', 'company']);
                $fbrService = $fbrService ?: new FbrService();
                $result = $fbrService->submitFbrPosTransaction($tx);
                if (($result['status'] ?? null) === 'success') {
                    $sweep['submitted']++;
                } else {
                    $sweep['failed']++; // service stamped its own status; Fail Queue retryable
                }
            } catch (\Throwable $e) {
                // Internet/FBR down at close time — bill stays 'pending' (Fail Queue retryable).
                \Log::warning('FBR day-close auto-finalize submit failed', ['company' => $companyId, 'tx' => $row->id, 'err' => $e->getMessage()]);
                $sweep['failed']++;
            }
        }

        return $sweep;
    }

    /**
     * 🧾 Shared day-close writer — single source of truth used by:
     *   1. Manual close (closeDayReport)
     *   2. Auto-close on next-open (apiAutoCloseDay)
     *
     * Concurrency-safe:
     *   - Wrapped in DB transaction with row-level lock on the duplicate check
     *   - Atomic MAX(report_number)+1 for sequential numbering (no count()+1 race)
     *   - Retry loop on 23000 unique-constraint violation (returns existing row if same date raced;
     *     retries with fresh MAX if report_number collided)
     *   - Idempotent: returns existing report when already closed (never throws on duplicate intent)
     *   - Returns null only when no transactions exist for that date
     */
    public function performDayClose(int $companyId, string $date, ?int $userId, ?string $notes = null, ?array $cashRecon = null, bool $allowEmpty = false, ?array $actionOverride = null): ?FbrDayCloseReport
    {
        // Never create a misleading retail zero-total Z-report for school cash.
        if (Company::find($companyId)?->isLocalCollectionPilot()) return null;
        // Fast-path: already closed → return without locking
        $existing = FbrDayCloseReport::where('company_id', $companyId)
            ->where('report_date', $date)->first();
        if ($existing) {
            return $existing;
        }

        // ── AUTO-FINALIZE SWEEP (FBR mirror of the PRA 'Khud Final' day-close policy,
        // Aug 2026): when the company opted in, promote every pending provisional
        // through the SAME atomic-claim path F10 Make Final uses, BEFORE the day's
        // figures are queried so freshly-finalized bills count in this very Z-report.
        // NO receipt print (customer not present; printing is client-side anyway).
        // Bills that cannot be finalized are CARRIED — never deleted.
        // Per-close override (Task 676 — FBR mirror of Task 661): an admin may
        // force finalize / keep-local / delete for THIS close only; the standing
        // Customize policy stays untouched. Auto-close never passes an override.
        $company = Company::find($companyId);
        $provAction = $company?->pos_dayclose_provisional_action ?? null;
        if (is_array($actionOverride)
            && in_array($actionOverride['provisional'] ?? null, ['save', 'delete', 'carry', 'finalize'], true)) {
            $provAction = $actionOverride['provisional'];
        }
        // Task 687 (bill-by-bill, FBR mirror of PRA Task 677): per-bill picks
        // BEAT the standing policy / all-box action for their own bill. Only
        // finalize/save/delete are honored; anything else falls back to the
        // set action. Auto-close never passes bills — standing policy only.
        $billActions = [];
        foreach ((array) ($actionOverride['bills'] ?? []) as $bid => $act) {
            if ((int) $bid > 0 && in_array($act, ['finalize', 'save', 'delete'], true)) {
                $billActions[(int) $bid] = $act;
            }
        }
        if ($provAction === 'finalize') {
            // Whole-set finalize, but bills the admin explicitly marked
            // save/delete must NOT promote — they follow their own pick.
            $skipIds = array_keys(array_filter($billActions, fn ($a) => $a !== 'finalize'));
            $this->lastFinalizeSweep = $this->finalizeFbrProvisionalsAtDayClose($companyId, $company, $date, null, $skipIds);
        } elseif (in_array('finalize', $billActions, true)) {
            // Set action is save/delete/carry but specific bills were picked
            // for finalize — promote ONLY those.
            $onlyIds = array_keys(array_filter($billActions, fn ($a) => $a === 'finalize'));
            $this->lastFinalizeSweep = $this->finalizeFbrProvisionalsAtDayClose($companyId, $company, $date, $onlyIds);
        }
        // Task 691 (PRA local_summary parity): durable audit of what happened
        // to the day's pending bills at THIS close. Snapshot taken AFTER the
        // finalize sweep (leftover set — PRA convention) and BEFORE the delete
        // wash below, so rows about to be deleted still count. try/catch: the
        // audit must never fail a close.
        $localSummary = [];
        try {
            $auditRows = FbrPosTransaction::where('company_id', $companyId)
                ->tap(fn ($q) => $this->whereBizDate($q, $date, '<='))
                ->where('invoice_mode', 'local')
                ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                ->get();
            $hasBizCol = \Schema::hasColumn('fbr_pos_transactions', 'business_date');
            $localSummary['provisional'] = [
                // FBR has no archive: save/carry/null all mean "stays Local".
                'action' => $provAction ?: 'carry',
                'count' => $auditRows->count(),
                'amount' => round((float) $auditRows->sum('total_amount'), 2),
                'backlog' => $auditRows->filter(fn ($t) => ($d = ($hasBizCol ? $t->business_date : null) ?: $t->created_at?->toDateString()) && $d < $date)->count(),
            ];
            if ($this->lastFinalizeSweep !== null) {
                $localSummary['provisional'] = array_merge($localSummary['provisional'], $this->lastFinalizeSweep);
            }
            // Per-bill picks (Task 687): how the admin's bill-by-bill decisions
            // split the leftover set (finalized rows already left it).
            if (!empty($billActions)) {
                $eff = fn ($t) => $billActions[(int) $t->id] ?? $provAction;
                $saveN = $auditRows->filter(fn ($t) => $eff($t) === 'save')->count();
                $delN = $auditRows->filter(fn ($t) => $eff($t) === 'delete')->count();
                $localSummary['provisional']['per_bill'] = [
                    'save' => $saveN,
                    'delete' => $delN,
                    'carry' => $auditRows->count() - $saveN - $delN,
                ];
            }
        } catch (\Throwable $e) {
            $localSummary = [];
        }

        if ($provAction === 'delete' || in_array('delete', $billActions, true)) {
            // Permanent delete of pending provisionals (local+local triple,
            // biz-date ≤ close date) — same definition and item cleanup as
            // apiDeleteProvisional, batched. Month gate does not apply: a
            // deliberate delete removes the backlog too (PRA parity).
            // Effective action per bill = per-bill pick ?? set action.
            // 🛵 RIDER KHATA DELETE-GUARD (PRA parity, Task 677): a bill whose
            // cash is still WITH the rider (unsettled, not returned) must never
            // be deleted — FBR has no archive, so it simply STAYS Local and the
            // khata trail survives. Schema-guarded for pre-rider prod boxes.
            $this->lastWashDeleted = 0;
            $this->lastWashGuarded = 0;
            $riderReady = \Schema::hasColumn('fbr_pos_transactions', 'rider_id');
            $rows = FbrPosTransaction::where('company_id', $companyId)
                ->tap(fn ($q) => $this->whereBizDate($q, $date, '<='))
                ->where('invoice_mode', 'local')
                ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                ->get();
            $guard = fn ($t) => $riderReady
                && $t->rider_id
                && ($t->payment_method ?? null) === 'cash'
                && !$t->rider_settlement_id
                && ($t->delivery_status ?? null) !== 'returned';
            $pickedForDelete = $rows
                ->filter(fn ($t) => ($billActions[(int) $t->id] ?? $provAction) === 'delete');
            // Task 690: count the guarded rows so the success flash can tell
            // the cashier why they were NOT deleted (khata trail survives).
            // Task 694: keep their IDs too — guarded bills stay Local, so a
            // bulk run's later days re-select them; the bulk flash de-dupes.
            $this->lastWashGuardedIds = $pickedForDelete->filter($guard)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $this->lastWashGuarded = count($this->lastWashGuardedIds);
            $ids = $pickedForDelete->reject($guard)->pluck('id');
            // Task 691 audit: bills the rider khata delete-guard kept alive
            // (cash still with the rider — they simply STAY Local).
            if ($this->lastWashGuarded > 0 && isset($localSummary['provisional'])) {
                $localSummary['provisional']['rider_guarded'] = $this->lastWashGuarded;
            }
            if ($ids->isNotEmpty()) {
                $prospectiveQuota = \App\Services\ProspectiveSubscriptionPolicy::available()
                    && (\App\Services\PlanLimitService::getActiveSubscription($companyId)?->hasLifecycleSnapshot() ?? false);
                \DB::transaction(function () use ($ids, $companyId, $prospectiveQuota) {
                    if ($prospectiveQuota) Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
                    $deleteRows = FbrPosTransaction::where('company_id', $companyId)
                        ->whereIn('id', $ids)
                        ->where('invoice_mode', 'local')
                        ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                    ->where('status', 'completed')
                    ->when(\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type'),
                        fn ($q) => $q->where(fn ($w) => $w->whereNull('transaction_type')->orWhere('transaction_type', 'sale')))
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    foreach ($deleteRows as $deleteRow) {
                        $items = FbrPosTransactionItem::where('transaction_id', $deleteRow->id)
                            ->lockForUpdate()->get();
                        app(\App\Services\OptionalLocalBillArchive::class)->capture($deleteRow, 'fbrpos', $items);
                        \App\Services\InventoryService::restoreFbrTransaction(
                            (int) $companyId,
                            $items,
                            (int) $deleteRow->id,
                            'fbr_pos_day_close_void',
                            (int) $deleteRow->id,
                            (string) $deleteRow->invoice_number,
                            $deleteRow->branch_id !== null ? (int) $deleteRow->branch_id : null,
                            Auth::guard('fbrpos')->id()
                        );
                    }
                    \App\Services\FbrProspectiveQuotaRetention::capture($deleteRows, 'day-close');
                    FbrPosTransactionItem::whereIn('transaction_id', $deleteRows->pluck('id'))->delete();
                    $this->lastWashDeleted = FbrPosTransaction::where('company_id', $companyId)
                        ->whereIn('id', $deleteRows->pluck('id'))
                        ->where('invoice_mode', 'local')
                        ->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')
                    ->where('status', 'completed')
                    ->when(\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type'),
                        fn ($q) => $q->where(fn ($w) => $w->whereNull('transaction_type')->orWhere('transaction_type', 'sale')))
                        ->delete();
                });
            }
            // Task 691 audit: how many were actually removed at this close.
            if ($this->lastWashDeleted > 0 && isset($localSummary['provisional'])) {
                $localSummary['provisional']['deleted'] = $this->lastWashDeleted;
            }
        }
        // 'save' / 'carry' / null: bills simply stay Local (FBR has no archive
        // concept — provisionals carry forward untouched).

        // Task 492: the persisted Z-report keys on business_date — same bucket
        // as the preview/PDF/thermal paths, so a 1 AM sale closes with its
        // trading day, never the next calendar day.
        $transactions = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn ($q) => $this->whereBizDate($q, $date))
            ->with('creator')->orderBy('created_at')->get();
        // Task 519 (FBR mirror of PRA Task 516): $allowEmpty lets a stranded
        // PRIOR day close with a zero-figure Z-report so it finally leaves the
        // banner. Today's empty close still refuses (allowEmpty=false).
        if ($transactions->isEmpty() && !$allowEmpty) {
            return null;
        }

        // Return / credit-note netting (Task 607 — FBR mirror of the PRA
        // Task 570 Z-report netting): returns NET the stored figures, never
        // inflate them. Counts + fiscal serial range stay SALES-only (credit
        // notes carry FRET- numbers outside the sale sequence). Schema-guarded
        // for prod drift — pre-migration boxes treat every row as a sale.
        [$saleRows, $returnRows] = $this->splitFbrSaleReturnRows($transactions);

        $baseData = [
            'company_id' => $companyId,
            'report_date' => $date,
            'total_invoices' => $saleRows->count(),
            'fbr_invoices' => $saleRows->where('fbr_status', 'submitted')->count(),
            'local_invoices' => $saleRows->where('fbr_status', 'local')
                    ->whereNull('fbr_invoice_number')->count(),
            'failed_invoices' => $saleRows->whereIn('fbr_status', ['failed', 'pending'])->count(),
            'gross_sales' => $saleRows->sum('subtotal') - $returnRows->sum('subtotal'),
            'total_discount' => $saleRows->sum('discount_amount') - $returnRows->sum('discount_amount'),
            'net_sales' => ($saleRows->sum('subtotal') - $returnRows->sum('subtotal'))
                - ($saleRows->sum('discount_amount') - $returnRows->sum('discount_amount')),
            'total_tax' => $saleRows->sum('tax_amount') - $returnRows->sum('tax_amount'),
            'total_fbr_fee' => $saleRows->sum('fbr_service_charge') - $returnRows->sum('fbr_service_charge'),
            'total_amount' => $saleRows->sum('total_amount') - $returnRows->sum('total_amount'),
            // Refunds net their own bucket (a cash refund reduces the expected
            // drawer cash) — mirrors the PRA POS Z-report netting. Buckets use
            // the shared classifier so khata refunds net udhaar (Task 607).
            'cash_amount' => $this->fbrBucketNet($saleRows, $returnRows, 'cash'),
            'card_amount' => $this->fbrBucketNet($saleRows, $returnRows, 'card'),
            'udhaar_amount' => $this->fbrBucketNet($saleRows, $returnRows, 'udhaar'),
            'other_amount' => $this->fbrBucketNet($saleRows, $returnRows, 'other'),
            'first_invoice_number' => $saleRows->first()->invoice_number ?? null,
            'last_invoice_number' => $saleRows->last()->invoice_number ?? null,
            'first_invoice_time' => $saleRows->first()->created_at ?? null,
            'last_invoice_time' => $saleRows->last()->created_at ?? null,
            'closed_by' => $userId,
            'notes' => $notes,
        ];

        // Returns detail on the Z-report (schema-guarded — the columns arrive
        // with a later migration; drift self-heal convention).
        if (\Schema::hasColumn('fbr_day_close_reports', 'returns_count')) {
            $baseData['returns_count'] = $returnRows->count();
        }
        if (\Schema::hasColumn('fbr_day_close_reports', 'returns_amount')) {
            $baseData['returns_amount'] = round((float) $returnRows->sum('total_amount'), 2);
        }

        // Delivery Riders (Task 541 — FBR mirror of the PRA Jul 2026 figures):
        // computed BEFORE the recon so expected cash reflects rider khata.
        $riderFigures = $this->buildFbrRiderDayFigures($companyId, $date);

        // Cash reconciliation (Z-report): expected = opening float + cash sales
        // − rider cash still out with riders + rider cash received today for
        // earlier days' bills; variance = counted − expected. Columns nullable +
        // schema-guarded (prod drift self-heal) — auto-close paths pass no
        // $cashRecon. Merged BEFORE the hash so the recon figures are
        // integrity-protected too.
        if ($cashRecon !== null && \Schema::hasColumn('fbr_day_close_reports', 'opening_float')) {
            $openingFloat = $cashRecon['opening_float'] ?? null;
            $countedCash = $cashRecon['counted_cash'] ?? null;
            $expectedCash = round((float) ($openingFloat ?? 0) + (float) $baseData['cash_amount']
                - (float) $riderFigures['cash_out'] + (float) $riderFigures['cash_in'], 2);
            $baseData['opening_float'] = $openingFloat;
            $baseData['counted_cash'] = $countedCash;
            $baseData['expected_cash'] = $expectedCash;
            $baseData['cash_variance'] = $countedCash !== null ? round((float) $countedCash - $expectedCash, 2) : null;
        }

        // Retry loop — max 3 attempts to handle rare concurrent report_number collisions
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return \DB::transaction(function () use ($companyId, $date, $baseData, $riderFigures, $localSummary) {
                    // Race-safe re-check inside transaction
                    $locked = FbrDayCloseReport::where('company_id', $companyId)
                        ->where('report_date', $date)->lockForUpdate()->first();
                    if ($locked) return $locked;

                    // Atomic MAX+1 — parses trailing digits from existing 'ZRPT-XXXXX' numbers.
                    // Far safer than count()+1 (which double-counts under concurrency).
                    // SUBSTRING_INDEX is MySQL-only — sqlite (test suite) computes in PHP;
                    // the row-level lock above keeps both paths race-safe.
                    $maxNum = in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
                        ? (int) FbrDayCloseReport::where('company_id', $companyId)
                            ->max(\DB::raw("CAST(SUBSTRING_INDEX(report_number, '-', -1) AS UNSIGNED)"))
                        : (int) FbrDayCloseReport::where('company_id', $companyId)
                            ->pluck('report_number')
                            ->map(fn ($n) => (int) \Illuminate\Support\Str::afterLast((string) $n, '-'))
                            ->max();
                    $reportNumber = 'ZRPT-' . str_pad($maxNum + 1, 5, '0', STR_PAD_LEFT);

                    $data = array_merge($baseData, ['report_number' => $reportNumber]);
                    $data['hash'] = hash('sha256', json_encode($data));
                    $report = FbrDayCloseReport::create($data);

                    // Task 691: pending-bill decision audit on the Z-report
                    // (PRA local_summary parity). Stored only when something
                    // was pending or handled. Schema-drift try/catch — the
                    // column may not exist on a prod box mid-deploy; the close
                    // must never fail over the informational summary.
                    $ls = $localSummary['provisional'] ?? null;
                    if ($ls && (($ls['count'] ?? 0) > 0 || ($ls['finalized'] ?? 0) > 0 || ($ls['deleted'] ?? 0) > 0)) {
                        try {
                            $report->forceFill(['local_summary' => $localSummary])->save();
                        } catch (\Throwable $e) {
                            // local_summary column missing pre-migration — skip detail
                        }
                    }

                    // Delivery Riders (Task 541): rider day detail on the
                    // Z-report. Same schema-drift try/catch pattern as PRA —
                    // never fail the close over reporting.
                    if (!empty($riderFigures['active'])) {
                        try {
                            $report->forceFill(['rider_summary' => $riderFigures])->save();
                        } catch (\Throwable $e) {
                            // rider_summary column missing pre-migration — skip detail
                        }
                    }
                    return $report;
                });
            } catch (\Illuminate\Database\QueryException $e) {
                // 23000 = Integrity constraint (unique violation)
                $isDuplicate = $e->getCode() === '23000'
                    || str_contains(strtolower($e->getMessage()), 'duplicate');
                if ($isDuplicate) {
                    // Case A: (company_id, report_date) raced — same day already closed by other request
                    $row = FbrDayCloseReport::where('company_id', $companyId)
                        ->where('report_date', $date)->first();
                    if ($row) return $row;
                    // Case B: report_number collision (no unique index, but defensive) → retry with fresh MAX
                    if ($attempt < 3) continue;
                }
                \Log::error('performDayClose failed', ['company' => $companyId, 'date' => $date, 'err' => $e->getMessage()]);
                throw $e;
            }
        }
        return null;
    }

    /**
     * 🚀 API: Auto-close one or all pending past day(s).
     * Safety: NEVER closes today or future dates.
     * Body: { date: 'YYYY-MM-DD' } OR { all: true }
     */
    public function apiAutoCloseDay(Request $request)
    {
        try {
            $companyId = app('currentCompanyId');
            $userId = Auth::guard('fbrpos')->id();
            $today = today()->format('Y-m-d');

            // Task 684 (ZFC waqia follow-up): the rush-recovery auto-close must
            // never sweep past undispatched delivery bills — the same guard the
            // manual close / hourly auto-close applies. Blocker days are SKIPPED
            // (reported back), other days still close.
            $company = Company::find($companyId);
            $closed = [];
            $skipped = [];
            if ($request->boolean('all')) {
                foreach ($this->getPendingDayCloses($companyId, 30) as $p) {
                    $pendingDel = $this->undispatchedDeliverySummary($companyId, $company, (string) $p['date']);
                    if ($pendingDel->count > 0) {
                        $skipped[] = ['date' => $p['date'], 'undispatched' => (int) $pendingDel->count];
                        \Log::warning('fbrpos apiAutoCloseDay skipped day — undispatched deliveries', [
                            'company_id' => $companyId, 'date' => $p['date'], 'undispatched' => (int) $pendingDel->count,
                        ]);
                        continue;
                    }
                    $r = $this->performDayClose($companyId, $p['date'], $userId, 'Auto-closed on next open (rush recovery)');
                    if ($r) $closed[] = ['number' => $r->report_number, 'date' => $p['date']];
                }
            } else {
                $date = $request->input('date');
                if (!$date) {
                    return response()->json(['ok' => false, 'error' => 'date required'], 422);
                }
                if ($date >= $today) {
                    return response()->json(['ok' => false, 'error' => 'Cannot auto-close today or future dates'], 422);
                }
                $pendingDel = $this->undispatchedDeliverySummary($companyId, $company, (string) $date);
                if ($pendingDel->count > 0) {
                    \Log::warning('fbrpos apiAutoCloseDay refused — undispatched deliveries', [
                        'company_id' => $companyId, 'date' => $date, 'undispatched' => (int) $pendingDel->count,
                    ]);
                    return response()->json([
                        'ok' => false,
                        'error' => __('pos.dayclose_blocked_undispatched', ['count' => (int) $pendingDel->count]),
                        'undispatched' => (int) $pendingDel->count,
                    ], 409);
                }
                $r = $this->performDayClose($companyId, $date, $userId, 'Auto-closed on next open (rush recovery)');
                if ($r) $closed[] = ['number' => $r->report_number, 'date' => $date];
            }

            return response()->json(['ok' => true, 'closed' => $closed, 'count' => count($closed), 'skipped' => $skipped]);
        } catch (\Throwable $e) {
            // A day-close failure can include SQL, filesystem, or upstream details. This
            // authenticated API is consumed directly by the counter UI, so never return
            // or concatenate that untrusted diagnostic text into a response or log line.
            \Log::error('fbrpos apiAutoCloseDay failed', [
                'operation' => $request->boolean('all') ? 'bulk' : 'single',
                'exception' => class_basename($e),
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Unable to auto-close the requested day. Please try again.',
            ], 500);
        }
    }

    public function create()
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        if ($company?->isSchoolFeePilot()) {
            return redirect()->away('/fbr-pos/school-fees');
        }
        if ($company?->isHospitalCollectionPilot()) {
            return redirect()->away('/fbr-pos/hospital');
        }

        // 💊 Pharmacy Mode (Task 1558) — Step 9, scale. A medical store runs a
        // 10,000-medicine catalogue; baking every row into the sale screen's
        // x-data froze the counter on boot (the PRA 11k-customer lesson). Above
        // the cap only the grid-visible subset is baked as an instant/OFFLINE
        // fallback and /fbr-pos/api/products/search becomes the source of truth
        // for lookups. A normal FBR shop is nowhere near the cap, so its screen
        // is baked exactly as before.
        $pharmacyMode = \App\Services\PosFeatureService::pharmacyLive($company);
        $pharmacyBatchTracking = \App\Services\PharmacyBatchService::trackingEnabled($company);
        $pharmacyLooseSale = $pharmacyMode
            && (bool) (\App\Services\PosFeatureService::forCompany($company)->loose_sale ?? false);
        // Near-expiry window = the shop's own setting (feature_flags rides
        // posConfigRev, so the baked number already joins the boot fingerprint).
        $pharmacyNearDays = \App\Services\PharmacyExpirySummaryService::windowDays($company);
        // 💊 Alternatives panel (Sep 2026): the FBR screen bakes no stock, so
        // the counter asks /pharmacy/stock-check when the company tracks
        // inventory. Column is in posConfigRev → fingerprint already covers it.
        $pharmacyInventoryOn = $pharmacyMode && (bool) ($company->inventory_enabled ?? false);

        $prodBase = Product::where('company_id', $companyId)->where('is_active', true);
        $productsTruncated = (clone $prodBase)->count() > self::PRODUCT_BAKE_CAP;
        $products = $productsTruncated
            // Grid-visible items first (those are the ones a tap can reach at
            // all), then the rest by name until the cap is full.
            ? (clone $prodBase)->orderByDesc('show_on_sale')->orderBy('name')
                ->limit(self::PRODUCT_BAKE_CAP)->get()
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()
            : $prodBase->orderBy('name')->get();

        $fbrReportingEnabled = (bool) $company->fbr_reporting_enabled;
        // The setup warning is an owner/company-admin concern. Keep the flag
        // server-side so cashier pages do not even render the notice.
        $fbrUser = Auth::guard('fbrpos')->user();
        $isFbrCompanyAdmin = $fbrUser?->role === 'company_admin';
        // The Khata page itself is manager-only. Bake the same verdict into the
        // sale screen so a cashier never sees a shortcut they cannot use.
        $canManageKhata = $fbrUser && !$fbrUser->isPosCashier();

        // 🧮 Pending Day-Close detection (rush/holiday recovery)
        $pendingDayCloses = $this->getPendingDayCloses($companyId, 10);

        // 🔥 Frequently sold products (last 30 days, top 12 by total qty sold)
        // Used by the bottom "Quick Add" tile grid on the create page so cashiers can
        // one-click add their routine high-velocity items without typing/searching.
        $topIds = \DB::table('fbr_pos_transaction_items as fi')
            ->join('fbr_pos_transactions as ft', 'ft.id', '=', 'fi.transaction_id')
            ->where('ft.company_id', $companyId)
            ->where('ft.created_at', '>=', now()->subDays(30))
            ->whereNotNull('fi.product_id')
            ->select('fi.product_id', \DB::raw('SUM(fi.quantity) as sold_qty'))
            ->groupBy('fi.product_id')
            ->orderByDesc('sold_qty')
            ->limit(12)
            ->pluck('fi.product_id')
            ->all();
        if (!empty($topIds)) {
            $orderClause = 'FIELD(id,' . implode(',', array_map('intval', $topIds)) . ')';
            $frequentProducts = Product::where('company_id', $companyId)
                ->where('is_active', true)
                ->where('show_on_sale', true)
                ->whereIn('id', $topIds)
                ->orderByRaw($orderClause)
                ->get();
        } else {
            // Cold start (no sales yet) — fall back to the first 12 active products by name
            // (grid tiles respect show_on_sale; hidden products stay searchable + billable)
            $frequentProducts = $products->where('show_on_sale', true)->take(12)->values();
        }

        // Phase 2: terminals, shift, loyalty, promotions
        $terminals = \App\Models\FbrPosTerminal::where('company_id', $companyId)->where('is_active', true)->orderBy('terminal_name')->get();
        $currentShift = \App\Models\FbrPosShift::where('company_id', $companyId)
            ->where('user_id', Auth::guard('fbrpos')->id())
            ->where('status', 'open')->latest('id')->first();
        $loyaltySettings = \App\Models\FbrPosLoyaltySetting::forCompany($companyId);
        if (!$this->fbrPlanAllows('loyalty_enabled')) {
            // Display-only mask (never saved): plan without loyalty must not
            // offer redemption on the sale screen; store() rejects it too.
            $loyaltySettings->is_enabled = false;
        }
        $heldCount = \App\Models\FbrPosHeldSale::where('company_id', $companyId)->count();
        $activePromos = $this->fbrPlanAllows('deals_enabled')
            ? \App\Models\FbrPosPromotion::where('company_id', $companyId)
                ->where('is_active', true)->orderByDesc('id')->limit(20)->get()
            : collect();

        // Peti (Wholesale) Rate (Task 1414): server-computed peti rates for the
        // sale screen. Cost price NEVER reaches the browser — only the finished
        // customer-facing rate. When the switch is OFF the map is empty, so the
        // screen behaves exactly as before (no bake, no decision, no UI).
        // hasColumn-guarded: a live DB that predates the migration degrades to
        // "feature off" instead of 500ing the sale screen (prod schema drift).
        $petiRateEnabled = \Illuminate\Support\Facades\Schema::hasColumn('companies', 'fbr_peti_rate_enabled')
            && \Illuminate\Support\Facades\Schema::hasColumn('products', 'pack_size')
            && (bool) ($company->fbr_peti_rate_enabled ?? false);
        $petiRates = $petiRateEnabled
            ? \App\Services\FbrPetiRateService::ratesForProducts(
                $company, $products,
                \App\Services\BranchStockService::writeBranchId($companyId, null)
            )
            : [];

        // 🌐 Classic create screen RETIRED (Aug 2026, owner order): the universal
        // screen is the ONLY FBR sale screen — fbr_universal_enabled no longer
        // consulted. fbr-pos/create.blade.php kept on disk as a DEAD file (PRA
        // convention: keep legacy views for reviewable diffs, never render them).
        $viewName = 'fbr-pos.universal';

        // Universal screen needs the customer list for its phone-lookup bar.
        // Task 100 (Aug 2026): never bake thousands of customers — over the cap
        // bake only the most-recently-active subset (instant/OFFLINE fallback);
        // /fbr-pos/api/customer-search is the source of truth for lookups.
        $custBakeCap = 500;
        $customersTruncated = false;
        $customers = collect();
        if ($viewName === 'fbr-pos.universal') {
            $custBase = \App\Models\PosCustomer::where('company_id', $companyId)->where('is_active', true);
            $customersTruncated = (clone $custBase)->count() > $custBakeCap;
            $customers = $customersTruncated
                ? (clone $custBase)->orderByDesc('updated_at')->limit($custBakeCap)
                    ->get(['id', 'name', 'phone', 'khata_balance'])
                    ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()
                : $custBase->orderBy('name')->get(['id', 'name', 'phone', 'khata_balance']);
        }

        // 🛠 Services (Task 1272 — PRA port): non-stock service items (repairs
        // etc.) baked like PRA allServices; they sell as product_id-NULL lines
        // carrying their own tax_rate/is_tax_exempt (item-level FBR compliance).
        $services = \App\Models\PosService::where('company_id', $companyId)
            ->where('is_active', true)->orderBy('name')->get();

        // 🍔 Deals (Task 1273 — FBR twin of PRA deals): active fixed-price combos
        // baked with a SERVER-computed per-unit allocation preview (net/tax) so
        // client totals mirror the store() allocation exactly. Deals whose
        // components are missing/inactive are unsellable and never baked.
        $activeDeals = [];
        if ($this->fbrPlanAllows('deals_enabled') && \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deals')) {
            $choiceTablesReady = $this->fbrDealChoiceTablesReady();
            $dealRows = \App\Models\FbrPosDeal::where('company_id', $companyId)
                ->where('is_active', true)
                ->with($choiceTablesReady ? ['items', 'choiceGroups.options'] : ['items'])
                ->orderBy('name')->get()
                ->filter(fn ($d) => $d->isAvailableAt());
            $choiceOptionProductIds = $choiceTablesReady
                ? $dealRows->flatMap(fn ($deal) => $deal->choiceGroups->flatMap(fn ($group) => $group->options->pluck('product_id')))->unique()
                : collect();
            $choiceOptionProducts = $choiceOptionProductIds->isNotEmpty()
                ? Product::where('company_id', $companyId)->where('is_active', true)->whereIn('id', $choiceOptionProductIds)->get()->keyBy('id')
                : collect();
            foreach ($dealRows as $dealRow) {
                // Choice products alter tax/price allocation. Use the first
                // allowed option only as an initial display preview; the cashier
                // picker recomputes it from their actual choice before cart add,
                // and store() recomputes it again from the locked deal.
                // Ignore groups whose usable option list is empty. Old/test rows
                // can retain a group after its products were retired; it must not
                // force a sale-screen choice modal for a fixed-only deal.
                $usableChoiceGroups = $choiceTablesReady ? $dealRow->choiceGroups
                    ->filter(fn ($group) => $group->options->contains(
                        fn ($option) => $choiceOptionProducts->has((int) $option->product_id)
                    )) : collect();
                // A persisted choice group is required. Do not offer a deal
                // whose group has no active company-owned option; checkout uses
                // the identical rule under the deal lock.
                if ($choiceTablesReady && $usableChoiceGroups->count() !== $dealRow->choiceGroups->count()) {
                    continue;
                }
                $previewChoices = $usableChoiceGroups->map(function ($group) use ($choiceOptionProducts) {
                    $option = $group->options->first(
                        fn ($option) => $choiceOptionProducts->has((int) $option->product_id)
                    );
                    return $option ? ['group_id' => (int) $group->id, 'product_id' => (int) $option->product_id] : null;
                })->filter()->values()->all();
                $units = $this->fbrAllocateDealUnits($dealRow, $previewChoices);
                if (empty($units)) { continue; }
                $quota = $dealRow->quotaMetadata();
                $net = 0.0;
                foreach ($units as $u) { $net += $u['unit_net']; }
                $activeDeals[] = [
                    'id' => (int) $dealRow->id,
                    'name' => (string) $dealRow->name,
                    'description' => (string) ($dealRow->description ?? ''),
                    'price' => round((float) $dealRow->price, 2),
                    'net_price' => round($net, 2),
                    'tax_amount' => round((float) $dealRow->price - $net, 2),
                    'components' => array_map(fn ($u) => [
                        'product_id' => (int) $u['product']->id,
                        'name' => (string) $u['product']->name,
                        'quantity' => (int) $u['component_qty'],
                    ], $units),
                    // Fixed components are supplied separately from the preview
                    // list above: choice deals need the browser to recompute its
                    // display tax preview after the cashier selects a different
                    // eligible product.
                    'fixed_components' => $dealRow->items->map(fn ($item) => [
                        'product_id' => (int) $item->product_id,
                        'quantity' => (int) $item->quantity,
                    ])->values(),
                    'choice_groups' => $usableChoiceGroups->map(fn ($group) => [
                        'id' => (int) $group->id,
                        'label' => (string) $group->label,
                        'quantity' => (int) $group->quantity,
                        'options' => $group->options->map(function ($option) use ($choiceOptionProducts) {
                            $product = $choiceOptionProducts->get((int) $option->product_id);
                            return $product ? [
                                'product_id' => (int) $product->id,
                                'name' => (string) $product->name,
                                'price' => (float) ($product->default_price ?? 0),
                                'tax_rate' => (($product->tax_type ?? 'standard') === 'exempt' || (bool) ($product->is_third_schedule ?? false))
                                    ? 0.0 : (float) ($product->default_tax_rate ?? 18),
                                'is_tax_exempt' => (($product->tax_type ?? 'standard') === 'exempt'),
                                'is_third_schedule' => (bool) ($product->is_third_schedule ?? false),
                            ] : null;
                        })->filter()->values(),
                    ])->values(),
                    ...$quota,
                ];
            }
        }

        // OFFLINE-FIRST BOOT (Aug 2026 — PRA port): fingerprint baked into the
        // page so a SW-cached copy of this screen can detect staleness via
        // /fbr-pos/api/boot-check. offlineAllowed = plan gate for NEW offline
        // queueing (baked, so it also joins the settings fingerprint).
        $offlineAllowed = $this->fbrPlanAllows('offline_enabled');
        $bootFp = $this->fbrBootFingerprint($company, Auth::guard('fbrpos')->user());

        // Task 1271: per-user grid visibility prefs (PRA parity) — keys are
        // "product:ID"; user pref overrides admin show_on_sale BOTH directions.
        $userGridPrefs = \App\Models\PosUserItemPref::mapForFbrUser(Auth::guard('fbrpos')->id());

        // Task 1389: baked store-slip REPRINT verdict — the held-sales modal and
        // the post-billing receipt popup hide their Store Slip / Re-send buttons
        // on this flag; the slip routes and the print-job endpoint re-enforce the
        // SAME verdict (PosAccessService::kotReprintAllowed — PRA twin).
        $canKotReprint = \App\Services\PosAccessService::kotReprintAllowed(
            Auth::guard('fbrpos')->user(), $company
        );

        // Units follow the shop's business category (PosUnitCatalog): the
        // quick-create select, the per-line unit select, the new-item default
        // and the decimal/value-mode rule all read this ONE grouped list.
        $uomGroups = \App\Services\PosUnitCatalog::groupsFor($company);

        return response(view($viewName, compact(
            'company', 'products', 'services', 'fbrReportingEnabled', 'frequentProducts',
            'terminals', 'currentShift', 'loyaltySettings', 'heldCount', 'activePromos',
            'pendingDayCloses', 'customers', 'customersTruncated', 'bootFp', 'offlineAllowed',
            'userGridPrefs', 'activeDeals', 'isFbrCompanyAdmin', 'canManageKhata', 'canKotReprint',
            'petiRates', 'petiRateEnabled',
            // 💊 Pharmacy Mode (Task 1558)
            'pharmacyMode', 'pharmacyBatchTracking', 'pharmacyLooseSale', 'pharmacyNearDays',
            'pharmacyInventoryOn',
            'productsTruncated', 'uomGroups'
        )))
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
        ->header('X-TaxNest-Sale-Document', 'fbr')
        ->header('Pragma', 'no-cache')
        ->header('Expires', '0');
    }

    /**
     * OFFLINE-FIRST SALE SCREEN (Aug 2026 — FBR port of PRA): the service worker
     * serves /fbr-pos/create cache-first (SALE_CACHE in public/sw.js). This
     * fingerprint — baked into the rendered page AND served by bootCheck() —
     * lets a cached copy detect that it is stale (new deploy, catalog change,
     * settings change, user/company switch) and reload itself once.
     * NEVER hash raw companies.updated_at (frequent writers → reload loop);
     * posConfigRev() hashes an explicit whitelist incl. fbr_reporting_enabled.
     */
    private function fbrBootFingerprint(Company $company, $user): array
    {
        $companyId = $company->id;
        $agg = function ($query) {
            $row = $query->selectRaw('COUNT(*) AS cnt, MAX(updated_at) AS mx')->first();
            return ($row->cnt ?? 0) . ':' . (string) ($row->mx ?? '');
        };
        $promoAgg = $agg(\App\Models\FbrPosPromotion::where('company_id', $companyId));
        // Deals are baked into the sale screen (Task 1273) — add/edit/delete
        // must refresh SW-cached copies. Schema guard covers the deploy-before-
        // migrate window on PROD.
        $dealAgg = \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deals')
            ? $agg(\App\Models\FbrPosDeal::where('company_id', $companyId))
            : '0:';
        $choiceGroupsAgg = $this->fbrDealChoiceTablesReady()
            ? $agg(\App\Models\FbrPosDealChoiceGroup::whereIn('deal_id', \App\Models\FbrPosDeal::where('company_id', $companyId)->select('id')))
            : '0:';
        $choiceOptionsAgg = $this->fbrDealChoiceTablesReady()
            ? $agg(\App\Models\FbrPosDealChoiceOption::whereIn('group_id', \App\Models\FbrPosDealChoiceGroup::whereIn(
                'deal_id', \App\Models\FbrPosDeal::where('company_id', $companyId)->select('id')
            )->select('id')))
            : '0:';
        $dealUsageAgg = \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_usages')
            ? $agg(\Illuminate\Support\Facades\DB::table('fbr_pos_deal_usages')->where('company_id', $companyId))
            : '0:';
        $catalogRev = md5(implode('|', [
            $agg(Product::where('company_id', $companyId)),
            // Services are baked into the sale screen (Task 1272) — a service
            // add/edit must refresh SW-cached copies, same rule as products.
            $agg(\App\Models\PosService::where('company_id', $companyId)),
            $promoAgg,
            $dealAgg,
            $choiceGroupsAgg,
            $choiceOptionsAgg,
            $dealUsageAgg,
            $agg(\App\Models\FbrPosTerminal::where('company_id', $companyId)),
            // Promotions AND deals carry date windows — a day change must refresh
            // the screen, but ONLY for companies that actually have them (PRA
            // deals lesson: no needless morning reload churn for the rest).
            (str_starts_with($promoAgg, '0:') && str_starts_with($dealAgg, '0:')) ? '' : now()->toDateString(),
            // Peti (Wholesale) Rate (Task 1414): the baked peti rate is derived
            // from avg purchase COST — which changes on every purchase WITHOUT
            // touching products.updated_at. Fold an InventoryStock aggregate in
            // so a fresh kharid busts the SW-cached screen (otherwise a cached
            // screen keeps deriving the peti rate from a stale cost). ONLY for
            // companies with the switch ON — no cost-write churn for the rest.
            // hasColumn-guarded so a pre-migration DB degrades to "off", never 500.
            (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'fbr_peti_rate_enabled')
                && (bool) ($company->fbr_peti_rate_enabled ?? false))
                ? $agg(\App\Models\InventoryStock::where('company_id', $companyId))
                : '',
        ]));

        $settingsRev = md5(json_encode([
            $company->posConfigRev(),
            optional($user->updated_at)->timestamp,
            (string) ($user->role ?? ''),
            $agg(\App\Models\FbrPosLoyaltySetting::where('company_id', $companyId)),
            // Plan gates baked into the screen — a plan change (upgrade/downgrade)
            // must refresh the offline-cached copy.
            (bool) $this->fbrPlanAllows('offline_enabled'),
            (bool) $this->fbrPlanAllows('deals_enabled'),
            (bool) $this->fbrPlanAllows('loyalty_enabled'),
            // Task 1271: per-user grid prefs are BAKED into the screen — a
            // toggle/reset must refresh the SW-cached copy (PRA twin rule).
            \App\Models\PosUserItemPref::mapForFbrUser($user->id),
            // Task 1389: the store-slip REPRINT verdict is BAKED into the screen —
            // flipping the Customize switch or a Custom Access tick must refresh
            // the offline-cached copy, or a cached screen keeps showing (and
            // firing) buttons the server now refuses.
            (bool) \App\Services\PosAccessService::kotReprintAllowed($user, $company),
            // Caller ID is BAKED as "switch AND plan/add-on gate" (PRA twin rule).
            // The switch alone rides posConfigRev, but a plan change or an add-on
            // purchase moves the verdict WITHOUT touching the column.
            (bool) \App\Services\PosFeatureService::callerIdLive($company),
            // 💊 Pharmacy Mode (Task 1558): the mode, batch tracking and loose
            // sale are all BAKED into the screen (medicine block on every product
            // row, batch chip, loose button, Rx chip). Turning the mode on while a
            // cached copy is open must refresh it, and the same verdict rides a
            // plan change/add-on that never touches the company row.
            (bool) \App\Services\PosFeatureService::pharmacyLive($company),
            (bool) \App\Services\PharmacyBatchService::trackingEnabled($company),
        ]));

        $screenPath = resource_path('views/fbr-pos/universal.blade.php');
        return [
            'u' => (int) $user->id,
            'c' => (int) $companyId,
            // Task 658: baked i18n = used-keys subset — lang-file-only edits
            // must refresh cached copies (see PRA twin note).
            // Keep the shell hash inside the existing 's' key so legacy cached
            // documents (whose JavaScript knows only the old key set) still see
            // a mismatch after a layout/runtime-only deploy.
            's' => \App\Support\PosSaleShellRevision::bootScreenRevision(
                'fbr',
                is_file($screenPath) ? (string) @filemtime($screenPath) : '0',
                \App\Support\PosI18n::langRev()
            ),
            'cat' => $catalogRev,
            'set' => $settingsRev,
        ];
    }

    /**
     * 🍔 DEALS ALLOCATION (Task 1273) — FBR IMS reporting is ITEM-LEVEL, so a
     * fixed-price deal must be stored as real component rows, each carrying its
     * own FBR tax rate, whose gross amounts sum EXACTLY to the deal price.
     *
     * Per-deal-UNIT allocation (drift-free): the deal price P (tax-INCLUSIVE
     * gross) is split across components in integer paisa, proportional to
     * (product.default_price × component qty), using sequential-remainder
     * rounding so Σ unit_gross = P exactly. Per component: tax rate comes from
     * the product (exempt / Third-Schedule → 0, same rule as store()'s
     * product lines), unit_net = gross ÷ (1 + r/100), unit_tax = gross − net.
     * Row values for dealQty D are per-unit × D (2dp × int = exact, no drift).
     *
     * Returns [] when any component product is missing or inactive (deal is
     * unsellable) — callers skip the deal (create bake) or reject the sale.
     */
    private function fbrAllocateDealUnits(\App\Models\FbrPosDeal $deal, mixed $postedChoices = []): array
    {
        $components = $deal->items->concat($this->fbrDealChoiceComponents($deal, $postedChoices));
        if ($components->isEmpty()) { return []; }

        $productIds = $components->pluck('product_id')->map(fn ($v) => (int) $v)->all();
        $productMap = Product::where('company_id', $deal->company_id)
            ->where('is_active', true)
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $rows = [];
        $sumW = 0;
        foreach ($components as $comp) {
            $product = $productMap->get((int) $comp->product_id);
            if (!$product) { return []; } // component gone → deal unsellable
            $qty = max(1, (int) $comp->quantity);
            // Weight in integer paisa; a zero-priced component gets weight 0
            // (equal-split fallback below covers the all-zero pathological case).
            $w = (int) round(((float) ($product->default_price ?? 0)) * 100) * $qty;
            $rows[] = [
                'product' => $product,
                'component_qty' => $qty,
                'w' => max(0, $w),
                'choice_group_id' => $comp->choice_group_id ?? null,
                'choice_group_label' => $comp->choice_group_label ?? null,
            ];
            $sumW += max(0, $w);
        }
        if ($sumW <= 0) {
            // All components priced 0 → equal split.
            foreach ($rows as &$r0) { $r0['w'] = 1; }
            unset($r0);
            $sumW = count($rows);
        }

        // Sequential-remainder split of P (paisa) — Σ shares = P exactly.
        $remaining = (int) round(((float) $deal->price) * 100);
        $remW = $sumW;
        $units = [];
        $n = count($rows);
        foreach ($rows as $i => $r) {
            if ($i === $n - 1) {
                $gPaisa = $remaining;
            } else {
                $gPaisa = $remW > 0 ? (int) round($remaining * $r['w'] / $remW) : 0;
                $gPaisa = max(0, min($gPaisa, $remaining));
            }
            $remaining -= $gPaisa;
            $remW -= $r['w'];

            $product = $r['product'];
            $isThird = (bool) ($product->is_third_schedule ?? false);
            $isExempt = (($product->tax_type ?? 'standard') === 'exempt') || $isThird;
            $rate = $isExempt ? 0.0 : (float) ($product->default_tax_rate ?? 18);

            $gross = round($gPaisa / 100, 2);
            $net = $rate > 0 ? round($gross / (1 + $rate / 100), 2) : $gross;
            $tax = round($gross - $net, 2);

            $units[] = [
                'product' => $product,
                'component_qty' => $r['component_qty'],
                'choice_group_id' => $r['choice_group_id'],
                'choice_group_label' => $r['choice_group_label'],
                'unit_gross' => $gross,
                'unit_net' => $net,
                'unit_tax' => $tax,
                'tax_rate' => $rate,
                'is_tax_exempt' => $isExempt,
                'is_third_schedule' => $isThird,
            ];
        }
        return $units;
    }

    /**
     * GET /fbr-pos/api/boot-check — tiny freshness probe for the SW-cached sale
     * screen. Never cached ('/api/' is in the SW skip list; no-store headers).
     */
    public function bootCheck()
    {
        $user = Auth::guard('fbrpos')->user();
        $company = Company::find(app('currentCompanyId'));
        if (!$user || !$company) {
            return response()->json(['ok' => false], 401);
        }
        return response()->json(['ok' => true, 'fp' => $this->fbrBootFingerprint($company, $user)])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Support-only startup telemetry for the FBR sale screen. The browser sends
     * only a bounded error summary; authenticated context identifies the shop.
     */
    public function bootDiagnostics(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        Log::warning('FBR POS sale boot diagnostic', [
            'company_id' => app('currentCompanyId'),
            'user_id' => $user?->id,
            'variant' => 'fbr',
            'reason' => substr((string) $request->input('reason', 'unknown'), 0, 80),
            'message' => substr((string) $request->input('message', ''), 0, 180),
            'online' => $request->boolean('online'),
            'controlled' => $request->boolean('controlled'),
        ]);
        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        // Never reinterpret tuition as retail goods or an exempt/zero-rate sale.
        abort_if($company?->isSchoolFeePilot(), 422, __('pos.school_use_fee_desk'));
        abort_if($company?->isHospitalCollectionPilot(), 422, __('pos.hospital_use_collection_desk'));

        // The universal cart and its queued copies call a fixed PKR discount "amount".
        // Normalize only the order-level name before validation and persistence.
        if ($request->input('discount_type') === 'amount') {
            $request->merge(['discount_type' => 'fixed']);
        }

        // 🧹 Server-side empty-row scrub — defense-in-depth in case JS cleanEmptyItems missed any
        $rawItems = $request->input('items', []);
        if (is_array($rawItems)) {
            $cleanItems = array_values(array_filter($rawItems, function ($it) {
                if (!is_array($it)) return false;
                $name = trim((string)($it['item_name'] ?? ''));
                $qty = (float)($it['quantity'] ?? 0);
                $price = (float)($it['unit_price'] ?? 0);
                return $name !== '' && $qty > 0 && $price > 0;
            }));
            $request->merge(['items' => $cleanItems]);
        }

        try {
            $request->validate([
            'items' => 'required|array|min:1',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.001',
            'items.*.unit_price' => 'required|numeric|min:0.01',
            'items.*.hs_code' => 'nullable|string|max:20',
            'items.*.uom' => ['nullable', 'string', \App\Services\PosUnitCatalog::rule()],
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.is_tax_exempt' => 'nullable|boolean',
            // Peti (Wholesale) Rate (Task 1414): receipt/report marker only —
            // the billed unit_price stays authoritative. Stored solely so the
            // receipt shows the "Peti rate" badge; never re-prices the line.
            'items.*.is_peti_rate' => 'nullable|boolean',
            // Services (Task 1272): id into pos_services — when present the server
            // resolves the AUTHORITATIVE tax_rate/is_tax_exempt from the DB row.
            'items.*.service_id' => 'nullable|integer|min:1',
            // Deals (Task 1273): id into fbr_pos_deals — the server resolves the
            // deal from the DB and expands it into component rows at the
            // server-enforced price; client price/tax values are never trusted.
            'items.*.deal_id' => 'nullable|integer|min:1',
            'items.*.item_discount' => 'nullable|numeric|min:0',
            'items.*.value_input' => 'nullable|numeric|min:0.01',
            // Per-item Store note (Task 1403) — printed on the store slip. max:190
            // matches the column and the write-path trim, so an over-long note is
            // rejected up front instead of being silently shortened on save.
            'items.*.special_notes' => 'nullable|string|max:190',
            // 💊 Pharmacy Mode (Task 1558). Both are HINTS: batch_id is the
            // cashier's manual override of FEFO (re-resolved and re-checked
            // server-side), loose_units is the count of single tablets handed
            // over (the billed fraction is derived here, never trusted from the
            // client). Outside pharmacy mode both are ignored outright.
            'items.*.batch_id' => 'nullable|integer|min:1',
            'items.*.loose_units' => 'nullable|integer|min:1|max:100000',
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:20',
            'customer_ntn' => 'nullable|string|max:30',
            // 'credit' = Udhaar/Khata sale (Aug 2026 — Retail Core): requires a saved
            // customer; amount lands in fbr_customer_ledgers + pos_customers.khata_balance.
            'payment_method' => 'required|in:cash,card,bank_transfer,online,credit',
            'discount_type' => 'nullable|in:percentage,fixed',
            'discount_value' => 'nullable|numeric|min:0',
            'terminal_id' => 'nullable|integer',
            'customer_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('pos_customers', 'id')->where('company_id', $companyId)],
            'promotion_id' => 'nullable|integer',
            'promotion_code' => 'nullable|string|max:50',
            'loyalty_points_redeemed' => 'nullable|integer|min:0',
            'cash_received' => 'nullable|numeric|min:0',
            'payment_breakdown' => 'nullable|array',
            'payment_breakdown.*.method' => 'required_with:payment_breakdown|string',
            'payment_breakdown.*.amount' => 'required_with:payment_breakdown|numeric|min:0',
            'tax_inclusive' => 'nullable|boolean',
            // Task 156: order-type + delivery-address SNAPSHOT — frozen on the
            // bill so later edits to the customer's saved address never rewrite
            // receipts. Feeds the Pending Deliveries panel (Task 122).
            'order_type' => 'nullable|string|max:20',
            'delivery_address' => 'nullable|string|max:500',
            // OFFLINE-FIRST FBR POS (Aug 2026 — PRA port): client idempotency UUID
            // rides on EVERY attempt; queued-bill replays also carry the ORIGINAL
            // sale moment + cashier + branch so a next-morning sync books the bill
            // under the right date/user/branch (server clamps + company-checks).
            'offline_uuid' => 'nullable|string|max:64',
            'offline_queued_at' => 'nullable|date',
            'offline_queued_by' => 'nullable|integer',
            'offline_branch_id' => 'nullable|integer',
            // Task 1271: recalled-draft settlement — the sale claims/consumes the
            // draft server-side (atomic; prevents two cashiers billing one draft).
            'draft_id' => 'nullable|integer',
            // (Khata upgrade Aug 2026) explicit owner/manager override of the
            // per-customer udhaar hadd. A cashier posting this flag is still
            // hard-blocked below — the flag alone never bypasses the limit.
            'khata_limit_override' => 'nullable|boolean',
            // 💊 Prescription capture (Task 1558, step 8). Pharmacy-only: the
            // fields are IGNORED outright below unless the mode is live, so a
            // non-pharmacy shop cannot use the bill as a file-upload channel.
            // The image arrives as a data URL because the bill posts as JSON
            // (and may sit in the offline queue before it ever reaches us).
            'doctor_name' => 'nullable|string|max:150',
            'patient_name' => 'nullable|string|max:150',
            'prescription_image' => 'nullable|string|max:6000000',
            ]);
        } catch (\Illuminate\Validation\ValidationException $ve) {
            Log::warning('FBR POS Store: validation failed', [
                'errors' => $ve->errors(),
                'item_count' => count($request->input('items', [])),
                'payment_method' => $request->input('payment_method'),
            ]);
            throw $ve;
        }

        // A credit sale is never anonymous. Do this before any invoice, quota,
        // stock or ledger mutation so a forged payload cannot create a bill that
        // says "credit" without a customer ledger entry.
        if ($request->input('payment_method') === 'credit' && !$request->filled('customer_id')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'customer_id' => __('pos.udhaar_pick_customer'),
            ]);
        }

        // A UUID identifies one sale, including after authorized day-close deletion.
        // Prefer live data so later fiscal acknowledgements and print details are preserved.
        $offlineUuid = trim((string) $request->input('offline_uuid', ''));
        $offlineUuidColumnExists = $offlineUuid !== '' && \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'offline_uuid');
        if ($offlineUuidColumnExists && ($replay = $this->replaySale($request, $company, $companyId, $offlineUuid))) {
            return $replay;
        }

        // ── Task 1271: DRAFT SETTLEMENT (one-winner protocol) ────────────────────
        // A sale settling a recalled draft carries draft_id. The AUTHORITATIVE
        // claim is a conditional DELETE of the draft row INSIDE the same DB
        // transaction that creates the sale (see the closure below): the row's
        // InnoDB lock serializes competing settlements — even two tabs of the
        // SAME cashier with different offline_uuids — so exactly one wins. A
        // failed sale rolls the delete back (draft survives, retry works); a
        // lost claim aborts via FbrDraftConflictException before any fiscal row.
        $draftId = (int) $request->input('draft_id', 0);
        if ($draftId > 0 && !\Illuminate\Support\Facades\Schema::hasTable('fbr_pos_drafts')) {
            $draftId = 0; // not-yet-migrated PROD window — sale proceeds draft-less
        }

        $fbrEnabled = (bool) $company->fbr_reporting_enabled;
        // 💾 SAVE AS PROVISIONAL (universal sale screen) — cashier explicitly asked
        // for a local bill (no FBR submission now). Same semantics as a local-mode
        // sale: invoice_mode='local' + fbr_status='local'. Promote later via F10.
        $saveAsProvisional = $request->boolean('save_as_provisional');

        // Order-type flow rules (owner, Jul 2026 — PRA parity, Task 164): on restaurant-ish
        // companies (order-type widget visible = any of tables/kot/kitchen/delivery on),
        // provisional bills are DELIVERY-only — Dine-In uses the Hold/KOT/recall procedure,
        // Takeaway is billed directly as final. Only enforced when the client sent
        // order_type (older queued offline payloads lack it — never strand a replay).
        if ($saveAsProvisional && $request->filled('order_type') && $request->input('order_type') !== 'delivery') {
            $flowFeatures = \App\Services\PosFeatureService::forCompany($company);
            if (($flowFeatures->tables ?? false) || ($flowFeatures->kot ?? false) || ($flowFeatures->kitchen ?? false) || ($flowFeatures->delivery ?? false)) {
                $flowMsg = __('pos.provisional_delivery_only_flow');
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'error' => $flowMsg, 'message' => $flowMsg], 422);
                }
                return back()->withInput()->with('error', $flowMsg);
            }
        }

        if ($saveAsProvisional) {
            // Deliberate provisional — editable/deletable via F10 Local modal until promoted.
            $invoiceMode = 'local';
            $initialFbrStatus = 'local';
        } elseif ($fbrEnabled) {
            $invoiceMode = 'fbr';
            $initialFbrStatus = 'pending';
        } else {
            // FBR-reporting-OFF company, FINAL sale. Must NOT be local-mode — local
            // hides the bill from transactions/KPIs (which filter to fbr/NULL) and
            // pollutes the F10 provisional modal where cashiers could edit/delete a
            // final bill. 'fbr' mode + NULL fbr_status = normal bill, no FBR
            // involvement (fail-queue/retry/promote all key off fbr_status).
            $invoiceMode = 'fbr';
            $initialFbrStatus = null;
        }

        // OFFLINE-FIRST FBR POS (Aug 2026 — PRA port): honor the ORIGINAL sale
        // moment + cashier + branch for offline-queued bills. Only trusted when
        // the request also carries an offline_uuid (came through the offline
        // queue). Timestamp clamped to [now-3d, now] — a wrong PC clock or a
        // stale queue can never back-date beyond the wash window or post-date.
        // Attribution only sticks when the claimed user/branch belongs to THIS
        // company (spoof-safe) AND the plan actually includes offline billing —
        // server-side gate so a hand-crafted POST can't backdate bills on a
        // package without the offline feature (offline_uuid dedupe itself stays
        // ungated: it must ALWAYS work to stop lost-response duplicates).
        $offlineQueuedAt = null;
        $offlineQueuedBy = null;
        $offlineBranchId = $offlineUuidColumnExists ? PosSaleReplay::requestedBranch($request) : null;
        if ($offlineUuidColumnExists && $this->fbrPlanAllows('offline_enabled')) {
            if ($request->filled('offline_queued_at')) {
                try {
                    // Browser sends UTC ISO ("...Z") — convert to app TZ (Asia/Karachi)
                    // or the stored created_at lands 5h early → wrong business day.
                    $qa = \Carbon\Carbon::parse($request->input('offline_queued_at'))->setTimezone(config('app.timezone'));
                    if ($qa->lt(now()->subDays(3))) {
                        $qa = now()->subDays(3);
                    }
                    if ($qa->gt(now())) {
                        $qa = now();
                    }
                    $offlineQueuedAt = $qa;
                } catch (\Throwable $e) {
                    $offlineQueuedAt = null;
                }
            }
            if ($request->filled('offline_queued_by')) {
                $qbId = (int) $request->input('offline_queued_by');
                if ($qbId > 0 && $qbId !== (int) Auth::guard('fbrpos')->id()) {
                    $offlineQueuedBy = \App\Models\User::where('id', $qbId)
                        ->where('company_id', $companyId)
                        ->value('id');
                }
            }

        }

        $prospectiveQuota = \App\Services\ProspectiveSubscriptionPolicy::available()
            && (\App\Services\PlanLimitService::getActiveSubscription($companyId)?->hasLifecycleSnapshot() ?? false);
        try {
            $transaction = DB::transaction(function () use ($request, $companyId, $company, $invoiceMode, $initialFbrStatus, $offlineUuid, $offlineUuidColumnExists, $offlineQueuedAt, $offlineQueuedBy, $offlineBranchId, $draftId, $prospectiveQuota) {
                // Serialize UUID claims and new-policy capacity checks before any
                // mutation. Use current reads after waiting for another checkout.
                if ($prospectiveQuota || $offlineUuidColumnExists) {
                    Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
                }
                if ($offlineUuidColumnExists && ($replay = $this->replaySale($request, $company, $companyId, $offlineUuid, true))) {
                    return $replay;
                }
                if ($prospectiveQuota) {
                    $context = \App\Services\ProspectiveQuotaGuard::context($companyId);
                    \App\Services\FbrProspectiveQuotaRetention::assertCapacity($companyId, $context);
                }

                // ── Task 1271: ATOMIC DRAFT CONSUME = THE CLAIM ──────────────
                // Conditional DELETE first: DELETE has no affected-rows-on-
                // unchanged-values gotcha, and the row lock serializes every
                // competing settlement (same OR different user). 0 rows = the
                // draft is gone (already billed) or freshly locked by someone
                // else → abort the WHOLE sale before any serial/fiscal work.
                // A later failure in this closure rolls the delete back too —
                // creation and consumption are one transactional protocol.
                $draft = null;
                if ($draftId > 0) {
                    $draft = \App\Models\FbrPosDraft::where('company_id', $companyId)->whereKey($draftId)->lockForUpdate()->first();
                    $consumed = \App\Models\FbrPosDraft::where('company_id', $companyId)
                        ->where('id', $draftId)
                        ->lockFreeFor((int) (Auth::guard('fbrpos')->id() ?? 0))
                        ->delete();
                    if (!$consumed) {
                        throw new \App\Exceptions\FbrDraftConflictException($draftId);
                    }
                }

                $selectedId = $request->filled('customer_id') ? (int) $request->customer_id : null;
                $savedContact = $selectedId !== null && (int) ($draft->customer_id ?? 0) === $selectedId ? $draft : null;
                \App\Services\PosCustomerPhoneIdentity::assertSelectionPhone((int) $companyId, $selectedId, $request->input('customer_phone'), $savedContact, $offlineQueuedAt);
                $customerPhone = $savedContact ? $savedContact->customer_phone : $request->customer_phone;

                $subtotal = 0;
                $totalTax = 0;
                $itemsData = [];

                $defaultTaxRate = 18;

                // ── PER-BRANCH STOCK (Task 1365) ─────────────────────────────────
                // Every stock read and write below is keyed to the branch this
                // BILL belongs to — never the session selector. An owner ringing
                // up from another shop, or an offline bill synced later, must
                // still move the maal of the branch that actually sold it.
                // NULL for a company with no branches (single-shop, unchanged).
                $billBranchId = \App\Services\BranchStockService::writeBranchId(
                    $companyId,
                    $offlineBranchId ?? (app()->bound('currentBranchId') ? app('currentBranchId') : null)
                );
                $branchStockScope = function ($query) use ($billBranchId) {
                    // STRICT: a branch-less row must not leak into a branch's
                    // figures (healLegacyRows has already adopted them anyway).
                    return $billBranchId ? $query->where('branch_id', $billBranchId) : $query->whereNull('branch_id');
                };

                // ── COST SNAPSHOT (Munafa report, Aug 2026) ──────────────────────
                // Freeze the purchase cost per line at SALE time so later purchase
                // rate changes never rewrite profit history. avg first, last as
                // fallback; manual items (no product_id) stay NULL = cost unknown.
                $costProductIds = collect($request->items)->pluck('product_id')->filter()->unique()->values();
                $costMap = $costProductIds->isEmpty() ? collect() :
                    $branchStockScope(\App\Models\InventoryStock::where('company_id', $companyId))
                        ->whereIn('product_id', $costProductIds)
                        ->get(['product_id', 'avg_purchase_price', 'last_purchase_price'])
                        ->keyBy('product_id');

                // 🍔 Deals (Task 1273): aggregate component stock needs across ALL
                // deal lines — the block check runs AFTER the loop so two deal
                // lines sharing a component are counted together.
                $dealStockNeeds = [];
                $dealStockNames = [];

                // Per-item Store note gate (Task 1403). Resolved ONCE here, not per
                // item: a note only exists if the package allows store slips, the
                // shop's Store Slip master switch is on, AND the note feature itself
                // is on. Anything else and the posted note is dropped — the sale
                // screen keeps its old state after a toggle or a downgrade, so the
                // payload can never be trusted on its own.
                $storeNotesOn = $this->fbrStoreNotesEnabled($company);
                // Peti (Wholesale) Rate (Task 1414): resolved ONCE before the
                // loop — the switch is the single source of truth. OFF ⇒ the
                // marker is never stored no matter what the payload claims.
                // hasColumn-guarded so a live DB that predates the migration
                // degrades to "feature off" instead of 500ing the sale.
                $petiRateOn = \Illuminate\Support\Facades\Schema::hasColumn('companies', 'fbr_peti_rate_enabled')
                    && \Illuminate\Support\Facades\Schema::hasColumn('products', 'pack_size')
                    && (bool) ($company->fbr_peti_rate_enabled ?? false);
                // Company margin fraction, resolved once (service handles the
                // NULL-column / negative default safely).
                $petiMargin = \App\Services\FbrPetiRateService::marginFraction($company);

                // ── 💊 PHARMACY MODE (Task 1558) ─────────────────────────────────
                // Resolved ONCE, exactly like the peti switch: a sale screen left
                // open after the owner turns the mode off must not keep posting
                // loose counts, MRP claims or batch ids. Batch tracking is a
                // further switch beneath it (a pharmacy may run the catalogue
                // without recording batches yet).
                $pharmacyMode = \App\Services\PosFeatureService::pharmacyLive($company);
                $batchTracking = $pharmacyMode
                    && \App\Services\PharmacyBatchService::trackingEnabled($company);

                // ── 💊 PRESCRIPTION CAPTURE (Task 1558, step 8) ──────────────────
                // Doctor / patient / prescription image are recorded on the BILL,
                // and are only DEMANDED for the medicines the shop itself marked
                // as schedule / prescription-required. Everything else in the
                // pharmacy bills exactly as before. Outside pharmacy mode the
                // three fields are dropped on the floor.
                $rxFields = [];
                if ($pharmacyMode) {
                    $rxFields = $this->resolvePrescriptionFields($request, $companyId);
                }

                foreach ($request->items as $item) {
                    // ── 🍔 DEAL LINE (Task 1273): fixed-price combo → REAL component
                    // rows, each at its own FBR tax rate, gross summing EXACTLY to
                    // the server-enforced deal price × deal qty. Client price/tax
                    // values for deal lines are never trusted.
                    if (!empty($item['deal_id'])) {
                        // Exactly ONE catalog reference per line (same trust
                        // boundary as the service/product conflict below).
                        if (!empty($item['product_id']) || isset($item['service_id'])) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.deal_conflict_line', ['name' => (string) ($item['item_name'] ?? 'Deal')])],
                            ]);
                        }
                        // Operational plan gate — same column as promotions.
                        if (!$this->fbrPlanAllows('deals_enabled')) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.plan_locked_feature')],
                            ]);
                        }
                        // Deals never ride the OFFLINE queue: component stock can't
                        // be validated at (offline) sale time, so a queued deal bill
                        // could fail at sync AFTER the customer left with a receipt.
                        // The sale screen blocks offline deal checkout up front; this
                        // is the server-side belt for stale cached clients (rejects
                        // ONCE with a clear message instead of retrying forever).
                        if ($request->filled('offline_queued_at')) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.deal_offline_block')],
                            ]);
                        }
                        $dealQtyRaw = (float) $item['quantity'];
                        if ($dealQtyRaw < 1 || abs($dealQtyRaw - round($dealQtyRaw)) > 0.0001) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => ["Deal quantity must be a whole number ≥ 1 for '{$item['item_name']}'."],
                            ]);
                        }
                        $dealQty = (int) round($dealQtyRaw);
                        $deal = \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deals')
                            ? \App\Models\FbrPosDeal::where('company_id', $companyId)
                                ->where('is_active', true)
                                ->with($this->fbrDealChoiceTablesReady() ? ['items', 'choiceGroups.options'] : ['items'])
                                ->lockForUpdate()->find((int) $item['deal_id'])
                            : null;
                        if (!$deal || !$deal->isAvailableAt()) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.deal_unavailable_line', ['name' => (string) ($item['item_name'] ?? 'Deal')])],
                            ]);
                        }
                        \App\Services\PosDealQuotaService::reserve($deal, $dealQty);
                        $dealUnits = $this->fbrAllocateDealUnits($deal, $item['deal_choices'] ?? []);
                        if (empty($dealUnits)) {
                            // A component product was deleted/deactivated mid-sale.
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.deal_unavailable_line', ['name' => (string) $deal->name])],
                            ]);
                        }

                        // Component cost snapshot (costMap only covers top-level
                        // request product_ids — deal components need their own read).
                        $compIds = array_map(fn ($u) => (int) $u['product']->id, $dealUnits);
                        $compStock = $branchStockScope(\App\Models\InventoryStock::where('company_id', $companyId))
                            ->whereIn('product_id', $compIds)
                            ->get(['product_id', 'avg_purchase_price', 'last_purchase_price'])
                            ->keyBy('product_id');

                        // One uuid per deal CART LINE — the receipt groups component
                        // rows under a single customer-facing deal header.
                        $dealGroup = (string) \Illuminate\Support\Str::uuid();
                        $dealColsOk = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'deal_group');

                        // Per-item Store note on a DEAL line (Task 1403). The cart
                        // holds ONE note for the whole combo, but the deal explodes
                        // into component rows — so the note rides on the FIRST
                        // component only. Repeating it on every row would print the
                        // same line three times on the slip; dropping it (the old
                        // behavior) meant a note visible on the pre-pay ticket
                        // vanished from the post-pay reprint. Same write-time gate
                        // as normal lines.
                        $dealNoteCol = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'special_notes');
                        $dealNote = $storeNotesOn ? trim((string) ($item['special_notes'] ?? '')) : '';
                        $dealNote = $dealNote === '' ? null : \Illuminate\Support\Str::limit($dealNote, 190, '');
                        $dealNoteUsed = false;

                        foreach ($dealUnits as $u) {
                            $pid = (int) $u['product']->id;
                            $rowQty = $u['component_qty'] * $dealQty;
                            $rowNet = round($u['unit_net'] * $dealQty, 2);
                            $rowTax = round($u['unit_tax'] * $dealQty, 2);

                            $subtotal += $rowNet;
                            $totalTax += $rowTax;

                            $dealStockNeeds[$pid] = ($dealStockNeeds[$pid] ?? 0) + $rowQty;
                            $dealStockNames[$pid] = (string) $u['product']->name;

                            $compRow = [
                                'item_name' => (string) $u['product']->name,
                                'hs_code' => $u['product']->hs_code,
                                'uom' => $u['product']->uom ?: 'U',
                                'product_id' => $pid,
                                'quantity' => $rowQty,
                                // Display-only (FbrService uses stored subtotal/tax):
                                // per-single-unit gross share of the deal price.
                                'unit_price' => round($u['component_qty'] > 0 ? $u['unit_gross'] / $u['component_qty'] : $u['unit_gross'], 2),
                                'cost_price' => (function () use ($pid, $compStock) {
                                    $s = $compStock->get($pid);
                                    if (!$s) { return null; }
                                    $avg = (float) $s->avg_purchase_price;
                                    $last = (float) $s->last_purchase_price;
                                    return $avg > 0 ? $avg : ($last > 0 ? $last : null);
                                })(),
                                'discount' => 0,
                                'item_discount' => 0,
                                'tax_rate' => $u['tax_rate'],
                                'tax_amount' => $rowTax,
                                'subtotal' => $rowNet,
                                'total' => round($rowNet + $rowTax, 2),
                                'is_tax_exempt' => $u['is_tax_exempt'],
                            ];
                            if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'is_third_schedule')) {
                                $compRow['is_third_schedule'] = $u['is_third_schedule'];
                            }
                            if ($dealColsOk) {
                                $compRow['deal_group'] = $dealGroup;
                                $compRow['deal_id'] = (int) $deal->id;
                                $compRow['deal_name'] = (string) $deal->name;
                                $compRow['deal_quantity'] = $dealQty;
                                $compRow['deal_unit_price'] = round((float) $deal->price, 2);
                            }
                            if ($dealNoteCol) {
                                $compRow['special_notes'] = $dealNoteUsed ? null : $dealNote;
                                $dealNoteUsed = true;
                            }
                            $itemsData[] = $compRow;
                        }
                        continue;
                    }

                    $price = (float) $item['unit_price'];
                    $uom = strtoupper($item['uom'] ?? 'U');
                    $valueInput = isset($item['value_input']) && $item['value_input'] !== ''
                        ? (float) $item['value_input'] : 0;

                    // 🔒 FIXED-PRICE ENFORCEMENT (server-side guard against payload tampering)
                    // If product is linked AND is_price_editable=false, force unit_price from DB
                    // and reject any value-mode (Rs) entry. Cashier UI already hides these, but
                    // a crafted request could otherwise bypass and submit arbitrary prices.
                    //
                    // Peti (Wholesale) Rate (Task 1414): a fixed-price product IS allowed to
                    // bill at the SERVER-DERIVED peti rate — that is the whole feature — so the
                    // reset-to-retail below must not clobber it. $lineProduct is loaded here and
                    // reused for the peti decision after qty is known (below); $forcedRetail
                    // records that this is a fixed-price line whose price we would otherwise pin.
                    $lineProduct = null;
                    $forcedRetail = false;
                    if (!empty($item['product_id'])) {
                        $lineProduct = \App\Models\Product::where('id', $item['product_id'])
                            ->where('company_id', $companyId)
                            ->first();
                        if ($lineProduct && $lineProduct->is_price_editable === false) {
                            // NOTE: column is default_price — reading the non-existent
                            // ->price attribute silently returned null → every fixed-price
                            // product line became Rs 0 (total = just the Rs1 FBR charge).
                            // Defer the actual pin until AFTER the peti re-derivation so an
                            // authorised peti rate on a fixed-price product survives.
                            $forcedRetail = true;
                            $valueInput = 0; // hard-reject value-mode for fixed-price products
                        }
                    }

                    // 🎯 VALUE MODE — derive qty from Rs amount (authoritative) for measure UoMs only
                    if ($valueInput > 0) {
                        if (!in_array($uom, self::VALUE_MODE_UOMS, true)) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => "Value (Rs) entry only allowed for measure units (" . implode('/', self::VALUE_MODE_UOMS) . "). Got '{$uom}' for item '{$item['item_name']}'.",
                            ]);
                        }
                        if ($price <= 0) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => "Cannot derive quantity from value: unit price must be > 0 for '{$item['item_name']}'.",
                            ]);
                        }
                        $qty = round($valueInput / $price, 4);
                    } else {
                        $qty = round((float) $item['quantity'], 4);
                    }

                    // 🚫 Reject qty <= 0 outright (no silent fallback to 1)
                    if ($qty <= 0) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => "Item '{$item['item_name']}' has invalid quantity (must be > 0).",
                        ]);
                    }

                    // ─── 💊 LOOSE SALE (Task 1558) — server-authoritative ────────────────
                    // A medical store sells 3 tablets out of a 10-tablet strip. Stock
                    // stays measured in the STOCKED pack (one unit of measure across
                    // reports, receipts and the FBR payload), so a loose line is simply
                    // a FRACTION of a pack: 3 of 10 ⇒ qty 0.3 at the full pack price.
                    // The money, the stock movement and the margin all stay correct
                    // without inventing a second unit anywhere.
                    // The posted loose count is only honoured when the catalogue really
                    // allows it and really says how many units are in a pack — otherwise
                    // "half a strip" has no arithmetic behind it and the count would drift.
                    // The divisor is the units in a STOCKED PACK, which for a box of
                    // 10 strips of 10 tablets is 100, not 10. Dividing by the strip
                    // alone would sell 3 tablets as three-tenths of a whole box and
                    // take ten times the stock (and ten times the money) off a
                    // multi-strip pack. Product::looseUnitsPerPack() is the one place
                    // that arithmetic lives, so the counter and the server agree.
                    $looseUnits = 0;
                    $loosePerPack = $lineProduct ? $lineProduct->looseUnitsPerPack() : null;
                    if ($pharmacyMode && $lineProduct
                        && !empty($lineProduct->allow_loose_sale)
                        && $loosePerPack
                        && (int) ($item['loose_units'] ?? 0) > 0) {
                        $looseUnits = (int) $item['loose_units'];
                        $qty = round($looseUnits / $loosePerPack, 4);
                        if ($qty <= 0) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.ph_loose_invalid', ['name' => (string) $item['item_name']])],
                            ]);
                        }
                    }

                    // 🚫 Decimal qty NOT allowed for unit-based UoMs (PCS/U/BOX/PKT/...)
                    // 💊 …except a pharmacy loose line, which is a deliberate fraction
                    // of a pack (see above) and would otherwise be rejected here.
                    if ($looseUnits === 0 && !in_array($uom, self::VALUE_MODE_UOMS, true) && abs($qty - round($qty)) > 0.0001) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => "Decimal quantity not allowed for unit-based UoM '{$uom}' on item '{$item['item_name']}'. Use whole numbers only (or switch UoM to KG/LTR for value-mode).",
                        ]);
                    }

                    // ─── 📦 PETI (WHOLESALE) RATE — server-authoritative (Task 1414) ─────
                    // The browser only ever suggests a peti price; the SALE INVARIANT is
                    // enforced here. We RE-DERIVE the peti rate from the bill's own branch
                    // cost + product retail + company margin (the SAME service, floors and
                    // caps as the sale-screen bake — never below avg cost, never at/above
                    // retail, silent when pack size or cost is unknown), then:
                    //   • is_peti_rate is set ONLY when the price actually billed equals that
                    //     server rate — the posted marker is never trusted.
                    //   • a full-carton line whose posted price equals the server rate is
                    //     AUTHORISED even on a fixed-price product (so $forcedRetail is
                    //     cancelled — screen and bill agree).
                    //   • a below-floor / mismatched posted price is simply NOT a peti line;
                    //     the cashier's legitimate manual rate flows through untouched
                    //     (fixed-price lines still get pinned to retail just below).
                    // Cost NEVER leaves the server — only the derived rate is compared.
                    $petiLine = false;
                    if ($petiRateOn && $lineProduct) {
                        $packSize = (int) ($lineProduct->pack_size ?? 0);
                        if ($packSize > 0 && $qty >= $packSize) {
                            $stockRow = $costMap->get($item['product_id']);
                            $avg = $stockRow ? (float) $stockRow->avg_purchase_price : 0.0;
                            $last = $stockRow ? (float) $stockRow->last_purchase_price : 0.0;
                            $cost = $avg > 0 ? $avg : ($last > 0 ? $last : null);
                            $serverPetiRate = \App\Services\FbrPetiRateService::deriveRate(
                                $cost,
                                (float) ($lineProduct->default_price ?? 0),
                                $petiMargin
                            );
                            // Accept as a peti line only when the posted price MATCHES the
                            // server rate to the paisa. A crafted below-floor price fails
                            // this equality → never marked peti, never billed as peti.
                            if ($serverPetiRate !== null && abs($price - $serverPetiRate) < 0.005) {
                                $petiLine = true;
                                $price = $serverPetiRate;   // authoritative
                                $forcedRetail = false;      // authorised even if fixed-price
                            }
                        }
                    }

                    // 🔒 FIXED-PRICE PIN (deferred from the enforcement block above): a
                    // non-editable product that did NOT qualify as a peti line is forced
                    // back to its catalog retail price — a crafted payload can neither
                    // discount it nor sneak a fake peti marker past the equality check.
                    if ($forcedRetail && $lineProduct) {
                        $price = (float) $lineProduct->default_price;
                    }

                    // ─── 💊 MRP DISCIPLINE (Task 1558) — server-authoritative ────────────
                    // A medicine carries its maximum retail price printed on the pack.
                    // Billing above it is not a pricing choice, it is an offence the
                    // customer can read off the box, so the ceiling is enforced here
                    // rather than trusted to the counter. Discount BELOW the MRP stays
                    // completely free — that is the everyday pharmacy discount.
                    if ($pharmacyMode && $lineProduct && (float) ($lineProduct->mrp ?? 0) > 0) {
                        $mrpCeiling = (float) $lineProduct->mrp;
                        if ($price > $mrpCeiling + 0.005) {
                            $price = $mrpCeiling;
                        }
                    }

                    // ─── Third Schedule: resolve from DB FIRST (authoritative) ───────────
                    // Must happen before $isExempt / $taxRate so that Third-Schedule
                    // products always get 0-tax regardless of what the client sent.
                    // For product-backed lines: DB is the only truth — client payload
                    // is ignored to prevent tax-spoofing via crafted requests.
                    // For manual lines (no product_id): flag is always false (cashier
                    // cannot manually create a Third-Schedule ad-hoc line).
                    $fbrProdId = $item['product_id'] ?? null;
                    $fbrIsThirdSchedule = false;
                    $fbrDbLookupDone = false;
                    if ($fbrProdId && \Illuminate\Support\Facades\Schema::hasColumn('products', 'is_third_schedule')) {
                        // Scoped to current company — prevents cross-company flag injection
                        $fbrProd = \App\Models\Product::where('company_id', $companyId)->find($fbrProdId);
                        $fbrIsThirdSchedule = $fbrProd ? (bool) $fbrProd->is_third_schedule : false;
                        $fbrDbLookupDone = true;
                    }
                    // Client payload is authoritative ONLY when the product has no catalog
                    // entry (e.g. barcode-scanned item that was never persisted); for all
                    // catalog-backed lines the DB flag wins unconditionally.
                    // (No fallback: manual/custom lines default to false above.)

                    $isExempt = !empty($item['is_tax_exempt']);
                    // Third Schedule overrides exempt (belt-and-suspenders)
                    if ($fbrIsThirdSchedule) { $isExempt = true; }
                    $taxRate = $isExempt ? 0 : (float) ($item['tax_rate'] ?? $defaultTaxRate);

                    // ─── Services (Task 1272): resolve tax from pos_services (authoritative) ───
                    // Same DB-wins rule as Third Schedule above: for catalog-backed service
                    // lines the stored rate/exemption ALWAYS come from the DB row — a 5%
                    // service must never bill at the 18% default via a stale or crafted
                    // payload. Company-scoped lookup blocks cross-company ids. A missing,
                    // deleted, inactive, or foreign service_id REJECTS the sale (422) —
                    // client tax values are never trusted for service lines. The sale
                    // screen reloads its baked service list on boot, so a legit cashier
                    // only hits this if the service was deleted/disabled mid-sale; the
                    // clear message tells them to remove the line and re-add.
                    if (isset($item['service_id'])) {
                        // Exactly ONE catalog reference per line: a crafted payload
                        // carrying BOTH product_id and service_id would bill a taxable
                        // product at the service's (lower/zero) rate while still moving
                        // product stock — hard-reject the conflict at this trust boundary.
                        if (!empty($item['product_id'])) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.service_product_conflict_line', ['name' => (string) ($item['item_name'] ?? 'Item')])],
                            ]);
                        }
                        $svcRow = \App\Models\PosService::where('company_id', $companyId)
                            ->where('is_active', true)
                            ->find((int) $item['service_id']);
                        if (!$svcRow) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.service_unavailable_line', ['name' => (string) ($item['item_name'] ?? 'Service')])],
                            ]);
                        }
                        $isExempt = (bool) ($svcRow->is_tax_exempt ?? false);
                        $taxRate = $isExempt ? 0 : (float) ($svcRow->tax_rate ?? $defaultTaxRate);
                    }
                    $itemDiscount = round((float) ($item['item_discount'] ?? 0), 2);

                    // 🎯 TAX-INCLUSIVE MODE — cart-level toggle (e.g. "150 ka rice" should TOTAL 150)
                    // unit_price is treated as INCLUSIVE of tax → reverse-calculate the net.
                    // net_per_unit = unit_price / (1 + tax_rate/100)
                    // tax_per_unit = unit_price - net_per_unit
                    // lineTotal stays = unit_price * qty (after item discount applied to net)
                    $taxInclusive = $request->boolean('tax_inclusive');
                    if ($taxInclusive && $taxRate > 0) {
                        $grossInclusiveLine = round($price * $qty, 2);
                        if ($itemDiscount > $grossInclusiveLine) { $itemDiscount = $grossInclusiveLine; }
                        $afterDiscInclusive = $grossInclusiveLine - $itemDiscount;
                        $lineSubtotal = round($afterDiscInclusive / (1 + $taxRate / 100), 2);
                        $lineTax = round($afterDiscInclusive - $lineSubtotal, 2);
                        $lineTotal = round($lineSubtotal + $lineTax, 2);
                    } else {
                        $grossLine = round($price * $qty, 2);
                        if ($itemDiscount > $grossLine) { $itemDiscount = $grossLine; }
                        $lineSubtotal = round($grossLine - $itemDiscount, 2);
                        $lineTax = round($lineSubtotal * $taxRate / 100, 2);
                        $lineTotal = round($lineSubtotal + $lineTax, 2);
                    }

                    $subtotal += $lineSubtotal;
                    $totalTax += $lineTax;

                    $itemDataRow = [
                        'item_name' => $item['item_name'],
                        'hs_code' => $item['hs_code'] ?? null,
                        'uom' => $uom,
                        'product_id' => $item['product_id'] ?? null,
                        'quantity' => $qty,
                        'unit_price' => $price,
                        'cost_price' => (function () use ($item, $costMap) {
                            $s = !empty($item['product_id']) ? $costMap->get($item['product_id']) : null;
                            if (!$s) { return null; }
                            $avg = (float) $s->avg_purchase_price;
                            $last = (float) $s->last_purchase_price;
                            return $avg > 0 ? $avg : ($last > 0 ? $last : null);
                        })(),
                        'discount' => 0,
                        'item_discount' => $itemDiscount,
                        'tax_rate' => $taxRate,
                        'tax_amount' => $lineTax,
                        'subtotal' => $lineSubtotal,
                        'total' => $lineTotal,
                        'is_tax_exempt' => $isExempt,
                    ];
                    if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'is_third_schedule')) {
                        $itemDataRow['is_third_schedule'] = $fbrIsThirdSchedule;
                    }
                    // Per-item Store note (Task 1403). hasColumn-guarded: PROD has
                    // drifted before, and a missing column here would 500 the sale.
                    // $storeNotesOn is resolved ONCE before the item loop: a sale
                    // screen opened while notes were on keeps posting them after
                    // the owner switches the feature off, so the note is dropped
                    // here rather than trusted from the payload.
                    if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'special_notes')) {
                        $note = $storeNotesOn ? trim((string) ($item['special_notes'] ?? '')) : '';
                        $itemDataRow['special_notes'] = $note === '' ? null : \Illuminate\Support\Str::limit($note, 190, '');
                    }
                    // Peti (Wholesale) Rate (Task 1414): persist the marker from the
                    // SERVER-derived decision ($petiLine) above — never the posted
                    // flag. $petiLine is only ever true when the price actually
                    // billed equals the server peti rate (floors/caps enforced), so
                    // a below-floor or spoofed line can never carry a lying marker.
                    // hasColumn guards the deploy-before-migrate window on PROD.
                    if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'is_peti_rate')) {
                        $itemDataRow['is_peti_rate'] = $petiLine;
                    }

                    // ─── 💊 BATCH SELECTION (Task 1558) ──────────────────────────────────
                    // The counter never picks a batch by hand unless it means to: the
                    // shortest-dated usable batch goes first (FEFO), because that is the
                    // one that will otherwise become a write-off. Expired stock is the
                    // single hard refusal in this whole sale path — everything else that
                    // cannot be matched to a batch simply falls through to the shop's
                    // pre-batch remainder, so a pharmacy that has not finished entering
                    // batches keeps billing exactly as it does today.
                    if ($looseUnits > 0 && \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'loose_units')) {
                        $itemDataRow['loose_units'] = $looseUnits;
                    }
                    if ($batchTracking && $lineProduct && $qty > 0) {
                        // Manual batch override is an OWNER/MANAGER decision, and the
                        // decision is taken here, not in the browser. A cashier's
                        // posted batch_id is ignored outright (not refused — the sale
                        // must still go through), so the line simply falls back to
                        // FEFO. Without this the "owner override" would be nothing
                        // but a hidden field anybody at the counter could set.
                        $forceBatchId = !empty($item['batch_id']) ? (int) $item['batch_id'] : null;
                        $saleUser = Auth::guard('fbrpos')->user();
                        if ($forceBatchId && $saleUser && $saleUser->isPosCashier()) {
                            $forceBatchId = null;
                        }
                        $plan = \App\Services\PharmacyBatchService::planAllocation(
                            $companyId, $lineProduct, $billBranchId, $qty, $forceBatchId
                        );
                        if ($plan['error']) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [$plan['error']],
                            ]);
                        }
                        if (!empty($plan['allocations'])) {
                            $primary = $plan['primary'];
                            foreach ([
                                'batch_id' => $primary['batch_id'] ?? null,
                                'batch_number' => $primary['batch_number'] ?? null,
                                'batch_expiry' => $primary['expiry'] ?? null,
                                // The FULL split is stored, not just the primary: a
                                // three-batch line must refund to those exact three
                                // batches, and guessing the proportions later would
                                // put expired stock back on a live shelf.
                                'batch_allocation' => $plan['allocations'],
                            ] as $col => $val) {
                                if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', $col)) {
                                    $itemDataRow[$col] = $val;
                                }
                            }
                        }
                    }

                    $itemsData[] = $itemDataRow;
                }

                // ── 🍔 DEAL STOCK BLOCK (Task 1273, deliberate deviation from the
                // never-block retail rule above): a deal PROMISES its components,
                // so selling one with a missing component breaks the combo. Block
                // only when stock tracking is ON and a stock row EXISTS with
                // insufficient quantity — products never stocked don't block.
                // lockForUpdate + deterministic product_id order: we're inside the
                // sale DB::transaction, so the row locks are held until commit —
                // a concurrent sale of the same components waits here, then
                // rechecks against the POST-deduction quantity (no two sales can
                // both pass on the same last units). InventoryService::deductStock
                // later re-locks the same rows in the SAME transaction (no-op).
                if (!empty($dealStockNeeds) && $company->inventory_enabled) {
                    $dealStockRows = $branchStockScope(\App\Models\InventoryStock::where('company_id', $companyId))
                        ->whereIn('product_id', array_keys($dealStockNeeds))
                        ->orderBy('product_id')
                        ->lockForUpdate()
                        ->get(['product_id', 'quantity'])
                        ->keyBy('product_id');
                    foreach ($dealStockNeeds as $needPid => $needed) {
                        $srow = $dealStockRows->get($needPid);
                        if ($srow && (float) $srow->quantity < (float) $needed) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => [__('pos.deal_component_out_of_stock', ['name' => $dealStockNames[$needPid] ?? ('#' . $needPid)])],
                            ]);
                        }
                    }
                }

                $discountType = $request->discount_type;
                $discountValue = (float) ($request->discount_value ?? 0);
                $discountAmount = 0;
                if ($discountType === 'percentage' && $discountValue > 0) {
                    $discountAmount = round($subtotal * $discountValue / 100, 2);
                } elseif ($discountType === 'fixed' && $discountValue > 0) {
                    $discountAmount = min($discountValue, $subtotal);
                }

                // Rs 1 POS service fee applies ONLY to bills actually reported to FBR.
                // FBR-reporting-OFF finals are 'fbr' mode with NULL status (never
                // submitted) — no fee. Provisionals (local) — no fee until promoted.
                // Task 1277: reporting ON but integration NOT configured (no POSID /
                // usable token / agent setup) also gets NO fee — such a bill can never
                // reach FBR, so the customer must not pay the extra rupee. Offline
                // replays flow through here too and inherit the same rule.
                $fbrServiceCharge = ($invoiceMode === 'fbr' && $initialFbrStatus !== null
                    && $company->fbrPosIntegrationConfigured()) ? 1.00 : 0.00;

                // Phase 2: Promotion discount (cart-level, separate from manual discount)
                $promotionDiscount = 0;
                $promo = null;
                // Operational deals gate: a plan without deals_enabled must not
                // APPLY promotions at billing time (management pages are gated
                // separately). Explicit reject — never a silent total mismatch.
                if ($request->promotion_id && !$this->fbrPlanAllows('deals_enabled')) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'promotion_id' => __('pos.plan_locked_feature'),
                    ]);
                }
                if ($request->promotion_id) {
                    $promo = \App\Models\FbrPosPromotion::where('company_id', $companyId)
                        ->where('id', $request->promotion_id)->where('is_active', true)->first();
                    if ($promo) {
                        $check = $promo->isUsable($subtotal);
                        if ($check['ok']) {
                            $promotionDiscount = $promo->calcDiscount($subtotal);
                            $discountAmount += $promotionDiscount;
                        }
                    }
                }

                // Phase 2: Loyalty redemption
                $loyaltyRedemptionAmount = 0;
                $loyaltyPointsRedeemed = (int) ($request->loyalty_points_redeemed ?? 0);
                $loyaltySettings = \App\Models\FbrPosLoyaltySetting::forCompany($companyId);
                // Operational loyalty gate — redemption changes the payable
                // total, so reject explicitly when the plan lacks loyalty.
                $loyaltyPlanOk = $this->fbrPlanAllows('loyalty_enabled');
                if ($loyaltyPointsRedeemed > 0 && !$loyaltyPlanOk) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'loyalty_points_redeemed' => __('pos.plan_locked_feature'),
                    ]);
                }
                if ($loyaltyPointsRedeemed > 0 && $loyaltySettings->is_enabled && $request->customer_id) {
                    $customer = \App\Models\PosCustomer::where('company_id', $companyId)
                        ->where('id', $request->customer_id)->first();
                    if ($customer && $customer->loyalty_points >= $loyaltyPointsRedeemed
                        && $loyaltyPointsRedeemed >= $loyaltySettings->min_redeem_points) {
                        $loyaltyRedemptionAmount = round($loyaltyPointsRedeemed * $loyaltySettings->point_value, 2);
                        // cap to remaining total
                        $maxRedeem = max(0, $subtotal - $discountAmount + $totalTax);
                        $loyaltyRedemptionAmount = min($loyaltyRedemptionAmount, $maxRedeem);
                    } else {
                        $loyaltyPointsRedeemed = 0;
                    }
                }

                $totalAmount = round($subtotal - $discountAmount + $totalTax + $fbrServiceCharge - $loyaltyRedemptionAmount, 2);
                if ($totalAmount < 0) $totalAmount = 0;

                // Loyalty earn (1 point per rs_per_point on net total) —
                // accrual silently skipped when the plan lacks loyalty (earn
                // never changes the payable total, so no hard reject needed).
                $loyaltyPointsEarned = 0;
                if ($loyaltyPlanOk && $loyaltySettings->is_enabled && $request->customer_id && $loyaltySettings->rs_per_point > 0) {
                    $loyaltyPointsEarned = (int) floor($totalAmount / (float) $loyaltySettings->rs_per_point);
                }

                // ── UDHAAR GUARD (Aug 2026 — Retail Core) ────────────────────────
                // Credit sale without a saved customer is meaningless (no one to
                // collect from). Block server-side; UI enforces it too.
                if ($request->payment_method === 'credit' && !$request->customer_id) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'customer_id' => 'Udhaar bill ke liye customer chunna zaroori hai.',
                    ]);
                }
                // Plan gate (strict feature binding): khata/udhaar sale needs
                // a plan with khata_enabled — same source hierarchy as PRA
                // (internal/override/trial pass via planAllows).
                if ($request->payment_method === 'credit'
                    && !$this->fbrPlanAllows('khata_enabled')) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payment_method' => __('pos.plan_locked_feature'),
                    ]);
                }
                // Tenant guard: the chosen customer must belong to THIS company —
                // a foreign customer_id must never create a ledger row or mutate
                // another tenant's khata balance.
                if ($request->payment_method === 'credit') {
                    $khataOwnerOk = \App\Models\PosCustomer::where('company_id', $companyId)
                        ->where('id', $request->customer_id)->exists();
                    if (!$khataOwnerOk) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'customer_id' => 'Customer nahi mila — dobara select karein.',
                        ]);
                    }
                }

                // (Khata upgrade Aug 2026) set true only when a manager explicitly
                // overrides the udhaar hadd — flows into the ledger note for audit.
                // The udhaar-hadd DECISION is NOT made here: it must read the
                // customer's balance from the SAME lockForUpdate row that books the
                // ledger, or two concurrent credit sales each approve against a
                // stale balance and blow past the limit with no authorised
                // override. So the check now lives inside the locked ledger block
                // below (one lock, one decision, one write). See
                // .agents/memory/fbr-retail-core.md.
                $khataLimitOverridden = false;

                // Cash received & change
                $cashReceived = (float) ($request->cash_received ?? 0);
                // 💵 SERVER-SIDE CASH GUARD — block sale if cash payment & received < total
                if ($request->payment_method === 'cash' && $cashReceived < $totalAmount) {
                    $shortBy = number_format($totalAmount - $cashReceived, 2);
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'cash_received' => "Cash received (Rs " . number_format($cashReceived, 2) . ") is less than total (Rs " . number_format($totalAmount, 2) . "). Short by Rs {$shortBy}. Sale blocked.",
                    ]);
                }
                $changeDue = max(0, $cashReceived - $totalAmount);

                // Payment breakdown
                $paymentBreakdown = $request->payment_breakdown;
                if (!$paymentBreakdown) {
                    $paymentBreakdown = [['method' => $request->payment_method, 'amount' => $totalAmount]];
                }

                // Active shift
                $shift = \App\Models\FbrPosShift::where('company_id', $companyId)
                    ->where('user_id', Auth::guard('fbrpos')->id())
                    ->where('status', 'open')->latest('id')->first();

                $invoiceNumber = $invoiceMode === 'local'
                    ? $this->generateLocalInvoiceNumber($companyId)
                    : $this->generateInvoiceNumber($companyId);

                // Task 156: order-type + delivery-address snapshot. hasColumn-guarded
                // so a not-yet-migrated PROD schema never 500s a sale (fields simply
                // don't stick until the migration lands — PRA rider-columns pattern).
                $orderTypeColumnsExist = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'order_type')
                    && \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'delivery_address');
                $orderTypeSnapshot = $request->filled('order_type')
                    ? substr((string) $request->input('order_type'), 0, 20)
                    : null;
                $orderTypeFields = $orderTypeColumnsExist ? [
                    'order_type' => $orderTypeSnapshot,
                    'delivery_address' => $orderTypeSnapshot === 'delivery'
                        ? ($request->input('delivery_address') ?: null)
                        : null,
                ] : [];

                // Order Matching (Aug 2026) — token_no / order_code from held sale.
                // hasColumn-guarded: silently skipped on a not-yet-migrated PROD schema.
                $omFields = [];
                if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'token_no')) {
                    $inTokenNo = $request->input('token_no');
                    $omFields['token_no'] = $inTokenNo !== null ? (int) $inTokenNo : null;
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'order_code')) {
                    $inOrderCode = trim((string) ($request->input('order_code', '') ?? ''));
                    $omFields['order_code'] = $inOrderCode !== '' ? strtoupper(substr($inOrderCode, 0, 10)) : null;
                }

                // Pass the validated offline_uuid into the row only when the column exists.
                // use() captures the outer-scope values (set before the DB::transaction closure).
                $offlineUuidField = ($offlineUuidColumnExists && $offlineUuid !== '')
                    ? ['offline_uuid' => $offlineUuid]
                    : [];

                $transaction = FbrPosTransaction::create($orderTypeFields + $omFields + $offlineUuidField + $rxFields + [
                    'company_id' => $companyId,
                    // Offline sync: book under the branch the bill was RUNG UP on
                    // (company-verified above), not whoever's session synced it.
                    // Task 1365: the SAME resolved branch the stock moved on —
                    // the bill and its maal must never disagree. From the owner's
                    // all-branches view the raw selector is NULL, which would
                    // leave a branch-less bill sitting against a head-office
                    // stock movement and break returns and branch reporting.
                    'branch_id' => $billBranchId,
                    'terminal_id' => $request->terminal_id,
                    'shift_id' => $shift?->id,
                    'invoice_number' => $invoiceNumber,
                    'invoice_mode' => $invoiceMode,
                    'transaction_type' => 'sale',
                    'customer_name' => $request->customer_name,
                    'customer_phone' => $customerPhone,
                    'customer_ntn' => $request->customer_ntn,
                    'customer_id' => $request->customer_id,
                    'subtotal' => $subtotal,
                    'discount_type' => $discountType,
                    'discount_value' => $discountValue,
                    'discount_amount' => $discountAmount,
                    'promotion_id' => $promo?->id,
                    'promotion_code' => $promo?->code,
                    'tax_rate' => $defaultTaxRate,
                    'tax_amount' => $totalTax,
                    'fbr_service_charge' => $fbrServiceCharge,
                    'loyalty_points_earned' => $loyaltyPointsEarned,
                    'loyalty_points_redeemed' => $loyaltyPointsRedeemed,
                    'loyalty_redemption_amount' => $loyaltyRedemptionAmount,
                    'total_amount' => $totalAmount,
                    'payment_method' => $request->payment_method,
                    'payment_breakdown' => $paymentBreakdown,
                    'cash_received' => $cashReceived,
                    'change_due' => $changeDue,
                    'status' => 'completed',
                    'fbr_status' => $initialFbrStatus,
                    // Offline sync: credit the cashier who RANG UP the bill, not
                    // whoever's session replayed the queue next morning.
                    'created_by' => $offlineQueuedBy ?: Auth::guard('fbrpos')->id(),
                ]);

                // Offline sync: stamp the bill with the ORIGINAL (clamped) sale
                // moment. created_at is NOT mass-assignable — set + save explicitly.
                if ($offlineQueuedAt) {
                    $transaction->created_at = $offlineQueuedAt;
                    // Task 492: the creating hook already stamped business_date
                    // from "now" (the SYNC moment) — re-stamp from the original
                    // sale moment so an offline 1 AM bill lands in the right
                    // trading day.
                    try {
                        if (\Schema::hasColumn('fbr_pos_transactions', 'business_date')) {
                            $transaction->business_date = \App\Services\PosBusinessDay::forMomentFbr((int) $companyId, $offlineQueuedAt);
                        }
                    } catch (\Throwable $e) {
                        // Never block a sync over the stamp — backfill repairs it.
                    }
                    $transaction->save();
                }

                // Update promotion usage
                if ($promo && $promotionDiscount > 0) {
                    $promo->increment('usage_count');
                }

                // Update shift totals
                if ($shift) {
                    $cashTotal = 0; $cardTotal = 0; $udhaarTotal = 0; $otherTotal = 0;
                    foreach ($paymentBreakdown as $pb) {
                        $m = strtolower($pb['method'] ?? '');
                        $a = (float) ($pb['amount'] ?? 0);
                        if ($m === 'cash') $cashTotal += $a;
                        elseif (in_array($m, ['card','credit_card','debit_card'])) $cardTotal += $a;
                        elseif ($m === 'credit') $udhaarTotal += $a; // Udhaar/Khata — not in the cash drawer
                        else $otherTotal += $a;
                    }
                    $shift->sales_count = (int) $shift->sales_count + 1;
                    $shift->total_sales = (float) $shift->total_sales + $totalAmount;
                    $shift->total_cash = (float) $shift->total_cash + $cashTotal;
                    $shift->total_card = (float) $shift->total_card + $cardTotal;
                    // total_udhaar column guarded: silently no-ops on old schema until migration lands.
                    if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_shifts', 'total_udhaar')) {
                        $shift->total_udhaar = (float) $shift->total_udhaar + $udhaarTotal;
                    }
                    $shift->total_other = (float) $shift->total_other + $otherTotal;
                    $shift->save();
                }

                // Update customer loyalty + stats
                if ($request->customer_id) {
                    $customer = \App\Models\PosCustomer::where('company_id', $companyId)
                        ->find($request->customer_id);
                    if ($customer) {
                        $netPoints = $loyaltyPointsEarned - $loyaltyPointsRedeemed;
                        $customer->loyalty_points = max(0, (int) $customer->loyalty_points + $netPoints);
                        $customer->total_spent = (float) $customer->total_spent + $totalAmount;
                        $customer->total_orders = (int) $customer->total_orders + 1;
                        $customer->save();

                        if ($loyaltyPointsRedeemed > 0) {
                            \App\Models\FbrPosLoyaltyLedger::create([
                                'company_id' => $companyId, 'customer_id' => $customer->id,
                                'transaction_id' => $transaction->id, 'type' => 'redeem',
                                'points' => -$loyaltyPointsRedeemed,
                                'balance_after' => $customer->loyalty_points,
                                'note' => "Redeemed on invoice {$invoiceNumber}",
                            ]);
                        }
                        if ($loyaltyPointsEarned > 0) {
                            \App\Models\FbrPosLoyaltyLedger::create([
                                'company_id' => $companyId, 'customer_id' => $customer->id,
                                'transaction_id' => $transaction->id, 'type' => 'earn',
                                'points' => $loyaltyPointsEarned,
                                'balance_after' => $customer->loyalty_points,
                                'note' => "Earned on invoice {$invoiceNumber}",
                            ]);
                        }
                    }
                }

                foreach ($itemsData as $itemData) {
                    $transaction->items()->create($itemData);
                }

                // ── UDHAAR/KHATA LEDGER ──────────────────────────────────────────
                // A single service owns every FBR credit write. It locks the
                // company-scoped customer and moves the immutable ledger + cached
                // balance together, so no write path can create a ledgerless bill.
                if ($request->payment_method === 'credit') {
                    // Keep the same locked customer instance through the limit
                    // decision and ledger write. The service owns the rule, while
                    // this early lock makes a vanished/foreign customer abort this
                    // sale before any later FBR side effect can escape.
                    $khataCustomer = \App\Models\PosCustomer::lockForUpdate()
                        ->where('company_id', $companyId)
                        ->find($request->customer_id);
                    if (!$khataCustomer) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'customer_id' => 'Customer nahi mila — udhaar bill cancel.',
                        ]);
                    }
                    $khataLimit = \App\Models\PosCustomer::khataColumnExists('khata_limit')
                        ? $khataCustomer->khata_limit
                        : null;
                    app(\App\Services\FbrKhataService::class)->recordCreditSale(
                        $companyId,
                        (int) $request->customer_id,
                        (float) $totalAmount,
                        (int) $transaction->id,
                        $invoiceNumber,
                        Auth::guard('fbrpos')->user(),
                        $request->boolean('khata_limit_override'),
                        $khataCustomer,
                    );
                }

                // ── STOCK DEDUCT (Aug 2026 — Retail Core) ────────────────────────
                // Only when the company has stock tracking ON. Sale is NEVER blocked
                // by stock (retail reality: bill first, count later) — quantity may
                // go negative and shows as a red badge in the stock report.
                if ($company->inventory_enabled) {
                    foreach ($itemsData as $itemData) {
                        if (!empty($itemData['product_id']) && (float) $itemData['quantity'] > 0) {
                            try {
                                \App\Services\InventoryService::deductStock(
                                    $companyId,
                                    $itemData['product_id'],
                                    (float) $itemData['quantity'],
                                    (float) $itemData['unit_price'],
                                    \App\Models\InventoryMovement::TYPE_SALE,
                                    // Task 1365: the BILL's branch, not the session's.
                                    $billBranchId,
                                    ['type' => 'fbr_pos_transaction', 'id' => $transaction->id, 'number' => $invoiceNumber],
                                    null,
                                    Auth::guard('fbrpos')->id(),
                                    // 💊 Stamp the batch onto the ledger line so a
                                    // later "which batch did we sell them?" has an
                                    // answer that does not depend on the bill row.
                                    !empty($itemData['batch_id']) ? [
                                        'batch_id' => $itemData['batch_id'],
                                        'batch_number' => $itemData['batch_number'] ?? null,
                                        'batch_expiry' => $itemData['batch_expiry'] ?? null,
                                    ] : []
                                );
                                // 💊 Draw the sold quantity down on the batch
                                // sub-ledger, in the SAME transaction as the
                                // aggregate — a rolled-back sale must never leave
                                // the batch ledger short.
                                if (!empty($itemData['batch_allocation'])) {
                                    \App\Services\PharmacyBatchService::applyAllocation($itemData['batch_allocation']);
                                }
                            } catch (\Throwable $stockEx) {
                                // Stock failure must NEVER kill a sale — log and move on.
                                Log::warning('FBR POS stock deduct failed', ['tx' => $transaction->id, 'err' => $stockEx->getMessage()]);
                            }
                        }
                    }
                }

                if ($offlineUuidColumnExists) {
                    PosSaleReplay::remember('fbrpos', $transaction, $offlineUuid);
                }
                return $transaction;
            });

            if ($transaction instanceof \Symfony\Component\HttpFoundation\Response) {
                return $transaction;
            }

            // Task 1271: WhatsApp Bill extras (FBR twin of the PRA pay JSON extras).
            // Never throws — nulls when feature off / provisional / no routable phone.
            $waExtras = ['wa_phone' => null, 'share_url' => null];
            try {
                $waExtras = $transaction->waBillPayload($company);
            } catch (\Throwable $waEx) {
                Log::warning('FBR waBillPayload failed', ['tx' => $transaction->id ?? null, 'err' => $waEx->getMessage()]);
            }

            if ($invoiceMode === 'local') {
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'transaction_id' => $transaction->id,
                        'invoice_number' => $transaction->invoice_number,
                        'total_amount' => (float) $transaction->total_amount,
                        'payment_method' => $transaction->payment_method,
                        'change_due' => (float) $transaction->change_due,
                        'invoice_mode' => 'local',
                        'fbr_status' => 'local',
                        'fbr_invoice_number' => null,
                        'message' => __('pos.local_sale_created_fbr_off', ['number' => $transaction->invoice_number]),
                    ]);
                }
                return redirect()->route('fbrpos.show', $transaction->id)
                    ->with('success', __('pos.local_sale_created_fbr_off_full', ['number' => $transaction->invoice_number, 'amount' => number_format($transaction->total_amount, 2)]));
            }

            // FBR-reporting-OFF company, FINAL sale — bill is saved as a normal
            // transaction (fbr_status NULL) and FBR submission is skipped entirely.
            if (!$fbrEnabled) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'transaction_id' => $transaction->id,
                        'invoice_number' => $transaction->invoice_number,
                        'total_amount' => (float) $transaction->total_amount,
                        'payment_method' => $transaction->payment_method,
                        'change_due' => (float) $transaction->change_due,
                        'wa_phone' => $waExtras['wa_phone'],
                        'share_url' => $waExtras['share_url'],
                        'invoice_mode' => 'fbr',
                        'fbr_status' => null,
                        'fbr_invoice_number' => null,
                        'message' => __('pos.bill_created_fbr_off_json', ['number' => $transaction->invoice_number, 'amount' => number_format($transaction->total_amount, 2)]),
                    ]);
                }
                return redirect()->route('fbrpos.show', $transaction->id)
                    ->with('success', __('pos.bill_created_fbr_off_flash', ['number' => $transaction->invoice_number, 'amount' => number_format($transaction->total_amount, 2)]));
            }

            // FISCAL DEVICE MODE — FBR retired cloud bulk PostData (Code 112). Instead of a direct
            // cloud submit, queue the reporting-ON final bill 'pending' for the Desktop Sync Agent,
            // which POSTs it to the LOCAL FBR IMS component (localhost:8524) on the shop PC. The FBR
            // invoice number lands later via the agent's submit-result callback.
            if ($company->agentServesFbr() && $company->agent_enabled) {
                $transaction->update(['fbr_status' => 'pending']);
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'transaction_id' => $transaction->id,
                        'invoice_number' => $transaction->invoice_number,
                        'total_amount' => (float) $transaction->total_amount,
                        'payment_method' => $transaction->payment_method,
                        'change_due' => (float) $transaction->change_due,
                        'wa_phone' => $waExtras['wa_phone'],
                        'share_url' => $waExtras['share_url'],
                        'invoice_mode' => 'fbr',
                        'fbr_status' => 'pending',
                        'fbr_invoice_number' => null,
                        'message' => __('pos.bill_queued_fiscal_device_json', ['number' => $transaction->invoice_number]),
                    ]);
                }
                return redirect()->route('fbrpos.show', $transaction->id)
                    ->with('success', __('pos.bill_queued_fiscal_device_flash', ['number' => $transaction->invoice_number, 'amount' => number_format($transaction->total_amount, 2)]));
            }

            $transaction->load(['items', 'company']);
            $fbrService = new FbrService();
            $fbrResult = $fbrService->submitFbrPosTransaction($transaction);

            if ($fbrResult['status'] === 'success') {
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'transaction_id' => $transaction->id,
                        'invoice_number' => $transaction->invoice_number,
                        'total_amount' => (float) $transaction->total_amount,
                        'payment_method' => $transaction->payment_method,
                        'change_due' => (float) $transaction->change_due,
                        'wa_phone' => $waExtras['wa_phone'],
                        'share_url' => $waExtras['share_url'],
                        'invoice_mode' => 'fbr',
                        'fbr_status' => 'submitted',
                        'fbr_invoice_number' => $fbrResult['fbr_invoice_number'] ?? null,
                        'message' => __('pos.sale_submitted_fbr_json', ['number' => $transaction->invoice_number, 'fbr' => $fbrResult['fbr_invoice_number'] ?? '']),
                    ]);
                }
                return redirect()->route('fbrpos.show', $transaction->id)
                    ->with('success', __('pos.sale_created_submitted_fbr', ['number' => $transaction->invoice_number, 'fbr' => $fbrResult['fbr_invoice_number']]));
            }

            $fbrErrors = implode(', ', $fbrResult['errors'] ?? ['Unknown error']);

            // ==== AUTO-RETRY ENGINE ====
            // For transient failures (curl/network/empty 200/timeout), schedule auto-retry job (10s, 20s, 30s, max 3 tries)
            // For hard failures (token missing, validation), no retry — manual fix needed
            $errorString = strtolower($fbrErrors);
            $isTransient = $fbrResult['status'] === 'retry'
                || str_contains($errorString, 'connection failed')
                || str_contains($errorString, 'timeout')
                || str_contains($errorString, 'empty response')
                || str_contains($errorString, 'unexpected response')
                || (isset($fbrResult['http_status']) && $fbrResult['http_status'] >= 500);

            $verificationPending = $fbrResult['status'] === 'verification_pending';
            if (!$verificationPending && $isTransient) {
                \App\Jobs\RetryFbrPosSubmissionJob::dispatch($transaction->id)->delay(now()->addSeconds(10));
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'transaction_id' => $transaction->id,
                        'invoice_number' => $transaction->invoice_number,
                        'total_amount' => (float) $transaction->total_amount,
                        'payment_method' => $transaction->payment_method,
                        'change_due' => (float) $transaction->change_due,
                        'wa_phone' => $waExtras['wa_phone'],
                        'share_url' => $waExtras['share_url'],
                        'invoice_mode' => 'fbr',
                        'fbr_status' => 'pending',
                        'fbr_invoice_number' => null,
                        'message' => __('pos.sale_saved', ['number' => $transaction->invoice_number]),
                        'warning' => __('pos.fbr_temp_failed_autoretry'),
                    ]);
                }
                return redirect()->route('fbrpos.show', $transaction->id)
                    ->with('success', __('pos.sale_saved_amount', ['number' => $transaction->invoice_number, 'amount' => number_format($transaction->total_amount, 2)]))
                    ->with('warning', __('pos.fbr_temp_failed_autoretry_detail', ['error' => $fbrErrors]));
            }

            // ✅ Sale was saved locally. FBR is a separate retry-able step — don't scare the cashier with red error.
            $isTokenIssue = str_contains(strtolower($fbrErrors), 'token');
            $warningMsg = match (true) {
                $verificationPending => __('pos.fbr_verification_pending_no_retry'),
                $isTokenIssue => __('pos.bill_saved_token_pending'),
                default => __('pos.bill_saved_fbr_pending', ['error' => $fbrErrors]),
            };

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'transaction_id' => $transaction->id,
                    'invoice_number' => $transaction->invoice_number,
                    'total_amount' => (float) $transaction->total_amount,
                    'payment_method' => $transaction->payment_method,
                    'change_due' => (float) $transaction->change_due,
                    'wa_phone' => $waExtras['wa_phone'],
                    'share_url' => $waExtras['share_url'],
                    'invoice_mode' => 'fbr',
                    'fbr_status' => $verificationPending ? 'verification_pending' : 'failed',
                    'fbr_invoice_number' => null,
                    'message' => __('pos.bill_created_amount', ['number' => $transaction->invoice_number, 'amount' => number_format($transaction->total_amount, 2)]),
                    'warning' => $warningMsg,
                ]);
            }

            return redirect()->route('fbrpos.show', $transaction->id)
                ->with('success', __('pos.bill_created_amount', ['number' => $transaction->invoice_number, 'amount' => number_format($transaction->total_amount, 2)]))
                ->with('warning', $warningMsg);

        } catch (\Illuminate\Validation\ValidationException $ve) {
            // 💵 Field-level validation errors (e.g. cash_received < total) MUST propagate
            // through Laravel's normal error bag so the error appears next to the cash input.
            // Re-throw before the generic Exception catch swallows it. (wantsJson requests
            // automatically get a 422 JSON error bag from the framework.)
            throw $ve;
        } catch (\App\Exceptions\FbrDraftConflictException $dce) {
            // ── Task 1271: DRAFT SETTLEMENT CLAIM LOST ───────────────────────────────
            // The in-transaction consume-DELETE claimed 0 rows: the draft was already
            // billed by a competing settlement (row gone) or another cashier holds a
            // fresh edit lock. The whole sale rolled back — no serial, no fiscal row.
            $draftRow = \App\Models\FbrPosDraft::where('company_id', $companyId)
                ->with('lockedBy:id,name')->find($dce->draftId);
            $draftMsg = $draftRow
                ? __('pos.draft_locked_by_user', ['name' => $draftRow->lockedBy?->name ?? '—'])
                : __('pos.draft_already_billed');
            Log::info('FBR POS draft settlement claim lost', ['company' => $companyId, 'draft' => $dce->draftId, 'exists' => (bool) $draftRow]);
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'draft_conflict' => true,
                    'message' => $draftMsg,
                ], 409);
            }
            return back()->with('error', $draftMsg);
        } catch (\Illuminate\Database\QueryException $qe) {
            // ── RACE-LOSER RECOVERY (concurrent identical submits) ──────────────────
            // When two requests carrying the same offline_uuid hit store() at the same
            // instant, both pass the app-level replay guard (neither row exists yet),
            // and both enter DB::transaction. One wins the INSERT; the other gets a
            // MySQL 1062 Duplicate Entry on the unique(company_id, offline_uuid) index.
            // Without this catch, the loser would surface as a 500 that the client
            // cannot distinguish from a real failure — the cashier would see an error
            // popup and possibly try to ring up the bill again.
            //
            // Recovery: detect the 1062 on our index, re-lookup the winner's row, and
            // return its success payload — exactly the same shape as the app-level
            // replay path above. The client sees a transparent success.
            $isUniqueViolation = $qe->getCode() == 23000        // SQLSTATE: integrity constraint
                && str_contains($qe->getMessage(), '1062')      // MySQL: Duplicate entry
                && str_contains($qe->getMessage(), 'fbr_txn_offline_uuid_unique');

            if ($isUniqueViolation && $offlineUuidColumnExists) {
                if ($replay = $this->replaySale($request, $company, $companyId, $offlineUuid)) {
                    return $replay;
                }
            }

            // Any other QueryException (real DB error) falls through to the generic handler.
            Log::error('FBR POS Store Error', ['error' => $qe->getMessage()]);
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => __('pos.failed_create_sale', ['error' => $qe->getMessage()])], 500);
            }
            return back()->withInput()->with('error', __('pos.failed_create_sale', ['error' => $qe->getMessage()]));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            // Replay branch authorization failures must retain their HTTP status.
            throw $e;
        } catch (\Exception $e) {
            Log::error('FBR POS Store Error', ['error' => $e->getMessage()]);
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => __('pos.failed_create_sale', ['error' => $e->getMessage()])], 500);
            }
            return back()->withInput()->with('error', __('pos.failed_create_sale', ['error' => $e->getMessage()]));
        }
    }

    private function replaySale(Request $request, Company $company, int $companyId, string $offlineUuid, bool $lock = false): ?\Symfony\Component\HttpFoundation\Response
    {
        $query = FbrPosTransaction::where('company_id', $companyId)->where('offline_uuid', $offlineUuid);
        $existing = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$existing) {
            $marker = PosSaleReplay::find('fbrpos', $companyId, $offlineUuid, $lock);
            return $marker ? PosSaleReplay::respond($request, $marker, 'fbrpos.transactions') : null;
        }

        PosSaleReplay::assertBranch($existing->branch_id, $request);
        $message = __('pos.invoice_already_synced', ['number' => $existing->invoice_number]);

        return $request->wantsJson()
            ? response()->json([
                'success' => true,
                'replayed' => true,
                'transaction_id' => $existing->id,
                'invoice_number' => $existing->invoice_number,
                'total_amount' => (float) $existing->total_amount,
                'payment_method' => $existing->payment_method,
                'fbr_invoice_number' => $existing->fbr_invoice_number,
                'fbr_status' => $existing->fbr_status,
                'invoice_mode' => $existing->invoice_mode,
                'change_due' => (float) $existing->change_due,
                ...$existing->waBillPayload($company),
                'message' => $message,
            ])
            : redirect()->route('fbrpos.show', $existing->id)->with('success', $message);
    }

    /**
     * 💊 PHARMACY MODE (Task 1558, step 8) — prescription capture.
     *
     * Returns the doctor / patient / image columns to write onto the bill, and
     * refuses the sale when the cart carries a medicine the shop itself marked
     * schedule / prescription-required and NOTHING was recorded against it.
     * Deliberately lenient about WHICH detail was captured: some counters keep
     * the doctor's name, some photograph the slip. Demanding all three would
     * only teach the cashier to type a dot.
     *
     * Called only when pharmacy mode is live (see store()).
     *
     * @return array<string,mixed> hasColumn-guarded fields for the insert
     */
    private function resolvePrescriptionFields(Request $request, int $companyId): array
    {
        $doctor = trim((string) ($request->input('doctor_name') ?? ''));
        $patient = trim((string) ($request->input('patient_name') ?? ''));
        $rawImage = (string) ($request->input('prescription_image') ?? '');

        // Which of these medicines actually needs a prescription behind it?
        $needsRx = false;
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'prescription_required')) {
            $productIds = collect($request->input('items', []))
                ->pluck('product_id')->filter()->map(fn ($v) => (int) $v)->unique()->all();
            if (!empty($productIds)) {
                $needsRx = Product::where('company_id', $companyId)
                    ->whereIn('id', $productIds)
                    ->where('prescription_required', true)
                    ->exists();
            }
        }

        if ($needsRx && $doctor === '' && $patient === '' && $rawImage === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'prescription' => [__('pos.ph_rx_required')],
            ]);
        }

        $stored = null;
        if ($rawImage !== '' && \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'prescription_image')) {
            $stored = $this->storePrescriptionImage($rawImage, $companyId);
        }

        $fields = [];
        foreach ([
            'doctor_name' => $doctor !== '' ? substr($doctor, 0, 150) : null,
            'patient_name' => $patient !== '' ? substr($patient, 0, 150) : null,
            'prescription_image' => $stored,
        ] as $column => $value) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', $column)) {
                $fields[$column] = $value;
            }
        }

        return $fields;
    }

    /**
     * The slip arrives as a data URL (the bill posts as JSON and may have sat
     * in the offline queue for hours, where a File object could not survive).
     * Only real raster images are accepted — anything else is dropped rather
     * than written to disk, so the bill endpoint can never become a general
     * file drop. Returns the public-disk path, or null.
     */
    private function storePrescriptionImage(string $dataUrl, int $companyId): ?string
    {
        if (!preg_match('#^data:image/(jpeg|jpg|png|webp);base64,#i', $dataUrl, $m)) {
            return null;
        }
        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
        $binary = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
        if ($binary === false || strlen($binary) === 0 || strlen($binary) > 4 * 1024 * 1024) {
            return null;
        }
        // Second gate: the DECODED bytes must really be an image, not a script
        // wearing an image mime type.
        $info = @getimagesizefromstring($binary);
        if ($info === false) {
            return null;
        }

        $path = 'prescriptions/' . $companyId . '/' . date('Y-m') . '/rx_' . uniqid('', true) . '.' . $ext;
        try {
            \Illuminate\Support\Facades\Storage::disk('public')->put($path, $binary);
        } catch (\Throwable $e) {
            Log::warning('FBR POS: prescription image could not be stored', ['error' => $e->getMessage()]);
            return null;
        }

        return $path;
    }

    public function transactions(Request $request)
    {
        if (Company::find(app('currentCompanyId'))?->isSchoolFeePilot()) {
            return app(FbrPosSchoolFeeController::class)->history($request);
        }
        if (Company::find(app('currentCompanyId'))?->isHospitalCollectionPilot()) {
            return app(FbrPosHospitalController::class)->history($request);
        }
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $tab = $request->get('tab', 'fbr');

        $branchSvc = app(\App\Services\BranchContextService::class);
        $query = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn($q) => $branchSvc->applyToQuery($q))
            ->with('creator');

        if ($tab === 'local') {
            if (!empty($company->confidential_pin) && !$this->isPinSessionValid()) {
                return redirect()->route('fbrpos.transactions', ['tab' => 'fbr'])
                    ->with('error', __('pos.pin_required_local_invoices'));
            }
            $query->where('invoice_mode', 'local');
        } else {
            $query->where(function ($q) {
                $q->where('invoice_mode', 'fbr')->orWhereNull('invoice_mode');
            });
        }

        if ($request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(invoice_number) LIKE ?', ['%' . strtolower($search) . '%'])
                    ->orWhereRaw('LOWER(customer_name) LIKE ?', ['%' . strtolower($search) . '%'])
                    ->orWhereRaw('LOWER(fbr_invoice_number) LIKE ?', ['%' . strtolower($search) . '%']);
            });
        }

        if ($request->status) {
            $query->where('fbr_status', $request->status);
        }

        if ($request->date_from) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $transactions = $query->latest()->paginate(20)->withQueryString();

        $stats = FbrPosTransaction::where('company_id', $companyId)
            ->where(function ($q) use ($tab) {
                if ($tab === 'local') {
                    $q->where('invoice_mode', 'local');
                } else {
                    $q->where('invoice_mode', 'fbr')->orWhereNull('invoice_mode');
                }
            })
            ->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN fbr_status = 'submitted' THEN 1 ELSE 0 END) as submitted,
                SUM(CASE WHEN fbr_status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN fbr_status = 'failed' THEN 1 ELSE 0 END) as failed
            ")
            ->first();

        $localCount = FbrPosTransaction::where('company_id', $companyId)
            ->where('invoice_mode', 'local')
            ->count();

        $localRevenue = 0;
        if ($tab === 'local') {
            $localRevenue = FbrPosTransaction::where('company_id', $companyId)
                ->where('invoice_mode', 'local')
                ->sum('total_amount');
        }

        $hasPinSet = !empty($company->confidential_pin);

        return view('fbr-pos.transactions', compact('transactions', 'stats', 'tab', 'localCount', 'localRevenue', 'hasPinSet', 'company'));
    }

    public function show($id)
    {
        $companyId = app('currentCompanyId');
        $transaction = FbrPosTransaction::where('company_id', $companyId)
            ->with(['items', 'creator', 'fbrLogs', 'deliveredBy'])
            ->findOrFail($id);

        if ($transaction->invoice_mode === 'local') {
            $company = Company::find($companyId);
            if (!empty($company->confidential_pin) && !$this->isPinSessionValid()) {
                return redirect()->route('fbrpos.transactions')
                    ->with('error', __('pos.pin_required_view_local_invoices'));
            }
        }

        return view('fbr-pos.show', compact('transaction'));
    }

    /**
     * Task 655 — lightweight FBR status probe (twin of PosController::apiPraStatus).
     * fiscal_device companies save bills as fbr_status='pending' (Desktop Agent
     * submits within seconds); the sale screen polls this to flip the popup badge
     * + refresh the receipt iframe once the fiscal number lands.
     */
    public function apiFbrStatus($id)
    {
        $companyId = app('currentCompanyId');
        $tx = FbrPosTransaction::where('company_id', $companyId)
            ->select(['id', 'fbr_status', 'fbr_invoice_number'])
            ->find($id);
        if (!$tx) {
            return response()->json(['success' => false], 404);
        }
        return response()->json([
            'success' => true,
            'fbr_status' => $tx->fbr_status,
            'fbr_invoice_number' => $tx->fbr_invoice_number,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function retryFbr($id)
    {
        $companyId = app('currentCompanyId');
        $transaction = FbrPosTransaction::where('company_id', $companyId)->findOrFail($id);

        if (\App\Services\FbrPosAgentClaim::active($transaction)) {
            return redirect()->route('fbrpos.show', $id)->with('error', __('pos.fbr_verification_pending_no_retry'));
        }

        if ($transaction->fbr_status === 'submitted') {
            return redirect()->route('fbrpos.show', $id)->with('error', __('pos.already_submitted_fbr'));
        }

        // A verification hold may already represent a number allocated by the
        // shop-PC IMS. Retrying it could create a duplicate fiscal invoice, so
        // only reconciliation may release this state.
        if ($transaction->fbr_status === 'verification_pending') {
            return redirect()->route('fbrpos.show', $id)
                ->with('error', __('pos.fbr_verification_pending_no_retry'));
        }

        if ($transaction->invoice_mode === 'local') {
            return redirect()->route('fbrpos.show', $id)->with('error', __('pos.local_cannot_submit_fbr'));
        }

        if (!\App\Services\FbrPosAgentClaim::prepareRetry($transaction)) {
            return redirect()->route('fbrpos.show', $id)->with('error', __('pos.fbr_verification_pending_no_retry'));
        }

        $transaction->load(['items', 'company']);
        $fbrService = new FbrService();
        $fbrResult = $fbrService->submitFbrPosTransaction($transaction);

        if ($fbrResult['status'] === 'success') {
            return redirect()->route('fbrpos.show', $id)
                ->with('success', __('pos.fbr_submission_successful_num', ['fbr' => $fbrResult['fbr_invoice_number']]));
        }

        $fbrErrors = implode(', ', $fbrResult['errors'] ?? ['Unknown error']);
        return redirect()->route('fbrpos.show', $id)
            ->with('error', __('pos.fbr_retry_failed', ['error' => $fbrErrors]));
    }

    /**
     * ✏️ Edit & Retry — show editable form for a FAILED FBR submission.
     * Cashier can fix the issue (e.g. wrong HS code, wrong tax rate) without regenerating the bill.
     * Only allowed for fbr_status in ['failed', 'pending_verification'] — never for submitted invoices.
     */
    public function editFailed($id)
    {
        $companyId = app('currentCompanyId');
        $transaction = FbrPosTransaction::where('company_id', $companyId)
            ->with(['items', 'fbrLogs' => function ($q) { $q->latest()->limit(1); }])
            ->findOrFail($id);

        if ($transaction->fbr_status === 'submitted') {
            return redirect()->route('fbrpos.show', $id)
                ->with('error', __('pos.already_submitted_no_edit'));
        }

        if ($transaction->invoice_mode === 'local') {
            return redirect()->route('fbrpos.show', $id)
                ->with('error', __('pos.local_no_fbr_retry'));
        }

        // 🔒 Concurrency guard — only allow edits on `failed` (terminal-failed). `pending`/`pending_verification`
        // may have a queued retry job in-flight (RetryFbrPosSubmissionJob), so editing them risks duplicate FBR sends.
        if ($transaction->fbr_status !== 'failed') {
            return redirect()->route('fbrpos.show', $id)
                ->with('error', __('pos.edit_retry_failed_only'));
        }

        $lastError = optional($transaction->fbrLogs->first())->error_message;
        // Units follow the shop's business category (PosUnitCatalog).
        $uomGroups = \App\Services\PosUnitCatalog::groupsFor(Company::find($companyId));

        return view('fbr-pos.edit-failed', compact('transaction', 'lastError', 'uomGroups'));
    }

    /**
     * 💾 Save edits + immediately re-submit to FBR. Snapshots the original line-items to
     * fbr_pos_logs (status='edit_snapshot') for audit before mutating.
     * Recomputes subtotal/tax/total since user may have fixed qty/price/tax_rate.
     */
    public function updateAndRetry(Request $request, $id)
    {
        $companyId = app('currentCompanyId');
        $transaction = FbrPosTransaction::where('company_id', $companyId)
            ->with('items')
            ->findOrFail($id);

        if ($transaction->fbr_status === 'submitted') {
            return redirect()->route('fbrpos.show', $id)
                ->with('error', __('pos.already_submitted_no_edit'));
        }
        if ($transaction->invoice_mode === 'local') {
            return redirect()->route('fbrpos.show', $id)
                ->with('error', __('pos.local_cannot_submit_fbr'));
        }
        // 🔒 Concurrency guard — only `failed` is editable. `pending`/`pending_verification` may collide
        // with the queued RetryFbrPosSubmissionJob and trigger duplicate FBR submissions.
        if ($transaction->fbr_status !== 'failed') {
            return redirect()->route('fbrpos.show', $id)
                ->with('error', __('pos.edit_retry_failed_only_short'));
        }

        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.hs_code' => 'nullable|string|max:20',
            'items.*.uom' => ['nullable', 'string', \App\Services\PosUnitCatalog::rule()],
            'items.*.quantity' => 'required|numeric|min:0.001',
            'items.*.unit_price' => 'required|numeric|min:0.01',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.is_tax_exempt' => 'nullable|boolean',
            'items.*.item_discount' => 'nullable|numeric|min:0',
            'items.*.value_input' => 'nullable|numeric|min:0.01',
            'edit_reason' => 'nullable|string|max:500',
        ]);

        // 🔐 STRICT item integrity check — prevent tampered payloads dropping/adding rows.
        // Every existing item MUST appear in the submitted payload exactly once, and every
        // submitted ID MUST belong to this transaction. No silent skip.
        $existingIds = $transaction->items->pluck('id')->map(fn($v) => (int) $v)->sort()->values()->all();
        $submittedIds = collect($request->items)->pluck('id')->map(fn($v) => (int) $v)->sort()->values()->all();
        if (count($submittedIds) !== count(array_unique($submittedIds))) {
            return redirect()->route('fbrpos.editFailed', $id)
                ->with('error', __('pos.duplicate_item_ids'));
        }
        if ($existingIds !== $submittedIds) {
            $missing = array_diff($existingIds, $submittedIds);
            $extra = array_diff($submittedIds, $existingIds);
            $msg = __('pos.item_set_mismatch');
            if (!empty($missing)) $msg .= __('pos.item_set_missing_ids', ['ids' => implode(',', $missing)]);
            if (!empty($extra))   $msg .= __('pos.item_set_unknown_ids', ['ids' => implode(',', $extra)]);
            return redirect()->route('fbrpos.editFailed', $id)->with('error', $msg);
        }

        // 📜 FULL audit snapshot — items + transaction header pre-state for deterministic rollback
        $editAttemptId = (string) Str::uuid();
        $originalItems = $transaction->items->map(function ($it) {
            return [
                'id' => $it->id,
                'item_name' => $it->item_name,
                'hs_code' => $it->hs_code,
                'uom' => $it->uom,
                'quantity' => (float) $it->quantity,
                'unit_price' => (float) $it->unit_price,
                'tax_rate' => (float) $it->tax_rate,
                'is_tax_exempt' => (bool) $it->is_tax_exempt,
                'item_discount' => (float) $it->item_discount,
                'subtotal' => (float) $it->subtotal,
                'tax_amount' => (float) $it->tax_amount,
                'total' => (float) $it->total,
            ];
        })->all();
        $originalHeader = [
            'subtotal' => (float) $transaction->subtotal,
            'discount_type' => $transaction->discount_type,
            'discount_value' => (float) $transaction->discount_value,
            'discount_amount' => (float) $transaction->discount_amount,
            'tax_amount' => (float) $transaction->tax_amount,
            'fbr_service_charge' => (float) ($transaction->fbr_service_charge ?? 0),
            'loyalty_redemption_amount' => (float) ($transaction->loyalty_redemption_amount ?? 0),
            'total_amount' => (float) $transaction->total_amount,
            'fbr_status' => $transaction->fbr_status,
            'fbr_submission_hash' => $transaction->fbr_submission_hash,
            'fbr_invoice_number' => $transaction->fbr_invoice_number,
        ];

        \App\Models\FbrPosLog::create([
            'company_id' => $companyId,
            'transaction_id' => $transaction->id,
            'request_payload' => [
                'edit_attempt_id' => $editAttemptId,
                'original_items' => $originalItems,
                'original_header' => $originalHeader,
                'submitted_items' => $request->items,
            ],
            'response_payload' => [
                'edit_attempt_id' => $editAttemptId,
                'edited_by_user_id' => Auth::guard('fbrpos')->id(),
                'edit_reason' => $request->edit_reason,
                'edited_at' => now()->toIso8601String(),
            ],
            'response_code' => 0,
            'status' => 'edit_snapshot',
            'error_message' => 'Cashier edited line items before FBR retry (attempt ' . $editAttemptId . ')',
        ]);

        // 🔁 Apply edits — update items, then RECOMPUTE totals from PERSISTED rows (not request)
        $submittedById = collect($request->items)->keyBy(fn($r) => (int) $r['id']);

        DB::transaction(function () use ($transaction, $submittedById) {
            $current = FbrPosTransaction::where('company_id', $transaction->company_id)
                ->lockForUpdate()->findOrFail($transaction->id);
            if ($current->fbr_status !== 'failed' || $current->fbr_invoice_number
                || \App\Services\FbrPosAgentClaim::active($current)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => __('pos.edit_retry_failed_only_short'),
                ]);
            }
            foreach ($transaction->items as $item) {
                $row = $submittedById[$item->id]; // guaranteed present by integrity check above
                $price = (float) $row['unit_price'];
                $uom = strtoupper($row['uom'] ?? 'U');
                $valueInput = isset($row['value_input']) && $row['value_input'] !== ''
                    ? (float) $row['value_input'] : 0;

                // 🎯 VALUE MODE — derive qty from Rs amount (authoritative) for measure UoMs only
                if ($valueInput > 0) {
                    if (!in_array($uom, self::VALUE_MODE_UOMS, true)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => "Value (Rs) entry only allowed for measure units (" . implode('/', self::VALUE_MODE_UOMS) . "). Got '{$uom}' for item ID #{$item->id}.",
                        ]);
                    }
                    if ($price <= 0) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => "Cannot derive quantity from value: unit price must be > 0 for item ID #{$item->id}.",
                        ]);
                    }
                    $qty = round($valueInput / $price, 4);
                } else {
                    $qty = round((float) $row['quantity'], 4);
                }

                // 🚫 Reject qty <= 0 (no silent fallback to 1)
                if ($qty <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => "Invalid quantity (must be > 0) for item ID #{$item->id}.",
                    ]);
                }

                // 🚫 Decimal qty NOT allowed for unit-based UoMs
                if (!in_array($uom, self::VALUE_MODE_UOMS, true) && abs($qty - round($qty)) > 0.0001) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => "Decimal quantity not allowed for unit-based UoM '{$uom}' on item ID #{$item->id}. Use whole numbers only.",
                    ]);
                }

                $isExempt = !empty($row['is_tax_exempt']);
                $taxRate = $isExempt ? 0 : (float) ($row['tax_rate'] ?? 18);
                $itemDiscount = round((float) ($row['item_discount'] ?? 0), 2);
                $grossLine = round($price * $qty, 2);
                if ($itemDiscount > $grossLine) $itemDiscount = $grossLine;
                $lineSubtotal = round($grossLine - $itemDiscount, 2);
                $lineTax = round($lineSubtotal * $taxRate / 100, 2);
                $lineTotal = round($lineSubtotal + $lineTax, 2);

                $item->update([
                    'item_name' => $row['item_name'],
                    'hs_code' => $row['hs_code'] ?? null,
                    'uom' => $uom,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'tax_rate' => $taxRate,
                    'is_tax_exempt' => $isExempt,
                    'item_discount' => $itemDiscount,
                    'subtotal' => $lineSubtotal,
                    'tax_amount' => $lineTax,
                    'total' => $lineTotal,
                ]);
            }

            // 🧮 Recompute totals from FRESH DB read so we never trust request math
            $persisted = FbrPosTransactionItem::where('transaction_id', $transaction->id)->get();
            $newSubtotal = round($persisted->sum('subtotal'), 2);
            $newTotalTax = round($persisted->sum('tax_amount'), 2);

            // Re-apply existing transaction-level discount (percentage/fixed) on new subtotal
            $discountAmount = 0;
            if ($transaction->discount_type === 'percentage' && $transaction->discount_value > 0) {
                $discountAmount = round($newSubtotal * (float) $transaction->discount_value / 100, 2);
            } elseif ($transaction->discount_type === 'fixed' && $transaction->discount_value > 0) {
                $discountAmount = min((float) $transaction->discount_value, $newSubtotal);
            }

            $fbrServiceCharge = (float) ($transaction->fbr_service_charge ?? 0);
            $loyaltyRedemption = (float) ($transaction->loyalty_redemption_amount ?? 0);
            $newTotal = round($newSubtotal - $discountAmount + $newTotalTax + $fbrServiceCharge - $loyaltyRedemption, 2);
            if ($newTotal < 0) $newTotal = 0;

            $transaction->update([
                'subtotal' => $newSubtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $newTotalTax,
                'total_amount' => $newTotal,
                'fbr_submission_hash' => null, // 🔓 reset so FBR accepts the new payload
            ]);
        });

        // 🚀 Re-submit to FBR with corrected data
        $transaction->refresh()->load(['items', 'company']);
        $fbrService = new FbrService();
        $fbrResult = $fbrService->submitFbrPosTransaction($transaction);

        if ($fbrResult['status'] === 'success') {
            return redirect()->route('fbrpos.show', $id)
                ->with('success', __('pos.edited_submitted_fbr', ['fbr' => $fbrResult['fbr_invoice_number']]));
        }

        $fbrErrors = implode(', ', $fbrResult['errors'] ?? ['Unknown error']);
        return redirect()->route('fbrpos.editFailed', $id)
            ->with('error', __('pos.edits_saved_fbr_rejected', ['error' => $fbrErrors]));
    }

    /**
     * Fail Queue — list of all failed/pending FBR POS transactions for this company
     */
    public function failQueue(Request $request)
    {
        $companyId = app('currentCompanyId');

        // Optional FBR integration (Sep 2026): a reporting-OFF shop has no FBR
        // queue. The page renders empty with a plain note instead of a red list.
        $fbrCompany = Company::find($companyId);
        $fbrReportingOff = $fbrCompany && !$fbrCompany->fbr_reporting_enabled;
        if ($fbrReportingOff) {
            // Reporting OFF does not prove older IMS submissions were rejected.
            // Retain only reconciliation holds; ordinary retry queues remain hidden.
            $recovery = \App\Services\FbrPosOwnerReconciliation::recoveryQueue((int) $companyId);
            $transactions = (clone $recovery)->latest()->paginate(20)->withQueryString();
            $stats = (object) ['failed_count' => 0, 'pending_count' => 0, 'verification_pending_count' => (clone $recovery)->count(),
                'submitted_count' => 0, 'failed_amount' => 0, 'config_error_count' => 0];
            return view('fbr-pos.fail-queue', compact('transactions', 'stats', 'fbrReportingOff'));
        }

        // config_error bills are included in the Fail Queue page (but NOT in the
        // auto-retry pool on the sale screen). They get a distinct visual treatment
        // and a "Fix Settings" note so the admin knows what to do.
        $query = FbrPosTransaction::where('company_id', $companyId)
            ->whereIn('fbr_status', ['failed', 'pending', 'config_error', 'verification_pending'])
            ->where(function ($q) {
                $q->where('invoice_mode', 'fbr')->orWhereNull('invoice_mode');
            })
            ->with(['fbrLogs' => function ($q) {
                $q->latest()->limit(1);
            }]);

        if ($request->search) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->whereRaw('LOWER(invoice_number) LIKE ?', ['%' . strtolower($s) . '%'])
                    ->orWhereRaw('LOWER(customer_name) LIKE ?', ['%' . strtolower($s) . '%']);
            });
        }

        $transactions = $query->latest()->paginate(20)->withQueryString();

        $stats = FbrPosTransaction::where('company_id', $companyId)
            ->where(function ($q) {
                $q->where('invoice_mode', 'fbr')->orWhereNull('invoice_mode');
            })
            ->selectRaw("
                SUM(CASE WHEN fbr_status = 'failed' THEN 1 ELSE 0 END) as failed_count,
                SUM(CASE WHEN fbr_status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN fbr_status = 'verification_pending' THEN 1 ELSE 0 END) as verification_pending_count,
                SUM(CASE WHEN fbr_status = 'submitted' THEN 1 ELSE 0 END) as submitted_count,
                SUM(CASE WHEN fbr_status IN ('failed','config_error') THEN total_amount ELSE 0 END) as failed_amount,
                SUM(CASE WHEN fbr_status = 'config_error' THEN 1 ELSE 0 END) as config_error_count
            ")
            ->first();

        return view('fbr-pos.fail-queue', compact('transactions', 'stats', 'fbrReportingOff'));
    }

    /**
     * Bulk retry — schedule auto-retry job for all failed invoices
     */
    public function failQueueRetryAll()
    {
        $companyId = app('currentCompanyId');

        // Reporting OFF = nothing goes to FBR (optional integration, Sep 2026).
        $fbrCompany = Company::find($companyId);
        if ($fbrCompany && !$fbrCompany->fbr_reporting_enabled) {
            return redirect()->route('fbrpos.failQueue')->with('error', __('pos.fbr_reporting_disabled_enable'));
        }

        $failed = FbrPosTransaction::where('company_id', $companyId)
            ->whereIn('fbr_status', ['failed', 'pending'])
            ->where(function ($q) {
                $q->where('invoice_mode', 'fbr')->orWhereNull('invoice_mode');
            })
            ->get();

        $count = 0;
        foreach ($failed as $tx) {
            if (!\App\Services\FbrPosAgentClaim::prepareRetry($tx)) continue;
            \App\Jobs\RetryFbrPosSubmissionJob::dispatch($tx->id)->delay(now()->addSeconds(10));
            $count++;
        }

        return redirect()->route('fbrpos.failQueue')
            ->with('success', __('pos.autoretry_scheduled_failed', ['count' => $count]));
    }

    /**
     * Schedule retry job for a single failed invoice (also accepts config_error bills).
     */
    public function failQueueRetryOne($id)
    {
        $companyId = app('currentCompanyId');
        $tx = FbrPosTransaction::where('company_id', $companyId)->findOrFail($id);

        if ($tx->fbr_status === 'submitted') {
            return back()->with('error', __('pos.already_submitted_fbr_short'));
        }
        if ($tx->fbr_status === 'verification_pending') {
            return back()->with('error', __('pos.fbr_verification_pending_no_retry'));
        }

        $fbrCompany = Company::find($companyId);
        if ($fbrCompany && !$fbrCompany->fbr_reporting_enabled) {
            return back()->with('error', __('pos.fbr_reporting_disabled_enable'));
        }

        // config_error bills may be manually retried from the Fail Queue page after
        // the admin has fixed the FBR Settings (POSID / token). Reset to 'pending' so
        // the job can attempt submission; if config is still broken it will re-land as
        // 'config_error' (not 'failed') and stay out of the auto-retry pool.
        if (!\App\Services\FbrPosAgentClaim::prepareRetry($tx)) {
            return back()->with('error', __('pos.fbr_verification_pending_no_retry'));
        }
        \App\Jobs\RetryFbrPosSubmissionJob::dispatch($tx->id)->delay(now()->addSeconds(5));

        return back()->with('success', __('pos.autoretry_scheduled_one', ['number' => $tx->invoice_number]));
    }

    public function fbrSettings(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $user = Auth::guard('fbrpos')->user();

        if ($user->role !== 'company_admin') {
            return back()->with('error', __('pos.only_company_admin_fbr_settings'));
        }

        if ($request->isMethod('post')) {
            abort_if($request->session()->get('impersonation.readonly'), 403);
            if ($request->has('pin_update')) {
                if ($request->has('remove_pin')) {
                    $company->update(['confidential_pin' => null]);
                    return back()->with('success', __('pos.confidential_pin_removed'));
                }

                if ($request->filled('confidential_pin')) {
                    $request->validate(['confidential_pin' => 'required|digits_between:4,6']);
                    $company->update(['confidential_pin' => \Hash::make($request->confidential_pin)]);
                    return back()->with('success', __('pos.confidential_pin_updated'));
                }

                return back()->with('error', __('pos.enter_valid_pin'));
            }

            // Pending-bill day-close policy (FBR mirror of PRA 'Khud Final', Aug 2026):
            // 'carry' = leave provisionals untouched (default) | 'finalize' = auto-promote at day close.
            if ($request->has('dayclose_pending_update')) {
                abort_if($company->isLocalCollectionPilot(), 422);
                $request->validate(['pending_policy' => 'required|in:carry,finalize']);
                // Prod schema drift guard — never pretend to save into a missing column.
                if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_dayclose_provisional_action')) {
                    return back()->with('error', __('pos.setting_not_available_yet'));
                }
                // Direct assignment, NOT $company->update([...]): this column is shared
                // with the PRA day-close vocabulary and is deliberately absent from
                // Company::$fillable, so a mass-assignment write is SILENTLY DROPPED —
                // the page reported "saved" while the value never changed (Aug 2026).
                // PosController::updateLocalBilling writes it the same direct way.
                $company->pos_dayclose_provisional_action = $request->pending_policy;
                $company->save();
                return back()->with('success', __('pos.fbr_dayclose_policy_saved'));
            }

            // Peti (Wholesale) Rate (Task 1414): the ONE per-company switch + the
            // single "peti par munafa %" number. Deliberately a lone source of
            // truth (pos-inventory-dual-switch.md) — no feature_flags mirror; the
            // sale-screen bake and every gate read the two columns directly.
            // Gated on its own presence marker so a stale cached form that
            // predates this card can never silently flip the switch OFF.
            if ($request->has('peti_rate_update')) {
                abort_if($company->isLocalCollectionPilot(), 422);
                $request->validate([
                    // 0–100% — a margin above 100 or below 0 makes no business
                    // sense; the safety clamps (never below cost, never above
                    // retail) run at derive time regardless.
                    'peti_margin_pct' => 'nullable|numeric|min:0|max:100',
                ]);
                // hasColumn-guarded (prod schema drift): a live DB that predates
                // the migration must not 500 when the owner saves — only write
                // the columns that actually exist; missing ones degrade to off.
                $petiUpdate = [];
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'fbr_peti_rate_enabled')) {
                    $petiUpdate['fbr_peti_rate_enabled'] = $request->boolean('peti_rate_enabled');
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'fbr_peti_margin_pct')) {
                    // Blank margin ⇒ keep the sensible 3% default rather than 0
                    // (0% would make the peti rate == cost, tripping the clamp).
                    $petiUpdate['fbr_peti_margin_pct'] = $request->filled('peti_margin_pct')
                        ? (float) $request->peti_margin_pct : 3.00;
                }
                if (!empty($petiUpdate)) {
                    $company->update($petiUpdate);
                }
                return back()->with('success', __('pos.fbr_peti_settings_saved'));
            }

            // Regenerate the Desktop Sync Agent API key. Invalidates the old key,
            // so any agent using the previous key must be reconnected with the new one.
            //
            // Task 1403: this used to ALSO write fbr_connection_mode='fiscal_device'.
            // Rotating a printing credential silently moved the whole shop onto the
            // fiscal-device submission route — a different place for every invoice
            // to go. Key minting and submission routing are now strictly separate:
            // the mode changes only where the admin explicitly picks it (below).
            // Kept as a compatibility handler for cached copies of the old form;
            // the live page now links to the FBR Desktop Agent page instead.
            if ($request->has('regenerate_agent_key')) {
                $company->update([
                    'agent_enabled' => true,
                    'agent_api_key' => 'tnk_' . \Illuminate\Support\Str::random(48),
                ]);
                return back()->with('success', __('pos.agent_key_regenerated'));
            }

            // Optional FBR integration (Sep 2026): the settings section is the
            // permanent home of the ON/OFF choice. ON refuses while the setup
            // is incomplete (same predicate as the sale-screen toggle).
            if ($request->has('integration_toggle')) {
                $request->validate(['integration_toggle' => 'required|in:on,off,start']);
                $svc = app(\App\Services\FbrIntegrationDecisionService::class);
                $action = $request->input('integration_toggle');
                if ($action === 'start') {
                    // "FBR integration shuru karein" — remembers the intent so the
                    // save that completes the setup turns reporting ON by itself.
                    $r = $svc->chooseConnect($company, $user->id);
                    return back()->with('success', $r['enabled']
                        ? __('pos.fbr_reporting_enabled_msg')
                        : __('pos.fbr_decision_connect_next'));
                }
                $r = $svc->setReporting($company, $action === 'on', $user->id);
                if (!$r['ok']) {
                    return back()->with('error', __('pos.fbr_on_requires_setup', ['missing' => $this->fbrMissingLabels($r['missing'])]));
                }
                return back()->with('success', $r['enabled'] ? __('pos.fbr_reporting_enabled_msg') : __('pos.fbr_reporting_disabled_msg'));
            }

            $request->validate([
                'fbr_pos_environment' => 'required|in:sandbox,production',
                'fbr_connection_mode' => 'nullable|in:cloud,fiscal_device',
                'fbr_pos_id' => 'nullable|string|max:100',
                'fbr_sales_tax_registration_number' => 'nullable|string|max:30',
                'fbr_tax_office' => 'nullable|string|max:150',
                'fbr_pos_token' => 'nullable|string|max:2000',
                'fbr_access_code' => 'nullable|string|max:500',
            ]);

            $updateData = [
                'fbr_pos_environment' => $request->fbr_pos_environment,
            ];

            if ($request->filled('fbr_connection_mode')) {
                $updateData['fbr_connection_mode'] = $request->fbr_connection_mode;

                // Fiscal Device submissions only happen from the shop PC — the desktop agent is
                // mandatory (FBR retired cloud bulk PostData, Code 112). Auto-enable it + mint a key.
                if ($request->fbr_connection_mode === 'fiscal_device') {
                    $updateData['agent_enabled'] = true;
                    if (empty($company->agent_api_key)) {
                        $updateData['agent_api_key'] = 'tnk_' . \Illuminate\Support\Str::random(48);
                    }
                }
            }

            foreach (['fbr_sales_tax_registration_number', 'fbr_tax_office'] as $field) {
                if ($request->has($field)) $updateData[$field] = trim((string) $request->input($field)) ?: null;
            }
            if ($request->filled('fbr_pos_id')) {
                $updateData['fbr_pos_id'] = $request->fbr_pos_id;
            }

            if ($request->filled('fbr_pos_token')) {
                $updateData['fbr_pos_token'] = Crypt::encryptString(trim($request->fbr_pos_token));
            }

            // IRIS "Point of Sale Registration" grid Access Code — needed once at FBRIMS
            // (fiscal component) install time. Stored encrypted so the cloud-VPS setup can be
            // done without asking the client again.
            if ($request->filled('fbr_access_code')) {
                $updateData['fbr_access_code'] = Crypt::encryptString(trim($request->fbr_access_code));
            }

            $company->update($updateData);

            // A shop that chose "connect" and has just completed its setup gets
            // reporting ON without a second click (optional integration, Sep 2026).
            $autoOn = app(\App\Services\FbrIntegrationDecisionService::class)
                ->maybeAutoEnableReporting($company, $user->id);

            return back()->with('success', $autoOn
                ? __('pos.fbr_settings_updated') . ' ' . __('pos.fbr_integration_auto_on')
                : __('pos.fbr_settings_updated'));
        }

        $fbrLogs = FbrPosLog::where('company_id', $companyId)->orderBy('created_at', 'desc')->take(20)->get();

        $posToken = '';
        if ($company->fbr_pos_token) {
            try { $posToken = Crypt::decryptString($company->fbr_pos_token); } catch (\Exception $e) { $posToken = $company->fbr_pos_token; }
        }
        $maskedPosToken = $posToken ? substr($posToken, 0, 8) . '****' . substr($posToken, -4) : '';

        $accessCode = '';
        if ($company->fbr_access_code) {
            try { $accessCode = Crypt::decryptString($company->fbr_access_code); } catch (\Exception $e) { $accessCode = $company->fbr_access_code; }
        }
        $maskedAccessCode = $accessCode ? substr($accessCode, 0, 3) . '****' . substr($accessCode, -2) : '';

        $hasSandboxFallback = !empty($company->fbr_sandbox_token);
        $hasProductionFallback = !empty($company->fbr_production_token);
        // Optional FBR integration (Sep 2026): one honest verdict for the
        // settings section — on / off / setup_pending + what is still missing.
        $fbrIntegrationState = $company->fbrIntegrationState();
        $fbrIntegrationMissing = $company->fbrIntegrationMissing();
        $fbrIntegrationDecision = $company->fbrIntegrationDecision();
        $fbrIntegrationConfigured = empty($fbrIntegrationMissing);
        $fbrSubmissionDiagnostics = app(\App\Services\FbrPosSubmissionEvidenceService::class)
            ->diagnostics($company);

        // Peti (Wholesale) Rate (Task 1414): the "reh gaye" list — products that
        // ALREADY sell in bulk (a past sale line hit a big quantity) but can't
        // get a peti rate because pack_size OR purchase cost is missing. The
        // owner only ever fixes these few, not the whole catalog. Computed only
        // when the switch is on (no query cost for shops not using the feature)
        // and only when the columns exist (PROD deploy-before-migrate window).
        $petiGaps = [];
        if ((bool) ($company->fbr_peti_rate_enabled ?? false)
            && \Illuminate\Support\Facades\Schema::hasColumn('products', 'pack_size')) {
            $petiGaps = $this->fbrPetiGaps($companyId);
        }

        return view('fbr-pos.settings', compact(
            'company',
            'fbrLogs',
            'maskedPosToken',
            'maskedAccessCode',
            'hasSandboxFallback',
            'hasProductionFallback',
            'fbrIntegrationState',
            'fbrIntegrationMissing',
            'fbrIntegrationDecision',
            'fbrIntegrationConfigured',
            'fbrSubmissionDiagnostics',
            'petiGaps'
        ));
    }

    /**
     * Peti (Wholesale) Rate (Task 1414): the "reh gaye" gaps list. Products
     * that have SOLD in a big quantity on at least one past bill (so they are
     * real bulk sellers) yet still lack pack_size OR a purchase cost — the two
     * things the peti rate needs. Returns a small array of
     * [id, name, missing_pack, missing_cost] rows, capped so the settings card
     * stays short. Cost values are NEVER returned — only the "missing" boolean.
     */
    private function fbrPetiGaps(int $companyId): array
    {
        // A line quantity of a dozen or more is our "sells in bulk" signal —
        // deliberately catalog-agnostic (no per-shop threshold to tune).
        $bulkThreshold = 12;

        // product_id => max line qty ever sold (only meaningful bulk lines).
        $bulkProductIds = FbrPosTransactionItem::query()
            ->whereHas('transaction', fn ($q) => $q->where('company_id', $companyId))
            ->where('quantity', '>=', $bulkThreshold)
            ->whereNotNull('product_id')
            ->distinct()
            ->pluck('product_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        if (empty($bulkProductIds)) {
            return [];
        }

        // Which of those have a usable purchase cost on hand.
        $costed = InventoryStock::where('company_id', $companyId)
            ->whereIn('product_id', $bulkProductIds)
            ->where(function ($q) {
                $q->where('avg_purchase_price', '>', 0)
                  ->orWhere('last_purchase_price', '>', 0);
            })
            ->pluck('product_id')
            ->map(fn ($v) => (int) $v)
            ->flip();

        $products = Product::where('company_id', $companyId)
            ->whereIn('id', $bulkProductIds)
            ->get(['id', 'name', 'pack_size']);

        $gaps = [];
        foreach ($products as $p) {
            $missingPack = ((int) ($p->pack_size ?? 0) <= 0);
            $missingCost = !isset($costed[(int) $p->id]);
            // Only a genuine gap — a product with BOTH is already set up.
            if ($missingPack || $missingCost) {
                $gaps[] = [
                    'id' => (int) $p->id,
                    'name' => $p->name,
                    'missing_pack' => $missingPack,
                    'missing_cost' => $missingCost,
                ];
                if (count($gaps) >= 30) { break; } // keep the card short
            }
        }
        return $gaps;
    }

    /**
     * FBR POS receipt print-style settings (bold + logo position).
     * Stored in invoice_display_prefs['pos_style'] — same key as PRA, so
     * posReceiptStyle() reads changes here immediately on the FBR receipt.
     * logo_finals_only is deliberately omitted: FBR POS has no local-bill flow.
     */
    public function fbrReceiptSettings(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company   = Company::find($companyId);
        $user      = Auth::guard('fbrpos')->user();

        if ($user->role !== 'company_admin') {
            abort(403);
        }

        if ($request->isMethod('post')) {
            $request->validate([
                'rp_style_bold'   => 'nullable|in:1',
                'rp_logo_style'   => 'nullable|in:side,center',
                'rp_receipt_theme' => 'nullable|in:' . implode(',', \App\Support\PosReceiptThemes::keys()),
                'rp_order_match'  => 'nullable|in:off,token,code',
                'rp_print_confirm'         => 'nullable|in:1',
                'rp_print_confirm_present' => 'nullable|in:1',
                'rp_show_verify_line' => 'nullable|in:1',
                'rp_verify_present'   => 'nullable|in:1',
                // Task 1263: PRA-parity display prefs on the FBR receipt-settings page.
                'rp_fbr_display_present' => 'nullable|in:1',
                'rp_footer_text'         => 'nullable|string|max:150',
                'rp_pos_style_present'   => 'nullable|in:1',
                'rp_printer_size'        => 'nullable|in:80mm,58mm,a4',
                'rp_align_center'        => 'nullable|in:0,1',
                'rp_left_margin_mm'      => 'nullable|integer|min:0|max:30',
                'rp_delivery_receipt_present' => 'nullable|in:1',
                'rp_delivery_receipt_on_assign' => [
                    'sometimes',
                    'required',
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        if ((!is_string($value) && !is_int($value))
                            || !in_array((string) $value, ['0', '1'], true)) {
                            $fail(__('pos.delivery_receipt_default_invalid'));
                        }
                    },
                ],
            ], [
                'rp_delivery_receipt_on_assign.required' => __('pos.delivery_receipt_default_invalid'),
            ]);

            // Lost-update guard (Sep 2026): merged onto the FRESH row under a lock
            // (Company::mergeJsonColumn) — a PRA receipt-settings or business-
            // profile save racing this POST keeps its keys. Key rules unchanged.
            $company->mergeJsonColumn('invoice_display_prefs', function (array $prefs) use ($request): array {
                $style = is_array($prefs['pos_style'] ?? null) ? $prefs['pos_style'] : [];

                // Preserve keys we don't touch on this page (show_logo, logo_finals_only,
                // show_menu_qr, pdf_paper) so saving here never clobbers PRA settings.
                // Receipt Themes (Task 712): the form submits a named theme mapped by
                // PosReceiptThemes (single truth, shared with PRA receipt-settings) onto
                // the same bold/logo keys; re-saving the active theme never rewrites the
                // stored pair. Legacy rp_style_bold/rp_logo_style POSTs keep working; a
                // POST with neither leaves the company's current pair untouched.
                $theme = $request->input('rp_receipt_theme');
                if (\App\Support\PosReceiptThemes::isValid($theme)) {
                    $pair = \App\Support\PosReceiptThemes::apply($theme, Company::receiptStyleFrom($prefs));
                    $style['bold'] = $pair['bold'];
                    $style['logo'] = $pair['logo'];
                } elseif ($request->filled('rp_logo_style') || $request->has('rp_style_bold')) {
                    $style['bold'] = $request->has('rp_style_bold');
                    $style['logo'] = $request->input('rp_logo_style', 'center') === 'side' ? 'side' : 'center';
                }

                $prefs['pos_style'] = $style;

                // Task 769: "Scan with FBR Tax Asaan App" verify-line toggle — stored
                // in the 'fbrpos' set (merge-preserve the business-profile keys).
                // Gated on the rp_verify_present marker so a stale cached form that
                // predates the checkbox can never silently flip the line OFF.
                if ($request->has('rp_verify_present')) {
                    $fbrSet = is_array($prefs['fbrpos'] ?? null) ? $prefs['fbrpos'] : [];
                    $fbrSet['show_verify_line'] = $request->has('rp_show_verify_line');
                    $prefs['fbrpos'] = $fbrSet;
                }

                // Task 1263: PRA-parity receipt display prefs — stored in the 'fbrpos'
                // set (merge-preserve show_verify_line + the business-profile keys,
                // which also writes some of these; last save from either page wins,
                // same convention as PRA Settings vs receipt-settings paper size).
                // Gated on rp_fbr_display_present so a stale cached form that
                // predates these checkboxes can never silently flip them all OFF.
                if ($request->has('rp_fbr_display_present')) {
                    $fbrSet = is_array($prefs['fbrpos'] ?? null) ? $prefs['fbrpos'] : [];
                    $fbrSet['show_address']       = $request->has('rp_show_address');
                    $fbrSet['show_ntn']           = $request->has('rp_show_ntn');
                    $fbrSet['show_email']         = $request->has('rp_show_email');
                    $fbrSet['show_mobile']        = $request->has('rp_show_mobile');
                    $fbrSet['show_cashier']       = $request->has('rp_show_cashier');
                    $fbrSet['show_footer']        = $request->has('rp_show_footer');
                    $fbrSet['show_business_name'] = $request->has('rp_show_business_name');
                    $fbrSet['show_developed_by']  = $request->has('rp_show_developed_by');
                    // Customer-copy tax display only — amounts submitted to FBR are
                    // never affected (mirrors the PRA pos_receipt_show_tax rule).
                    $fbrSet['show_tax']           = $request->has('rp_show_tax');
                    $fbrSet['footer_text']        = trim((string) $request->input('rp_footer_text', '')) ?: null;
                    $prefs['fbrpos'] = $fbrSet;
                }

                // Task 1263: show_logo master switch — pos_style is shared with PRA
                // receipts; $style above is a read-modify-write copy, so untouched
                // keys (logo_finals_only, show_menu_qr, pdf_paper) survive. Gated on
                // its own presence marker (mirrors PRA's rp_pos_style_present).
                if ($request->has('rp_pos_style_present')) {
                    $style = $prefs['pos_style'];
                    $style['show_logo'] = $request->has('rp_show_logo');
                    $prefs['pos_style'] = $style;
                }

                return $prefs;
            });

            // Task 1263: paper size — FBR's own print_paper_size column (also
            // editable on business-profile; last save wins). NOTE: FBR PDF
            // downloads (invoice-pdf) are full A4 tax invoices by design — the
            // PRA-style thermal-PDF toggle doesn't apply here; 'a4' instead
            // switches the browser receipt itself to A4 layout.
            if ($request->filled('rp_printer_size')) {
                $company->print_paper_size = match ($request->input('rp_printer_size')) {
                    '58mm'  => 'thermal58',
                    'a4'    => 'a4',
                    default => 'thermal',
                };
            }

            // Task 1263: print position (receipt_* columns, decoupled from KOT).
            // hasColumn guards = PROD schema-drift parity with business-profile.
            if ($request->filled('rp_align_center')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'receipt_align_center')) {
                $company->receipt_align_center = (bool) ((int) $request->input('rp_align_center'));
            }
            if ($request->filled('rp_left_margin_mm')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'receipt_left_margin_mm')) {
                $company->receipt_left_margin_mm = max(0, min(30, (int) $request->input('rp_left_margin_mm')));
            }

            // Order Matching style — stored directly on the companies row (shared with PRA).
            // hasColumn guard: silently no-ops on a not-yet-migrated PROD schema.
            // Task 652: validate against the allowed set (mirrors PRA) — a missing
            // or garbage value keeps the company's current style instead of
            // silently forcing 'off' (which would break the new 'code' default).
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'order_match_style')
                && in_array($request->input('rp_order_match'), ['off', 'token', 'code'], true)) {
                $company->order_match_style = $request->input('rp_order_match');
                // Task 662: manual save = deliberate choice — lock it so future
                // bulk rollout migrations (which must WHERE locked=false) can
                // never override this shop's pick again.
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'order_match_style_locked')) {
                    $company->order_match_style_locked = true;
                }
            }

            // Task 565: opt-in Yes/No print-confirm dialog — shared flag with PRA
            // POS, stored in pos_printer_settings (normalized-shape rebuild so no
            // other key gets dropped).
            // Gated on rp_print_confirm_present (mirrors the rp_verify_present
            // pattern) so a stale/bare second POST cannot silently flip the
            // setting OFF when the user has deliberately enabled it.
            if ($request->has('rp_print_confirm_present')) {
                // Fresh-row merge: agent telemetry / printer-settings saves racing
                // this POST keep their keys (Company::mergeJsonColumn).
                $company->mergeJsonColumn('pos_printer_settings', function (array $current) use ($request): array {
                    $pset = Company::printerSettingsFrom($current);
                    $pset['print_confirm_ask'] = $request->has('rp_print_confirm');
                    return $pset;
                });
            }
            // Same shop-level delivery default as PRA POS. Do not let a stale
            // receipt settings form silently turn an owner's choice off.
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'delivery_receipt_print_on_assign')
                && $request->has('rp_delivery_receipt_present')) {
                $company->delivery_receipt_print_on_assign = $request->boolean('rp_delivery_receipt_on_assign');
            }

            $company->save();

            return back()->with('success', __('pos.receipt_style_saved'));
        }

        return view('fbr-pos.receipt-settings', compact('company'));
    }

    /**
     * Store Slip master switch — companies.kitchen_printer_enabled.
     *
     * Task 1403: the shop's OWN switch, separate from the package gate
     * (planAllows('kot_enabled')). Both must pass before a slip is rendered
     * or queued, otherwise a sale screen that was already open when the owner
     * switched Store Slip off — or a hand-typed ticket URL — keeps printing
     * slips the shop has turned off. Bill printing is deliberately untouched.
     *
     * On a deployment where the column was never added we fall back to the
     * plan gate alone rather than dead-locking every slip.
     */
    protected function fbrStoreSlipEnabled(?Company $company = null): bool
    {
        $company = $company ?: Company::find(app('currentCompanyId'));
        return \App\Services\PosFeatureService::fbrSlipSwitchOn($company);
    }

    /**
     * Per-item Store note switch — feature_flags.kitchen_notes.
     *
     * Read RAW: kitchen_notes is a RESTAURANT_FLAG and every fbrpos plan ships
     * restaurant_enabled=0, so forCompany() would mask it to false forever.
     * The note rides ON the slip, so all three must hold: the package allows
     * store slips, the shop's Store Slip switch is on, and the note feature
     * itself is on. Used on both the write path and both render paths — a sale
     * screen keeps its old state after a toggle or a downgrade, so neither a
     * posted payload nor an already-stored note can be trusted on its own.
     */
    protected function fbrStoreNotesEnabled(?Company $company = null): bool
    {
        $company = $company ?: Company::find(app('currentCompanyId'));
        return $this->fbrPlanAllows('kot_enabled')
            && $this->fbrStoreSlipEnabled($company)
            && \App\Services\PosFeatureService::rawFlag($company, 'kitchen_notes');
    }

    /**
     * Response twin of fbrStoreSlipEnabled() for the two ticket views.
     * Call AFTER fbrPlanGate() so a package problem still routes to billing
     * and only a switched-off shop is sent to Customize.
     */
    protected function fbrStoreSlipGate(?Company $company = null)
    {
        if ($this->fbrStoreSlipEnabled($company)) {
            return null;
        }
        if (request()->expectsJson()) {
            abort(403, __('pos.fbr_store_slip_switched_off'));
        }
        return redirect()->route('fbrpos.customize')
            ->with('error', __('pos.fbr_store_slip_switched_off'));
    }

    /**
     * FBR KOT — kitchen ticket for a held sale.
     * GET /fbr-pos/held/{id}/kitchen-ticket
     */
    public function kotTicket(int $id)
    {
        if ($resp = $this->fbrPlanGate('kot_enabled')) return $resp;
        if ($resp = $this->fbrStoreSlipGate()) return $resp;
        $companyId = app('currentCompanyId');
        $company   = Company::find($companyId);
        $held      = \App\Models\FbrPosHeldSale::where('company_id', $companyId)->findOrFail($id);

        // Task 1389 — REPRINT permission gate (PRA twin: RestaurantPosController::
        // kitchenTicket). Hiding the button is not a block: a blocked staffer must
        // not get the slip by pasting the URL or reusing an old tab. Only REPRINTS
        // are gated — the FIRST "Send to Store" fire always reaches the store.
        // Unauthenticated renders (Desktop Agent print jobs) never reach here;
        // those are gated at enqueue in fbrApiCreatePrintJob().
        $claim = $this->fbrKotReprintGate($held, $company, 'fbr_pos_held_sales');

        // The slip counts as sent only once its HTML actually exists — render it
        // here (not lazily after the response leaves) so a template failure hands
        // the first send back instead of locking the store out of a retry.
        try {
            $cartData  = $held->cart_data ?? [];
            $items     = is_array($cartData['items'] ?? null) ? $cartData['items'] : [];

            // Notes stored on a held cart from BEFORE the feature was switched off (or
            // before a downgrade) must not print now — the switch decides at render
            // time, not at hold time.
            if (!$this->fbrStoreNotesEnabled($company)) {
                $items = array_map(function ($it) {
                    if (is_array($it)) { unset($it['special_notes']); }
                    return $it;
                }, $items);
            }
            $tokenNo   = isset($held->token_no)   ? (int)  $held->token_no   : (isset($cartData['token_no'])   ? (int)  $cartData['token_no']   : null);
            $orderCode = isset($held->order_code) ? (string) $held->order_code : (isset($cartData['order_code']) ? (string) $cartData['order_code'] : null);
            $customerName = $held->customer_name ?? ($cartData['customer_name'] ?? null);
            $kitchenNotes = $cartData['kitchen_notes'] ?? null;
            $now = now();

            $autoPrint = request()->boolean('auto_print');

            $html = view('fbr-pos.kitchen-ticket', compact(
                'company', 'held', 'items', 'tokenNo', 'orderCode',
                'customerName', 'kitchenNotes', 'now', 'autoPrint'
            ))->render();
        } catch (\Throwable $e) {
            $this->fbrReleaseKotSend($held, 'fbr_pos_held_sales', $claim);
            throw $e;
        }

        return response($html);
    }

    /**
     * FBR KOT — kitchen ticket reprinted from a completed transaction.
     * GET /fbr-pos/transaction/{id}/kot-reprint
     */
    public function kotReprint(int $id)
    {
        if ($resp = $this->fbrPlanGate('kot_enabled')) return $resp;
        if ($resp = $this->fbrStoreSlipGate()) return $resp;
        $companyId = app('currentCompanyId');
        $company   = Company::find($companyId);

        $transaction = \App\Models\FbrPosTransaction::with('items')
            ->where('company_id', $companyId)
            ->findOrFail($id);

        // Task 1389 — REPRINT permission gate. Despite the route name this path
        // also serves the FIRST slip of a straight (never-held) bill: auto-KOT
        // fires it right after payment. kot_sent_at is what tells the two apart,
        // so a genuine first fire is never blocked.
        $claim = $this->fbrKotReprintGate($transaction, $company, 'fbr_pos_transactions');

        // See kotTicket() — render inside the try so a failure releases the claim.
        try {
            $tokenNo   = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'token_no')
                ? ($transaction->token_no ? (int) $transaction->token_no : null)
                : null;
            $orderCode = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'order_code')
                ? ($transaction->order_code ?: null)
                : null;

            // Build a simple items array from the transaction lines (KOT needs name+qty
            // plus the per-item Store note). Task 1403: the note used to be hardcoded
            // null here, so a slip reprinted after payment silently lost every note the
            // cashier typed. hasColumn-guarded for PROD schema drift.
            // Task 1403: the switch decides at REPRINT time. A note captured while the
            // feature was on must stop printing once the shop switches it off.
            $hasNotes = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'special_notes')
                && $this->fbrStoreNotesEnabled($company);
            $items = $transaction->items->map(function ($it) use ($hasNotes) {
                return [
                    'item_name'     => $it->item_name,
                    'quantity'      => (float) $it->quantity,
                    'special_notes' => $hasNotes ? ($it->special_notes ?: null) : null,
                ];
            })->all();

            $customerName = $transaction->customer_name;
            $kitchenNotes = null;
            $now = $transaction->created_at ?? now();
            $held = null; // not a held sale — template branches on this

            $autoPrint = request()->boolean('auto_print');

            $html = view('fbr-pos.kitchen-ticket', compact(
                'company', 'held', 'items', 'tokenNo', 'orderCode',
                'customerName', 'kitchenNotes', 'now', 'autoPrint'
            ))->render();
        } catch (\Throwable $e) {
            $this->fbrReleaseKotSend($transaction, 'fbr_pos_transactions', $claim);
            throw $e;
        }

        return response($html);
    }

    /**
     * Task 1389 — FBR store-slip REPRINT gate, shared by the two render routes
     * and the silent print-job enqueue so they can never drift apart.
     *
     * The verdict itself is PosAccessService::kotReprintAllowed() — the SAME
     * single source of truth the PRA screen uses (company master switch
     * `kot_reprint_enabled` + per-member Custom Access tick). The reprint test
     * is `kot_sent_at`: FBR holds are JSON carts and FBR bills are their own
     * table, but both now carry that column, written on the first send — the
     * same signal KotPrintService::isTransactionReprint() reads for PRA.
     *
     * Only a REPRINT is refused. A first fire (Send to Store, auto-KOT after
     * payment) always reaches the store: a lost slip is worse than a duplicate.
     *
     * The first send is CLAIMED, not merely detected: two requests that both
     * read an unsent row (double-click, two tabs, multi-worker server) would
     * otherwise both be waved through as "first sends" and the block would be
     * bypassable. The claim is a conditional whereNull update — exactly one
     * request can win it; every other request is a reprint and is gated.
     *
     * @param  \Illuminate\Database\Eloquent\Model|null  $row  held sale or transaction
     * @param  string  $table  the row's table, for the claim
     * @return string|null  the claim token when THIS request won the first send
     *                      (pass it to fbrReleaseKotSend if the send then fails);
     *                      null when there was nothing to claim
     */
    private function fbrKotReprintGate($row, ?Company $company, string $table): ?string
    {
        $claim = $this->fbrClaimKotSend($row, $table);
        if ($claim !== false) {
            return $claim; // won the first send (string) — or no signal available (null)
        }

        // The slip is already out (an earlier send, or a racing request that won
        // the claim), so this one is a REPRINT.
        $user = Auth::guard('fbrpos')->user();
        if (!$user || \App\Services\PosAccessService::kotReprintAllowed($user, $company)) {
            return null;
        }
        if (request()->expectsJson()) {
            abort(response()->json([
                'success' => false,
                'reason' => 'not_allowed',
                'message' => __('pos.kot_reprint_not_allowed'),
            ], 403));
        }
        abort(403, __('pos.kot_reprint_not_allowed'));
    }

    /**
     * Task 1389 — atomically claim "the store is getting this slip now".
     *
     * @return string|false|null  claim token when this caller won the first send;
     *                            false when the slip was already sent (= reprint);
     *                            null when there is no signal to read, so nothing
     *                            can be judged a reprint (PROD drift: migration
     *                            not yet run → today's behaviour, printing never
     *                            breaks; likewise any DB error — bookkeeping must
     *                            never be why a slip misses the store).
     */
    private function fbrClaimKotSend($row, string $table)
    {
        try {
            if (!$row || !\Illuminate\Support\Facades\Schema::hasColumn($table, 'kot_sent_at')) {
                return null;
            }
            if (!empty($row->kot_sent_at)) {
                return false;
            }
            $claimed = \Illuminate\Support\Facades\DB::table($table)
                ->where('id', $row->id)
                ->whereNull('kot_sent_at')
                ->update(['kot_sent_at' => now()->format('Y-m-d H:i:s')]);
            // Read the value BACK: the token has to be what the column really
            // holds, not what we handed it. A plain MySQL `timestamp` keeps
            // whole seconds, so a token carrying anything finer would never
            // match again and the claim could never be released.
            $stored = \Illuminate\Support\Facades\DB::table($table)
                ->where('id', $row->id)->value('kot_sent_at');
            $row->kot_sent_at = $stored;
            if (!$claimed) {
                return false; // someone else won it between our read and the update
            }
            return is_string($stored) && $stored !== '' ? $stored : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Task 1389 — give a claimed first send BACK when it never happened (the
     * print job could not be queued). The sale screen falls back to browser
     * printing on any non-2xx, and that fallback must still count as the first
     * send, or a blocked staffer is left with no slip at all. Matches on the
     * token so a racing worker's genuine send is never released.
     */
    private function fbrReleaseKotSend($row, string $table, ?string $claim): void
    {
        if (!$row || !$claim) {
            return;
        }
        try {
            \Illuminate\Support\Facades\DB::table($table)
                ->where('id', $row->id)
                ->where('kot_sent_at', $claim)
                ->update(['kot_sent_at' => null]);
            $row->kot_sent_at = null;
        } catch (\Throwable $e) {
            // Best effort — a stuck claim only costs one blocked reprint.
        }
    }

    public function testConnection()
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_test_connection')]);
        }

        if (($company->fbr_connection_mode ?? 'cloud') === 'fiscal_device') {
            return response()->json([
                'success' => $company->agentOnline(),
                'message' => $company->agentOnline()
                    ? __('pos.fbr_agent_connection_online')
                    : __('pos.fbr_agent_connection_offline'),
            ]);
        }

        $env = $company->fbr_pos_environment ?? 'sandbox';
        $fbrService = new FbrService();

        $ref = new \ReflectionMethod($fbrService, 'getFbrPosToken');
        $ref->setAccessible(true);
        $token = $ref->invoke($fbrService, $company);

        if (empty($token)) {
            return response()->json([
                'success' => false,
                'message' => __('pos.no_token_configured', ['env' => $env]),
            ]);
        }

        $urlRef = new \ReflectionMethod($fbrService, 'getFbrPosUrl');
        $urlRef->setAccessible(true);
        $url = $urlRef->invoke($fbrService, $company);

        try {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.connection_failed_detail', ['error' => $curlError]),
                ]);
            }

            $body = (string) $response;
            $faultCode = null;
            $decoded = json_decode($body, true);
            if (is_array($decoded) && isset($decoded['fault']['code'])) {
                $faultCode = (string) $decoded['fault']['code'];
            } elseif (preg_match('/\b(9009\d{2})\b/', $body, $m)) {
                $faultCode = $m[1];
            }

            $envLabel = $env === 'production' ? __('pos.env_production_live') : __('pos.env_sandbox_testing');
            $otherLabel = $env === 'production' ? __('pos.env_sandbox') : __('pos.env_production');

            if ($faultCode === '900901' || $httpCode === 401) {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.fbr_token_rejected_env', ['envLabel' => $envLabel, 'otherLabel' => $otherLabel]),
                ]);
            }

            if ($faultCode === '900908') {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.fbr_api_not_enabled', ['envLabel' => $envLabel]),
                ]);
            }

            if ($faultCode === '900902') {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.fbr_no_token_received'),
                ]);
            }

            if ($faultCode !== null) {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.fbr_gateway_rejected', ['code' => $faultCode, 'envLabel' => $envLabel]),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('pos.fbr_token_accepted', ['envLabel' => $envLabel, 'code' => $httpCode]),
                'environment' => $env,
                'http_code' => $httpCode,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => __('pos.connection_error', ['error' => $e->getMessage()]),
            ]);
        }
    }

    public function toggleFbrReporting()
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_toggle_fbr')], 403);
        }

        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $wantOn = !$company->fbr_reporting_enabled;

        // Optional FBR integration (Sep 2026): ON requires a configured
        // integration — mirrors the PRA toggle refusing without an NTN. The
        // UI must show server truth ('enabled') and the plain reason.
        $res = app(\App\Services\FbrIntegrationDecisionService::class)
            ->setReporting($company, $wantOn, Auth::guard('fbrpos')->id());

        if (!$res['ok']) {
            return response()->json([
                'success' => false,
                'enabled' => (bool) $res['enabled'],
                'missing' => $res['missing'],
                'message' => __('pos.fbr_on_requires_setup', ['missing' => $this->fbrMissingLabels($res['missing'])]),
                'settings_url' => route('fbrpos.settings', [], false),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'enabled' => (bool) $res['enabled'],
            'message' => $res['enabled'] ? __('pos.fbr_reporting_enabled_msg') : __('pos.fbr_reporting_disabled_msg'),
        ]);
    }

    /** Human list of what the FBR setup still lacks (pos_id / token / agent keys). */
    private function fbrMissingLabels(array $missing): string
    {
        $labels = array_map(fn ($k) => __('pos.fbr_missing_' . $k), $missing);
        return implode(', ', $labels);
    }

    /**
     * Optional FBR integration (Sep 2026) — the one-time decision card POST.
     * choice: connect | without_fbr | later | reset. company_admin only;
     * 'later' only snoozes the card for this session (no dismiss loop, no
     * schema); the settings section is the permanent home of the choice.
     */
    public function fbrIntegrationDecision(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || $user->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_toggle_fbr')], 403);
        }
        if (session('impersonation')['readonly'] ?? false) {
            return response()->json(['success' => false, 'message' => __('pos.view_only_no_changes')], 403);
        }

        $request->validate(['choice' => 'required|in:connect,without_fbr,later,reset']);
        $choice = $request->input('choice');

        if ($choice === 'later') {
            session([\App\Services\FbrIntegrationDecisionService::SESSION_LATER => true]);
            return response()->json(['success' => true, 'choice' => 'later']);
        }

        $company = Company::find(app('currentCompanyId'));
        $svc = app(\App\Services\FbrIntegrationDecisionService::class);

        if ($choice === 'reset') {
            $svc->resetDecision($company, $user->id);
            session()->forget(\App\Services\FbrIntegrationDecisionService::SESSION_LATER);
            return $request->expectsJson()
                ? response()->json(['success' => true, 'choice' => 'reset'])
                : back()->with('success', __('pos.fbr_decision_card_will_show'));
        }

        if ($choice === 'connect') {
            $r = $svc->chooseConnect($company, $user->id);
            return response()->json([
                'success' => true,
                'choice' => 'connect',
                'enabled' => (bool) $r['enabled'],
                'redirect' => route('fbrpos.settings', [], false),
                'message' => $r['enabled'] ? __('pos.fbr_reporting_enabled_msg') : __('pos.fbr_decision_connect_next'),
            ]);
        }

        $r = $svc->chooseWithoutFbr($company, $user->id);
        session()->forget(\App\Services\FbrIntegrationDecisionService::SESSION_LATER);
        return response()->json([
            'success' => true,
            'choice' => 'without_fbr',
            'enabled' => false,
            'converted' => (int) $r['converted'],
            'message' => __('pos.fbr_decision_without_done'),
        ]);
    }

    /**
     * 🍽️ Toggle Auto-KOT for FBR POS (admin-only, company-scoped).
     *
     * FBR equivalent of PosController::toggleAutoKot.  Persists in
     * companies.auto_print_kot (same column as PRA); a hasColumn guard
     * keeps the site alive if the migration has not yet run on a given
     * deployment.
     *
     * Gate: kitchen_printer_enabled must be ON (FBR uses this column
     * instead of PosFeatureService's features->kot which always returns
     * false for FBR companies).
     */
    public function toggleAutoKot()
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_toggle_fbr')], 403);
        }
        if ($resp = $this->fbrPlanGate('kot_enabled')) return $resp;

        $companyId = app('currentCompanyId');
        $company   = Company::findOrFail($companyId);

        if (!$company->kitchen_printer_enabled) {
            return response()->json([
                'success' => false,
                // Task 1285: FBR Store branding — never surface "KOT" wording here.
                'message' => __('pos.fbr_auto_store_slip_requires_feature'),
            ], 422);
        }

        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'auto_print_kot')) {
            return response()->json([
                'success' => false,
                'message' => 'Schema not ready — run migrations first.',
            ], 503);
        }

        $company->auto_print_kot = !(bool) $company->auto_print_kot;
        $company->save();

        return response()->json([
            'success' => true,
            'enabled' => (bool) $company->auto_print_kot,
            'message' => $company->auto_print_kot
                ? __('pos.auto_kot_enabled')
                : __('pos.auto_kot_disabled'),
        ]);
    }

    /**
     * 🌐 Universal sale screen toggle — RETIRED (Aug 2026).
     * The classic create screen is gone; /fbr-pos/create always serves the
     * universal screen. Endpoint kept so stale cached settings/customize pages
     * don't 404 — it now only force-enables and reports ON, never disables.
     */
    public function toggleUniversal()
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_toggle_universal')], 403);
        }

        Company::where('id', app('currentCompanyId'))->update(['fbr_universal_enabled' => true]);

        return response()->json([
            'success' => true,
            'enabled' => true,
            'message' => __('pos.universal_enabled'),
        ]);
    }

    /**
     * 🎛️ Customize FBR POS — single consolidated settings hub (admin-only).
     * Mirrors the PRA POS Customize page but stays in the blue-X theme family
     * so the FBR layout's accent-remap engine themes it correctly.
     */
    public function customize(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || $user->role !== 'company_admin') {
            abort(403, 'Only company admin can customize FBR POS.');
        }
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        if (!$company) {
            abort(404);
        }
        return view('fbr-pos.customize', compact('company'));
    }

    /**
     * 🎯 Toggle guided keyboard billing flow (admin-only) — Enter-driven fast
     * billing that the Universal sale screen reads via pos_guided_flow_enabled.
     */
    public function updateGuidedFlow(Request $request)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_change_setting')], 403);
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_guided_flow_enabled')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_yet')], 503);
        }
        $enabled = $request->boolean('enabled');
        $companyId = app('currentCompanyId');
        Company::where('id', $companyId)->update(['pos_guided_flow_enabled' => $enabled]);
        return response()->json(['success' => true, 'enabled' => $enabled]);
    }

    // ═══════════════════════════════════════════════════════════════════
    // 🎛️ Customize parity toggles (Task 1263) — FBR twins of the PRA POS
    // Customize endpoints. Same columns (shared companies table), same
    // validation, FBR admin gate (company_admin only; FBR has no manager
    // tier so posCashierBlocked() has no equivalent here).
    // ═══════════════════════════════════════════════════════════════════

    /** True (a response) when the pressing user may NOT change settings. */
    private function fbrSettingGate()
    {
        $u = Auth::guard('fbrpos')->user();
        if (!$u || $u->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => __('pos.only_company_admin_change_setting')], 403);
        }
        return null;
    }

    /** Quick Type Mode toggle — admin-only, OPT-IN (default OFF). */
    public function updateQuickType(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;
        $enabled = $request->boolean('enabled');
        Company::where('id', app('currentCompanyId'))->update(['pos_quick_type_enabled' => $enabled]);
        return response()->json(['success' => true, 'enabled' => $enabled]);
    }

    /** Receipt popup auto-close timer (seconds; 0 = never, NULL = default 10s). */
    public function updateReceiptAutoclose(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;
        // Prod schema drift guard — never pretend to save into a missing column.
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_receipt_autoclose_seconds')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_yet')], 503);
        }
        $secs = (int) $request->input('seconds', 10);
        if (!in_array($secs, [0, 5, 10, 15, 20, 30], true)) {
            return response()->json(['success' => false, 'message' => __('pos.invalid_value')], 422);
        }
        Company::where('id', app('currentCompanyId'))->update(['pos_receipt_autoclose_seconds' => $secs]);
        return response()->json(['success' => true, 'seconds' => $secs]);
    }

    /** Cash Received / change-due box — per-company OPT-IN (default OFF). */
    public function toggleCashReceived(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_cash_received_enabled')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_yet')], 503);
        }
        $enabled = $request->boolean('enabled');
        Company::where('id', app('currentCompanyId'))->update(['pos_cash_received_enabled' => $enabled]);
        return response()->json(['success' => true, 'enabled' => $enabled]);
    }

    /**
     * KOT Reprint button toggle — the FBR sale screen already reads
     * companies.kot_reprint_enabled (default ON); PRA flips it via the
     * receipt/KOT settings page, FBR gets a dedicated Customize toggle.
     */
    public function updateKotReprint(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'kot_reprint_enabled')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_yet')], 503);
        }
        $enabled = $request->boolean('enabled');
        Company::where('id', app('currentCompanyId'))->update(['kot_reprint_enabled' => $enabled]);
        return response()->json(['success' => true, 'enabled' => $enabled]);
    }

    /** Restock-on-void toggle (only meaningful when inventory is ON). */
    public function updateRestockToggle(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;
        $enabled = $request->boolean('enabled');
        Company::where('id', app('currentCompanyId'))->update(['pos_restock_on_void' => $enabled]);
        return response()->json(['success' => true, 'enabled' => $enabled]);
    }

    /**
     * Inventory master toggle — DUAL-SWITCH rule: the Features-wizard
     * 'inventory' flag and the inventory_enabled column must always agree
     * (gates read only the column; the wizard displays the flag).
     */
    public function updateInventoryToggle(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;
        $enabled = $request->boolean('enabled');
        $company = Company::find(app('currentCompanyId'));
        if ($company) {
            // Flag map + master columns move together, through the one shared
            // derivation (it can cascade children off, so the columns are read
            // from what we actually store — never from the request alone).
            $company->update(
                \App\Services\PosFeatureService::inventoryToggleUpdates($company, $enabled)
            );
        }
        return response()->json(['success' => true, 'enabled' => $enabled]);
    }

    /**
     * FBR "Features" card on the Customize hub (Task 1403).
     *
     * Three FBR-owned switches that previously had NO panel UI at all — a
     * shop could only get them by asking us to flip a column by hand:
     *
     *   store_slip   → companies.kitchen_printer_enabled (plan: kot_enabled)
     *                  master gate for the whole Store-slip family: the
     *                  Send-to-Store button, auto slip after payment, slip
     *                  reprint, and the Store Printer picker.
     *   delivery     → feature_flags.delivery (plan: riders_enabled)
     *                  Delivery Board + Riders panel.
     *   store_notes  → feature_flags.kitchen_notes (plan: kot_enabled)
     *                  per-item note line in the cart, printed on the slip.
     *
     * Turning a feature OFF is always allowed even on a locked plan — a shop
     * whose plan lapsed must still be able to switch off something it can no
     * longer use (same rule as inventory disable).
     */
    public function updateFbrFeatureToggle(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;

        $data = $request->validate([
            'feature' => 'required|in:store_slip,delivery,store_notes,pharmacy,batch_expiry,loose_sale',
            'enabled' => 'required|boolean',
        ]);
        $feature = $data['feature'];
        $enabled = (bool) $data['enabled'];

        $company = Company::find(app('currentCompanyId'));
        if (!$company) {
            return response()->json(['success' => false, 'message' => __('pos.setting_save_failed')], 404);
        }

        $planColumn = match ($feature) {
            'delivery' => 'riders_enabled',
            // Pharmacy Mode (Task 1558) — master and both children ride the one
            // package gate; the children additionally need the master ON below.
            'pharmacy', 'batch_expiry', 'loose_sale' => 'pharmacy_enabled',
            default => 'kot_enabled',
        };
        if ($enabled && !\App\Services\PosFeatureService::planAllows($company, $planColumn)) {
            return response()->json(['success' => false, 'message' => __('pos.plan_locked_feature')], 403);
        }

        if ($feature === 'store_slip') {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'kitchen_printer_enabled')) {
                return response()->json(['success' => false, 'message' => __('pos.setting_save_failed')], 503);
            }
            $update = ['kitchen_printer_enabled' => $enabled];
            // Switching the slip OFF must also drop the auto-print-after-payment
            // switch that rides on it. Otherwise auto_print_kot stays true in the
            // DB (its own card is hidden, so nobody can see or clear it) and slips
            // start printing again the moment the feature is re-enabled.
            if (!$enabled && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'auto_print_kot')) {
                $update['auto_print_kot'] = false;
            }
            $company->update($update);

            // Per-item Store notes only exist to be printed ON the slip, so they
            // die with it. Clearing the flag server-side keeps the DB agreeing
            // with what the Customize card shows right after the flip — otherwise
            // the note switch springs back to ON on the next page load.
            // Like every other feature-map write this goes through
            // featureUpdates(): the map is resolved first and the master columns
            // derived from what is actually stored. Storing an unresolved map
            // here would leave a historically inconsistent shop (say KOT on with
            // no kitchen) marked as a restaurant while the runtime resolves all
            // of its restaurant features back off.
            // Fresh-row merge (Company::mergeJsonColumn): the single flag is
            // flipped on the CURRENT map and the master columns re-derived from it
            // in the same UPDATE — identical to featureUpdates(), minus the race.
            if (!$enabled) {
                $company->mergeJsonColumn('feature_flags', function (array $flags): ?array {
                    if (empty($flags['kitchen_notes'])) {
                        return null; // nothing to clear — leave the map untouched
                    }
                    $flags['kitchen_notes'] = false;
                    return \App\Services\PosFeatureService::normalize($flags);
                }, fn (array $flags) => \App\Services\PosFeatureService::masterSwitches($flags));
            }

            return response()->json(['success' => true, 'enabled' => (bool) $company->kitchen_printer_enabled]);
        }

        // ── Pharmacy Mode (Task 1558) ────────────────────────────────────
        // The master switch and its two children. Switching the master OFF must
        // also drop the children, exactly like the Store-slip family: their
        // cards disappear, so a stale true would silently spring back to life
        // on the next upgrade and start blocking sales on expired batches.
        if (in_array($feature, ['pharmacy', 'batch_expiry', 'loose_sale'], true)) {
            // Fresh-row merge (Company::mergeJsonColumn): the family flip lands on
            // the CURRENT map, master columns re-derived in the same UPDATE.
            $needsPharmacy = false;
            $flags = $company->mergeJsonColumn('feature_flags', function (array $flags) use ($feature, $enabled, &$needsPharmacy): ?array {
                if ($feature === 'pharmacy') {
                    $flags['pharmacy'] = $enabled;
                    if ($enabled) {
                        // Batch/expiry is the whole point of the module and it needs
                        // inventory underneath it — a pharmacy that switches the mode
                        // on and finds no batch tracking has been sold nothing.
                        $flags['inventory'] = true;
                        $flags['batch_expiry'] = true;
                    } else {
                        $flags['batch_expiry'] = false;
                        $flags['loose_sale'] = false;
                        // 'inventory' is deliberately LEFT ALONE: plenty of shops ran
                        // stock long before pharmacy mode, and this click was about
                        // pharmacy, not about emptying their inventory module.
                    }
                } else {
                    // A child cannot be switched on while the master is off — the UI
                    // hides its card entirely, so an accepted ON would be a success
                    // message for something the shop can never see.
                    if ($enabled && empty($flags['pharmacy'])) {
                        $needsPharmacy = true;
                        return null; // no write
                    }
                    $flags[$feature] = $enabled;
                    if ($feature === 'batch_expiry' && $enabled) {
                        $flags['inventory'] = true;
                    }
                }

                return \App\Services\PosFeatureService::normalize($flags);
            }, fn (array $flags) => \App\Services\PosFeatureService::masterSwitches($flags));
            if ($needsPharmacy) {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.fbr_feat_needs_pharmacy'),
                ], 422);
            }
            \App\Services\PosFeatureService::flushGateCaches();

            // Report what actually STUCK, never what was asked for.
            return response()->json([
                'success' => true,
                'enabled' => (bool) ($flags[$feature] ?? false),
                'flags' => [
                    'pharmacy' => (bool) ($flags['pharmacy'] ?? false),
                    'batch_expiry' => (bool) ($flags['batch_expiry'] ?? false),
                    'loose_sale' => (bool) ($flags['loose_sale'] ?? false),
                    'inventory' => (bool) ($flags['inventory'] ?? false),
                ],
            ]);
        }

        // Store notes ride ON the slip: without it there is nothing to print the
        // note on, so accepting the ON would be a success message for a feature
        // that never runs. OFF stays free.
        if ($feature === 'store_notes' && $enabled && !$company->kitchen_printer_enabled) {
            return response()->json([
                'success' => false,
                'message' => __('pos.fbr_feat_needs_store_slip'),
            ], 422);
        }

        $flag  = $feature === 'delivery' ? 'delivery' : 'kitchen_notes';
        // Fresh-row merge (Company::mergeJsonColumn) — same resolve + master-column
        // derivation as featureUpdates(), applied to the CURRENT map under a lock.
        $flags = $company->mergeJsonColumn('feature_flags', function (array $flags) use ($flag, $feature, $enabled): array {
            $flags[$flag] = $enabled;

            // PosFeatureService::DEPENDENCIES — delivery requires customer_profile.
            // Without this line normalize() switches delivery straight back off and
            // the card would flip back on the next page load with no explanation.
            if ($feature === 'delivery' && $enabled) {
                $flags['customer_profile'] = true;
            }

            return \App\Services\PosFeatureService::normalize($flags);
        }, fn (array $flags) => \App\Services\PosFeatureService::masterSwitches($flags));

        // Report what actually STUCK after normalization, never what was asked for.
        return response()->json(['success' => true, 'enabled' => (bool) ($flags[$flag] ?? false)]);
    }

    /** "Cashier bhi Day Close kar sake" — default OFF (admin/manager work). */
    public function toggleCashierDayclose(Request $request)
    {
        if ($resp = $this->fbrSettingGate()) return $resp;
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_cashier_dayclose')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_save_failed')], 503);
        }
        $company = Company::find(app('currentCompanyId'));
        $company->pos_cashier_dayclose = $request->boolean('enabled');
        $company->save();
        return response()->json([
            'success' => true,
            'enabled' => (bool) $company->pos_cashier_dayclose,
            'message' => $company->pos_cashier_dayclose ? __('pos.cashier_dayclose_enabled') : __('pos.cashier_dayclose_disabled'),
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════
    // 🖨️ Printer Settings + silent print jobs (Task 1263) — FBR twins of
    // the PRA pages/endpoints. Same shared storage (pos_printer_settings
    // JSON, PosPrintJob table, PosAgentDevice registry) because FBR shops
    // run the SAME Desktop Agent under fiscal_device mode.
    // ═══════════════════════════════════════════════════════════════════

    /**
     * FBR Printer Settings page (GET) + save (POST) — admin-only.
     * DELIBERATE DIFFERENCE from PRA: print_confirm_ask is NOT on this form
     * (FBR receipt-settings owns it behind the rp_print_confirm_present
     * marker) — the POST must preserve the existing value, never rewrite it.
     */
    public function fbrPrinterSettings(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || $user->role !== 'company_admin') {
            abort(403, 'Only company admin can change printer settings.');
        }
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        if (!$company) { abort(404); }

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'silent_print_enabled' => 'nullable|boolean',
                'receipt_printer' => 'nullable|string|max:255',
                // KOT-family picks may arrive union-encoded ("uid::name").
                'kot_printer' => 'nullable|string|max:340',
                'counter_kot_printer' => 'nullable|string|max:340',
                'counter_kot_enabled' => 'nullable|boolean',
            ]);

            // Stale-form guard (Task 1393 — mirrors the PRA printer-settings page and
            // the PRA Receipt Settings page, Task 1377). Every value below is rebuilt
            // wholesale from what the request happens to carry, so a POST that never
            // carried this form at all silently unset the printers and switched the
            // tick-boxes OFF. Unchecked checkboxes send nothing, so "form absent" and
            // "everything unticked" look identical on the wire — only the marker can
            // tell them apart. As on the PRA twin, the WHOLE form is ONE block: a real
            // POST that omits the Counter KOT fields still means the admin cleared
            // them (locked by PosCounterKotGuardTest).
            $psPresent = $request->has('ps_present') || $request->hasAny([
                'silent_print_enabled', 'counter_kot_enabled',
                'receipt_printer', 'kot_printer', 'counter_kot_printer',
            ]);

            // Multi-counter section BEFORE the master eligibility check (a shop
            // configured only with per-counter printers can still enable silent).
            $this->fbrSavePrinterDeviceSettings($request, $companyId);

            $hasDevicePrinter = false;
            if (\App\Http\Controllers\AgentController::deviceRoutingReady()) {
                try {
                    $hasDevicePrinter = \App\Models\PosAgentDevice::where('company_id', $companyId)
                        ->whereNotNull('receipt_printer')
                        ->exists();
                } catch (\Throwable $e) {
                    $hasDevicePrinter = false;
                }
            }

            // Lost-update guard (Sep 2026): routing keys merged onto the FRESH row
            // under a lock (Company::mergeJsonColumn) — an agent printers report or
            // LiveOps rebind landing mid-edit is no longer overwritten. Same
            // normalized-shape rebuild and key rules as before.
            $company->mergeJsonColumn('pos_printer_settings', function (array $current) use ($request, $validated, $company, $psPresent, $hasDevicePrinter): array {
                $settings = Company::printerSettingsFrom($current);
                $known = collect($settings['available_printers'])->pluck('name')->all();

                if ($psPresent) {
                    // Only accept printers the agent actually reported (or blank = unset).
                    $receipt = trim((string) ($validated['receipt_printer'] ?? ''));
                    $settings['receipt_printer'] = ($receipt !== '' && in_array($receipt, $known, true)) ? $receipt : null;
                    $kotPick = \App\Models\PosAgentDevice::resolvePick($company, $validated['kot_printer'] ?? '');
                    $settings['kot_printer'] = $kotPick['valid'] ? $kotPick['name'] : null;
                    $settings['kot_printer_device'] = $kotPick['valid'] ? $kotPick['device_uid'] : null;
                    $counterPick = \App\Models\PosAgentDevice::resolvePick($company, $validated['counter_kot_printer'] ?? '');
                    $settings['counter_kot_printer'] = $counterPick['valid'] ? $counterPick['name'] : null;
                    $settings['counter_kot_printer_device'] = $counterPick['valid'] ? $counterPick['device_uid'] : null;
                    $settings['counter_kot_enabled'] = $request->boolean('counter_kot_enabled') && $settings['counter_kot_printer'];

                    $settings['silent_print_enabled'] = $request->boolean('silent_print_enabled')
                        && ($settings['receipt_printer'] || $settings['kot_printer'] || $hasDevicePrinter);
                }
                // print_confirm_ask: PRESERVED as-is (owned by FBR receipt-settings).
                // Manual save = deliberate choice — never nag with the one-click prompt.
                $settings['prompt_dismissed_at'] = $settings['prompt_dismissed_at'] ?? now()->toIso8601String();

                return $settings;
            });

            return redirect()->route('fbrpos.printer-settings')->with('success', __('pos.printer_settings_saved'));
        }

        $settings = $company->printerSettings();
        $agentOnline = $company->agentOnline();
        $recentFailed = \App\Models\PosPrintJob::where('company_id', $companyId)
            ->where('status', 'failed')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $devices = collect();
        $assignableTeam = collect();
        if (\App\Http\Controllers\AgentController::deviceRoutingReady()) {
            $devices = \App\Models\PosAgentDevice::where('company_id', $companyId)
                ->orderByDesc('last_seen_at')
                ->get();
            if ($devices->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_device_uid')) {
                // Everyone who can press Print on an FBR bill: admins + cashiers.
                $assignableTeam = \App\Models\User::where('company_id', $companyId)
                    ->where(function ($q) {
                        $q->where('role', 'company_admin')
                          ->orWhereIn('pos_role', ['pos_admin', 'pos_manager', 'pos_cashier']);
                    })
                    ->orderByRaw("CASE WHEN pos_role = 'pos_admin' OR role = 'company_admin' THEN 0 WHEN pos_role = 'pos_manager' THEN 1 ELSE 2 END")
                    ->orderBy('name')
                    ->get();
            }
        }

        $kotOptions = \App\Models\PosAgentDevice::kotPrinterOptions($company);

        return view('fbr-pos.printer-settings', compact('company', 'settings', 'agentOnline', 'recentFailed', 'devices', 'assignableTeam', 'kotOptions'));
    }

    /**
     * Multi-counter section of the FBR Printer Settings form (twin of the PRA
     * helper): device_receipt_printer[uid], device_name[uid], user_device[id].
     * Every value validated against THIS company's devices and each device's
     * own reported printer list.
     */
    private function fbrSavePrinterDeviceSettings(Request $request, int $companyId): void
    {
        if (!\App\Http\Controllers\AgentController::deviceRoutingReady()) {
            return;
        }
        $devices = \App\Models\PosAgentDevice::where('company_id', $companyId)->get()->keyBy('device_uid');
        if ($devices->isEmpty()) {
            return;
        }

        $printerPicks = (array) $request->input('device_receipt_printer', []);
        $names = (array) $request->input('device_name', []);
        foreach ($devices as $uid => $device) {
            $dirty = [];
            if (array_key_exists($uid, $printerPicks)) {
                $pick = trim((string) $printerPicks[$uid]);
                $own = collect($device->printers ?? [])->pluck('name')->all();
                $dirty['receipt_printer'] = ($pick !== '' && in_array($pick, $own, true)) ? $pick : null;
            }
            if (array_key_exists($uid, $names)) {
                $name = mb_substr(trim((string) $names[$uid]), 0, 60);
                $dirty['name'] = $name !== '' ? $name : null;
            }
            if ($dirty) {
                $device->update($dirty);
            }
        }

        if ($request->has('user_device') && \Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_device_uid')) {
            foreach ((array) $request->input('user_device', []) as $userId => $uid) {
                if (!is_numeric($userId)) {
                    continue;
                }
                $member = \App\Models\User::where('company_id', $companyId)->find((int) $userId);
                if (!$member) {
                    continue;
                }
                $uid = trim((string) $uid);
                $member->pos_device_uid = ($uid !== '' && $devices->has($uid)) ? $uid : null;
                $member->save();
            }
        }
    }

    /**
     * Per-counter routing for FBR bill silent prints (twin of the PRA helper):
     * pressing user assigned to a counter → device row exists → agent on that
     * PC online → counter has its own receipt printer. Otherwise null =
     * company-wide printer. Schema-guarded.
     */
    private function fbrResolveUserPrintDevice($user, int $companyId): ?array
    {
        try {
            if (!\App\Http\Controllers\AgentController::deviceRoutingReady()
                || !\Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_device_uid')) {
                return null;
            }
            $uid = $user->pos_device_uid ?? null;
            if (!$uid) {
                return null;
            }
            $device = \App\Models\PosAgentDevice::where('company_id', $companyId)
                ->where('device_uid', $uid)
                ->first();
            if (!$device || !$device->isOnline() || !$device->receipt_printer) {
                return null;
            }
            return ['device_uid' => $device->device_uid, 'printer' => $device->receipt_printer];
        } catch (\Throwable $e) {
            return null; // routing must never break the print fallback chain
        }
    }

    /**
     * Session-authed enqueue of a silent FBR print job (bill receipt or KOT).
     * Types: 'fbr_bill' (transaction_id) and 'fbr_kot' (restaurant_order_id =
     * FbrPosHeldSale id for pre-pay tickets, OR transaction_id for reprints).
     * Returns 409 when silent printing cannot happen right now — the sale
     * screen falls back to the iframe/popup print path on ANY non-2xx.
     * NO admin gate: cashiers print bills.
     */
    public function fbrApiCreatePrintJob(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user) { abort(403); }
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        if (!$company) { abort(404); }

        $validated = $request->validate([
            'type' => 'required|in:fbr_bill,fbr_kot',
            'transaction_id' => 'required_if:type,fbr_bill|nullable|integer',
            'restaurant_order_id' => 'nullable|integer',
        ]);

        $settings = $company->printerSettings();
        if (!$settings['silent_print_enabled']) {
            return response()->json(['success' => false, 'reason' => 'disabled'], 409);
        }
        if (!$company->agentOnline()) {
            return response()->json(['success' => false, 'reason' => 'agent_offline'], 409);
        }

        $deviceRoute = $this->fbrResolveUserPrintDevice($user, $companyId);

        // ── BILL: single job on the receipt printer ─────────────────────────
        if ($validated['type'] === 'fbr_bill') {
            if (\App\Http\Controllers\AgentController::deviceRoutingReady()
                && \Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_device_uid')
                && !empty($user->pos_device_uid) && !$deviceRoute) {
                return response()->json(['success' => false, 'reason' => 'counter_unavailable'], 409);
            }
            if (!$deviceRoute && !$settings['receipt_printer']) {
                return response()->json(['success' => false, 'reason' => 'no_printer'], 409);
            }
            $exists = FbrPosTransaction::where('company_id', $companyId)
                ->where('id', (int) $validated['transaction_id'])
                ->exists();
            if (!$exists) {
                return response()->json(['success' => false, 'reason' => 'not_found'], 404);
            }
            // Impatient double-press guard — same bill already queued/printing
            // (< 2 min, matches the agent's stale-requeue window) = deduped.
            $inFlight = \App\Models\PosPrintJob::where('company_id', $companyId)
                ->where('type', 'fbr_bill')
                ->where('transaction_id', (int) $validated['transaction_id'])
                ->whereIn('status', ['pending', 'printing'])
                ->where('created_at', '>=', now()->subMinutes(2))
                ->orderByDesc('id')
                ->first();
            if ($inFlight) {
                return response()->json(['success' => true, 'job_id' => $inFlight->id, 'deduped' => true]);
            }
            $job = \App\Models\PosPrintJob::create([
                'company_id' => $companyId,
                'type' => 'fbr_bill',
                'target_printer' => $deviceRoute['printer'] ?? $settings['receipt_printer'],
                'device_uid' => $deviceRoute['device_uid'] ?? null,
                'transaction_id' => (int) $validated['transaction_id'],
                'status' => 'pending',
                'created_by' => $user->id,
            ]);
            return response()->json(['success' => true, 'job_id' => $job->id]);
        }

        // ── KOT: needs ONE of the two ids ───────────────────────────────────
        if (!$request->filled('restaurant_order_id') && !$request->filled('transaction_id')) {
            return response()->json(['success' => false, 'reason' => 'missing_id'], 422);
        }
        // Task 1403: the Store Slip switch is the master gate for slips — plan
        // AND the shop's own toggle. A sale screen left open before the owner
        // switched it off must not keep queueing slips. Bills are unaffected:
        // this check sits after the fbr_bill branch has already returned.
        if (!$this->fbrPlanAllows('kot_enabled') || !$this->fbrStoreSlipEnabled($company)) {
            return response()->json(['success' => false, 'reason' => 'store_slip_off'], 409);
        }
        if (!$settings['kot_printer']) {
            return response()->json(['success' => false, 'reason' => 'no_printer'], 409);
        }

        // KOT from a HELD SALE (pre-pay Send-to-Kitchen ticket). The held-sale
        // id rides the restaurant_order_id column (FBR holds are Phase2 JSON
        // carts — there is no RestaurantOrder row).
        if ($request->filled('restaurant_order_id')) {
            $held = \App\Models\FbrPosHeldSale::where('company_id', $companyId)
                ->find((int) $validated['restaurant_order_id']);
            if (!$held) {
                return response()->json(['success' => false, 'reason' => 'not_found'], 404);
            }
            // Task 1389 — REPRINT gate on the SILENT path, mirroring the render
            // gate in kotTicket(). The Desktop Agent renders the slip through an
            // unauthenticated route, so enqueue time is where a blocked staffer
            // must be stopped — and where the first-send stamp has to be written.
            $claim = $this->fbrKotReprintGate($held, $company, 'fbr_pos_held_sales');
            try {
                $inFlight = \App\Models\PosPrintJob::where('company_id', $companyId)
                    ->where('type', 'fbr_kot')
                    ->where('restaurant_order_id', (int) $validated['restaurant_order_id'])
                    ->whereIn('status', ['pending', 'printing'])
                    ->where('created_at', '>=', now()->subMinutes(2))
                    ->orderByDesc('id')->first();
                if ($inFlight) {
                    // A slip IS on its way — the claim stays taken.
                    return response()->json(['success' => true, 'job_id' => $inFlight->id, 'deduped' => true]);
                }
                $attrs = [
                    'company_id' => $companyId,
                    'type' => 'fbr_kot',
                    'target_printer' => $settings['kot_printer'],
                    'restaurant_order_id' => (int) $validated['restaurant_order_id'],
                    'status' => 'pending',
                    'created_by' => $user->id,
                ];
                // Route to the counter that owns the KOT printer (ONLINE only).
                if ($stamp = \App\Services\KotPrintService::deviceStampFor($companyId, $settings['kot_printer_device'] ?? null)) {
                    $attrs['device_uid'] = $stamp;
                }
                $job = \App\Models\PosPrintJob::create($attrs);
            } catch (\Throwable $e) {
                // The slip never left: give the claimed first send back so the
                // screen's iframe fallback is still treated as a FIRST print.
                $this->fbrReleaseKotSend($held, 'fbr_pos_held_sales', $claim);
                throw $e;
            }
            return response()->json(['success' => true, 'job_id' => $job->id]);
        }

        // KOT REPRINT from a completed transaction (K key / post-pay button).
        $txn = FbrPosTransaction::where('company_id', $companyId)
            ->find((int) $validated['transaction_id']);
        if (!$txn) {
            return response()->json(['success' => false, 'reason' => 'not_found'], 404);
        }
        // Task 1389 — same gate + first-send stamp as the held branch above.
        // Auto-KOT after payment also lands here, so kot_sent_at (not the route
        // name) is what decides whether this send is a reprint.
        $claim = $this->fbrKotReprintGate($txn, $company, 'fbr_pos_transactions');
        try {
            $inFlight = \App\Models\PosPrintJob::where('company_id', $companyId)
                ->where('type', 'fbr_kot')
                ->where('transaction_id', (int) $validated['transaction_id'])
                ->whereIn('status', ['pending', 'printing'])
                ->where('created_at', '>=', now()->subMinutes(2))
                ->orderByDesc('id')->first();
            if ($inFlight) {
                return response()->json(['success' => true, 'job_id' => $inFlight->id, 'deduped' => true]);
            }
            $attrs = [
                'company_id' => $companyId,
                'type' => 'fbr_kot',
                'target_printer' => $settings['kot_printer'],
                'transaction_id' => (int) $validated['transaction_id'],
                'status' => 'pending',
                'created_by' => $user->id,
            ];
            if ($stamp = \App\Services\KotPrintService::deviceStampFor($companyId, $settings['kot_printer_device'] ?? null)) {
                $attrs['device_uid'] = $stamp;
            }
            $job = \App\Models\PosPrintJob::create($attrs);
        } catch (\Throwable $e) {
            // See the held branch — an enqueue that never happened must not
            // leave the slip looking sent.
            $this->fbrReleaseKotSend($txn, 'fbr_pos_transactions', $claim);
            throw $e;
        }
        return response()->json(['success' => true, 'job_id' => $job->id]);
    }

    public function verifyPin(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        if (empty($company->confidential_pin)) {
            session(['fbr_pos_pin_verified' => true, 'fbr_pos_pin_verified_at' => now()->timestamp]);
            return response()->json(['success' => true, 'message' => __('pos.no_pin_set_access_granted')]);
        }

        $cacheKey = "fbrpos_pin_lockout_{$companyId}";
        $attemptsKey = "fbrpos_pin_attempts_{$companyId}";

        if (cache()->get($cacheKey)) {
            $remaining = (int) ceil((cache()->get($cacheKey) - now()->timestamp) / 60);
            return response()->json([
                'success' => false,
                'message' => __('pos.account_locked_minutes', ['minutes' => $remaining]),
            ], 429);
        }

        $pin = $request->input('pin', '');

        if (!\Hash::check($pin, $company->confidential_pin)) {
            $attempts = (int) cache()->get($attemptsKey, 0) + 1;
            cache()->put($attemptsKey, $attempts, 900);

            if ($attempts >= 5) {
                cache()->put($cacheKey, now()->addMinutes(15)->timestamp, 900);
                cache()->forget($attemptsKey);
                return response()->json([
                    'success' => false,
                    'message' => __('pos.too_many_failed_locked'),
                ], 429);
            }

            return response()->json([
                'success' => false,
                'message' => __('pos.incorrect_pin_remaining', ['count' => 5 - $attempts]),
            ]);
        }

        cache()->forget($attemptsKey);
        session(['fbr_pos_pin_verified' => true, 'fbr_pos_pin_verified_at' => now()->timestamp]);

        return response()->json(['success' => true, 'message' => __('pos.pin_verified')]);
    }

    public function checkPinSession()
    {
        return response()->json(['verified' => $this->isPinSessionValid()]);
    }

    private function isPinSessionValid(): bool
    {
        $verified = session('fbr_pos_pin_verified', false);
        $verifiedAt = session('fbr_pos_pin_verified_at', 0);
        return $verified && (now()->timestamp - $verifiedAt) < 1800;
    }

    private function generateInvoiceNumber(int $companyId): string
    {
        return \App\Services\FbrPosInvoiceSeries::issue($companyId, 'FPOS-'.now()->format('Y').'-');
    }

    private function generateLocalInvoiceNumber(int $companyId): string
    {
        return \App\Services\FbrPosInvoiceSeries::issue($companyId, 'FLOCAL-'.now()->format('Y').'-');
    }

    public function billing()
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        // Sellable packages only (23 Aug 2026): Pro was merged into Business, so
        // the panel must never offer it again — even though shops still on it
        // keep it. Same allowlist the landing and signup use.
        $plans = \App\Services\FbrPosPlanComparisonService::plans();
        $currentSubscription = \App\Models\Subscription::where('company_id', $companyId)
            ->where('active', true)
            ->with('pricingPlan')
            ->first();

        $billingHistory = \App\Services\SubscriptionBillingHistory::forCompany((int) $companyId);
        $billingDocumentRoutes = ['invoice' => 'fbrpos.billing.documents.invoice', 'receipt' => 'fbrpos.billing.documents.receipt'];

        return view('fbr-pos.billing', compact('company', 'plans', 'currentSubscription', 'billingHistory', 'billingDocumentRoutes'));
    }

    public function receipt($id)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $transaction = FbrPosTransaction::where('company_id', $companyId)
            ->with(['items', 'creator'])
            ->findOrFail($id);

        // (Khata upgrade Aug 2026) Udhaar parchi par purana + naya baqaya.
        // A credit bill's receipt prints "pehle ka baqaya / ye bill / kul baqaya".
        // We use the LEDGER SNAPSHOT for THIS bill (the udhaar entry's
        // balance_after; previous = balance_after − amount) — NOT the customer's
        // live khata_balance — so a reprint after later bills still shows what was
        // true at the moment of this sale. Cash/card bills get NULL (no snapshot,
        // receipt looks exactly as before).
        $khataSnapshot = null;
        if (strtolower((string) $transaction->payment_method) === 'credit' && $transaction->customer_id) {
            $udhaarEntry = \App\Models\FbrCustomerLedger::where('company_id', $companyId)
                ->where('transaction_id', $transaction->id)
                ->where('entry_type', 'udhaar')
                ->first();
            if ($udhaarEntry) {
                $after = round((float) $udhaarEntry->balance_after, 2);
                $amt = round((float) $udhaarEntry->amount, 2);
                $khataSnapshot = [
                    'previous' => round($after - $amt, 2),
                    'bill' => $amt,
                    'total' => $after,
                ];
            }
        }

        // 💊 Pharmacy Mode (Task 1558): batch + expiry ride the printed line only
        // for a shop that actually keeps batches. Everyone else prints as before.
        $pharmacyPrintBatch = \App\Services\PharmacyBatchService::trackingEnabled($company);

        return view('fbr-pos.receipt', compact('transaction', 'company', 'khataSnapshot', 'pharmacyPrintBatch'));
    }

    public function reports(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        // Task 492: shop-facing sales reports group by TRADING day
        // (business_date) — a 1 AM sale shows in yesterday's figures. FBR /
        // tax reporting surfaces keep real created_at.
        $bizToday = $this->fbrBizToday($companyId);
        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();
        $monthScope = fn ($q) => $this->hasBizDate()
            ? $q->whereBetween('business_date', [$monthStart, $monthEnd])
            : $q->whereYear('created_at', now()->year)->whereMonth('created_at', now()->month);

        // Return / credit-note netting (Task 591 — FBR mirror of PRA Task 570/578
        // reports convention): SIGNED money sums, SALES-only bill counts.
        [$signExpr, $saleRowExpr] = $this->fbrReturnNettingExprs();

        // Branch scoping — the SAME rule exportReportCsv applies, so the screen
        // and the CSV it offers always agree (a requested branch must be one
        // this user may see; otherwise the active branch context, legacy NULL
        // rows kept, owner's "all branches" = company-wide). The four tiles
        // below used to be company_id + date only, i.e. every branch's money
        // under one branch's heading.
        $branchScope = $this->fbrReportBranchScope($request, Auth::guard('fbrpos')->user());

        $todayStats = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->tap(fn ($q) => $this->whereBizDate($q, $bizToday))
            ->selectRaw("COALESCE(SUM({$saleRowExpr}),0) as count, COALESCE(SUM(({$signExpr}) * total_amount),0) as revenue, COALESCE(SUM(({$signExpr}) * tax_amount),0) as tax, COALESCE(SUM(({$signExpr}) * discount_amount),0) as discount")
            ->first();

        $monthStats = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->tap($monthScope)
            ->selectRaw("COALESCE(SUM({$saleRowExpr}),0) as count, COALESCE(SUM(({$signExpr}) * total_amount),0) as revenue, COALESCE(SUM(({$signExpr}) * tax_amount),0) as tax, COALESCE(SUM(({$signExpr}) * discount_amount),0) as discount")
            ->first();

        $dailySales = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->tap($monthScope)
            ->selectRaw($this->bizDateExpr() . " as date, COALESCE(SUM({$saleRowExpr}),0) as count, COALESCE(SUM(({$signExpr}) * total_amount),0) as revenue")
            ->groupByRaw($this->bizDateExpr())
            ->orderBy('date')
            ->get();

        $paymentBreakdown = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->tap($monthScope)
            ->selectRaw("payment_method, COALESCE(SUM({$saleRowExpr}),0) as count, COALESCE(SUM(({$signExpr}) * total_amount),0) as revenue")
            ->groupBy('payment_method')
            ->get();

        // Plan gate (Task 664 review, FBR mirror): analytics deep dive is a paid
        // entitlement (analytics_enabled — Pro on the FBR ladder). Ineligible
        // plans get NULL; the view renders an upgrade-locked card instead.
        $rangeAnalytics = null;
        $exportRange = null;
        if (\App\Services\PosFeatureService::planAllows($company, 'analytics_enabled')) {
            [$from, $to] = $this->resolveFbrReportRange($request);
            [$fullFrom, $fullTo] = $this->resolveFbrReportRange($request, bounded: false);
            $exportRange = ['from' => $fullFrom->toDateString(), 'to' => $fullTo->toDateString()];
            $rangeAnalytics = $this->buildFbrReportRangeAnalytics($companyId, $from, $to, Auth::guard('fbrpos')->user(), $branchScope);
        }

        return view('fbr-pos.reports', compact('company', 'todayStats', 'monthStats', 'dailySales', 'paymentBreakdown', 'rangeAnalytics', 'exportRange'));
    }

    /**
     * Branch predicate for the FBR sales-report surfaces — one rule for the
     * screen tiles, the range analytics and exportReportCsv: an explicitly
     * requested branch_id must be accessible to THIS user (admin = all,
     * manager = pivot branches, cashier = own branch only) and is applied
     * exactly; otherwise the active branch context applies (legacy NULL rows
     * stay visible; the owner's "all branches" view = no filter), the same
     * convention as BranchContextService::applyToQuery everywhere else.
     */
    private function fbrReportBranchScope(Request $request, $user): \Closure
    {
        $branchCtx = app(\App\Services\BranchContextService::class);
        if ($request->filled('branch_id')) {
            $requestedBranch = (int) $request->branch_id;
            abort_unless(!$user || $branchCtx->canAccess($requestedBranch), 403, __('pos.access_denied'));
            return fn ($q) => $q->where('branch_id', $requestedBranch);
        }
        return fn ($q) => $branchCtx->applyToQuery($q);
    }

    /**
     * ═══ Staff Hazri — FBR mirror (Task #560) ═══
     * Attendance report page — ADMIN/MANAGER-ONLY (cashiers kabhi staff ki
     * hazri na dekhein). Data = pos_user_sessions (fbrpos-guard logins bhi
     * Task 558 ke baad yahin likhte hain) + us business day ke FBR bills.
     * PRA report (PosController::hazriReport) untouched.
     */
    public function hazriReport(Request $request)
    {
        if ($resp = $this->fbrPlanGate('hazri_enabled')) {
            return $resp;
        }
        $companyId = app('currentCompanyId');
        $user = Auth::guard('fbrpos')->user();
        if (!$user || !$user->isPosAdmin()) {
            abort(403);
        }
        $company = Company::find($companyId);

        $date = $request->get('date');
        try {
            $date = $date
                ? \Carbon\Carbon::parse($date)->toDateString()
                : \App\Services\PosBusinessDay::currentFbr($companyId);
        } catch (\Throwable $e) {
            $date = \App\Services\PosBusinessDay::currentFbr($companyId);
        }

        $rows = $this->buildFbrHazriRows($companyId, $date);

        // Biometric punches for this business day (FBR port, Aug 2026 —
        // same shared PosBiometricRows builder the PRA report uses).
        // Late-arrival marking: first check-in after companies.pos_bio_late_after
        // (HH:MM, admin-set on the Biometric Setup page; NULL = off).
        $bioLateAfter = $company->pos_bio_late_after ?: null;
        $bioPunches = $this->buildFbrBiometricRows($companyId, $date, $bioLateAfter);
        $hasBioDevices = \Illuminate\Support\Facades\Schema::hasTable('pos_biometric_devices')
            && \App\Models\PosBiometricDevice::where('company_id', $companyId)->exists();

        // Unmapped-PIN count (last 14 days) — drives the subtle badge on this page.
        $unmappedPinCount = 0;
        if ($hasBioDevices && \Illuminate\Support\Facades\Schema::hasTable('pos_biometric_punches')) {
            try {
                $unmappedPinCount = \App\Models\PosBiometricPunch::where('company_id', $companyId)
                    ->whereNull('user_id')
                    ->whereNotNull('device_pin')
                    ->where('punched_at', '>=', now()->subDays(14))
                    ->distinct('device_pin')
                    ->count('device_pin');
            } catch (\Throwable $e) {
                $unmappedPinCount = 0;
            }
        }

        // ── Payroll range summary (FBR mirror of PRA Task #280) ──────────
        $rangeRows    = null;   // array of session-summary stdClass objects, or null = not requested
        $rangeBioRows = null;   // array of biometric-summary stdClass objects, or null = not requested
        $dateFrom     = null;
        $dateTo       = null;
        $rangeError   = null;

        if ($request->filled('date_from') && $request->filled('date_to')) {
            try {
                $dateFrom = \Carbon\Carbon::parse($request->get('date_from'))->toDateString();
                $dateTo   = \Carbon\Carbon::parse($request->get('date_to'))->toDateString();
            } catch (\Throwable $e) {
                $rangeError = __('pos.payroll_range_invalid');
                $dateFrom = $dateTo = null;
            }

            if ($dateFrom && $dateTo) {
                try {
                    [$rangeRows, $rangeBioRows] = $this->buildFbrHazriRangeSummary($companyId, $dateFrom, $dateTo, $bioLateAfter);
                } catch (\InvalidArgumentException $e) {
                    $rangeError = $e->getMessage() === 'range_too_long'
                        ? __('pos.payroll_range_too_long')
                        : ($e->getMessage() === 'range_future'
                            ? __('pos.payroll_range_future')
                            : __('pos.payroll_range_invalid'));
                    $dateFrom = $dateTo = null;
                } catch (\Throwable $e) {
                    \Log::warning('fbr hazri range summary error: ' . $e->getMessage());
                    $rangeError = __('pos.payroll_range_invalid');
                    $dateFrom = $dateTo = null;
                }
            }
        }

        $bioLateEnabled = (bool) $bioLateAfter;

        return view('fbr-pos.reports-hazri', compact(
            'company', 'date', 'rows', 'bioPunches', 'hasBioDevices', 'unmappedPinCount',
            'rangeRows', 'rangeBioRows', 'dateFrom', 'dateTo', 'rangeError', 'bioLateEnabled'
        ));
    }

    /**
     * Payroll PDF export — FBR mirror of PosController::payrollHazriPdf,
     * same gates as hazriReport. Reuses the panel-neutral PRA PDF view
     * (pos.reports-hazri-payroll-pdf) — it only reads company/date/rows.
     * GET /fbr-pos/reports/hazri/payroll-pdf?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD
     */
    public function payrollHazriPdf(Request $request)
    {
        if ($resp = $this->fbrPlanGate('hazri_enabled')) {
            return $resp;
        }
        $companyId = app('currentCompanyId');
        $user = Auth::guard('fbrpos')->user();
        if (!$user || !$user->isPosAdmin()) {
            abort(403);
        }
        $company = Company::find($companyId);

        $dateFrom = $request->get('date_from');
        $dateTo   = $request->get('date_to');

        try {
            $dateFrom = $dateFrom ? \Carbon\Carbon::parse($dateFrom)->toDateString() : null;
            $dateTo   = $dateTo   ? \Carbon\Carbon::parse($dateTo)->toDateString()   : null;
        } catch (\Throwable $e) {
            abort(400, __('pos.payroll_range_invalid'));
        }

        if (!$dateFrom || !$dateTo) {
            abort(400, 'Date range required.');
        }

        $bioLateAfter = $company->pos_bio_late_after ?: null;

        try {
            [$rangeRows, $rangeBioRows] = $this->buildFbrHazriRangeSummary($companyId, $dateFrom, $dateTo, $bioLateAfter);
        } catch (\InvalidArgumentException $e) {
            $msg = $e->getMessage() === 'range_too_long'
                ? __('pos.payroll_range_too_long')
                : ($e->getMessage() === 'range_future'
                    ? __('pos.payroll_range_future')
                    : __('pos.payroll_range_invalid'));
            abort(400, $msg);
        }

        // bioLateEnabled gates the Late-Days column in the shared PDF blade —
        // PRA's controller never passes it, so the PRA PDF is unchanged.
        $bioLateEnabled = (bool) $bioLateAfter;

        // Task 1287: route through renderReportPdf so the 'ur' locale gets a
        // shaped Nastaleeq mPDF render (DomPDF can't shape Urdu; it stays the
        // en/rur path and the fallback via applyPdfSafeLocale inside).
        $filename = 'FBR-Payroll-Hazri-' . $dateFrom . '-to-' . $dateTo . '.pdf';
        return $this->renderReportPdf(
            'pos.reports-hazri-payroll-pdf',
            compact('company', 'dateFrom', 'dateTo', 'rangeRows', 'rangeBioRows', 'bioLateEnabled'),
            $filename
        );
    }

    /**
     * ── Payroll range summary (FBR mirror of PRA buildHazriRangeSummary) ──
     * Per-staff aggregated duty hours across a date range: ONE bulk query per
     * table (sessions, bills, biometric punches), grouped by business-day
     * bucket (6 AM boundary) in PHP. Bills come from fbr_pos_transactions —
     * business_date when the column exists, created_at 6AM-window fallback
     * (hasBizDate convention used across this controller).
     *
     * Returns [sessionSummary[], biometricSummary[]]
     * Throws \InvalidArgumentException('range_too_long' | 'range_future') on bad input.
     */
    private function buildFbrHazriRangeSummary(int $companyId, string $from, string $to, ?string $lateAfter = null): array
    {
        $start = \Carbon\Carbon::parse($from);
        $end   = \Carbon\Carbon::parse($to);

        if ($end->lt($start)) {
            throw new \InvalidArgumentException('range_future');
        }
        if ($start->diffInDays($end) > 62) {
            throw new \InvalidArgumentException('range_too_long');
        }

        // Bulk window: $from 06:00 → ($to + 1 day) 06:00
        $rangeStart = \Carbon\Carbon::parse($from, config('app.timezone'))->setTime(6, 0);
        $rangeEnd   = \Carbon\Carbon::parse($to,   config('app.timezone'))->setTime(6, 0)->addDay();

        // ── 1. Fetch all sessions, bills, and biometric punches in one pass ──
        $allSessions = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('pos_user_sessions')) {
            $allSessions = \App\Models\PosUserSession::where('company_id', $companyId)
                ->where('login_at', '>=', $rangeStart)
                ->where('login_at', '<', $rangeEnd)
                ->orderBy('login_at')
                ->get();
        }

        // Bills: per-user totals only (the summary sums across the range, so
        // no per-day granularity is needed — one grouped query either way).
        $billQuery = FbrPosTransaction::where('company_id', $companyId);
        if ($this->hasBizDate()) {
            $billQuery->whereBetween('business_date', [$from, $to]);
        } else {
            $billQuery->where('created_at', '>=', $rangeStart)->where('created_at', '<', $rangeEnd);
        }
        $allBills = $billQuery
            ->selectRaw('created_by, COUNT(*) as bill_count, SUM(total_amount) as revenue')
            ->groupBy('created_by')
            ->get();

        $allPunches = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('pos_biometric_punches')) {
            $allPunches = \App\Models\PosBiometricPunch::where('company_id', $companyId)
                ->where('punched_at', '>=', $rangeStart)
                ->where('punched_at', '<', $rangeEnd)
                ->orderBy('punched_at')
                ->get();
        }

        // ── 2. Pre-fetch all users in a single query ─────────────────────────
        $allUserIds = $allSessions->pluck('user_id')
            ->merge($allBills->pluck('created_by'))
            ->merge($allPunches->pluck('user_id')->filter())
            ->unique()->filter()->values();
        $users = $allUserIds->isNotEmpty()
            ? User::where('company_id', $companyId)->whereIn('id', $allUserIds)->get()->keyBy('id')
            : collect();

        // ── 3. Bucket sessions by business date (subHours(6) maps 6AM–6AM → date) ──
        $sessionsByDay = [];    // ['YYYY-MM-DD' => ['user_id' => [sessions…]]]
        foreach ($allSessions as $s) {
            $biz = \Carbon\Carbon::parse($s->login_at, config('app.timezone'))->subHours(6)->toDateString();
            $sessionsByDay[$biz][$s->user_id][] = $s;
        }

        // ── 4. Per-staff session totals ───────────────────────────────────────
        $sessionTotals = [];  // user_id => stdClass aggregate

        foreach ($sessionsByDay as $bizDate => $byUser) {
            $cutoff = \Carbon\Carbon::parse($bizDate, config('app.timezone'))->setTime(6, 0)->addDay();
            foreach ($byUser as $uid => $sList) {
                $duty = \App\Support\PosHazriDutyHours::fromSessions(collect($sList), $cutoff);
                if (!isset($sessionTotals[$uid])) {
                    $u = $users->get($uid);
                    $sessionTotals[$uid] = (object)[
                        'user_id'       => $uid,
                        'name'          => $u?->name ?? ('#'.$uid),
                        'pos_role'      => $u ? ($u->pos_role ?: ($u->role === 'company_admin' ? 'pos_admin' : null)) : null,
                        'days_present'  => 0,
                        'total_minutes' => 0,
                        'any_open'      => false,
                        'total_bills'   => 0,
                        'total_revenue' => 0.0,
                    ];
                }
                $sessionTotals[$uid]->days_present++;
                $sessionTotals[$uid]->total_minutes += $duty->minutes;
                if ($duty->open) { $sessionTotals[$uid]->any_open = true; }
            }
        }

        // Merge bill totals (already grouped per user, just copy in)
        foreach ($allBills as $b) {
            $uid = $b->created_by;
            if (isset($sessionTotals[$uid])) {
                $sessionTotals[$uid]->total_bills   += (int)   $b->bill_count;
                $sessionTotals[$uid]->total_revenue += (float) $b->revenue;
            }
        }

        usort($sessionTotals, fn($a, $b) => strcmp($a->name, $b->name));

        // ── 5. Bucket biometric punches by business date ─────────────────────
        $punchesByDay = [];   // ['YYYY-MM-DD' => ['u_N' | 'pin_X' => [punches…]]]
        foreach ($allPunches as $p) {
            $biz = \Carbon\Carbon::parse($p->punched_at, config('app.timezone'))->subHours(6)->toDateString();
            $key = $p->user_id ? 'u_'.$p->user_id : 'pin_'.($p->device_pin ?? 'unknown');
            $punchesByDay[$biz][$key][] = $p;
        }

        // ── 6. Per-staff biometric totals ─────────────────────────────────────
        $bioTotals = [];  // key => stdClass aggregate

        $lateValid = $lateAfter && preg_match('/^\d{1,2}:\d{2}$/', $lateAfter);

        foreach ($punchesByDay as $bizDate => $byKey) {
            $cutoff = \Carbon\Carbon::parse($bizDate, config('app.timezone'))->setTime(6, 0)->addDay();
            // Late threshold: wall-clock inside THIS business-day window
            // (06:00 bizDate → 05:59 next day). A pre-06:00 threshold (night
            // shift, e.g. 03:00) belongs to the NEXT calendar day — same
            // rollover as PosBiometricRows, or every punch would count late.
            $lateThreshold = null;
            if ($lateValid) {
                $lateThreshold = \Carbon\Carbon::parse($bizDate . ' ' . $lateAfter, config('app.timezone'));
                if ($lateThreshold->lt($cutoff->copy()->subDay())) {
                    $lateThreshold->addDay();
                }
            }
            foreach ($byKey as $key => $pList) {
                $duty = \App\Support\PosHazriDutyHours::fromPunches($pList, $cutoff);
                if (!isset($bioTotals[$key])) {
                    $first = $pList[0];
                    $u = $first->user_id ? $users->get($first->user_id) : null;
                    $bioTotals[$key] = (object)[
                        'user_id'       => $first->user_id,
                        'device_pin'    => $first->device_pin,
                        'name'          => $u?->name,
                        'days_present'  => 0,
                        'total_minutes' => 0,
                        'any_open'      => false,
                        'late_days'     => 0,
                    ];
                }
                $bioTotals[$key]->days_present++;
                $bioTotals[$key]->total_minutes += $duty->minutes;
                if ($duty->open) { $bioTotals[$key]->any_open = true; }
                // Late day = FIRST check-in of this business day after the
                // threshold. Judged only from check-in punches — an open duty
                // (missing checkout) keeps its separate amber * convention.
                if ($lateThreshold) {
                    $firstIn = collect($pList)
                        ->filter(fn ($p) => $p->punch_type === 'check_in')
                        ->min('punched_at');
                    if ($firstIn && \Carbon\Carbon::parse($firstIn, config('app.timezone'))->gt($lateThreshold)) {
                        $bioTotals[$key]->late_days++;
                    }
                }
            }
        }

        usort($bioTotals, fn($a, $b) => strcmp(
            $a->name ?? ($a->device_pin ?? ''),
            $b->name ?? ($b->device_pin ?? '')
        ));

        return [array_values($sessionTotals), array_values($bioTotals)];
    }

    /**
     * Hazri rows for one BUSINESS day (6 AM → next 6 AM window, wahi rule jo
     * PRA-side buildHazriRows ka hai). Ek row per staff member: pehla login,
     * aakhri logout (ya last-seen jab logout kabhi dabaya hi nahi), session
     * count, duty minutes + FBR bills. Table na ho (prod migrate pending) to
     * khali array — report kabhi na toote.
     */
    private function buildFbrHazriRows(int $companyId, string $date): array
    {
        return \App\Support\PosSessionHazriRows::build(
            $companyId,
            $date,
            // Bills of the SAME business day. business_date column prod par
            // abhi missing ho sakta hai — created_at window fallback.
            function ($start, $end) use ($companyId, $date) {
                $billQuery = FbrPosTransaction::where('company_id', $companyId);
                if ($this->hasBizDate()) {
                    $billQuery->where('business_date', $date);
                } else {
                    $billQuery->where('created_at', '>=', $start)->where('created_at', '<', $end);
                }
                return $billQuery
                    ->selectRaw('created_by, COUNT(*) as bill_count, MIN(created_at) as first_sale, MAX(created_at) as last_sale, SUM(total_amount) as revenue')
                    ->groupBy('created_by')
                    ->get()
                    ->keyBy('created_by');
            },
            'fbr hazri rows failed'
        );
    }

    /**
     * Biometric punch rows for one BUSINESS day (FBR mirror of PRA
     * PosController::buildBiometricRows — Task #563). Same 6 AM → 6 AM window.
     * One row per staff member (or unmapped PIN) with first check-in, last
     * check-out, punch counts and duty hours. Returns [] when the table is
     * missing or on any error.
     */
    private function buildFbrBiometricRows(int $companyId, string $date, ?string $lateAfter = null): array
    {
        return \App\Support\PosBiometricRows::build($companyId, $date, $lateAfter);
    }

    /**
     * A4 PDF export of the range analytics (FBR mirror of the PRA version).
     */
    public function reportsAnalyticsPdf(Request $request)
    {
        if ($resp = $this->fbrPlanGate('analytics_enabled')) return $resp;
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        [$from, $to] = $this->resolveFbrReportRange($request);
        $user = Auth::guard('fbrpos')->user();
        $branchScope = $this->fbrReportBranchScope($request, $user);
        $analytics = $this->buildFbrReportRangeAnalytics($companyId, $from, $to, $user, $branchScope);

        return $this->renderReportPdf(
            'fbr-pos.reports-analytics-pdf',
            compact('company', 'analytics'),
            'FBR-Sales-Analytics-' . $analytics->from . '-to-' . $analytics->to . '.pdf'
        );
    }

    /**
     * CSV export of range transactions (FBR mirror of PosController::exportReportCsv).
     * reports_enabled plan gate; cashiers/viewers are locked to their own sales.
     * GET /fbr-pos/reports/export-csv?from=&to=&branch_id=
     */
    public function exportReportCsv(Request $request)
    {
        if ($resp = $this->fbrPlanGate('reports_enabled')) return $resp;

        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => $request->filled('from')
                ? ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']
                : ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);
        [$from, $to] = $this->resolveFbrReportRange($request, bounded: false);
        $filename = 'FBR-Sales-' . $from->toDateString() . '-to-' . $to->toDateString() . '.csv';

        // Capture the authorized scope and admission watermark before
        // returning the lazy body; later inserts cannot enter this export.
        $scope = $this->fbrSalesExportScope($request, $from, $to);
        $upper = (clone $scope)->max('id') ?? 0;
        $scope->where('id', '<=', $upper);

        return response()->streamDownload(function () use ($scope) {
            $out = fopen('php://output', 'w');
            try {
                \App\Services\PosFinancialHistory::consistentReportRead(function () use ($scope, $out) {
                    foreach ($this->streamFbrSalesRows($scope, false) as $row) {
                        if (fputcsv($out, $row, ',', '"', '') === false) throw new \RuntimeException('Cannot write complete FBR Sales CSV.');
                    }
                });
            } finally {
                fclose($out);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Shared by the direct CSV and the guarded standalone FBR artifact route. */
    public function fbrSalesExportRows(Request $request, \Carbon\Carbon $from, \Carbon\Carbon $to, bool $typed = false, ?FbrReportArchiveScope $archiveScope = null): \Generator
    {
        $scope = $this->fbrSalesExportScope($request, $from, $to, $archiveScope);
        $upper = (clone $scope)->max('id') ?? 0;
        yield from $this->streamFbrSalesRows($scope->where('id', '<=', $upper), $typed);
    }

    private function fbrSalesExportScope(Request $request, \Carbon\Carbon $from, \Carbon\Carbon $to, ?FbrReportArchiveScope $archiveScope = null): \Illuminate\Database\Eloquent\Builder
    {
        $companyId = $archiveScope?->companyId ?? app('currentCompanyId');
        $q = FbrPosTransaction::where('company_id', $companyId)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to->copy()->addDay()->startOfDay())
            // Historical creator IDs may point outside the invoice tenant. Keep the sale and omit that name.
            ->with(['creator' => static fn ($creator) => $creator->select('id', 'name')->where('company_id', $companyId)]);
        if ($archiveScope !== null) {
            $archiveScope->apply($q);
            return $q;
        }
        $user = Auth::guard('fbrpos')->user();
        if ($user && in_array($user->pos_role ?? '', ['pos_cashier', 'local_viewer'], true)) {
            $q->where('created_by', $user->id);
        }
        $this->fbrReportBranchScope($request, $user)($q);
        return $q;
    }

    private function streamFbrSalesRows(\Illuminate\Database\Eloquent\Builder $q, bool $typed): \Generator
    {
        $expected = (clone $q)->count();
        $actual = 0;
        $safe = static function ($value): string {
            $text = (string) $value;
            return preg_match('/^(?:[\t\r\n]|[\p{Z}\x00-\x20\x{FEFF}]*[=+\-@＝＋－＠])/u', $text) ? "'".$text : $text;
        };
        $money = static fn ($n) => $n === null ? null : ($typed ? round((float) $n, 2) : $n);
        yield ['Date', 'Invoice #', 'FBR Invoice #', 'Customer', 'Payment', 'Subtotal', 'Discount', 'Tax', 'Total', 'FBR Status', 'Staff'];
        foreach ($q->lazyById(500) as $t) {
            ++$actual;
            yield [$t->created_at->format('Y-m-d H:i'), $safe($t->invoice_number), $safe($t->fbr_invoice_number),
                $safe($t->customer_name), $safe($t->payment_method), $money($t->subtotal), $money($t->discount_amount),
                $money($t->tax_amount), $money($t->total_amount), $safe($t->fbr_status), $safe($t->creator?->name)];
        }
        if ($actual !== $expected) throw new \RuntimeException('FBR Sales invoice count changed inside the export snapshot.');
    }

    // ═══════════════════════════════════════════════════════════════════
    // 👥 TEAM MANAGEMENT — FBR twin of /pos/team (strict feature binding
    // pass, Aug 2026). Owner/pos_admin only; quota = plan user_limit via
    // PlanLimitService::canAddPosUser (pos_manager + pos_cashier count).
    // ═══════════════════════════════════════════════════════════════════

    /** Team management is owner/admin only (managers/cashiers never see it). */
    private function fbrTeamAdminOnly(): void
    {
        $u = Auth::guard('fbrpos')->user();
        if (!$u || !($u->role === 'company_admin' || ($u->pos_role ?? '') === 'pos_admin')) {
            abort(403, __('pos.access_denied'));
        }
    }

    public function fbrTeam()
    {
        $this->fbrTeamAdminOnly();
        $companyId = app('currentCompanyId');

        $team = \App\Models\User::where('company_id', $companyId)
            ->whereIn('pos_role', ['pos_admin', 'pos_manager', 'pos_cashier'])
            ->orderByRaw("CASE WHEN pos_role = 'pos_admin' THEN 0 WHEN pos_role = 'pos_manager' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get();

        // Owner rule (Jul 2026, same as PRA): admin can VIEW stored team
        // passwords. Decrypted server-side, team roles only, admin-gated page.
        $teamPasswords = [];
        foreach ($team as $member) {
            if (in_array($member->pos_role, ['pos_cashier', 'pos_manager'], true)
                && !empty($member->pos_team_password_enc)) {
                try {
                    $teamPasswords[$member->id] = \Illuminate\Support\Facades\Crypt::decryptString($member->pos_team_password_enc);
                } catch (\Throwable $e) {
                    // APP_KEY rotated / corrupt payload — treat as "not stored".
                }
            }
        }

        $branches = \App\Models\Branch::where('company_id', $companyId)->orderBy('name')->get();
        $quota = \App\Services\PlanLimitService::canAddPosUser($companyId);

        return view('fbr-pos.team', compact('team', 'teamPasswords', 'branches', 'quota'));
    }

    public function fbrStoreTeamMember(Request $request)
    {
        $this->fbrTeamAdminOnly();
        $companyId = app('currentCompanyId');

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', 'max:150', \App\Support\IdentityScope::uniqueEmail('fbrpos')],
            'password' => ['required', 'string', 'max:100', \Illuminate\Validation\Rules\Password::defaults()],
            'pos_role' => 'required|in:pos_cashier,pos_manager',
            'default_branch_id' => 'nullable|integer',
            // Task 529 (twin of PRA storeCashier): optional short login name —
            // globally unique, no spaces/@ (must never look like an email).
            'username' => \App\Services\LoginIdentifierResolver::usernameRules(null, 'fbrpos'),
        ], [
            ...\App\Services\LoginIdentifierResolver::usernameMessages(),
        ]);

        $check = \App\Services\PlanLimitService::canAddPosUser($companyId);
        if (!($check['allowed'] ?? true)) {
            return back()->with('error', $check['reason'] ?? __('pos.plan_locked_feature'));
        }

        $user = new \App\Models\User();
        $user->name = $request->name;
        $user->email = $request->email;
        // Blank → NULL (unique index must keep allowing username-less accounts).
        // hasColumn = schema-drift guard (same pattern as pos_team_password_enc).
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'username')) {
            $user->username = $request->input('username') ?: null;
        }
        $user->password = \Illuminate\Support\Facades\Hash::make($request->password);
        $user->company_id = $companyId;
        $user->role = 'employee';
        $user->pos_role = $request->pos_role;
        $user->is_active = true;
        $user->default_branch_id = $this->fbrResolveBranchId($request, $companyId);
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_team_password_enc')) {
            $user->pos_team_password_enc = \Illuminate\Support\Facades\Crypt::encryptString($request->password);
        }
        $user->save();

        return back()->with('success', __('pos.member_added'));
    }

    public function fbrUpdateTeamMember(Request $request, int $id)
    {
        $this->fbrTeamAdminOnly();
        $companyId = app('currentCompanyId');

        // Never lets the admin row be edited through this path.
        $member = \App\Models\User::where('company_id', $companyId)
            ->whereIn('pos_role', ['pos_cashier', 'pos_manager'])
            ->findOrFail($id);

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', 'max:150', \App\Support\IdentityScope::uniqueEmail('fbrpos', $member->id)],
            'password' => ['nullable', 'string', 'max:100', \Illuminate\Validation\Rules\Password::defaults()],
            'pos_role' => 'required|in:pos_cashier,pos_manager',
            'default_branch_id' => 'nullable|integer',
            // Task 529: set/change username from the edit row (own row exempt).
            'username' => \App\Services\LoginIdentifierResolver::usernameRules($member->id, 'fbrpos'),
        ], [
            ...\App\Services\LoginIdentifierResolver::usernameMessages(),
        ]);

        $member->name = $request->name;
        $member->email = $request->email;
        // Blank clears the username (back to email-only login) — NULL, never ''.
        // hasColumn = schema-drift guard (same pattern as pos_team_password_enc).
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'username')) {
            $member->username = $request->input('username') ?: null;
        }
        $member->pos_role = $request->pos_role;
        $member->default_branch_id = $this->fbrResolveBranchId($request, $companyId);

        // Task 1271: identity-switch counterpart link (PRA parity, but NO
        // billing-scope condition — the FBR panel has no billing scopes).
        // Cashier rows only, cashier targets only, never self; invalid target
        // keeps the old link. Role demotion to manager clears the link.
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_counterpart_user_id')) {
            if ($request->pos_role !== 'pos_cashier') {
                $member->pos_counterpart_user_id = null;
            } elseif ($request->exists('pos_counterpart_user_id')) {
                $cpInput = $request->input('pos_counterpart_user_id');
                $oldCp = $member->pos_counterpart_user_id ? (int) $member->pos_counterpart_user_id : null;
                $newCp = $oldCp;
                if ($cpInput === null || $cpInput === '') {
                    $newCp = null;
                } elseif ((int) $cpInput !== $member->id) {
                    $cpTarget = \App\Models\User::where('company_id', $companyId)
                        ->where('id', (int) $cpInput)
                        ->where('pos_role', 'pos_cashier') // NEVER manager/owner/admin
                        ->first();
                    if ($cpTarget) {
                        $newCp = (int) $cpTarget->id;
                    }
                }
                $member->pos_counterpart_user_id = $newCp;
            }
        }

        if ($request->filled('password')) {
            $member->password = \Illuminate\Support\Facades\Hash::make($request->password);
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_team_password_enc')) {
                $member->pos_team_password_enc = \Illuminate\Support\Facades\Crypt::encryptString($request->password);
            }
        }
        $member->save();

        return back()->with('success', __('pos.member_updated'));
    }

    public function fbrToggleTeamMember(int $id)
    {
        $this->fbrTeamAdminOnly();
        $companyId = app('currentCompanyId');

        $member = \App\Models\User::where('company_id', $companyId)
            ->whereIn('pos_role', ['pos_cashier', 'pos_manager'])
            ->findOrFail($id);

        // Reactivation re-checks the quota (deactivate → create → reactivate
        // must not bypass user_limit — same rule as PRA toggleCashier).
        if (!$member->is_active) {
            $check = \App\Services\PlanLimitService::canAddPosUser($companyId);
            if (!($check['allowed'] ?? true)) {
                return back()->with('error', $check['reason'] ?? __('pos.plan_locked_feature'));
            }
        }

        $member->is_active = !$member->is_active;
        $member->save();

        return back()->with('success', $member->is_active ? __('pos.activate') : __('pos.deactivate'));
    }

    /** Company-owned branch id from the request, or null (main shop). */
    private function fbrResolveBranchId(Request $request, int $companyId): ?int
    {
        if (!$request->filled('default_branch_id')) {
            return null;
        }
        $branchId = (int) $request->default_branch_id;
        return \App\Models\Branch::where('company_id', $companyId)->where('id', $branchId)->exists()
            ? $branchId : null;
    }

    /**
     * Shared range parsing for the reports analytics surfaces: a fresh visit
     * defaults to today, swaps reversed inputs, caps the window at 366 days.
     *
     * @return array{0:\Carbon\Carbon,1:\Carbon\Carbon}
     */
    /**
     * Render an A4 report PDF via mPDF for 'ur' locale or DomPDF for en/rur.
     * Mirrors PosController::renderReportPdf — see that method for full notes.
     */
    private function renderReportPdf(
        string $view,
        array $data,
        string $filename,
        string $orientation = 'portrait',
        bool $download = true
    ): \Illuminate\Http\Response {
        $isUrdu = app()->getLocale() === \App\Support\PosLocale::URDU_SCRIPT;
        $data['pdfUrdu'] = $isUrdu;

        if ($isUrdu) {
            try {
                return \App\Support\MpdfRenderer::render(
                    $view, $data, 'a4-report', $filename, !$download, $orientation
                );
            } catch (\Throwable $e) {
                \Log::warning("mPDF report render failed [{$filename}]: " . $e->getMessage());
            }
        }

        \App\Support\PosLocale::applyPdfSafeLocale();
        $data['pdfUrdu'] = false;

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView($view, $data)
            ->setPaper('a4', $orientation);

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    private function resolveFbrReportRange(Request $request, bool $bounded = true): array
    {
        try {
            $from = $request->filled('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfDay();
        } catch (\Throwable) {
            $from = now()->startOfDay();
        }
        try {
            $to = $request->filled('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();
        } catch (\Throwable) {
            $to = now()->endOfDay();
        }
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        if ($bounded && $from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366)->startOfDay();
        }

        return [$from, $to];
    }

    /**
     * Range analytics for the FBR POS Reports page (owner request Jul 2026 —
     * mirror of the PRA version): date-window deep dive — product breakdown
     * (the `products` table has NO category column, so no category layer),
     * profit (ADMIN-ONLY, coverage-aware), previous-period comparison, daily +
     * hourly chart data, cashier performance, top customers, payment split,
     * FBR submission health.
     *
     * PROFIT-FREEZE (Task 416, owner decision): cost basis = the cost_price
     * SNAPSHOT frozen on each sold line at sale time — same basis as the
     * Stock-page Munafa report. NEVER the product's current cost: a kharid-rate
     * edit must not retro-rewrite a past range's profit. Lines without a
     * stored snapshot are cost-unknown and excluded (coverage_pct shows it).
     */
    private function buildFbrReportRangeAnalytics(int $companyId, \Carbon\Carbon $from, \Carbon\Carbon $to, $user, ?\Closure $branchScope = null): object
    {
        $isAdminView = $user && $user->role === 'company_admin';

        // Branch scoping (same rule as the report tiles / CSV). Callers that
        // pass nothing (analytics PDF) get the active-branch convention, so a
        // branch's PDF carries that branch's figures — never the whole company.
        $branchScope ??= fn ($q) => app(\App\Services\BranchContextService::class)->applyToQuery($q);

        // Return / credit-note rows are EXCLUDED from the range deep-dive
        // entirely (Task 591 — same convention as the PRA range analytics):
        // item rankings, hourly/cashier/payment breakdowns must never be
        // polluted or netted by return lines. Schema-guarded for prod drift.
        $excludeReturns = function ($q) {
            try {
                if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type')) {
                    $q->where(function ($w) {
                        $w->whereNull('transaction_type')->orWhere('transaction_type', '!=', 'return');
                    });
                }
            } catch (\Throwable $e) {
                // pre-migration schema — keep the old all-rows behaviour
            }
        };

        $transactions = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->whereBetween('created_at', [$from, $to])
            ->tap($excludeReturns)
            ->get(['id', 'created_at', 'created_by', 'customer_id', 'customer_name', 'customer_phone', 'subtotal', 'total_amount', 'tax_amount', 'discount_amount', 'payment_method', 'fbr_status']);

        $ids = $transactions->pluck('id')->all();
        $items = empty($ids) ? collect() : FbrPosTransactionItem::whereIn('transaction_id', $ids)
            ->get(['transaction_id', 'product_id', 'item_name', 'quantity', 'subtotal', 'tax_amount', 'item_discount', 'promotion_discount', 'cost_price']);

        // Cost resolution: per-line frozen snapshot ONLY (no live product cost).
        $items->each(function ($it) use ($isAdminView) {
            $cost = null;
            if ($isAdminView && $it->cost_price !== null && (float) $it->cost_price > 0) {
                $cost = (float) $it->cost_price * (float) $it->quantity;
            }
            $it->resolved_cost = $cost;
        });

        $revenueTotal = (float) $items->sum('subtotal');
        $products = $items->groupBy('item_name')->map(function ($g) use ($revenueTotal, $isAdminView) {
            $revenue = (float) $g->sum('subtotal');
            $withCost = $g->filter(fn ($it) => $it->resolved_cost !== null);
            $cost = (float) $withCost->sum('resolved_cost');
            $costedRevenue = (float) $withCost->sum('subtotal');
            return (object) [
                'qty' => (float) $g->sum('quantity'),
                'revenue' => $revenue,
                'tax' => (float) $g->sum('tax_amount'),
                'share' => $revenueTotal > 0 ? round($revenue / $revenueTotal * 100, 1) : 0,
                'profit' => ($isAdminView && $withCost->isNotEmpty()) ? round($costedRevenue - $cost, 2) : null,
            ];
        })->sortByDesc('revenue')->take(25);

        // Profit summary (ADMIN-ONLY): only lines carrying a frozen sale-time
        // cost snapshot count — coverage_pct tells the admin how complete it is.
        $profit = null;
        if ($isAdminView) {
            $withCost = $items->filter(fn ($it) => $it->resolved_cost !== null);
            $cost = (float) $withCost->sum('resolved_cost');
            $costedRevenue = (float) $withCost->sum('subtotal');
            $productQty = (float) $items->where('product_id', '!=', null)->sum('quantity');
            $costedQty = (float) $withCost->sum('quantity');
            $profit = (object) [
                'cost' => $cost,
                'revenue' => $costedRevenue,
                'profit' => round($costedRevenue - $cost, 2),
                'margin_pct' => $costedRevenue > 0 ? round(($costedRevenue - $cost) / $costedRevenue * 100, 1) : null,
                'coverage_pct' => $productQty > 0 ? (int) round($costedQty / $productQty * 100) : 0,
            ];
        }

        // Daily trend — zero-filled so the chart x-axis has every day of the range.
        $daily = [];
        $cursor = $from->copy()->startOfDay();
        $endDay = $to->copy()->startOfDay();
        while ($cursor->lte($endDay)) {
            $daily[$cursor->toDateString()] = (object) ['count' => 0, 'revenue' => 0.0];
            $cursor->addDay();
        }
        foreach ($transactions as $t) {
            $d = $t->created_at?->toDateString();
            if ($d !== null && isset($daily[$d])) {
                $daily[$d]->count++;
                $daily[$d]->revenue += (float) $t->total_amount;
            }
        }

        $hourly = [];
        for ($h = 0; $h < 24; $h++) {
            $hourly[$h] = (object) ['count' => 0, 'revenue' => 0.0];
        }
        foreach ($transactions as $t) {
            if (!$t->created_at) {
                continue;
            }
            $h = (int) $t->created_at->format('G');
            $hourly[$h]->count++;
            $hourly[$h]->revenue += (float) $t->total_amount;
        }

        $cashierNames = \App\Models\User::where('company_id', $companyId)->pluck('name', 'id');
        $cashiers = $transactions->groupBy('created_by')->map(function ($g) use ($cashierNames) {
            $revenue = (float) $g->sum('total_amount');
            return (object) [
                'name' => $cashierNames[$g->first()->created_by] ?? 'Unknown',
                'count' => $g->count(),
                'revenue' => $revenue,
                'tax' => (float) $g->sum('tax_amount'),
                'avg' => round($revenue / max(1, $g->count()), 2),
            ];
        })->sortByDesc('revenue')->values();

        $topCustomers = $transactions
            ->filter(fn ($t) => $t->customer_id || !empty($t->customer_phone) || trim((string) $t->customer_name) !== '')
            ->groupBy(fn ($t) => $t->customer_id ?: ($t->customer_phone ?: mb_strtolower(trim((string) $t->customer_name))))
            ->map(function ($g) {
                $t0 = $g->first();
                return (object) [
                    'name' => trim((string) $t0->customer_name) !== '' ? $t0->customer_name : ($t0->customer_phone ?: ('Customer #' . $t0->customer_id)),
                    'count' => $g->count(),
                    'revenue' => (float) $g->sum('total_amount'),
                ];
            })->sortByDesc('revenue')->take(10)->values();

        $payments = $transactions->groupBy('payment_method')->map(function ($g) {
            return (object) [
                'count' => $g->count(),
                'revenue' => (float) $g->sum('total_amount'),
            ];
        })->sortByDesc('revenue');

        // FBR submission health across the range.
        $fbrHealth = (object) [
            'submitted' => $transactions->where('fbr_status', 'submitted')->count(),
            'pending' => $transactions->where('fbr_status', 'pending')->count(),
            'failed' => $transactions->where('fbr_status', 'failed')->count(),
            'local' => $transactions->where('fbr_status', 'local')->count(),
        ];

        // Previous equal-length period (immediately before the range).
        $days = $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $prevFrom = $from->copy()->subDays($days)->startOfDay();
        $prevTo = $from->copy()->subDay()->endOfDay();
        $prevRow = FbrPosTransaction::where('company_id', $companyId)
            ->tap($branchScope)
            ->whereBetween('created_at', [$prevFrom, $prevTo])
            ->tap($excludeReturns)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount),0) as revenue, COALESCE(SUM(tax_amount),0) as tax')
            ->first();
        $pct = function (float $prev, float $cur): ?float {
            return $prev > 0 ? round(($cur - $prev) / $prev * 100, 1) : null;
        };

        $revenue = (float) $transactions->sum('total_amount');
        $tax = (float) $transactions->sum('tax_amount');
        $billCount = $transactions->count();
        $summary = (object) [
            'bills' => $billCount,
            'revenue' => $revenue,
            'tax' => $tax,
            'discount' => (float) $transactions->sum('discount_amount') + (float) $items->sum('item_discount') + (float) $items->sum('promotion_discount'),
            'avg_bill' => $billCount > 0 ? $revenue / $billCount : 0.0,
            'unique_customers' => $transactions
                ->filter(fn ($t) => $t->customer_id || !empty($t->customer_phone) || trim((string) $t->customer_name) !== '')
                ->unique(fn ($t) => $t->customer_id ?: ($t->customer_phone ?: mb_strtolower(trim((string) $t->customer_name))))
                ->count(),
        ];
        $previous = (object) [
            'from' => $prevFrom->toDateString(),
            'to' => $prevTo->toDateString(),
            'bills' => (int) ($prevRow->cnt ?? 0),
            'revenue' => (float) ($prevRow->revenue ?? 0),
            'tax' => (float) ($prevRow->tax ?? 0),
            'revenue_pct' => $pct((float) ($prevRow->revenue ?? 0), $revenue),
            'bills_pct' => $pct((float) ($prevRow->cnt ?? 0), (float) $billCount),
            'tax_pct' => $pct((float) ($prevRow->tax ?? 0), $tax),
        ];

        return (object) [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'summary' => $summary,
            'previous' => $previous,
            'products' => $products,
            'profit' => $profit,
            'is_admin_view' => $isAdminView,
            'daily' => $daily,
            'hourly' => $hourly,
            'cashiers' => $cashiers,
            'top_customers' => $topCustomers,
            'payments' => $payments,
            'fbr_health' => $fbrHealth,
        ];
    }

    public function taxReports(Request $request)
    {
        [$company, $monthlyTax, $fbrStats, $taxByRate, $billTypeFilter, $billTypeReady, $reportPeriod] =
            \App\Services\PosFinancialHistory::consistentReportRead(fn () => $this->fbrTaxReportData($request));

        return view('fbr-pos.tax-reports', compact('company', 'monthlyTax', 'fbrStats', 'taxByRate', 'billTypeFilter', 'billTypeReady', 'reportPeriod'));
    }

    /**
     * Shared data source for the FBR tax-report screen AND its CSV/PDF exports
     * (Task 698 — PRA parity): ONE query set so downloads always match the
     * on-screen netted figures exactly (monthly totals, rate-wise table,
     * credit-note count/refunded line), honoring the bill_type filter.
     *
     * @return array{0:?Company,1:object,2:object,3:\Illuminate\Support\Collection,4:string,5:bool,6:array{from:string,to:string}}
     */
    private function fbrTaxReportData(Request $request, ?FbrReportArchiveScope $archiveScope = null): array
    {
        $companyId = $archiveScope?->companyId ?? app('currentCompanyId');
        $company = Company::find($companyId);

        // Credit-note netting + bill-type filter (Task 695 — FBR mirror of the
        // PRA tax report): money sums are SIGNED (returns subtract, amounts
        // are stored POSITIVE on return rows), invoice counts stay sales-only,
        // and the credit-note count/refunded amount ride alongside. In
        // credit-notes-only mode figures stay POSITIVE (refunded amounts).
        [$signExpr, $saleRowExpr] = $this->fbrReturnNettingExprs();
        $typeReady = $signExpr !== '1';
        $billTypeFilter = $typeReady && in_array($request->get('bill_type'), ['sales', 'returns'], true)
            ? $request->get('bill_type') : '';
        $returnsOnly = $billTypeFilter === 'returns';
        if ($returnsOnly) {
            $signExpr = '1';
            $saleRowExpr = '1';
        }
        $isReturnExpr = $typeReady ? "CASE WHEN transaction_type = 'return' THEN 1 ELSE 0 END" : '0';
        $applyBillType = function ($q) use ($billTypeFilter) {
            if ($billTypeFilter === 'sales') {
                $q->where(function ($w) {
                    $w->whereNull('transaction_type')->orWhere('transaction_type', '!=', 'return');
                });
            } elseif ($billTypeFilter === 'returns') {
                $q->where('transaction_type', 'return');
            }
        };

        $dates = $request->validate([
            'date_from' => ['nullable', 'required_with:date_to', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $reportPeriod = [
            'from' => $dates['date_from'] ?? now()->startOfMonth()->toDateString(),
            'to' => $dates['date_to'] ?? now()->endOfMonth()->toDateString(),
        ];
        $endExclusive = \Carbon\Carbon::parse($reportPeriod['to'])->addDay()->startOfDay();
        $baseQuery = FbrPosTransaction::where('company_id', $companyId)
            ->where('created_at', '>=', $reportPeriod['from'].' 00:00:00')
            ->where('created_at', '<', $endExclusive)
            ->tap($applyBillType);
        if ($archiveScope !== null) {
            $archiveScope->apply($baseQuery);
        } elseif ($user = Auth::guard('fbrpos')->user()) {
            $baseQuery->tap($this->fbrReportBranchScope($request, $user));
            if (in_array($user->pos_role ?? '', ['pos_cashier', 'local_viewer'], true)) {
                $baseQuery->where('created_by', $user->id);
            }
        }

        $schema = \Illuminate\Support\Facades\Schema::getFacadeRoot();
        $loyaltyExpr = $schema->hasColumn('fbr_pos_transactions', 'loyalty_redemption_amount')
            ? 'COALESCE(loyalty_redemption_amount, 0)' : '0';

        $monthlyTax = (clone $baseQuery)
            ->selectRaw("
                COALESCE(SUM(({$signExpr}) * tax_amount), 0) as total_tax,
                COALESCE(SUM(({$signExpr}) * subtotal), 0) as total_sales,
                COALESCE(SUM(({$signExpr}) * fbr_service_charge), 0) as total_pos_fee,
                COALESCE(SUM(({$signExpr}) * COALESCE(discount_amount, 0)), 0) as cart_discount,
                COALESCE(SUM(({$signExpr}) * ({$loyaltyExpr})), 0) as loyalty_discount,
                COALESCE(SUM(({$signExpr}) * total_amount), 0) as billed_total,
                COALESCE(SUM({$saleRowExpr}), 0) as invoice_count,
                COALESCE(SUM({$isReturnExpr}), 0) as return_count,
                COALESCE(SUM(({$isReturnExpr}) * total_amount), 0) as return_amount,
                COALESCE(SUM(({$isReturnExpr}) * tax_amount), 0) as return_tax
            ")
            ->first();

        $fbrStats = (clone $baseQuery)
            ->selectRaw("
                COUNT(CASE WHEN fbr_status = 'submitted' THEN 1 END) as submitted,
                COUNT(CASE WHEN fbr_status = 'pending' THEN 1 END) as pending,
                COUNT(CASE WHEN fbr_status = 'failed' THEN 1 END) as failed,
                COUNT(CASE WHEN fbr_status = 'local' THEN 1 END) as local_count
            ")->first();

        // Line amounts are the saved after-item-discount values. Deals are
        // persisted as allocated component rows; never reuse the per-deal price.
        // For old bills without lines, disclose header-only evidence explicitly.
        $scopedBills = (clone $baseQuery)->select(['id', 'tax_rate', 'subtotal', 'tax_amount'])
            ->selectRaw("({$signExpr}) AS bill_sign, ({$saleRowExpr}) AS sale_flag, ({$isReturnExpr}) AS return_flag");
        $rateQuery = DB::query()->fromSub($scopedBills, 'bills');
        $rate = 'bills.tax_rate';
        $kind = "'header'";
        $value = 'bills.subtotal';
        $tax = 'bills.tax_amount';
        if ($schema->hasTable('fbr_pos_transaction_items')) {
            $rateQuery->leftJoin('fbr_pos_transaction_items as lines', 'lines.transaction_id', '=', 'bills.id');
            $kind = "CASE WHEN lines.id IS NULL THEN 'header' WHEN lines.is_tax_exempt = 1 THEN 'exempt'
                WHEN lines.tax_rate IS NULL THEN 'unknown' ELSE 'rate' END";
            $rate = 'CASE WHEN lines.id IS NULL THEN bills.tax_rate WHEN lines.is_tax_exempt = 1 THEN NULL ELSE lines.tax_rate END';
            $value = 'CASE WHEN lines.id IS NULL THEN bills.subtotal ELSE lines.subtotal END';
            $tax = 'CASE WHEN lines.id IS NULL THEN bills.tax_amount ELSE lines.tax_amount END';
        }
        $taxByRate = $rateQuery->selectRaw("
                {$kind} AS evidence_kind, {$rate} AS tax_rate,
                COUNT(DISTINCT CASE WHEN bills.sale_flag = 1 THEN bills.id END) AS count,
                COUNT(DISTINCT CASE WHEN bills.return_flag = 1 THEN bills.id END) AS return_count,
                COALESCE(SUM(bills.bill_sign * ({$value})), 0) AS sales_total,
                COALESCE(SUM(bills.bill_sign * ({$tax})), 0) AS tax_total
            ")
            ->groupByRaw("{$kind}, {$rate}")
            ->orderBy('evidence_kind')->orderBy('tax_rate')->get();
        foreach ($taxByRate as $row) {
            $row->rate_label = match ($row->evidence_kind) {
                'exempt' => 'Exempt',
                'unknown' => 'Unknown',
                'header' => $row->tax_rate === null ? 'Unknown (header only)' : number_format((float) $row->tax_rate, 2).'% (header only)',
                default => number_format((float) $row->tax_rate, 2).'%',
            };
            $row->gross_total = round((float) $row->sales_total + (float) $row->tax_total, 2);
        }
        $monthlyTax->rate_gross_total = round($taxByRate->sum('gross_total'), 2);
        $monthlyTax->unallocated_adjustment = round((float) $monthlyTax->billed_total
            - ($monthlyTax->rate_gross_total + (float) $monthlyTax->total_pos_fee
                - (float) $monthlyTax->cart_discount - (float) $monthlyTax->loyalty_discount), 2);

        return [$company, $monthlyTax, $fbrStats, $taxByRate, $billTypeFilter, $typeReady, $reportPeriod];
    }

    /**
     * CSV export of the FBR tax report (Task 698 — PRA parity).
     * Same shared data source as the screen, so figures always match exactly.
     */
    public function exportTaxReportCsv(Request $request)
    {
        if ($resp = $this->fbrPlanGate('reports_enabled')) {
            return $resp;
        }
        $filename = 'NestPOS_FBR_Tax_Report_' . now()->format('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($request) {
            $file = fopen('php://output', 'w');
            try {
                fwrite($file, "\xEF\xBB\xBF");
                \App\Services\PosFinancialHistory::consistentReportRead(function () use ($request, $file) {
                    foreach ($this->fbrTaxSummaryExportRows($request) as $row) {
                        if (fputcsv($file, $row, ',', '"', '') === false) throw new \RuntimeException('Cannot write complete FBR tax summary.');
                    }
                });
            } finally {
                fclose($file);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Exact same signed tax summary rows as the normal CSV, with workbook number cells on demand. */
    public function fbrTaxSummaryExportRows(Request $request, bool $typed = false, ?FbrReportArchiveScope $archiveScope = null): \Generator
    {
        [, $monthlyTax, $fbrStats, $taxByRate, $billTypeFilter, $billTypeReady, $reportPeriod] =
            $this->fbrTaxReportData($request, $archiveScope);
        $returnsOnly = $billTypeFilter === 'returns';
        $money = static fn ($amount) => $typed ? round((float) $amount, 2) : number_format($amount, 2, '.', '');

        $billTypeLabel = match ($billTypeFilter) {
            'sales' => 'Sales Only',
            'returns' => 'Credit Notes Only — refunded amounts',
            default => 'All Bills',
        };

        yield ['FBR POS Tax Report — ' . $reportPeriod['from'] . ' to ' . $reportPeriod['to']];
        yield ['Generated', now()->format('d/m/Y H:i')];
        if ($billTypeReady) {
            yield ['Bill Type', $billTypeLabel];
        }
        yield [];

        yield ['PERIOD SUMMARY' . ($returnsOnly ? ' (Credit Notes Only — refunded amounts)' : '')];
        yield ['Total Sales excl. Tax (PKR)', $money($monthlyTax->total_sales ?? 0)];
        yield ['Total Tax Collected (PKR)', $money($monthlyTax->total_tax ?? 0)];
        yield ['FBR POS Fee Collected (PKR)', $money($monthlyTax->total_pos_fee ?? 0)];
        yield ['Value plus tax before bill adjustments (PKR)', $money($monthlyTax->rate_gross_total)];
        yield ['Cart discounts (PKR)', $money($monthlyTax->cart_discount)];
        yield ['Loyalty redemption (PKR)', $money($monthlyTax->loyalty_discount)];
        yield ['Unallocated bill difference (PKR)', $money($monthlyTax->unallocated_adjustment)];
        yield ['Bill Total (PKR)', $money($monthlyTax->billed_total ?? 0)];
        yield ['Total Invoices', (int) ($monthlyTax->invoice_count ?? 0)];
        if ($billTypeReady) {
            yield ['Credit Notes (count)', (int) ($monthlyTax->return_count ?? 0)];
            yield ['Credit Notes Refunded (PKR)', $money($monthlyTax->return_amount ?? 0)];
            yield ['Credit Notes Tax Reversed (PKR)', $money($monthlyTax->return_tax ?? 0)];
        }
        yield [];

        yield ['FBR SUBMISSION STATUS'];
        yield ['Submitted', (int) ($fbrStats->submitted ?? 0)];
        yield ['Pending', (int) ($fbrStats->pending ?? 0)];
        yield ['Failed', (int) ($fbrStats->failed ?? 0)];
        yield ['Local (Offline)', (int) ($fbrStats->local_count ?? 0)];
        yield [];

        yield ['TAX BREAKDOWN BY RATE'];
        yield ['Tax rate / evidence', 'Invoices in bucket', 'Sales (PKR)', 'Tax (PKR)', 'Value + Tax (PKR)'];
        foreach ($taxByRate as $rate) {
            yield [
                $rate->rate_label,
                (int) $rate->count,
                $money($rate->sales_total),
                $money($rate->tax_total),
                $money($rate->gross_total),
            ];
        }

    }

    /**
     * PDF export of the FBR tax report (Task 698 — PRA parity).
     * Same shared data source as the screen, so figures always match exactly.
     */
    public function exportTaxReportPdf(Request $request)
    {
        if ($resp = $this->fbrPlanGate('reports_enabled')) {
            return $resp;
        }
        [$company, $monthlyTax, $fbrStats, $taxByRate, $billTypeFilter, $billTypeReady, $reportPeriod] =
            \App\Services\PosFinancialHistory::consistentReportRead(fn () => $this->fbrTaxReportData($request));

        $filename = 'NestPOS_FBR_Tax_Report_' . now()->format('Ymd_His') . '.pdf';

        return $this->renderReportPdf(
            'fbr-pos.tax-report-pdf',
            compact('company', 'monthlyTax', 'fbrStats', 'taxByRate', 'billTypeFilter', 'billTypeReady', 'reportPeriod'),
            $filename
        );
    }

    public function businessProfile(Request $request)
    {
        // Task 579: ADMIN-ONLY (FBR twin of the POS PosAdminOnly route group).
        // Business Profile now edits the company CNIC — a LOGIN identifier —
        // so a cashier must never reach this page's GET or POST.
        $gateUser = Auth::guard('fbrpos')->user();
        if (!$gateUser || !$gateUser->isPosAdmin()) {
            abort(403);
        }

        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'address' => 'nullable|string|max:500',
                'phone' => 'nullable|string|max:20',
                'email' => 'nullable|email|max:255',
                'ntn' => 'nullable|string|max:20',
                // Task 579: owner-facing CNIC — same rules the login router
                // understands (13 digits, dash-tolerant, globally unique).
                'cnic' => \App\Services\LoginIdentifierResolver::cnicRules($company->id, 'fbrpos'),
                'print_paper_size' => 'nullable|in:thermal,thermal58,a4',
                'receipt_align_center' => 'nullable|in:0,1',
                'receipt_left_margin_mm' => 'nullable|integer|min:0|max:30',
                'receipt_footer_note' => 'nullable|string|max:255',
                'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
                'remove_logo' => 'nullable|boolean',
            ], \App\Services\LoginIdentifierResolver::cnicMessages());

            // Handle logo upload / removal
            if ($request->boolean('remove_logo') && $company->logo_path) {
                \Storage::disk('public')->delete($company->logo_path);
                $company->logo_path = null;
            }
            if ($request->hasFile('logo')) {
                if ($company->logo_path) {
                    \Storage::disk('public')->delete($company->logo_path);
                }
                $company->logo_path = $request->file('logo')->store('company-logos', 'public');
            }

            // Receipt Display toggles (owner, 22 Jul 2026): stored under the
            // 'fbrpos' key of invoice_display_prefs — same generic set the PRA
            // receipt-settings page uses ('pos'/'pos_local' keys untouched).
            // Task 769: merge-preserve keys owned by other pages (show_verify_line
            // lives on receipt-settings) — a wholesale rewrite here would erase them.
            // Stale-form guard (Task 1393 — same shape as the PRA Receipt Settings
            // page, Task 1377). This block is a WHOLESALE rewrite driven by checkbox
            // presence, so a POST from an outdated copy of this page silently switched
            // OFF every receipt line the copy did not carry. Unchecked checkboxes send
            // nothing, so a stale form and a form with everything unticked look
            // identical on the wire — only the marker can tell them apart. The block is
            // rewritten when THIS request carries it: the hidden marker (freshly
            // rendered form) or any of the block's own fields (scripted and legacy
            // POSTs keep working). Otherwise the stored block is left as it is.
            $rdPresent = $request->has('rd_present') || $request->hasAny([
                'rd_show_address', 'rd_show_ntn', 'rd_show_phone',
                'rd_show_cashier', 'rd_show_footer',
            ]);
            if ($rdPresent) {
                // Merged onto the FRESH row under a lock (Company::mergeJsonColumn) so
                // a concurrent receipt-settings save (pos_style / fbrpos verify line)
                // is never overwritten by this request's stale snapshot.
                $company->mergeJsonColumn('invoice_display_prefs', function (array $prefs) use ($request): array {
                    $fbrExisting = is_array($prefs['fbrpos'] ?? null) ? $prefs['fbrpos'] : [];
                    $prefs['fbrpos'] = array_merge($fbrExisting, [
                        'show_address' => $request->has('rd_show_address'),
                        'show_ntn' => $request->has('rd_show_ntn'),
                        'show_mobile' => $request->has('rd_show_phone'),
                        'show_cashier' => $request->has('rd_show_cashier'),
                        'show_footer' => $request->has('rd_show_footer'),
                    ]);
                    return $prefs;
                });
            }

            // Print position (Task 828, Aug 2026): receipt_* columns are now the
            // dedicated FBR receipt position — decoupled from KOT (kot_*) columns.
            // hasColumn guards = prod self-heal parity (columns added Aug 14 2026).
            // Task 1393: these two ride the same receipt panel, but a select/number
            // input always submits a value — so their absence is unambiguous proof the
            // form never carried them. filled() keeps a stale POST from re-centering
            // the receipt or resetting the margin to 0 (mirrors rp_align_center on the
            // PRA receipt-settings page).
            if ($request->filled('receipt_align_center')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'receipt_align_center')) {
                $company->receipt_align_center = (bool) $request->input('receipt_align_center');
            }
            if ($request->filled('receipt_left_margin_mm')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'receipt_left_margin_mm')) {
                $company->receipt_left_margin_mm = max(0, min(30, (int) $request->input('receipt_left_margin_mm', 0)));
            }

            $company->fill([
                'name' => $validated['name'],
                'address' => $validated['address'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'ntn' => $validated['ntn'] ?? null,
                'print_paper_size' => $validated['print_paper_size'] ?? 'thermal',
                // Task 828: receipt_align_center / receipt_left_margin_mm are written
                // via the hasColumn guard blocks above — omitting here keeps the
                // fill() safe when the columns are absent (e.g. SQLite test schema
                // that hasn't run the Aug-14 migration yet).
                'receipt_footer_note' => $validated['receipt_footer_note'] ?? null,
            ]);

            // Task 579: owner-facing CNIC — stored as plain digits (login
            // compares the digit form). hasColumn = PROD schema-drift guard.
            if ($request->has('cnic') && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'cnic')) {
                $company->cnic = \App\Services\LoginIdentifierResolver::normalizeCnic($validated['cnic'] ?? null);
            }

            $company->save();

            return redirect()->route('fbrpos.business-profile')->with('success', __('pos.business_profile_updated'));
        }

        return view('fbr-pos.business-profile', compact('company'));
    }

    public function myProfile(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'email' => ['required', 'email', 'max:255', \App\Support\IdentityScope::uniqueEmail('fbrpos', $user->id)],
                'phone' => 'nullable|string|max:20',
                // Task 529: shared rules — no spaces/@, no identifier-shaped
                // digits (login routers would divert those to phone/NTN/CNIC).
                'username' => \App\Services\LoginIdentifierResolver::usernameRules($user->id, 'fbrpos'),
                'current_password' => 'nullable|required_with:new_password',
                'new_password' => 'nullable|min:8|confirmed',
            ], \App\Services\LoginIdentifierResolver::usernameMessages());

            $user->name = $validated['name'];
            $user->email = $validated['email'];
            $user->phone = $validated['phone'] ?? $user->phone;
            $user->username = $validated['username'] ?? $user->username;

            if (!empty($validated['current_password'])) {
                if (!\Hash::check($validated['current_password'], $user->password)) {
                    return back()->withErrors(['current_password' => __('pos.current_password_incorrect')]);
                }
                $user->password = \Hash::make($validated['new_password']);
            }

            $user->save();
            return redirect()->route('fbrpos.my-profile')->with('success', __('pos.profile_updated_success'));
        }

        return view('fbr-pos.my-profile', compact('user'));
    }

    public function downloadPdf($id)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $transaction = FbrPosTransaction::where('company_id', $companyId)
            ->with(['items', 'creator'])
            ->findOrFail($id);

        // Task 260: locale 'ur' → mPDF (Arabic OTL shaping). en/rur → DomPDF unchanged.
        if (app()->getLocale() === \App\Support\PosLocale::URDU_SCRIPT) {
            try {
                return \App\Support\MpdfRenderer::render(
                    'fbr-pos.invoice-pdf',
                    compact('transaction', 'company'),
                    'a4',
                    "FBR-POS-Invoice-{$transaction->invoice_number}.pdf",
                    false
                );
            } catch (\Throwable $e) {
                \Log::warning('mPDF render failed for FBR downloadPdf, falling back to DomPDF Roman Urdu: ' . $e->getMessage());
            }
        }

        \App\Support\PosLocale::applyPdfSafeLocale(); // DomPDF can't shape Urdu script — PDF falls back to Roman Urdu

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('fbr-pos.invoice-pdf', compact('transaction', 'company'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->download("FBR-POS-Invoice-{$transaction->invoice_number}.pdf");
    }

    public function previewPdf($id)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $transaction = FbrPosTransaction::where('company_id', $companyId)
            ->with(['items', 'creator'])
            ->findOrFail($id);

        // Task 260: locale 'ur' → mPDF (Arabic OTL shaping). en/rur → DomPDF unchanged.
        if (app()->getLocale() === \App\Support\PosLocale::URDU_SCRIPT) {
            try {
                return \App\Support\MpdfRenderer::render(
                    'fbr-pos.invoice-pdf',
                    compact('transaction', 'company'),
                    'a4',
                    "FBR-POS-Invoice-{$transaction->invoice_number}.pdf",
                    true
                );
            } catch (\Throwable $e) {
                \Log::warning('mPDF render failed for FBR previewPdf, falling back to DomPDF Roman Urdu: ' . $e->getMessage());
            }
        }

        \App\Support\PosLocale::applyPdfSafeLocale(); // DomPDF can't shape Urdu script — PDF falls back to Roman Urdu

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('fbr-pos.invoice-pdf', compact('transaction', 'company'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream("FBR-POS-Invoice-{$transaction->invoice_number}.pdf");
    }

    public function dayCloseReport(Request $request)
    {
        if (Company::find(app('currentCompanyId'))?->isSchoolFeePilot()) {
            return app(FbrPosSchoolFeeController::class)->dayClose($request);
        }
        if (Company::find(app('currentCompanyId'))?->isHospitalCollectionPilot()) {
            return app(FbrPosHospitalController::class)->dayClose($request);
        }
        // Owner rule (5 Aug 2026, mirrored from PRA): Day Close is admin/manager
        // work by DEFAULT. A cashier reaches it only when the company switch or
        // a Team Custom Access tick re-opens it — dayCloseAllowed = single
        // verdict shared with the nav and dashboard links.
        $dayCloseUser = Auth::guard('fbrpos')->user();
        if ($dayCloseUser && !\App\Services\PosAccessService::dayCloseAllowed($dayCloseUser)) {
            return redirect()->route('fbrpos.dashboard')->with('error', __('pos.custom_access_denied'));
        }
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $date = $request->get('date', today()->format('Y-m-d'));

        $existingReport = FbrDayCloseReport::where('company_id', $companyId)
            ->where('report_date', $date)
            ->first();

        // Task 492: a trading day = its business_date bucket, so a 1 AM sale
        // closes with yesterday's day, not today's.
        $transactions = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn ($q) => $this->whereBizDate($q, $date))
            ->with('creator')
            ->orderBy('created_at')
            ->get();

        // Return / credit-note netting (Task 607): the preview nets returns
        // exactly like the stored Z-report (performDayClose) so the page, PDF
        // and thermal never disagree. Counts + serial range stay SALES-only.
        [$dcSaleRows, $dcReturnRows] = $this->splitFbrSaleReturnRows($transactions);

        $stats = (object) [
            'total_invoices' => $dcSaleRows->count(),
            'fbr_invoices' => $dcSaleRows->where('fbr_status', 'submitted')->count(),
            'local_invoices' => $dcSaleRows->where('fbr_status', 'local')->count(),
            'failed_invoices' => $dcSaleRows->whereIn('fbr_status', ['failed', 'pending'])->count(),
            'gross_sales' => $dcSaleRows->sum('subtotal') - $dcReturnRows->sum('subtotal'),
            'total_discount' => $dcSaleRows->sum('discount_amount') - $dcReturnRows->sum('discount_amount'),
            'net_sales' => ($dcSaleRows->sum('subtotal') - $dcReturnRows->sum('subtotal'))
                - ($dcSaleRows->sum('discount_amount') - $dcReturnRows->sum('discount_amount')),
            'total_tax' => $dcSaleRows->sum('tax_amount') - $dcReturnRows->sum('tax_amount'),
            'total_fbr_fee' => $dcSaleRows->sum('fbr_service_charge') - $dcReturnRows->sum('fbr_service_charge'),
            'total_amount' => $dcSaleRows->sum('total_amount') - $dcReturnRows->sum('total_amount'),
            // Refunds net their own bucket (cash refund reduces drawer cash).
            'cash_amount' => $this->fbrBucketNet($dcSaleRows, $dcReturnRows, 'cash'),
            'card_amount' => $this->fbrBucketNet($dcSaleRows, $dcReturnRows, 'card'),
            'udhaar_amount' => $this->fbrBucketNet($dcSaleRows, $dcReturnRows, 'udhaar'),
            'other_amount' => $this->fbrBucketNet($dcSaleRows, $dcReturnRows, 'other'),
            'first_invoice' => $dcSaleRows->first(),
            'last_invoice' => $dcSaleRows->last(),
            // Returns detail line for the page/PDF/thermal.
            'returns_count' => $dcReturnRows->count(),
            'returns_amount' => round((float) $dcReturnRows->sum('total_amount'), 2),
        ];

        // Cashier figures are SIGNED (Task 607): refunds net revenue/tax;
        // counts stay sales-only. Shared with the A4 PDF + thermal Z-report.
        $cashierBreakdown = $this->fbrCashierBreakdown($transactions);

        $previousReports = FbrDayCloseReport::where('company_id', $companyId)
            ->orderBy('report_date', 'desc')
            ->limit(10)
            ->get();

        $analytics = $this->buildFbrDayCloseAnalytics($companyId, $date, $transactions);

        // 'Khud Final' policy preview (Task mirror of PRA UX, Aug 2026): when the
        // company opted into auto-finalize, count exactly the bills the day-close
        // sweep (finalizeFbrProvisionalsAtDayClose) will flip — same filters incl.
        // the MONTH GATE (previous-month locals are carried, never finalized).
        $pendingAutoFinal = 0;
        if (!$existingReport && ($company->pos_dayclose_provisional_action ?? null) === 'finalize') {
            $pendingAutoFinal = FbrPosTransaction::where('company_id', $companyId)
                ->tap(fn ($q) => $this->whereBizDate($q, $date, '<='))
                ->where('created_at', '>=', now()->startOfMonth())
                ->where('invoice_mode', 'local')
                ->where('fbr_status', 'local')
                ->count();
        }

        // Stranded-day banner (Task 479 — FBR mirror of PRA Task 455): prior
        // days never closed, EXCLUDING the day currently being viewed (no
        // self-referential "close this day" nag on its own page).
        $unclosedPriorDays = $this->unclosedPriorBusinessDays($companyId, $date);

        // Delivery Riders (Task 541 — FBR mirror of the PRA Jul 2026 section):
        // live rider cash figures for the recon preview (unsettled rider cash
        // is OUT of the drawer; earlier-day settlements are IN).
        $riderFigures = $this->buildFbrRiderDayFigures($companyId, $date);

        // Pending checklist (Task 676 — FBR mirror of PRA Task 661, ZFC):
        // undispatched delivery bills HARD-BLOCK the close; rider unsettled
        // cash is a WARNING only (khata legitimately carries).
        $pendingDeliveries = $this->undispatchedDeliverySummary($companyId, $company, $date);

        // Pending local (provisional) bills of the day — checklist row +
        // per-close override visibility. Triple filter = FBR provisional
        // definition (completed + local + local).
        $pendingLocal = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn ($q) => $this->whereBizDate($q, $date, '<='))
            ->where('status', 'completed')
            ->where('invoice_mode', 'local')
            ->where('fbr_status', 'local')
            ->selectRaw('COUNT(*) as c, COALESCE(SUM(total_amount),0) as amt')
            ->first();
        $pendingLocalCount = (int) ($pendingLocal->c ?? 0);
        $pendingLocalAmount = (float) ($pendingLocal->amt ?? 0);

        // Bill-by-bill decision list (Task 687 — FBR mirror of PRA Task 677):
        // every pending provisional the wash will touch, so the admin can pick
        // finalize / keep-local / delete PER BILL. FBR set = provisionals only
        // (no final_local kind — reporting-OFF finals are fbr+NULL, untouched).
        // Khata flag (rider cash still out) disables delete in the UI; the
        // server guard in performDayClose is the authority. Schema-guarded.
        $washBills = collect();
        if (!$existingReport && $pendingLocalCount > 0) {
            $riderReady = \Schema::hasColumn('fbr_pos_transactions', 'rider_id');
            $washBills = FbrPosTransaction::where('company_id', $companyId)
                ->tap(fn ($q) => $this->whereBizDate($q, $date, '<='))
                ->where('status', 'completed')
                ->where('invoice_mode', 'local')
                ->where('fbr_status', 'local')
                ->orderBy($this->hasBizDate() ? 'business_date' : 'created_at')
                ->orderBy('id')
                ->get()
                ->map(fn ($t) => (object) [
                    'id' => (int) $t->id,
                    'invoice_number' => $t->invoice_number,
                    'customer_name' => $t->customer_name ?? null,
                    'total_amount' => (float) $t->total_amount,
                    'business_date' => $t->business_date ?? optional($t->created_at)->toDateString(),
                    'khata' => $riderReady
                        && $t->rider_id
                        && ($t->payment_method ?? null) === 'cash'
                        && !$t->rider_settlement_id
                        && ($t->delivery_status ?? null) !== 'returned',
                ])
                ->values();
        }

        // Parked bills (owner, 23 Aug 2026): held carts are not sales, so they
        // stay out of the figures — this is only a reminder that they exist.
        $parkedBills = \App\Services\PosParkedBills::count(\App\Services\PosParkedBills::FBR_TABLE, $companyId);

        return view('fbr-pos.day-close', compact('parkedBills', 'company', 'date', 'stats', 'existingReport', 'cashierBreakdown', 'previousReports', 'transactions', 'analytics', 'pendingAutoFinal', 'unclosedPriorDays', 'riderFigures', 'pendingDeliveries', 'pendingLocalCount', 'pendingLocalAmount', 'washBills'));
    }

    /**
     * Does fbr_pos_transactions have the business_date column yet? Guarded so
     * a tar-deploy window before `migrate --force` falls back to created_at
     * dates instead of 500ing (same convention as the PRA side).
     */
    private function hasBizDate(): bool
    {
        // No static cache: it would leak across the sqlite test suites (each
        // rebuilds a different schema in-process). hasColumn is cheap.
        try {
            return \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'business_date');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Current open TRADING day for an FBR company (PosBusinessDay cutoff rule). */
    private function fbrBizToday(int $companyId): string
    {
        return \App\Services\PosBusinessDay::currentFbr($companyId);
    }

    /**
     * Scope a query to one/ranged business date(s) — business_date when the
     * column exists, DATE(created_at) fallback pre-migration. Shop-facing
     * grouping ONLY: FBR / tax reporting must keep filtering on created_at.
     */
    private function whereBizDate($q, string $date, string $op = '=')
    {
        return $this->hasBizDate()
            ? $q->where('business_date', $op, $date)
            : $q->whereDate('created_at', $op, $date);
    }

    /** SQL expression for the business-date bucket (grouping / select). */
    private function bizDateExpr(): string
    {
        return $this->hasBizDate() ? 'business_date' : 'DATE(created_at)';
    }

    /**
     * Return / credit-note netting expressions (Task 591 — FBR mirror of PRA
     * Tasks 570/578): [signExpr, saleRowExpr]. Money sums multiply by signExpr
     * (returns subtract, amounts are stored POSITIVE on return rows); bill
     * counts SUM saleRowExpr (a credit note is not a bill). Schema-guarded for
     * prod drift — pre-migration boxes fall back to the old unsigned sums.
     */
    private function fbrReturnNettingExprs(): array
    {
        $ready = false;
        try {
            $ready = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type');
        } catch (\Throwable $e) {
            $ready = false;
        }

        return $ready
            ? ["CASE WHEN transaction_type = 'return' THEN -1 ELSE 1 END",
               "CASE WHEN transaction_type = 'return' THEN 0 ELSE 1 END"]
            : ['1', '1'];
    }

    /**
     * Split a loaded day's transactions into [saleRows, returnRows] for the
     * day-close netting (Task 607 — FBR mirror of the PRA Task 570 split).
     * Schema-guarded: pre-migration boxes treat every row as a sale.
     */
    private function splitFbrSaleReturnRows($transactions): array
    {
        $ready = false;
        try {
            $ready = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'transaction_type');
        } catch (\Throwable $e) {
            $ready = false;
        }
        if (!$ready) {
            return [$transactions, collect()];
        }

        return [
            $transactions->reject(fn ($t) => ($t->transaction_type ?? 'sale') === 'return')->values(),
            $transactions->filter(fn ($t) => ($t->transaction_type ?? 'sale') === 'return')->values(),
        ];
    }

    /**
     * Per-cashier day-close figures — SIGNED revenue/tax (refunds subtract),
     * SALES-only counts (Task 607). Single source shared by the day-close
     * page, the A4 PDF and the 80mm thermal Z-report so they never disagree.
     */
    /**
     * Shared payment-bucket classifier for day-close figures (Task 607).
     * 'cash' | 'card' (all stored card aliases) | 'udhaar' | 'other'.
     * Sales pay with 'credit' for udhaar; the return flow refunds onto the
     * ledger with 'khata' — BOTH must land in the udhaar bucket or a khata
     * refund silently inflates "Other" and misses the udhaar netting.
     */
    private function fbrPayBucket(?string $method): string
    {
        return match ($method) {
            'cash' => 'cash',
            'card', 'debit_card', 'credit_card' => 'card',
            'credit', 'khata' => 'udhaar',
            default => 'other',
        };
    }

    /** Signed (sale − return) total_amount for one payment bucket. */
    private function fbrBucketNet($saleRows, $returnRows, string $bucket): float
    {
        $sum = fn ($rows) => (float) $rows
            ->filter(fn ($t) => $this->fbrPayBucket($t->payment_method) === $bucket)
            ->sum('total_amount');
        return $sum($saleRows) - $sum($returnRows);
    }

    /**
     * Render-time udhaar figures for the PDF / thermal Z-report:
     * [$displayUdhaar, $displayOther].
     *
     * New rows store a SIGNED udhaar_amount (credit refunds net it — may be
     * negative) which is trusted verbatim whenever it is non-zero. Old
     * pre-column / zero rows fall back to a SIGNED derivation from the day's
     * transactions (credit sales minus credit returns, Task 607); only the
     * legacy POSITIVE portion was ever baked into other_amount, so only that
     * portion is subtracted back out for display.
     */
    private function fbrUdhaarDisplay($report, $transactions): array
    {
        [$uSaleRows, $uReturnRows] = $this->splitFbrSaleReturnRows($transactions);
        $derivedUdhaar = $this->fbrBucketNet($uSaleRows, $uReturnRows, 'udhaar');

        $hasUdhaarColumn = \Illuminate\Support\Facades\Schema::hasColumn('fbr_day_close_reports', 'udhaar_amount');
        $storedUdhaar = $hasUdhaarColumn ? (float) $report->udhaar_amount : 0.0;

        if ($hasUdhaarColumn && $storedUdhaar != 0.0) {
            return [$storedUdhaar, (float) $report->other_amount];
        }

        return [
            $derivedUdhaar,
            max(0.0, (float) $report->other_amount - max(0.0, $derivedUdhaar)),
        ];
    }

    private function fbrCashierBreakdown($transactions)
    {
        return $transactions->groupBy(fn ($t) => $t->creator ? $t->creator->name : 'Unknown')->map(function ($group) {
            $sign = fn ($t) => ($t->transaction_type ?? 'sale') === 'return' ? -1 : 1;
            return (object) [
                'count' => $group->filter(fn ($t) => ($t->transaction_type ?? 'sale') !== 'return')->count(),
                'revenue' => $group->sum(fn ($t) => $sign($t) * (float) $t->total_amount),
                'tax' => $group->sum(fn ($t) => $sign($t) * (float) $t->tax_amount),
            ];
        });
    }

    /**
     * Stranded-day detection (Task 479 — FBR mirror of PosController::
     * unclosedPriorBusinessDays): prior TRADING days that have bills but NO
     * FbrDayCloseReport row. Task 492: keyed on real business_date (created_at
     * date on pre-migration schemas), with "prior" = before the current open
     * trading day — this replaces the Task 489 calendar-day + pre-cutoff grace
     * heuristic: a 1 AM bill now CARRIES yesterday's business_date, so an
     * open late-night yesterday is simply "today" and never flagged.
     * Returns an ascending collection of Y-m-d strings (max 30 days back).
     */
    private function unclosedPriorBusinessDays(int $companyId, ?string $excludeDate = null, bool $oldestFirst = false)
    {
        $bizToday = $this->fbrBizToday($companyId);
        // Closed dates FIRST, excluded inside the query (Task 519 — same fix
        // as PRA Task 516): the old shape limited to the newest 30 dates
        // BEFORE dropping closed ones, so once a 30-date page was all closed,
        // remaining still-open days became invisible — the bulk close could
        // never finish a 31+ day backlog. Normalized in PHP (no whereIn on
        // report_date — drivers that store DATE with a time part would miss
        // every match); a company has few report rows.
        $closedDates = FbrDayCloseReport::where('company_id', $companyId)
            ->pluck('report_date')
            ->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString());
        $priorDates = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn ($q) => $this->whereBizDate($q, $bizToday, '<'))
            ->selectRaw($this->bizDateExpr() . ' as d')
            ->when($closedDates->isNotEmpty(),
                fn ($q) => $q->whereNotIn(\DB::raw($this->bizDateExpr()), $closedDates->all()))
            ->groupBy('d')
            // oldestFirst (Task 519 bulk close): page from the OLDEST open day so
            // chronological closing never skips days beyond the 30-row window.
            ->orderBy('d', $oldestFirst ? 'asc' : 'desc')
            ->limit(30)
            ->pluck('d')
            ->map(fn ($d) => (string) $d);

        return $priorDates
            ->reject(fn ($d) => $closedDates->contains($d) || $d === $excludeDate)
            ->sort()
            ->values();
    }

    /**
     * Comprehensive day-close analytics (owner request Jul 2026 — FBR mirror of
     * the PRA version) shared by the day-close page, A4 PDF and 80mm thermal
     * Z-report: top products, hourly breakdown, FBR submission health, discount
     * summary, averages and yesterday / last-week comparisons. Pure read.
     * NOTE: `products` table has NO category column, so the FBR side reports a
     * product breakdown instead of a category breakdown.
     */
    private function buildFbrDayCloseAnalytics(int $companyId, string $date, $transactions): object
    {
        // Return / credit-note netting (Task 607): analytics follow the SAME
        // signed / sales-only convention as the report totals — return item
        // lines net product figures, hourly revenue is signed, counts are
        // sales-only, averages divide signed revenue by sale count.
        [$anSaleRows, $anReturnRows] = $this->splitFbrSaleReturnRows($transactions);
        $returnIds = $anReturnRows->pluck('id')->flip();
        $rowSign = fn ($t) => $returnIds->has($t->id) ? -1 : 1;
        $itemSign = fn ($it) => $returnIds->has($it->transaction_id) ? -1 : 1;

        $ids = $transactions->pluck('id')->all();

        $items = empty($ids) ? collect() : FbrPosTransactionItem::whereIn('transaction_id', $ids)
            ->get(['transaction_id', 'product_id', 'item_name', 'quantity', 'subtotal', 'tax_amount', 'item_discount', 'promotion_discount']);

        $itemRevenueTotal = (float) $items->sum(fn ($it) => $itemSign($it) * (float) $it->subtotal);
        $topProducts = $items->groupBy('item_name')->map(function ($g) use ($itemRevenueTotal, $itemSign) {
            $revenue = (float) $g->sum(fn ($it) => $itemSign($it) * (float) $it->subtotal);
            return (object) [
                'qty' => (float) $g->sum(fn ($it) => $itemSign($it) * (float) $it->quantity),
                'revenue' => $revenue,
                'tax' => (float) $g->sum(fn ($it) => $itemSign($it) * (float) $it->tax_amount),
                'share' => $itemRevenueTotal > 0 ? round($revenue / $itemRevenueTotal * 100, 1) : 0,
            ];
        })->sortByDesc('revenue')->take(10);

        // Hourly sales — full 24-slot map so the chart x-axis stays stable.
        // Revenue SIGNED (a refund dents its hour), counts sales-only.
        $hourly = [];
        for ($h = 0; $h < 24; $h++) {
            $hourly[$h] = (object) ['count' => 0, 'revenue' => 0.0];
        }
        foreach ($transactions as $t) {
            if (!$t->created_at) {
                continue;
            }
            $h = (int) $t->created_at->format('G');
            if ($rowSign($t) > 0) {
                $hourly[$h]->count++;
            }
            $hourly[$h]->revenue += $rowSign($t) * (float) $t->total_amount;
        }

        // FBR submission health — every pipeline state at a glance.
        // SALES-only: a submitted credit note is not a submitted bill (it
        // would contradict the sales-only invoice counts on the same report).
        $fbrHealth = (object) [
            'submitted' => $anSaleRows->where('fbr_status', 'submitted')->count(),
            'pending' => $anSaleRows->where('fbr_status', 'pending')->count(),
            'failed' => $anSaleRows->where('fbr_status', 'failed')->count(),
            'local' => $anSaleRows->where('fbr_status', 'local')->count(),
        ];

        // Discounts: sale-side counts, SIGNED totals (returned discount share
        // leaves the day's discount figure — mirrors the report totals).
        $discountBills = $anSaleRows->filter(fn ($t) => (float) $t->discount_amount > 0);
        $itemDiscountTotal = (float) $items->sum(fn ($it) => $itemSign($it) * ((float) $it->item_discount + (float) $it->promotion_discount));
        $billDiscountTotal = (float) $discountBills->sum('discount_amount')
            - (float) $anReturnRows->sum('discount_amount');
        $discounts = (object) [
            'bill_count' => $discountBills->count(),
            'bill_total' => $billDiscountTotal,
            'item_total' => $itemDiscountTotal,
            'total' => $billDiscountTotal + $itemDiscountTotal,
        ];

        $billCount = $anSaleRows->count();
        $netRevenue = (float) $transactions->sum(fn ($t) => $rowSign($t) * (float) $t->total_amount);
        $avgBill = $billCount > 0 ? $netRevenue / $billCount : 0.0;
        $uniqueCustomers = $anSaleRows
            ->filter(fn ($t) => $t->customer_id || !empty($t->customer_phone) || !empty($t->customer_name))
            ->unique(fn ($t) => $t->customer_id ?: ($t->customer_phone ?: mb_strtolower(trim((string) $t->customer_name))))
            ->count();

        // Yesterday + same-day-last-week comparison — SIGNED (Task 607):
        // returns net the revenue/tax, credit notes never count as invoices.
        [$cmpSignExpr, $cmpSaleRowExpr] = $this->fbrReturnNettingExprs();
        $compareFor = function (string $cmpDate) use ($companyId, $cmpSignExpr, $cmpSaleRowExpr) {
            $row = FbrPosTransaction::where('company_id', $companyId)
                ->tap(fn ($q) => $this->whereBizDate($q, $cmpDate))
                ->selectRaw("COALESCE(SUM({$cmpSaleRowExpr}),0) as cnt, COALESCE(SUM(({$cmpSignExpr}) * total_amount),0) as revenue, COALESCE(SUM(({$cmpSignExpr}) * tax_amount),0) as tax")
                ->first();
            return (object) [
                'date' => $cmpDate,
                'invoices' => (int) ($row->cnt ?? 0),
                'revenue' => (float) ($row->revenue ?? 0),
                'tax' => (float) ($row->tax ?? 0),
            ];
        };
        // Today's side of the comparison must use the SAME signed convention
        // as $compareFor, or the pct would compare gross-today vs netted-prev.
        $todayRevenue = $netRevenue;
        $cmpBillCount = $billCount;
        $pct = function (float $prev, float $cur): ?float {
            return $prev > 0 ? round(($cur - $prev) / $prev * 100, 1) : null;
        };
        $yesterday = $compareFor(\Carbon\Carbon::parse($date)->subDay()->toDateString());
        $lastWeek = $compareFor(\Carbon\Carbon::parse($date)->subDays(7)->toDateString());
        $comparison = (object) [
            'yesterday' => $yesterday,
            'last_week' => $lastWeek,
            'vs_yesterday_revenue_pct' => $pct($yesterday->revenue, $todayRevenue),
            'vs_yesterday_invoices_pct' => $pct((float) $yesterday->invoices, (float) $cmpBillCount),
            'vs_last_week_revenue_pct' => $pct($lastWeek->revenue, $todayRevenue),
            'vs_last_week_invoices_pct' => $pct((float) $lastWeek->invoices, (float) $cmpBillCount),
        ];

        return (object) [
            'top_products' => $topProducts,
            'hourly' => $hourly,
            'fbr_health' => $fbrHealth,
            'discounts' => $discounts,
            'avg_bill' => $avgBill,
            'unique_customers' => $uniqueCustomers,
            'comparison' => $comparison,
        ];
    }

    /**
     * Delivery Riders (Task 541 — FBR mirror of PosController::
     * buildRiderDayFigures): per-day rider figures for the Z-report.
     *
     * cash_out = TODAY's FBR-set cash delivery bills' REMAINING (total −
     *            rider_partial_paid) still unsettled at close — that cash sits
     *            with the rider, NOT in the drawer.
     * cash_in  = settlements received TODAY for EARLIER days' FBR-set cash
     *            bills — HYBRID: allocation entries (panel='fbr', exact rupees)
     *            for Task-525 rows, legacy bill totals for pre-feature
     *            settlements (allocation NULL), never double-counting.
     * Both stay FBR-set (invoice_mode 'fbr'/NULL) for consistency with the
     * stored cash_amount; local provisionals are excluded from both sides.
     * Per-rider rows cover ALL rider bills of the day (operational truth).
     * Schema-guarded — returns inactive on prod mid-deploy.
     */
    private function buildFbrRiderDayFigures(int $companyId, string $date): array
    {
        $empty = ['active' => false, 'riders' => [], 'cash_out' => 0.0, 'cash_in' => 0.0];
        try {
            if (!\Schema::hasTable('pos_riders') || !\Schema::hasColumn('fbr_pos_transactions', 'rider_id')) {
                return $empty;
            }

            $dayBills = FbrPosTransaction::where('company_id', $companyId)
                ->tap(fn ($q) => $this->whereBizDate($q, $date))
                ->whereNotNull('rider_id')
                ->get();

            // rider_settled_at stays on the REAL calendar date (settlement
            // timestamps carry no business date) — same v1 limitation as PRA.
            // Partial settlements (Task 525): allocation-carrying settlement
            // rows contribute cash-in from their entries (exact rupees received
            // today against older bills); the legacy bill-based query stays for
            // pre-feature settlements (no allocation) so the transition day
            // never double-counts.
            $hasAllocation = \Schema::hasColumn('pos_rider_settlements', 'allocation');
            $legacyCashInQ = FbrPosTransaction::where('company_id', $companyId)
                ->whereNotNull('rider_id')
                ->where('payment_method', 'cash')
                ->whereNotNull('rider_settlement_id')
                ->whereDate('rider_settled_at', $date)
                ->tap(fn ($q) => $this->whereBizDate($q, $date, '<'))
                ->where(function ($q) {
                    $q->where('invoice_mode', 'fbr')->orWhereNull('invoice_mode');
                });
            if ($hasAllocation) {
                $legacyCashInQ->whereNotIn('rider_settlement_id', function ($q) use ($companyId) {
                    $q->select('id')->from('pos_rider_settlements')
                        ->where('company_id', $companyId)
                        ->whereNotNull('allocation');
                });
            }
            $cashIn = (float) $legacyCashInQ->sum('total_amount');
            if ($hasAllocation) {
                $allocCashIn = 0.0;
                \App\Models\PosRiderSettlement::where('company_id', $companyId)
                    ->where('panel', 'fbr')
                    ->whereNotNull('allocation')
                    ->whereDate('created_at', $date)
                    ->get()
                    ->each(function ($s) use (&$allocCashIn, $date) {
                        foreach ((array) $s->allocation as $entry) {
                            if (!empty($entry['business_date']) && $entry['business_date'] < $date) {
                                $allocCashIn += (float) ($entry['amount'] ?? 0);
                            }
                        }
                    });
                $cashIn += $allocCashIn;
            }

            if ($dayBills->isEmpty() && $cashIn == 0.0) {
                return $empty;
            }

            $isOpenCash = fn ($t) => $t->payment_method === 'cash'
                && !$t->rider_settlement_id
                && $t->delivery_status !== 'returned';

            // Khata remaining per bill — partial cash already received today is
            // IN the drawer, only the unpaid remainder is out with the rider.
            $hasPartialCol = \Schema::hasColumn('fbr_pos_transactions', 'rider_partial_paid');
            $remainingOf = fn ($t) => (float) $t->total_amount - ($hasPartialCol ? (float) ($t->rider_partial_paid ?? 0) : 0);

            $cashOut = (float) $dayBills
                ->filter(fn ($t) => ($t->invoice_mode === 'fbr' || $t->invoice_mode === null) && $isOpenCash($t))
                ->sum($remainingOf);

            $riderNames = \App\Models\PosRider::where('company_id', $companyId)
                ->whereIn('id', $dayBills->pluck('rider_id')->unique())
                ->pluck('name', 'id');
            $riders = [];
            foreach ($dayBills->groupBy('rider_id') as $rid => $rows) {
                $riders[] = [
                    'name' => $riderNames[$rid] ?? ('Rider #' . $rid),
                    'deliveries' => $rows->count(),
                    'delivered' => $rows->where('delivery_status', 'delivered')->count(),
                    'returned' => $rows->where('delivery_status', 'returned')->count(),
                    'cash_total' => round((float) $rows->filter(fn ($t) => $t->payment_method === 'cash' && $t->delivery_status !== 'returned')->sum('total_amount'), 2),
                    'cash_pending' => round((float) $rows->filter($isOpenCash)->sum($remainingOf), 2),
                ];
            }

            return ['active' => true, 'riders' => $riders, 'cash_out' => round($cashOut, 2), 'cash_in' => round($cashIn, 2)];
        } catch (\Throwable $e) {
            // Rider figures are reporting sugar — never let them break day-close.
            return $empty;
        }
    }

    /**
     * Task 519 (FBR mirror of PRA Task 516): bulk-close ALL stranded prior
     * trading days in one click. Iterates chronologically and calls the SAME
     * performDayClose routine per day — no parallel close path. Empty stranded
     * days get a zero-figure Z-report ($allowEmpty) so they leave the banner.
     */
    /**
     * Undispatched delivery bills for the FBR day-close pending checklist
     * (Task 676 — FBR mirror of PRA Task 661, ZFC waqia): completed delivery
     * bills sitting WITH A RIDER — assigned to him but never dispatched. These
     * HARD-BLOCK the manual close and make the hourly auto-close SKIP the day
     * (skip_alert policy).
     *
     * A company chooses whether a fresh delivery without a rider is treated as
     * shop-delivered (the safe default) or must block close until assigned.
     * The shared setting is honoured by manual, bulk and hourly auto-close.
     *
     * 'dispatched' does NOT block either — the rider has the order; its cash is
     * covered by the khata figures. Rider unsettled cash NEVER blocks (khata
     * legitimately carries to the next day) — warning-only context here.
     * Feature-gated (riders plan gate + Delivery toggle, mirrors
     * FbrPosRiderController::deliveryGate) and schema-guarded: non-rider shops
     * get a zeroed summary and are never blocked by this check.
     * PUBLIC: AutoCloseDayFbrPos calls it for the skip decision.
     */
    public function undispatchedDeliverySummary(int $companyId, ?Company $company, string $date): object
    {
        $empty = (object) ['active' => false, 'count' => 0, 'amount' => 0.0, 'assigned' => 0, 'unassigned' => 0, 'khata_count' => 0, 'khata_amount' => 0.0];
        try {
            if (! \Schema::hasColumn('fbr_pos_transactions', 'rider_id')
                || ! \Schema::hasColumn('fbr_pos_transactions', 'delivery_status')) {
                return $empty;
            }
            $company = $company ?: Company::find($companyId);
            if (! $company
                || ! \App\Services\PosFeatureService::planAllows($company, 'riders_enabled')
                || empty(\App\Services\PosFeatureService::forCompany($company)->delivery)) {
                return $empty;
            }

            $hasBizDate = $this->hasBizDate();
            $hasType = \Schema::hasColumn('fbr_pos_transactions', 'transaction_type');
            $unassignedBlocks = \App\Services\PosDayCloseDeliveryPolicy::unassignedBlocks($company);
            $rows = FbrPosTransaction::where('company_id', $companyId)
                ->where('status', 'completed')
                ->when($hasBizDate,
                    fn ($q) => $q->where('business_date', '<=', $date),
                    fn ($q) => $q->whereDate('created_at', '<=', $date))
                ->when($hasType, fn ($q) => $q->where(function ($w) {
                    $w->whereNull('transaction_type')->orWhere('transaction_type', '!=', 'return');
                }))
                ->where(function ($q) use ($unassignedBlocks) {
                    $q->where(function ($assigned) {
                        $assigned->whereNotNull('rider_id')
                            ->where('delivery_status', 'assigned')
                            ->whereNull('rider_settlement_id');
                    });
                    if ($unassignedBlocks) {
                        $q->orWhere(function ($unassigned) {
                            $unassigned->whereNull('rider_id')
                                ->whereNull('delivery_status')
                                ->whereNull('rider_settlement_id')
                                ->where('order_type', 'delivery');
                        });
                    }
                })
                ->get(['id', 'rider_id', 'total_amount']);

            // Rider unsettled cash khata — warning-only context (whole open
            // khata, same scope as the rider settle path). Own try/catch: a
            // khata-side failure must never zero the BLOCKER count above.
            $khataCount = 0;
            $khataAmount = 0.0;
            try {
                if (\Schema::hasTable('pos_riders')) {
                    $khata = FbrPosTransaction::where('company_id', $companyId)
                        ->whereNotNull('rider_id')
                        ->where('payment_method', 'cash')
                        ->whereNull('rider_settlement_id')
                        ->where(function ($q) {
                            $q->whereNull('delivery_status')->orWhere('delivery_status', '!=', 'returned');
                        })
                        ->selectRaw('COUNT(*) as c, COALESCE(SUM(' . \App\Models\PosRider::remainingExpr('fbr_pos_transactions') . '),0) as amt')
                        ->first();
                    $khataCount = (int) ($khata->c ?? 0);
                    $khataAmount = round((float) ($khata->amt ?? 0), 2);
                }
            } catch (\Throwable $e) {
                // warning-only figures stay zero
            }

            return (object) [
                'active' => true, // delivery feature live — checklist rows render
                'count' => $rows->count(),
                'amount' => round((float) $rows->sum('total_amount'), 2),
                'assigned' => $rows->filter(fn ($t) => $t->rider_id)->count(),
                'unassigned' => $rows->filter(fn ($t) => ! $t->rider_id)->count(),
                'khata_count' => $khataCount,
                'khata_amount' => $khataAmount,
            ];
        } catch (\Throwable $e) {
            // Checklist must never brick day-close on prod schema drift — fail
            // open (empty summary) exactly like the rider figures helper.
            return $empty;
        }
    }

    public function closeAllPriorDays(Request $request)
    {
        abort_if(Company::find(app('currentCompanyId'))?->isSchoolFeePilot(), 422, __('pos.school_close_blocked'));
        abort_if(Company::find(app('currentCompanyId'))?->isHospitalCollectionPilot(), 422, __('pos.hospital_use_collection_desk'));
        // Same authority gate as the single close (owner rule 5 Aug 2026).
        $user = Auth::guard('fbrpos')->user();
        if ($user && !\App\Services\PosAccessService::dayCloseAllowed($user)) {
            return redirect()->route('fbrpos.dashboard')->with('error', __('pos.custom_access_denied'));
        }
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        if ($this->unclosedPriorBusinessDays($companyId)->isEmpty()) {
            return back()->with('success', __('pos.dc_bulk_none_pending'));
        }

        $closed = 0;
        $zeroDays = 0;
        // Task 694: rider-khata delete-guard accumulated din-ba-din as a
        // UNIQUE ID set — guarded bills stay Local (no archive on FBR), so the
        // ≤date wash of every LATER day re-selects the same spared bill; a
        // plain sum would count it once per day. Union of IDs = honest count.
        $riderGuardedIds = [];
        // Task 696: deleted-count accumulated din-ba-din. Deleted bills are
        // GONE from the table, so a later day's ≤date wash can never re-select
        // them — a plain sum is honest here (unlike guarded IDs above).
        $bulkDeleted = 0;
        // Task 684 (FBR mirror of the PRA bulk-close guard, ZFC waqia follow-up):
        // undispatched delivery bills block PER-DAY — the blocker day (and,
        // cumulatively, every later day: the summary is ≤date) is SKIPPED while
        // earlier days still close. Skipped dates remembered so re-passes don't
        // double-count and the flash can say WHY they remain.
        $skippedDel = [];
        // The detector returns at most 30 dates per query — RE-QUERY until the
        // backlog is exhausted so 31+ open days still finish in ONE click.
        // oldestFirst: pages come CHRONOLOGICALLY (oldest day first) so reports
        // number in trading order. Guard caps the loop; each pass must make
        // progress or we bail (never spin).
        for ($pass = 0; $pass < 30; $pass++) {
            $pending = $this->unclosedPriorBusinessDays($companyId, null, true); // oldest 30, ascending
            if ($pending->isEmpty()) {
                break;
            }
            $closedThisPass = 0;
            foreach ($pending as $day) {
                // Task 684: undispatched delivery bills freeze THIS day — skip
                // it, keep closing the rest, log the reason (same authority as
                // the single close / hourly auto-close skip).
                if (isset($skippedDel[$day])) {
                    continue;
                }
                $pendingDel = $this->undispatchedDeliverySummary($companyId, $company, $day);
                if ($pendingDel->count > 0) {
                    $skippedDel[$day] = (int) $pendingDel->count;
                    Log::warning('fbrpos bulk day-close skipped day — undispatched deliveries', [
                        'company_id' => $companyId,
                        'date' => $day,
                        'undispatched' => (int) $pendingDel->count,
                    ]);
                    continue;
                }
                // Task 694: the wash resets the guarded props only when the
                // delete branch actually runs — clear them here so a day that
                // skips the wash can never re-count the previous day's figure.
                $this->lastWashGuarded = 0;
                $this->lastWashGuardedIds = [];
                // Task 696: same per-day reset for the deleted counter — a day
                // that skips the wash must never re-count the previous day's.
                $this->lastWashDeleted = 0;
                $report = $this->performDayClose($companyId, $day, $user?->id, null, null, true);
                if ($report) {
                    $closed++;
                    $closedThisPass++;
                    // Task 694: union this day's guarded IDs before the next
                    // performDayClose resets the prop — set semantics so a
                    // bill re-guarded on later days is still counted ONCE.
                    foreach ($this->lastWashGuardedIds as $gid) {
                        $riderGuardedIds[$gid] = true;
                    }
                    // Task 696: accumulate this day's deleted locals before the
                    // next performDayClose resets the prop.
                    $bulkDeleted += $this->lastWashDeleted;
                    if ((int) ($report->total_invoices ?? 0) === 0) {
                        $zeroDays++;
                    }
                }
            }
            if ($closedThisPass === 0) {
                break;
            }
        }

        $msg = __('pos.dc_bulk_done', ['closed' => $closed, 'zero' => $zeroDays]);
        // Sweep summary (same as the single close): tell the cashier what the
        // 'Khud Final' policy did across the bulk run, if anything.
        $sweep = $this->lastFinalizeSweep;
        if (($sweep['finalized'] ?? 0) > 0) {
            $msg .= __('pos.dayclose_bills_finalized', ['count' => $sweep['finalized']]);
        }
        // Task 696 (parity with the single close + PRA bulk path): local bills
        // deleted by the day-close wash, totalled across the bulk run.
        if ($bulkDeleted > 0) {
            $msg .= __('pos.dayclose_bills_deleted', ['count' => $bulkDeleted]);
        }
        // Task 694 (parity with the single close, Task 690): rider-khata
        // delete-guard — UNIQUE bills picked for delete but spared (kept
        // Local) because rider cash is still unsettled.
        if (!empty($riderGuardedIds)) {
            $msg .= __('pos.dayclose_bills_rider_guarded', ['count' => count($riderGuardedIds)]);
        }
        // Task 684: say WHY skipped days remain — undispatched delivery bills.
        if (!empty($skippedDel)) {
            $msg .= ' ' . __('pos.dc_bulk_skipped_undispatched', [
                'days' => count($skippedDel),
                'count' => array_sum($skippedDel),
            ]);
        }

        // Honest "all": if anything is somehow still pending after the capped
        // passes (900 days) or a stalled pass, say so instead of implying done.
        $remaining = $this->unclosedPriorBusinessDays($companyId, null, true)->count();
        if ($remaining > 0) {
            return redirect()->route('fbrpos.day-close')
                ->with('error', $msg . ' ' . __('pos.dc_bulk_partial', ['remaining' => $remaining]));
        }

        return redirect()->route('fbrpos.day-close')->with('success', $msg);
    }

    public function closeDayReport(Request $request)
    {
        if (Company::find(app('currentCompanyId'))?->isSchoolFeePilot()) {
            return app(FbrPosSchoolFeeController::class)->close($request);
        }
        if (Company::find(app('currentCompanyId'))?->isHospitalCollectionPilot()) {
            return app(FbrPosHospitalController::class)->close($request);
        }
        // Owner rule (5 Aug 2026, mirrored from PRA): cashier day-close only
        // via company switch / Custom Access tick.
        $dayCloseUser = Auth::guard('fbrpos')->user();
        if ($dayCloseUser && !\App\Services\PosAccessService::dayCloseAllowed($dayCloseUser)) {
            return redirect()->route('fbrpos.dashboard')->with('error', __('pos.custom_access_denied'));
        }
        $companyId = app('currentCompanyId');
        $user = Auth::guard('fbrpos')->user();
        $date = $request->input('date', today()->format('Y-m-d'));

        // Friendly UX: tell the user if they're trying to re-close (vs. silent idempotency)
        $alreadyClosed = FbrDayCloseReport::where('company_id', $companyId)
            ->where('report_date', $date)->exists();
        if ($alreadyClosed) {
            return back()->with('error', __('pos.dayclose_report_exists'));
        }

        // HARD BLOCK (Task 676 — FBR mirror of PRA Task 661, ZFC waqia):
        // undispatched delivery bills — assigned-but-not-dispatched or fresh
        // unassigned delivery bills — refuse the close. The day is not settled
        // while delivery orders never left the shop. Rider unsettled cash
        // (khata) deliberately does NOT block — it carries to the next day
        // (warning on the page only). The page hides the close button too,
        // but the endpoint is the authority.
        $company = Company::find($companyId);
        $pendingDel = $this->undispatchedDeliverySummary($companyId, $company, $date);
        if ($pendingDel->count > 0) {
            return back()->with('error', __('pos.dayclose_blocked_undispatched', ['count' => $pendingDel->count]));
        }

        // Cash reconciliation (optional): opening float + physically-counted cash.
        $request->validate([
            'opening_float' => 'nullable|numeric|min:0|max:99999999',
            'counted_cash' => 'nullable|numeric|min:0|max:99999999',
            // Per-close action override (Task 676 — FBR mirror of Task 661):
            // same vocabulary as PRA; 'standing' = no override. FBR has no
            // archive concept — 'save' simply keeps bills Local (carried).
            'wash_override' => 'nullable|in:standing,finalize,save,delete',
            // Bill-by-bill decision (Task 687 — FBR mirror of PRA Task 677):
            // per-bill pick beats the all-box / standing policy for its bill.
            // 'standing' = follow the default (dropped in sanitize below).
            'bill_actions' => 'nullable|array',
            'bill_actions.*' => 'nullable|in:standing,finalize,save,delete',
        ]);
        // Sanitize per-bill picks: int-id keyed map, 'standing' (= default)
        // dropped. Company/local ownership is enforced inside performDayClose
        // (the wash query is company- and status-scoped), so a crafted foreign
        // id simply matches nothing.
        $billActions = [];
        foreach ((array) $request->input('bill_actions', []) as $bid => $act) {
            if ((int) $bid > 0 && in_array($act, ['finalize', 'save', 'delete'], true)) {
                $billActions[(int) $bid] = $act;
            }
        }
        // Admin/manager only (isPosCashier ROLE check, NOT posCashierBlocked —
        // a cashier granted day-close custom access may CLOSE the day but must
        // not override the owner's standing pending-bill policy, nor pick
        // per-bill actions).
        $washOverride = $request->input('wash_override');
        $actionOverride = null;
        if (($washOverride && $washOverride !== 'standing') || !empty($billActions)) {
            if ($user && $user->isPosCashier()) {
                return back()->with('error', __('pos.only_admin_change_setting'));
            }
            $actionOverride = [
                'provisional' => ($washOverride && $washOverride !== 'standing') ? $washOverride : null,
                'bills' => $billActions,
            ];
        }
        $cashRecon = null;
        if ($request->filled('opening_float') || $request->filled('counted_cash')) {
            $cashRecon = [
                'opening_float' => $request->filled('opening_float') ? (float) $request->input('opening_float') : null,
                'counted_cash' => $request->filled('counted_cash') ? (float) $request->input('counted_cash') : null,
            ];
        }

        // Route through shared writer (transaction + atomic numbering + race-safe).
        // Task 519 (mirror of PRA Task 516): a PRIOR trading day may close with
        // zero figures (stranded empty day) — today's empty close still refuses.
        $allowEmpty = $date < $this->fbrBizToday($companyId);
        $report = $this->performDayClose($companyId, $date, $user->id, $request->input('notes'), $cashRecon, $allowEmpty, $actionOverride);

        if (!$report) {
            return back()->with('error', __('pos.dayclose_no_transactions'));
        }

        $msg = __('pos.dayclose_report_generated_for', ['number' => $report->report_number, 'date' => \Carbon\Carbon::parse($date)->format('d M Y')]);
        // Sweep summary (task: cashier ko batayein) — only when the 'finalize' policy
        // actually ran and did something. Breaks down FBR outcomes so the cashier knows
        // how many were submitted, how many are queued for the desktop agent, and how
        // many landed in the Fail Queue (retryable — never lost).
        $sweep = $this->lastFinalizeSweep;
        if (($sweep['finalized'] ?? 0) > 0) {
            $msg .= __('pos.dayclose_bills_finalized', ['count' => $sweep['finalized']]);
            if (($sweep['submitted'] ?? 0) > 0) {
                $msg .= __('pos.dayclose_bills_submitted', ['count' => $sweep['submitted']]);
            }
            if (($sweep['queued'] ?? 0) > 0) {
                $msg .= __('pos.dayclose_bills_queued', ['count' => $sweep['queued']]);
            }
            if (($sweep['failed'] ?? 0) > 0) {
                $msg .= __('pos.dayclose_bills_failed', ['count' => $sweep['failed']]);
            }
        }
        if ($this->lastWashDeleted > 0) {
            $msg .= __('pos.dayclose_bills_deleted', ['count' => $this->lastWashDeleted]);
        }
        // Task 690: rider-khata delete-guard — tell the cashier how many bills
        // were spared (cash still with the rider) so the deleted count adds up.
        if ($this->lastWashGuarded > 0) {
            $msg .= __('pos.dayclose_bills_rider_guarded', ['count' => $this->lastWashGuarded]);
        }
        // Parked-bill broom (owner, 23 Aug 2026 — PRA parity): held carts from
        // EARLIER days are abandoned; the day they belonged to is now closed.
        // Carts parked during the closed day itself survive.
        $parkedSwept = \App\Services\PosParkedBills::purgeBeforeDay(\App\Services\PosParkedBills::FBR_TABLE, $companyId, $date);
        if ($parkedSwept > 0) {
            $msg .= __('pos.hs_day_close_cleared', ['count' => $parkedSwept]);
        }
        return back()->with('success', $msg);
    }

    public function dayCloseReportPdf($id, ?Request $request = null)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $report = FbrDayCloseReport::where('company_id', $companyId)->findOrFail($id);

        $transactions = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn ($q) => $this->whereBizDate($q, $report->report_date->toDateString()))
            ->with('creator')
            ->orderBy('created_at')
            ->get();

        // Cashier figures SIGNED, counts sales-only (Task 607) — same helper
        // as the day-close page so page/PDF/thermal never disagree.
        $cashierBreakdown = $this->fbrCashierBreakdown($transactions);

        $analytics = $this->buildFbrDayCloseAnalytics($companyId, $report->report_date->toDateString(), $transactions);

        // Historical reports: render-time udhaar derivation — shared signed
        // helper (Task 607) so PDF/thermal honor negative netted udhaar.
        [$displayUdhaar, $displayOther] = $this->fbrUdhaarDisplay($report, $transactions);

        // Staff Hazri section (Task #561 — FBR mirror of the PRA day-close PDF).
        // Same plan gate as the hazri report page; builder returns [] on any error.
        $hazri = $this->fbrPlanAllows('hazri_enabled')
            ? $this->buildFbrHazriRows($companyId, $report->report_date->toDateString())
            : [];

        // Biometric punches section (Task #563 — FBR mirror of the PRA day-close PDF).
        // Same plan gate as session hazri; builder returns [] on any error.
        $bioPunches = $this->fbrPlanAllows('hazri_enabled')
            ? $this->buildFbrBiometricRows($companyId, $report->report_date->toDateString())
            : [];

        return $this->renderReportPdf(
            'fbr-pos.day-close-pdf',
            compact('company', 'report', 'transactions', 'cashierBreakdown', 'analytics', 'displayUdhaar', 'displayOther', 'hazri', 'bioPunches'),
            "Day-Close-{$report->report_number}-{$report->report_date->format('Y-m-d')}.pdf",
            'portrait',
            $request?->boolean('download') || (bool) $request?->route('download')
        );
    }

    /**
     * 80mm thermal Z-report (print-optimized HTML — FBR mirror of the PRA
     * version). Shares the analytics builder with the page + A4 PDF.
     */
    public function dayCloseThermal($id)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $report = FbrDayCloseReport::where('company_id', $companyId)->findOrFail($id);

        $transactions = FbrPosTransaction::where('company_id', $companyId)
            ->tap(fn ($q) => $this->whereBizDate($q, $report->report_date->toDateString()))
            ->with('creator')
            ->orderBy('created_at')
            ->get();

        // Cashier figures SIGNED, counts sales-only (Task 607) — same helper
        // as the day-close page so page/PDF/thermal never disagree.
        $cashierBreakdown = $this->fbrCashierBreakdown($transactions);

        $analytics = $this->buildFbrDayCloseAnalytics($companyId, $report->report_date->toDateString(), $transactions);

        // Historical reports: render-time derivation (same signed helper as
        // dayCloseReportPdf — Task 607).
        [$displayUdhaar, $displayOther] = $this->fbrUdhaarDisplay($report, $transactions);

        // Staff Hazri section (Task #561 — FBR mirror of the PRA thermal Z-report).
        $hazri = $this->fbrPlanAllows('hazri_enabled')
            ? $this->buildFbrHazriRows($companyId, $report->report_date->toDateString())
            : [];

        // Biometric punches section (Task #563 — FBR mirror of the PRA thermal Z-report).
        $bioPunches = $this->fbrPlanAllows('hazri_enabled')
            ? $this->buildFbrBiometricRows($companyId, $report->report_date->toDateString())
            : [];

        return view('fbr-pos.day-close-thermal', compact('company', 'report', 'transactions', 'cashierBreakdown', 'analytics', 'displayUdhaar', 'displayOther', 'hazri', 'bioPunches'));
    }

    public function products(Request $request)
    {
        $companyId = app('currentCompanyId');
        $search = $request->get('search', '');
        $products = $this->fbrProductListQuery($companyId, $search)
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();
        // Usage-vs-cap banner (Task 362): visibility for shops at/over their
        // plan's product cap (e.g. after a downgrade). null = unlimited.
        $productLimitStatus = \App\Services\PlanLimitService::productLimitStatus($companyId, 'fbr');
        return view('fbr-pos.products', compact('products', 'search', 'productLimitStatus'));
    }

    /**
     * The Products list and its "all matching" bulk actions must use the exact
     * same company-scoped search. Keeping this in one query builder prevents a
     * search result from meaning one thing on the page and another in bulk work.
     */
    private function fbrProductListQuery(int $companyId, ?string $search = null)
    {
        $query = Product::where('company_id', $companyId);
        if ($search) {
            $like = \App\Helpers\DbCompat::like();
            // Pharmacy Mode (Task 1558): a counter looks a medicine up by its
            // salt, its strength or the company that made it just as often as
            // by the printed brand name. Only added when those columns exist,
            // so a non-pharmacy shop's search plan is unchanged.
            $medicineCols = array_values(array_filter(
                ['generic_name', 'manufacturer', 'strength', 'shelf_location'],
                fn ($c) => \Illuminate\Support\Facades\Schema::hasColumn('products', $c)
            ));
            $query->where(function ($q) use ($search, $like, $medicineCols) {
                $q->where('name', $like, "%{$search}%")
                  ->orWhere('hs_code', $like, "%{$search}%");
                foreach ($medicineCols as $col) {
                    $q->orWhere($col, $like, "%{$search}%");
                }
            });
        }

        return $query;
    }

    public function createProduct()
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        $companyId = app('currentCompanyId');
        // Supplier block on the form (Task 1261) — same plan gate as the
        // Stock & Purchase routes (plan.limit:inventory).
        $inventoryAllowed = $this->fbrInventoryPlanAllowed($companyId);
        $suppliers = $inventoryAllowed
            ? \App\Models\Supplier::forCompany($companyId)->active()->orderBy('name')->get(['id', 'name', 'city'])
            : collect();
        $formCompany = Company::find($companyId);
        return view('fbr-pos.product-form', [
            'suppliers' => $suppliers,
            'inventoryAllowed' => $inventoryAllowed,
            // Pharmacy Mode (Task 1558): medicine fields appear ONLY here.
            'pharmacyMode' => \App\Services\PosFeatureService::pharmacyLive($formCompany),
            // Units follow the shop's business category (PosUnitCatalog).
            'uomGroups' => \App\Services\PosUnitCatalog::groupsFor($formCompany),
            // Save-and-continue sticky defaults (one-request flash from store).
            'sticky' => session('fbr_product_sticky', []),
        ]);
    }

    /**
     * Pharmacy Mode (Task 1558): the medicine fields a medical store bills on.
     *
     * Returns [] for every non-pharmacy shop, so a general store's product save
     * writes exactly the columns it always did. Column-guarded on top of that,
     * because the product form is shared and a box that has not run the
     * pharmacy migration must not start throwing "Unknown column".
     */
    private function pharmacyProductFields(Request $request, int $companyId): array
    {
        if (!\App\Services\PosFeatureService::pharmacyLive(Company::find($companyId))) {
            return [];
        }

        $out = [];
        $map = [
            'generic_name' => fn () => $request->filled('generic_name') ? trim((string) $request->generic_name) : null,
            'strength' => fn () => $request->filled('strength') ? trim((string) $request->strength) : null,
            'dosage_form' => fn () => in_array($request->input('dosage_form'), Product::DOSAGE_FORMS, true) ? $request->input('dosage_form') : null,
            'manufacturer' => fn () => $request->filled('manufacturer') ? trim((string) $request->manufacturer) : null,
            'drug_schedule' => fn () => in_array($request->input('drug_schedule'), Product::DRUG_SCHEDULES, true) ? $request->input('drug_schedule') : null,
            'prescription_required' => fn () => $request->boolean('prescription_required'),
            'shelf_location' => fn () => $request->filled('shelf_location') ? trim((string) $request->shelf_location) : null,
            'strips_per_pack' => fn () => $request->filled('strips_per_pack') ? max(1, (int) $request->strips_per_pack) : null,
            'units_per_strip' => fn () => $request->filled('units_per_strip') ? max(1, (int) $request->units_per_strip) : null,
            'allow_loose_sale' => fn () => $request->boolean('allow_loose_sale'),
        ];
        foreach ($map as $column => $resolve) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('products', $column)) {
                $out[$column] = $resolve();
            }
        }

        // A medicine cannot be broken open unless it says how many units are in
        // a pack — otherwise "half a strip" has no arithmetic behind it and the
        // stock count would drift on the first loose sale.
        if (isset($out['allow_loose_sale']) && $out['allow_loose_sale'] && empty($out['units_per_strip'])) {
            $out['allow_loose_sale'] = false;
        }

        return $out;
    }

    /** Validation rules for the pharmacy medicine fields (empty when off). */
    private function pharmacyProductRules(int $companyId): array
    {
        if (!\App\Services\PosFeatureService::pharmacyLive(Company::find($companyId))) {
            return [];
        }

        return [
            'generic_name' => 'nullable|string|max:190',
            'strength' => 'nullable|string|max:60',
            'dosage_form' => 'nullable|string|in:' . implode(',', Product::DOSAGE_FORMS),
            'manufacturer' => 'nullable|string|max:150',
            'drug_schedule' => 'nullable|string|in:' . implode(',', Product::DRUG_SCHEDULES),
            'shelf_location' => 'nullable|string|max:60',
            'strips_per_pack' => 'nullable|integer|min:1|max:9999',
            'units_per_strip' => 'nullable|integer|min:1|max:9999',
        ];
    }

    public function storeProduct(Request $request)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage products.');

        // Multi-row entry mode (Task 1261) — same route + plan.limit:products
        // middleware (guarantees at least one free slot); per-row quota is
        // enforced inside.
        if ($request->input('entry_mode') === 'multi') {
            return $this->storeMultipleProducts($request);
        }

        // Task 1365: opening stock / min level belong to ONE shop's shelf —
        // refuse before creating anything if the selector is on all branches.
        $this->assertPanelStockBranch($request, (int) app('currentCompanyId'));

        $request->validate([
            'name' => 'required|string|max:255',
            'default_price' => 'required|numeric|min:0',
            'hs_code' => 'nullable|string|max:50',
            // One unit catalogue (PosUnitCatalog): every code a shop can pick.
            'uom' => ['nullable', 'string', \App\Services\PosUnitCatalog::rule()],
            'barcode' => 'nullable|string|max:64',
            'sku' => 'nullable|string|max:64',
            'tax_type' => 'required|in:taxable,exempt,custom',
            'default_tax_rate' => 'nullable|numeric|min:0|max:100',
            'mrp' => 'nullable|numeric|min:0',
            'opening_stock' => 'nullable|numeric|min:0',
            'min_stock_level' => 'nullable|numeric|min:0',
            // Peti (Wholesale) Rate (Task 1414): pieces-per-peti — blank allowed.
            'pack_size' => 'nullable|integer|min:1',
            // Supplier + purchase cost (Task 1261)
            'unit_cost' => 'nullable|numeric|min:0',
            'supplier_id' => 'nullable|integer',
            'new_supplier_name' => 'nullable|string|max:150',
            'new_supplier_phone' => 'nullable|string|max:30',
            'new_supplier_city' => 'nullable|string|max:80',
            'save_action' => 'nullable|in:stay,list',
        ] + $this->pharmacyProductRules((int) app('currentCompanyId')));

        $taxType = $request->tax_type;
        $taxRate = $taxType === 'taxable' ? 18 : ($taxType === 'exempt' ? 0 : ($request->default_tax_rate ?? 0));
        $isThirdScheduleFbr = $request->boolean('is_third_schedule');
        if ($isThirdScheduleFbr) { $taxType = 'exempt'; $taxRate = 0; }

        // FBR requires the retail price on Third Schedule items — same invariant
        // as updateProduct (Task 1276): never create one without a positive MRP.
        if ($isThirdScheduleFbr && !($request->filled('mrp') && (float) $request->mrp > 0)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'mrp' => __('pos.fbr_pf_mrp_required_third'),
            ]);
        }

        $companyId = app('currentCompanyId');
        $createFbrData = [
            'company_id' => $companyId,
            'name' => $request->name,
            'barcode' => $request->barcode ?: null,
            'sku' => $request->sku ?: null,
            'default_price' => $request->default_price,
            'is_price_editable' => $request->boolean('is_price_editable'),
            'hs_code' => $request->hs_code,
            'uom' => \App\Services\PosUnitCatalog::normalize($request->uom) ?: \App\Services\PosUnitCatalog::defaultFor(Company::find($companyId)),
            'tax_type' => $taxType,
            'default_tax_rate' => $taxRate,
            'mrp' => $request->filled('mrp') ? (float) $request->mrp : null,
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'is_third_schedule')) {
            $createFbrData['is_third_schedule'] = $isThirdScheduleFbr;
        }
        // Peti (Wholesale) Rate (Task 1414): blank stays NULL (not-a-peti).
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'pack_size')) {
            $createFbrData['pack_size'] = $request->filled('pack_size') ? (int) $request->pack_size : null;
        }
        // Pharmacy Mode (Task 1558): medicine catalogue fields — [] when off.
        $createFbrData += $this->pharmacyProductFields($request, (int) $companyId);

        // Supplier (Task 1261): existing supplier validated BEFORE any write;
        // quick-added supplier is created inside the same transaction as the
        // product, so a failure leaves nothing behind.
        $inventoryAllowed = $this->fbrInventoryPlanAllowed($companyId);
        $existingSupplier = $this->resolveExistingSupplier($request, $companyId, $inventoryAllowed);

        $supplierId = null;
        $product = DB::transaction(function () use ($request, $createFbrData, $companyId, $inventoryAllowed, $existingSupplier, &$supplierId) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork($companyId);
            $product = Product::create($createFbrData);
            $supplier = $this->quickAddSupplierIfRequested($request, $companyId, $inventoryAllowed) ?? $existingSupplier;
            $supplierId = $supplier?->id;
            // Retail Core (Aug 2026): optional opening stock + low-stock threshold.
            $this->applyProductStockFields($request, $product, $supplier, $inventoryAllowed);
            return $product;
        });

        if ($request->input('save_action') === 'list') {
            return redirect()->route('fbrpos.products')->with('success', __('pos.product_created_success'));
        }

        // Save-and-continue (Task 1261): stay on the New Product page for
        // rapid consecutive entry; sticky defaults ride a one-request flash.
        return redirect()->route('fbrpos.products.create')
            ->with('success', __('pos.fbr_pf_created_named', ['name' => $product->name]))
            ->with('fbr_product_sticky', $this->productFormStickyDefaults($request, $supplierId, 'single'));
    }

    /**
     * Multi-product entry (Task 1261): one submit creates every row. Shared
     * defaults (tax mode, UoM, supplier) come from the same form fields as
     * single mode; per-row name/price/barcode/opening stock/cost. Nothing is
     * created until every filled row passes validation — error messages name
     * the failing rows and the blade re-fills all rows from old input.
     */
    private function storeMultipleProducts(Request $request)
    {
        $companyId = app('currentCompanyId');
        $this->assertPanelStockBranch($request, (int) $companyId);

        $request->validate([
            'tax_type' => 'required|in:taxable,exempt,custom',
            'default_tax_rate' => 'nullable|numeric|min:0|max:100',
            'uom' => ['nullable', 'string', \App\Services\PosUnitCatalog::rule()],
            'supplier_id' => 'nullable|integer',
            'new_supplier_name' => 'nullable|string|max:150',
            'new_supplier_phone' => 'nullable|string|max:30',
            'new_supplier_city' => 'nullable|string|max:80',
            'save_action' => 'nullable|in:stay,list',
            'rows' => 'required|array|min:1|max:50',
        ]);

        // Shared Third Schedule checkbox applies to every row — each row then
        // needs its own MRP (FBR retail-price invariant, Task 1276 review).
        $isThird = $request->boolean('is_third_schedule');

        // Row rules keyed by ORIGINAL index (blank rows skipped, never
        // re-indexed) so error keys always match the row numbers on screen.
        $rows = $request->input('rows', []);
        $rules = [];
        $attributes = [];
        $messages = [];
        $filled = [];
        foreach ($rows as $i => $row) {
            if (!is_array($row)) continue;
            $blank = trim((string) ($row['name'] ?? '')) === ''
                && trim((string) ($row['default_price'] ?? '')) === ''
                && trim((string) ($row['mrp'] ?? '')) === ''
                && trim((string) ($row['barcode'] ?? '')) === ''
                && trim((string) ($row['opening_stock'] ?? '')) === ''
                && trim((string) ($row['unit_cost'] ?? '')) === '';
            if ($blank) continue;
            $filled[$i] = $row;
            $rules["rows.$i.name"] = 'required|string|max:255';
            $rules["rows.$i.default_price"] = 'required|numeric|min:0';
            $rules["rows.$i.mrp"] = $isThird ? 'required|numeric|min:0.01' : 'nullable|numeric|min:0';
            $rules["rows.$i.barcode"] = 'nullable|string|max:64';
            $rules["rows.$i.opening_stock"] = 'nullable|numeric|min:0';
            $rules["rows.$i.unit_cost"] = 'nullable|numeric|min:0';
            $rowLabel = __('pos.fbr_pf_row_n', ['n' => $i + 1]);
            $attributes["rows.$i.name"] = $rowLabel . ' — ' . __('pos.product_name_label');
            $attributes["rows.$i.default_price"] = $rowLabel . ' — ' . __('pos.price_pkr');
            $attributes["rows.$i.mrp"] = $rowLabel . ' — ' . __('pos.mrp_label');
            $attributes["rows.$i.barcode"] = $rowLabel . ' — ' . __('pos.barcode_label');
            $attributes["rows.$i.opening_stock"] = $rowLabel . ' — ' . __('pos.fbr_pf_opening_stock');
            $attributes["rows.$i.unit_cost"] = $rowLabel . ' — ' . __('pos.stock_kharid_rate_ph');
            if ($isThird) {
                $messages["rows.$i.mrp.required"] = $rowLabel . ' — ' . __('pos.fbr_pf_mrp_required_third');
                $messages["rows.$i.mrp.min"] = $rowLabel . ' — ' . __('pos.fbr_pf_mrp_required_third');
            }
        }
        if (empty($filled)) {
            return back()->withInput()->withErrors(['rows' => __('pos.fbr_pf_rows_empty')]);
        }
        \Illuminate\Support\Facades\Validator::make($request->all(), $rules, $messages, $attributes)->validate();

        // Plan quota for EVERY row (the route middleware only guarantees one
        // free slot). null = unlimited.
        $remaining = \App\Services\PlanLimitService::remainingProductAllowance($companyId, 'fbr');
        if ($remaining !== null && count($filled) > $remaining) {
            return back()->withInput()->withErrors(['rows' => __('pos.fbr_pf_quota_rows', ['n' => $remaining])]);
        }

        $taxType = $request->tax_type;
        $taxRate = $taxType === 'taxable' ? 18 : ($taxType === 'exempt' ? 0 : ($request->default_tax_rate ?? 0));
        if ($isThird) { $taxType = 'exempt'; $taxRate = 0; }
        $hasThirdCol = \Illuminate\Support\Facades\Schema::hasColumn('products', 'is_third_schedule');

        $inventoryAllowed = $this->fbrInventoryPlanAllowed($companyId);
        $existingSupplier = $this->resolveExistingSupplier($request, $companyId, $inventoryAllowed);

        $supplierId = null;
        $created = DB::transaction(function () use ($request, $filled, $companyId, $taxType, $taxRate, $isThird, $hasThirdCol, $inventoryAllowed, $existingSupplier, &$supplierId) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork($companyId);
            $supplier = $this->quickAddSupplierIfRequested($request, $companyId, $inventoryAllowed) ?? $existingSupplier;
            $supplierId = $supplier?->id;

            $purchaseLines = [];
            $count = 0;
            foreach ($filled as $row) {
                $data = [
                    'company_id' => $companyId,
                    'name' => $row['name'],
                    'barcode' => trim((string) ($row['barcode'] ?? '')) !== '' ? $row['barcode'] : null,
                    'default_price' => (float) $row['default_price'],
                    'is_price_editable' => true,
                    'uom' => \App\Services\PosUnitCatalog::normalize($request->uom) ?: \App\Services\PosUnitCatalog::defaultFor(Company::find($companyId)),
                    'tax_type' => $taxType,
                    'default_tax_rate' => $taxRate,
                    'mrp' => trim((string) ($row['mrp'] ?? '')) !== '' ? (float) $row['mrp'] : null,
                ];
                if ($hasThirdCol) $data['is_third_schedule'] = $isThird;
                $product = Product::create($data);
                $count++;

                $opening = (float) ($row['opening_stock'] ?? 0);
                if ($opening > 0) {
                    $cost = ($inventoryAllowed && trim((string) ($row['unit_cost'] ?? '')) !== '') ? (float) $row['unit_cost'] : 0.0;
                    if ($supplier) {
                        // Collected into ONE received purchase below —
                        // supplier history shows a single entry for the batch.
                        $purchaseLines[] = ['product_id' => $product->id, 'quantity' => $opening, 'unit_price' => $cost];
                    } else {
                        \App\Services\InventoryService::addStock(
                            $companyId, $product->id, $opening, $cost,
                            \App\Models\InventoryMovement::TYPE_OPENING,
                            $this->panelStockBranchId($companyId),
                            ['type' => 'product_form', 'id' => $product->id, 'number' => null],
                            'Opening stock (product form)',
                            Auth::guard('fbrpos')->id()
                        );
                    }
                }
            }
            if (!empty($purchaseLines) && $supplier) {
                $this->recordProductFormPurchase($companyId, $supplier, $purchaseLines);
            }
            return $count;
        });

        if ($request->input('save_action') === 'list') {
            return redirect()->route('fbrpos.products')->with('success', __('pos.fbr_pf_created_n', ['n' => $created]));
        }
        return redirect()->route('fbrpos.products.create')
            ->with('success', __('pos.fbr_pf_created_n', ['n' => $created]))
            ->with('fbr_product_sticky', $this->productFormStickyDefaults($request, $supplierId, 'multi'));
    }

    public function editProduct($id)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        $companyId = app('currentCompanyId');
        $product = Product::where('company_id', $companyId)->findOrFail($id);
        // Full product edit (Task 1276): the stock-adjustment block needs the
        // same supplier list + inventory plan gate as the create form.
        $inventoryAllowed = $this->fbrInventoryPlanAllowed($companyId);
        $suppliers = $inventoryAllowed
            ? \App\Models\Supplier::forCompany($companyId)->active()->orderBy('name')->get(['id', 'name', 'city'])
            : collect();
        $formCompany = Company::find($companyId);
        $pharmacyMode = \App\Services\PosFeatureService::pharmacyLive($formCompany);
        // Units follow the shop's business category; the stored unit is always
        // present (even a legacy / off-category code) so the edit re-saves it.
        $uomGroups = \App\Services\PosUnitCatalog::groupsFor($formCompany, $product->uom);
        return view('fbr-pos.product-form', compact('product', 'suppliers', 'inventoryAllowed', 'pharmacyMode', 'uomGroups'));
    }

    public function updateProduct(Request $request, $id)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        $companyId = app('currentCompanyId');
        $product = Product::where('company_id', $companyId)->findOrFail($id);

        // Task 1365: the stock-adjustment card and min level write ONE branch's
        // shelf. Company-wide fields still save from the all-branches view;
        // only a real stock write is refused there.
        $this->assertPanelStockBranch($request, (int) $companyId);

        $request->validate([
            'name' => 'required|string|max:255',
            'default_price' => 'required|numeric|min:0',
            'hs_code' => 'nullable|string|max:50',
            // Catalogue codes + this product's own stored unit (a legacy /
            // unknown code must keep re-saving as-is, never block the edit).
            'uom' => ['nullable', 'string', \App\Services\PosUnitCatalog::rule([$product->uom])],
            'barcode' => 'nullable|string|max:64',
            'sku' => 'nullable|string|max:64',
            'tax_type' => 'required|in:taxable,exempt,custom',
            'default_tax_rate' => 'nullable|numeric|min:0|max:100',
            'opening_stock' => 'nullable|numeric|min:0',
            'min_stock_level' => 'nullable|numeric|min:0',
            // Full product edit (Task 1276): remaining model-backed fields.
            'pct_code' => 'nullable|string|max:50',
            'sro_reference' => 'nullable|string|max:100',
            'serial_number' => 'nullable|string|max:100',
            'mrp' => 'nullable|numeric|min:0',
            // Peti (Wholesale) Rate (Task 1414): pieces-per-peti — blank allowed.
            'pack_size' => 'nullable|integer|min:1',
            'schedule_type' => 'nullable|in:standard,reduced,3rd_schedule,exempt,zero_rated',
            // Stock adjustment on edit (Task 1276).
            'stock_action' => 'nullable|in:none,add,correct',
            'add_qty' => 'nullable|required_if:stock_action,add|numeric|min:0.001',
            'add_unit_cost' => 'nullable|numeric|min:0',
            'supplier_id' => 'nullable|integer',
            'new_qty' => 'nullable|required_if:stock_action,correct|numeric|min:0',
            'qty_reason' => 'nullable|string|max:200',
        ] + $this->pharmacyProductRules((int) $companyId));

        $taxType = $request->tax_type;
        $taxRate = $taxType === 'taxable' ? 18 : ($taxType === 'exempt' ? 0 : ($request->default_tax_rate ?? 0));
        $isThirdScheduleFbrUpd = $request->boolean('is_third_schedule');
        if ($isThirdScheduleFbrUpd) { $taxType = 'exempt'; $taxRate = 0; }

        // FBR requires the retail price on Third Schedule items — the tax was
        // already paid by the manufacturer at MRP, so a third-schedule product
        // without an MRP can't be reported correctly.
        if ($isThirdScheduleFbrUpd && !($request->filled('mrp') && (float) $request->mrp > 0)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'mrp' => __('pos.fbr_pf_mrp_required_third'),
            ]);
        }

        // Reporting/fiscal coupling (Task 1276 review): schedule_type
        // '3rd_schedule' (MRP-based reporting) may only be saved together with
        // the fiscal Third Schedule flag — which itself demands a positive MRP
        // above — so the two columns can never contradict each other.
        if ($request->input('schedule_type') === '3rd_schedule' && !$isThirdScheduleFbrUpd) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'schedule_type' => __('pos.fbr_sched_third_requires_flag'),
            ]);
        }

        $updateFbrData = [
            'name' => $request->name,
            'barcode' => $request->barcode ?: null,
            'sku' => $request->sku ?: null,
            'default_price' => $request->default_price,
            'is_price_editable' => $request->boolean('is_price_editable'),
            'hs_code' => $request->hs_code,
            'uom' => \App\Services\PosUnitCatalog::normalize($request->uom) ?: ($product->uom ?: \App\Services\PosUnitCatalog::defaultFor(Company::find($companyId))),
            'tax_type' => $taxType,
            'default_tax_rate' => $taxRate,
            // Full product edit (Task 1276): FBR reference fields + toggles.
            'pct_code' => $request->pct_code ?: null,
            'sro_reference' => $request->sro_reference ?: null,
            'serial_number' => $request->serial_number ?: null,
            'mrp' => $request->filled('mrp') ? (float) $request->mrp : null,
            'schedule_type' => $request->filled('schedule_type') ? $request->schedule_type : null,
            'show_on_sale' => $request->boolean('show_on_sale'),
            'is_active' => $request->boolean('is_active'),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'is_third_schedule')) {
            $updateFbrData['is_third_schedule'] = $isThirdScheduleFbrUpd;
        }
        // Peti (Wholesale) Rate (Task 1414): edit or clear pieces-per-peti.
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'pack_size')) {
            $updateFbrData['pack_size'] = $request->filled('pack_size') ? (int) $request->pack_size : null;
        }
        // Pharmacy Mode (Task 1558): medicine catalogue fields — [] when off,
        // so a non-pharmacy shop's edit never touches these columns.
        $updateFbrData += $this->pharmacyProductFields($request, (int) $companyId);

        // Stock-adjustment supplier resolved BEFORE any write (review fix): a
        // forged / inactive / cross-company supplier id must fail the request
        // while the product row is still untouched.
        $inventoryAllowedUpd = $this->fbrInventoryPlanAllowed($companyId);
        $editStockSupplier = null;
        if ($request->input('stock_action') === 'add' && $inventoryAllowedUpd && $request->filled('supplier_id')) {
            $editStockSupplier = \App\Models\Supplier::forCompany($companyId)->active()->find((int) $request->supplier_id);
            if (!$editStockSupplier) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'supplier_id' => __('pos.fbr_pf_supplier_invalid'),
                ]);
            }
        }

        // ONE transaction for the whole edit: field save + min-stock/opening
        // + stock adjustment commit together or not at all.
        DB::transaction(function () use ($request, $product, $updateFbrData, $editStockSupplier, $inventoryAllowedUpd) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int) $product->company_id);
            $product->update($updateFbrData);

            // Retail Core (Aug 2026): optional opening stock + low-stock threshold.
            $this->applyProductStockFields($request, $product);

            // Stock adjustment on edit (Task 1276): add-stock purchase or
            // quantity correction — always through InventoryService movements.
            $this->applyEditStockAdjustment($request, $product, $editStockSupplier, $inventoryAllowedUpd);
        });

        return redirect()->route('fbrpos.products')->with('success', __('pos.product_updated_success'));
    }

    /**
     * Per-branch stock (Task 1365): the branch a PANEL stock write lands in —
     * the shop the user is standing in, head office when the selector is on
     * "sab branches" or nothing usable is active. NULL for a company with no
     * branches (single-shop, byte-for-byte the old behaviour).
     *
     * Sales do NOT use this: they key off the BILL's branch (see $billBranchId
     * in the sale path) so an offline replay or an owner browsing from another
     * shop still moves the right maal.
     */
    private function panelStockBranchId(int $companyId): ?int
    {
        // Hard backstop: writeBranchId() silently falls back to head office, so
        // from the owner's "sab branches" view it would guess a shelf. Refuse
        // instead — callers reach this only when a stock write is really about
        // to happen, and every entry point already checks the same thing up
        // front via assertPanelStockBranch().
        if (\App\Services\BranchStockService::viewingAllBranches($companyId)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'branch_id' => __('pos.stock_edit_pick_branch'),
            ]);
        }

        return \App\Services\BranchStockService::writeBranchId($companyId, null);
    }

    /**
     * Task 1365: refuse a product-form submit that carries BRANCH-BOUND stock
     * input while the selector sits on "sab branches" — there is no single
     * shelf to write to and head office must not be guessed.
     *
     * Deliberately narrow: it fires only when the form actually asks for a
     * stock write. Renaming a product or fixing its price from the
     * all-branches view keeps working, because those fields are company-wide.
     */
    private function assertPanelStockBranch(Request $request, int $companyId): void
    {
        if (!\App\Services\BranchStockService::viewingAllBranches($companyId)) {
            return;
        }

        $wantsStockWrite = $request->filled('min_stock_level')
            || (float) ($request->input('opening_stock') ?? 0) > 0
            || in_array($request->input('stock_action'), ['add', 'correct'], true);

        if (!$wantsStockWrite) {
            // Multi-row entry mode: any row with an opening quantity counts.
            foreach ((array) $request->input('rows', []) as $row) {
                if (is_array($row) && (float) ($row['opening_stock'] ?? 0) > 0) {
                    $wantsStockWrite = true;
                    break;
                }
            }
        }

        if ($wantsStockWrite) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'branch_id' => __('pos.stock_edit_pick_branch'),
            ]);
        }
    }

    /**
     * Stock adjustment from the product edit form (Task 1276).
     *
     * add     → new stock in. With a supplier it is recorded as a RECEIVED
     *           purchase (same shape as the create form / Stock & Purchase
     *           page: PO + purchase movements, supplier history and avg/last
     *           kharid stay correct); without one it is a plain purchase
     *           movement via InventoryService.
     * correct → the target quantity is booked as an adjustment_in/out
     *           movement for the DELTA (never a raw column overwrite — same
     *           rule as the Stock page quick edit), so the audit trail,
     *           stat tiles and low-stock alerts all follow.
     */
    private function applyEditStockAdjustment(Request $request, Product $product, ?\App\Models\Supplier $supplier = null, bool $inventoryAllowed = false): void
    {
        $action = $request->input('stock_action');
        if (!in_array($action, ['add', 'correct'], true)) {
            return;
        }
        $companyId = app('currentCompanyId');
        $userId = Auth::guard('fbrpos')->id();
        $branchId = $this->panelStockBranchId($companyId);

        if ($action === 'add') {
            $qty = round((float) $request->add_qty, 3);
            if ($qty <= 0) {
                return;
            }
            // Supplier already resolved & validated by the caller BEFORE any
            // write (review fix) — this method never queries it itself.
            $cost = ($inventoryAllowed && $request->filled('add_unit_cost')) ? (float) $request->add_unit_cost : 0.0;
            if ($supplier) {
                $this->recordProductFormPurchase($companyId, $supplier, [
                    ['product_id' => $product->id, 'quantity' => $qty, 'unit_price' => $cost],
                ], $branchId);
            } else {
                \App\Services\InventoryService::addStock(
                    $companyId, $product->id, $qty, $cost,
                    \App\Models\InventoryMovement::TYPE_PURCHASE, $branchId,
                    ['type' => 'product_form', 'id' => $product->id, 'number' => null],
                    'Stock added (product edit form)',
                    $userId
                );
            }
            return;
        }

        // correct: book the delta as an adjustment movement.
        $newQty = round((float) $request->new_qty, 3);
        $reason = trim((string) ($request->qty_reason ?? ''));
        $note = 'Stock correction (product edit form)' . ($reason !== '' ? ' — ' . $reason : '');
        DB::transaction(function () use ($companyId, $product, $newQty, $note, $userId, $branchId) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork($companyId);
            $stock = \App\Services\BranchStockService::stockRow($companyId, (int) $product->id, $branchId);
            $delta = round($newQty - (float) $stock->quantity, 3);
            if (abs($delta) < 0.0005) {
                return;
            }
            $ref = ['type' => 'product_form', 'id' => $product->id, 'number' => null];
            if ($delta > 0) {
                \App\Services\InventoryService::addStock($companyId, $product->id, $delta, 0,
                    \App\Models\InventoryMovement::TYPE_ADJUSTMENT_IN, $branchId, $ref, $note, $userId);
            } else {
                \App\Services\InventoryService::deductStock($companyId, $product->id, abs($delta), 0,
                    \App\Models\InventoryMovement::TYPE_ADJUSTMENT_OUT, $branchId, $ref, $note, $userId);
            }
        });
    }

    /**
     * Retail Core (Aug 2026): apply the optional stock fields from the product
     * form. min_stock_level always saves (it's just a threshold). opening_stock
     * adds stock only when a value > 0 is supplied AND the product has never
     * been stocked through this form or a purchase (never duplicates on edit
     * re-save). With a supplier (Task 1261) the stock is recorded as a
     * RECEIVED purchase — supplier history + avg/last kharid stay correct;
     * without one it stays the plain OPENING movement it always was.
     */
    private function applyProductStockFields(Request $request, Product $product, ?\App\Models\Supplier $supplier = null, bool $inventoryAllowed = false): void
    {
        $companyId = app('currentCompanyId');

        // Task 1365: resolve the branch LAZILY — panelStockBranchId() refuses
        // the all-branches view, and a plain rename must not trip that when the
        // form asks for no stock write at all.
        if ($request->filled('min_stock_level')) {
            $stock = \App\Services\BranchStockService::stockRow(
                $companyId, (int) $product->id, $this->panelStockBranchId($companyId)
            );
            $stock->update(['min_stock_level' => (float) $request->min_stock_level]);
        }

        $opening = (float) ($request->opening_stock ?? 0);
        if ($opening > 0) {
            $branchId = $this->panelStockBranchId($companyId);
            // OPENING or PURCHASE: once first stock came in via either path
            // (or the Stock page), this form never adds again — the blade
            // shows the read-only "current stock" box for the same condition.
            $alreadyStocked = \App\Models\InventoryMovement::where('company_id', $companyId)
                ->where('product_id', $product->id)
                ->whereIn('type', [\App\Models\InventoryMovement::TYPE_OPENING, \App\Models\InventoryMovement::TYPE_PURCHASE])
                ->exists();
            if (!$alreadyStocked) {
                $cost = ($inventoryAllowed && $request->filled('unit_cost')) ? (float) $request->unit_cost : 0.0;
                try {
                    if ($supplier) {
                        $this->recordProductFormPurchase($companyId, $supplier, [
                            ['product_id' => $product->id, 'quantity' => $opening, 'unit_price' => $cost],
                        ], $branchId);
                    } else {
                        \App\Services\InventoryService::addStock(
                            $companyId,
                            $product->id,
                            $opening,
                            $cost,
                            \App\Models\InventoryMovement::TYPE_OPENING,
                            $branchId,
                            ['type' => 'product_form', 'id' => $product->id, 'number' => null],
                            'Opening stock (product form)',
                            Auth::guard('fbrpos')->id()
                        );
                    }
                } catch (\Throwable $e) {
                    Log::warning('FBR POS opening stock failed', ['product' => $product->id, 'err' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * Display twin of the plan.limit:inventory middleware (Task 1261): may
     * this company use supplier/purchase features? Same decision tree as
     * CheckPlanLimit's 'inventory' branch — internal accounts, active
     * overrides and no-plan companies pass; paid plans need
     * inventory_enabled; trial plans evaluate everything.
     */
    private function fbrInventoryPlanAllowed(int $companyId): bool
    {
        $company = Company::find($companyId);
        if ($company && $company->is_internal_account) {
            return true;
        }
        $sub = \App\Services\PlanLimitService::getActiveSubscription($companyId);
        if ($sub && $sub->hasLifecycleSnapshot() && !\App\Services\ProspectiveSubscriptionPolicy::snapshot($sub)) return false;
        if (!$sub || !$sub->entitlementPlan()) {
            return true;
        }
        if ($sub->hasActiveOverride() && (!$sub->hasLifecycleSnapshot())) {
            return true;
        }
        return (bool) $sub->entitlementPlan()->inventory_enabled || ((bool) $sub->entitlementPlan()->is_trial && (!$sub->hasLifecycleSnapshot()));
    }

    /**
     * Company-scoped, active-only lookup of the chosen supplier (Task 1261).
     * Quick-add (new_supplier_name) wins over the dropdown; a supplier_id that
     * doesn't resolve inside the company is an explicit validation error, not
     * a silent no-supplier fallback. Plan-gated: fields are ignored entirely
     * when the plan lacks the inventory feature (the form never showed them).
     */
    private function resolveExistingSupplier(Request $request, int $companyId, bool $inventoryAllowed): ?\App\Models\Supplier
    {
        if (!$inventoryAllowed || $request->filled('new_supplier_name') || !$request->filled('supplier_id')) {
            return null;
        }
        $supplier = \App\Models\Supplier::forCompany($companyId)->active()->find((int) $request->supplier_id);
        if (!$supplier) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'supplier_id' => __('pos.fbr_pf_supplier_invalid'),
            ]);
        }
        return $supplier;
    }

    /** Inline quick-add supplier from the product form (Task 1261). */
    private function quickAddSupplierIfRequested(Request $request, int $companyId, bool $inventoryAllowed): ?\App\Models\Supplier
    {
        if (!$inventoryAllowed || !$request->filled('new_supplier_name')) {
            return null;
        }
        return \App\Models\Supplier::create([
            'company_id' => $companyId,
            'name' => $request->new_supplier_name,
            'phone' => $request->new_supplier_phone,
            'city' => $request->new_supplier_city,
            'is_active' => true,
        ]);
    }

    /**
     * Received purchase created from the product form (Task 1261) — same
     * shape as FbrPosStockController::storePurchase (PUR- number, RECEIVED
     * status, purchase movements via InventoryService) so supplier history,
     * the purchases list, purchase void and avg/last kharid all behave as if
     * the entry was made on the Stock & Purchase page.
     */
    private function recordProductFormPurchase(int $companyId, \App\Models\Supplier $supplier, array $lines, ?int $branchId = null): \App\Models\PurchaseOrder
    {
        // Task 1365: the maal lands in the shop the user is standing in. The
        // caller passes its already-resolved branch where the call sits inside
        // a catch-all — panelStockBranchId() throws on the all-branches view
        // and that refusal must reach the user, not get logged as a warning.
        $branchId = $branchId ?? $this->panelStockBranchId($companyId);

        return DB::transaction(function () use ($companyId, $supplier, $lines, $branchId) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork($companyId);
            $total = 0;
            foreach ($lines as $l) {
                $total += round((float) $l['quantity'] * (float) $l['unit_price'], 2);
            }
            $po = \App\Models\PurchaseOrder::create([
                'company_id' => $companyId,
                'supplier_id' => $supplier->id,
                'po_number' => 'PUR-' . date('ymd') . '-' . strtoupper(Str::random(4)),
                'status' => \App\Models\PurchaseOrder::STATUS_RECEIVED,
                'order_date' => now()->toDateString(),
                'received_date' => now()->toDateString(),
                'total_amount' => $total,
                'notes' => 'Opening stock (new product form)',
                'created_by' => Auth::guard('fbrpos')->id(),
            ]);
            foreach ($lines as $l) {
                \App\Models\PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'product_id' => (int) $l['product_id'],
                    'quantity' => (float) $l['quantity'],
                    'unit_price' => (float) $l['unit_price'],
                    'total_price' => round((float) $l['quantity'] * (float) $l['unit_price'], 2),
                    'received_quantity' => (float) $l['quantity'],
                ]);
                \App\Services\InventoryService::addStock(
                    $companyId,
                    (int) $l['product_id'],
                    (float) $l['quantity'],
                    (float) $l['unit_price'],
                    \App\Models\InventoryMovement::TYPE_PURCHASE,
                    $branchId,
                    ['type' => 'purchase_order', 'id' => $po->id, 'number' => $po->po_number],
                    null,
                    Auth::guard('fbrpos')->id()
                );
            }
            return $po;
        });
    }

    /**
     * Sticky defaults for the save-and-continue flow (Task 1261): the next
     * blank form keeps the tax mode, UoM, price-editable choice, supplier and
     * entry mode of what was just saved. Checkbox absence is ambiguous in
     * multi mode (the single-mode field is disabled) — default editable=true
     * there, matching the create default.
     */
    private function productFormStickyDefaults(Request $request, ?int $supplierId, string $mode): array
    {
        return [
            'tax_type' => $request->tax_type,
            'default_tax_rate' => $request->default_tax_rate,
            'is_third_schedule' => $request->boolean('is_third_schedule'),
            'uom' => \App\Services\PosUnitCatalog::normalize($request->uom) ?: \App\Services\PosUnitCatalog::defaultFor(Company::find((int) app('currentCompanyId'))),
            'is_price_editable' => $request->has('is_price_editable') ? $request->boolean('is_price_editable') : true,
            'supplier_id' => $supplierId,
            'entry_mode' => $mode,
        ];
    }

    public function toggleProduct($id)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        $companyId = app('currentCompanyId');
        $product = Product::where('company_id', $companyId)->findOrFail($id);
        $product->update(['is_active' => !$product->is_active]);
        return redirect()->route('fbrpos.products')->with('success', __('pos.product_status_updated'));
    }

    /**
     * Toggle a single product's sale-screen visibility (show_on_sale).
     * Hidden products stay searchable + billable — they only leave the grid.
     */
    public function toggleProductSale($id)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        $companyId = app('currentCompanyId');
        $product = Product::where('company_id', $companyId)->findOrFail($id);
        $product->update(['show_on_sale' => !$product->show_on_sale]);
        return back()->with('success', $product->show_on_sale ? __('pos.product_visible_on_sale') : __('pos.product_hidden_from_sale'));
    }

    /**
     * Bulk hide/show ALL products on the sale-screen grid (port of the PRA
     * NestPOS bulk toggle). Admin-only. Uses the show_on_sale flag, so hidden
     * products stay searchable + billable exactly like single-hide.
     * NOTE: FBR products have no category column, so there is no category scope.
     */
    public function bulkToggleSale(Request $request)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            abort(403, 'Only admin can bulk-change sale screen visibility.');
        }
        $request->validate([
            'action' => 'required|in:hide,show',
        ]);
        $companyId = app('currentCompanyId');
        $show = $request->action === 'show';

        // Only flip rows actually in the opposite state so the flashed
        // count = products genuinely affected.
        $count = Product::where('company_id', $companyId)
            ->where('show_on_sale', !$show)
            ->update(['show_on_sale' => $show]);

        $msg = $show
            ? __('pos.products_shown_scope', ['count' => number_format($count), 'scope' => ''])
            : __('pos.products_hidden_scope', ['count' => number_format($count), 'scope' => '']);
        return back()->with('success', $msg);
    }

    public function destroyProduct($id)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        $companyId = app('currentCompanyId');
        $product = Product::where('company_id', $companyId)->findOrFail($id);
        $name = $product->name;
        $product->delete();
        return redirect()->route('fbrpos.products')->with('success', __('pos.product_deleted_named', ['name' => $name]));
    }

    /**
     * POST /fbr-pos/products/bulk — admin-only bulk ops on selected products
     * or every product matching the current name/HS-code search. FBR tax
     * coupling differs from PRA: exemption lives on tax_type (not a separate
     * flag), and Third Schedule forces tax_type='exempt' + rate 0 — same rule
     * as storeProduct.
     */
    public function bulkProductAction(Request $request)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') {
            abort(403, 'Only admin can bulk-manage products.');
        }
        $companyId = app('currentCompanyId');
        $allMatching = $request->boolean('all_matching');
        $rules = [
            'action' => 'required|string|in:activate,deactivate,delete,sale_show,sale_hide,price,price_percent,exempt_on,exempt_off,third_on,third_off',
            'all_matching' => 'nullable|boolean',
            'search' => 'nullable|string|max:255',
            'price_value' => 'nullable|numeric|min:0|max:10000000',
            'percent_value' => 'nullable|numeric|min:-90|max:500',
        ];
        if ($allMatching) {
            $rules['ids'] = 'nullable|array';
        } else {
            $rules['ids'] = 'required|array|min:1';
        }
        $rules['ids.*'] = 'integer';
        $request->validate($rules);

        $query = $allMatching
            ? $this->fbrProductListQuery($companyId, $request->input('search', ''))
            : Product::where('company_id', $companyId)->whereIn('id', $request->ids);
        $count = (clone $query)->count();

        switch ($request->action) {
            case 'activate':
                $query->update(['is_active' => true]);
                $msg = __('pos.products_activated_count', ['count' => $count]);
                break;
            case 'deactivate':
                $query->update(['is_active' => false]);
                $msg = __('pos.products_deactivated_count', ['count' => $count]);
                break;
            case 'sale_show':
                $query->update(['show_on_sale' => true]);
                $msg = __('pos.products_shown_scope', ['count' => number_format($count), 'scope' => '']);
                break;
            case 'sale_hide':
                $query->update(['show_on_sale' => false]);
                $msg = __('pos.products_hidden_scope', ['count' => number_format($count), 'scope' => '']);
                break;
            case 'price':
                if ($request->input('price_value') === null || $request->input('price_value') === '') {
                    return back()->with('error', __('pos.enter_new_price'));
                }
                $newPrice = round((float) $request->input('price_value'), 2);
                $query->update(['default_price' => $newPrice]);
                $msg = __('pos.products_price_set', ['count' => $count, 'price' => $newPrice]);
                break;
            case 'price_percent':
                // SQL-side so big selections stay one UPDATE (PRA convention).
                $pct = (float) $request->input('percent_value');
                if ($request->input('percent_value') === null || $request->input('percent_value') === '' || abs($pct) < 0.001) {
                    return back()->with('error', __('pos.enter_percent'));
                }
                $factor = sprintf('%.6F', 1 + $pct / 100);
                $query->update(['default_price' => DB::raw("ROUND(GREATEST(default_price * {$factor}, 0), 2)")]);
                $msg = __('pos.products_price_updated_pct', ['count' => $count, 'pct' => ($pct > 0 ? "+{$pct}%" : "{$pct}%")]);
                break;
            case 'exempt_on':
                // FBR coupling: exempt = tax_type + rate 0 (storeProduct rule).
                $query->update(['tax_type' => 'exempt', 'default_tax_rate' => 0]);
                $msg = __('pos.products_tax_exempt_on', ['count' => $count]);
                break;
            case 'exempt_off':
                // Back to standard-rated (18%) — matches storeProduct's taxable
                // default; per-product custom rates are set on the edit form.
                $query->update(['tax_type' => 'taxable', 'default_tax_rate' => 18]);
                $msg = __('pos.products_tax_exempt_off', ['count' => $count]);
                break;
            case 'third_on':
                // Third Schedule ON → tax_type='exempt' + rate 0 (storeProduct
                // coupling). Schema guard: column may not exist on prod yet.
                // MRP invariant (Task 1276): only products with a positive MRP
                // may be flagged — the rest are SKIPPED and reported, never
                // silently flipped into invalid Third Schedule state.
                if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'is_third_schedule')) {
                    $eligible = (clone $query)->whereNotNull('mrp')->where('mrp', '>', 0);
                    $eligibleCount = (clone $eligible)->count();
                    $skippedCount = $count - $eligibleCount;
                    if ($eligibleCount > 0) {
                        $eligible->update(['is_third_schedule' => true, 'tax_type' => 'exempt', 'default_tax_rate' => 0]);
                    }
                    if ($skippedCount > 0) {
                        $combined = __('pos.products_third_on', ['count' => $eligibleCount])
                            . ' — ' . __('pos.fbr_bulk_third_skipped_mrp', ['count' => $skippedCount]);
                        return back()->with($eligibleCount > 0 ? 'success' : 'error', $combined);
                    }
                    $msg = __('pos.products_third_on', ['count' => $eligibleCount]);
                } else {
                    $msg = __('pos.products_third_on', ['count' => $count]);
                }
                break;
            case 'third_off':
                if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'is_third_schedule')) {
                    $query->update(['is_third_schedule' => false]);
                }
                $msg = __('pos.products_third_off', ['count' => $count]);
                break;
            case 'delete':
                // FBR products carry no image files — plain delete (same as
                // destroyProduct; sold lines keep their snapshot columns).
                $query->delete();
                $msg = __('pos.products_deleted_count', ['count' => $count]);
                break;
            default:
                $msg = __('pos.no_action_taken');
        }

        return back()->with('success', $msg);
    }

    /**
     * GET /fbr-pos/products/labels — barcode/price label print page (Task 1272,
     * PRA port + picker upgrade). Bakes the WHOLE catalog so the page itself
     * offers search / select-all / quick filters / per-product quantity and
     * thermal-roll + A4 format presets; ?ids= preselects rows (products list
     * selection). Browser print — silent-print hook waits on the FBR printer
     * settings task. Not admin-gated (parity with PRA: cashiers print labels).
     */
    public function productLabels(Request $request)
    {
        $companyId = app('currentCompanyId');
        $preselectedIds = array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids', '')))));
        $products = Product::where('company_id', $companyId)->orderBy('name')->get();
        $company = Company::find($companyId);
        return view('fbr-pos.product-labels', compact('products', 'company', 'preselectedIds'));
    }

    // ═══════════════════════════════════════════════════════════════════
    // 🛠 Services (Task 1272 — PRA port): non-stock service items (repairs,
    // fittings). Shared pos_services table (company-scoped, panel-agnostic);
    // admin-gated in-controller per FBR convention. Sold as product_id-NULL
    // lines carrying the service's tax_rate / is_tax_exempt.
    // ═══════════════════════════════════════════════════════════════════

    public function services()
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage services.');
        $companyId = app('currentCompanyId');
        $services = \App\Models\PosService::where('company_id', $companyId)->orderBy('name')->get();
        return view('fbr-pos.services', compact('services'));
    }

    public function storeService(Request $request)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage services.');
        $companyId = app('currentCompanyId');
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'description' => 'nullable|string',
        ]);

        \App\Models\PosService::create([
            'company_id' => $companyId,
            'name' => $request->name,
            'description' => $request->description,
            'price' => $request->price,
            'tax_rate' => $request->tax_rate ?? 0,
            'is_active' => true,
            'is_tax_exempt' => $request->has('is_tax_exempt'),
        ]);

        return back()->with('success', __('pos.service_added_success'));
    }

    public function updateService(Request $request, $id)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage services.');
        $companyId = app('currentCompanyId');
        $service = \App\Models\PosService::where('company_id', $companyId)->findOrFail($id);

        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $service->update([
            'name' => $request->name,
            'description' => $request->description,
            'price' => $request->price,
            'tax_rate' => $request->tax_rate ?? $service->tax_rate,
            'is_active' => $request->has('is_active'),
            'is_tax_exempt' => $request->has('is_tax_exempt'),
        ]);

        return back()->with('success', __('pos.service_updated_success'));
    }

    public function deleteService($id)
    {
        if (Auth::guard('fbrpos')->user()->role !== 'company_admin') abort(403, 'Only admin can manage services.');
        $companyId = app('currentCompanyId');
        \App\Models\PosService::where('company_id', $companyId)->findOrFail($id)->delete();
        return back()->with('success', __('pos.service_deleted'));
    }

    // ═══════════════════════════════════════════════════════════════════
    // 📦 Product Excel export/template/import — FBR mirror of the PRA POS
    // round-trip (PosController::downloadProductTemplate / importProducts).
    // Real .xlsx (never CSV: barcodes mangle to 8.9E+12), SKU/Barcode written
    // as EXPLICIT strings, Third Schedule Yes/No round-trip with the
    // third-schedule-implies-0-tax rule.
    // ═══════════════════════════════════════════════════════════════════

    /** Category-aware blank-template samples and their import skip signatures. */
    private function fbrImportSampleRows(?Company $company): array
    {
        return collect(\App\Support\PosVocabulary::for($company)['import_rows'])
            ->values()
            ->map(function (array $row, int $index) {
                [$name, , $price, $unit] = $row;
                $sku = 'SAMPLE-' . ($index + 1);
                return [
                    'signature' => [$name, (float) $price, $sku],
                    'row' => [$name, (float) $price, '', $sku, '', 0, $unit, 'No', 'No', '', ''],
                ];
            })
            ->all();
    }

    public function downloadProductTemplate()
    {
        // Route sits behind fbrpos auth; extra belt-and-braces admin check like the
        // other product actions (null user = direct/CLI test invocation, allowed).
        $u = Auth::guard('fbrpos')->user();
        if ($u && $u->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        if ($resp = $this->fbrPlanGate('excel_enabled')) return $resp;

        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $existingProducts = Product::where('company_id', $companyId)->orderBy('name')->get();

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Products');

        // A..J — FBR product columns (no Description/Category on the products table;
        // HS Code replaces them; the rest mirrors the PRA set incl. Third Schedule).
        // J = MRP: required on import for Third Schedule rows (Task 1276), so the
        // export MUST round-trip it or an exported file can't be re-imported.
        // Column K = Pack Size (Peti) — pieces per carton, Peti Rate (Task 1414).
        $headers = ['Name', 'Price', 'HS Code', 'SKU', 'Barcode', 'Tax Rate %', 'Unit (UOM)', 'Tax Exempt (Yes/No)', 'Third Schedule (Yes/No)', 'MRP (Retail Price)', 'Pack Size (Peti)'];
        // 💊 Pharmacy Mode (Task 1558): L..U carry the medicine catalogue so the
        // bulk round trip is complete — a pharmacy that exports, edits salt
        // names in Excel and re-imports must not silently lose them. Columns
        // appear ONLY for a pharmacy; every other shop's file is unchanged.
        $pharmacyExcel = \App\Services\PosFeatureService::pharmacyLive($company);
        if ($pharmacyExcel) {
            $headers = array_merge($headers, [
                'Generic / Salt', 'Strength', 'Dosage Form', 'Manufacturer', 'Drug Schedule',
                'Prescription Required (Yes/No)', 'Shelf Location', 'Strips per Pack', 'Units per Strip', 'Loose Sale (Yes/No)',
            ]);
            // V = DRAP Reg No (Task 1579) — the catalogue alias the importer matches on.
            if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'drap_reg_no')) {
                $headers[] = 'DRAP Reg No';
            }
        }
        $drapExcel = $pharmacyExcel && \Illuminate\Support\Facades\Schema::hasColumn('products', 'drap_reg_no');
        $lastCol = $drapExcel ? 'V' : ($pharmacyExcel ? 'U' : 'K');
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:' . $lastCol . '1')->getFont()->setBold(true);
        $sheet->getStyle('A1:' . $lastCol . '1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('BFDBFE');
        $widths = ['A' => 32, 'B' => 10, 'C' => 16, 'D' => 14, 'E' => 18, 'F' => 11, 'G' => 12, 'H' => 18, 'I' => 20, 'J' => 16, 'K' => 16];
        if ($pharmacyExcel) {
            $widths += ['L' => 26, 'M' => 12, 'N' => 14, 'O' => 22, 'P' => 14, 'Q' => 26, 'R' => 14, 'S' => 14, 'T' => 14, 'U' => 16, 'V' => 14];
        }
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        // SKU + Barcode + HS Code columns forced to TEXT so Excel never converts
        // long codes to scientific notation or strips leading zeros.
        $sheet->getStyle('C:E')->getNumberFormat()
            ->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);

        $rowNum = 2;
        if ($existingProducts->isEmpty()) {
            foreach ($this->fbrImportSampleRows($company) as $sample) {
                $this->writeFbrProductRow($sheet, $rowNum++, $sample['row']);
            }
        } else {
            foreach ($existingProducts as $p) {
                $this->writeFbrProductRow($sheet, $rowNum++, array_merge([
                    $p->name,
                    (float) $p->default_price,
                    $p->hs_code ?? '',
                    $p->sku ?? '',
                    $p->barcode ?? '',
                    (float) ($p->default_tax_rate ?? 0),
                    $p->uom ?? 'U',
                    ($p->tax_type ?? '') === 'exempt' ? 'Yes' : 'No',
                    !empty($p->is_third_schedule) ? 'Yes' : 'No',
                    ($p->mrp !== null && (float) $p->mrp > 0) ? (float) $p->mrp : '',
                    // Pack Size (Peti Rate, Task 1414): blank when not a peti product.
                    ((int) ($p->pack_size ?? 0) > 0) ? (int) $p->pack_size : '',
                ], $pharmacyExcel ? [
                    $p->generic_name ?? '',
                    $p->strength ?? '',
                    $p->dosage_form ?? '',
                    $p->manufacturer ?? '',
                    $p->drug_schedule ?? '',
                    !empty($p->prescription_required) ? 'Yes' : 'No',
                    $p->shelf_location ?? '',
                    ((int) ($p->strips_per_pack ?? 0) > 0) ? (int) $p->strips_per_pack : '',
                    ((int) ($p->units_per_strip ?? 0) > 0) ? (int) $p->units_per_strip : '',
                    !empty($p->allow_loose_sale) ? 'Yes' : 'No',
                ] : [], $drapExcel ? [(string) ($p->drap_reg_no ?? '')] : []));
            }
        }

        $filename = $existingProducts->isEmpty() ? 'fbr_products_template.xlsx' : 'fbr_products_export.xlsx';
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    private function writeFbrProductRow($sheet, int $rowNum, array $vals): void
    {
        // A..J = Name, Price, HS Code, SKU, Barcode, Tax %, UOM, Tax Exempt, Third Schedule, MRP.
        // HS Code/SKU/Barcode written as EXPLICIT strings (Excel would otherwise turn
        // 8964000112345 into 8.964E+12 the moment the file is opened).
        $sheet->setCellValue('A' . $rowNum, $vals[0]);
        $sheet->setCellValue('B' . $rowNum, $vals[1]);
        $sheet->setCellValueExplicit('C' . $rowNum, (string) $vals[2], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('D' . $rowNum, (string) $vals[3], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('E' . $rowNum, (string) $vals[4], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->setCellValue('F' . $rowNum, $vals[5]);
        $sheet->setCellValue('G' . $rowNum, $vals[6]);
        $sheet->setCellValue('H' . $rowNum, $vals[7] ?? 'No');
        $sheet->setCellValue('I' . $rowNum, $vals[8] ?? 'No');
        $sheet->setCellValue('J' . $rowNum, $vals[9] ?? '');
        // K = Pack Size (Peti Rate, Task 1414) — plain integer or blank.
        $sheet->setCellValue('K' . $rowNum, $vals[10] ?? '');
        // 💊 L..U = the pharmacy medicine catalogue (Task 1558) — written only
        // when the caller supplied them, so a non-pharmacy row still ends at K.
        foreach (['L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'U'] as $offset => $col) {
            if (!array_key_exists(11 + $offset, $vals)) {
                break;
            }
            $sheet->setCellValue($col . $rowNum, $vals[11 + $offset]);
        }
        // V = DRAP Reg No (Task 1579) — explicit string, leading zeros matter ("019809").
        if (array_key_exists(21, $vals)) {
            $sheet->setCellValueExplicit('V' . $rowNum, (string) $vals[21], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
    }

    public function importProducts(Request $request)
    {
        $u = Auth::guard('fbrpos')->user();
        if ($u && $u->role !== 'company_admin') abort(403, 'Only admin can manage products.');
        if ($resp = $this->fbrPlanGate('excel_enabled')) return $resp;

        $companyId = app('currentCompanyId');
        $templateSamples = $this->fbrImportSampleRows(Company::find($companyId));

        // Subscription access gate (Task 361): the route deliberately has no
        // plan.limit middleware (an at-cap shop must still be able to run an
        // UPDATE-only import — the middleware 403s the whole request at cap),
        // so the middleware's Step-1 access check is applied here instead.
        // Per-row plan cap is enforced in the loop below.
        // FAIL CLOSED: no exception swallowing — an access-evaluation failure
        // aborts the request. The only pass-through is the narrow schema-compat
        // guard for minimal test schemas without a subscriptions table.
        if (\Illuminate\Support\Facades\Schema::hasTable('subscriptions')) {
            $accessCompany = Company::find($companyId);
            if ($accessCompany) {
                $access = \App\Services\SubscriptionAccessService::hasAccess($accessCompany);
                if (!$access['allowed']) {
                    return back()->with('error', \App\Services\SubscriptionAccessService::localizedLockReason($access['reason']));
                }
            }
        }

        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt,xlsx,xls|max:5120',
        ], [
            'csv_file.mimes' => 'File Excel (.xlsx) ya CSV honi chahiye.',
            'csv_file.max' => 'File 5 MB se choti honi chahiye.',
        ]);

        $file = $request->file('csv_file');
        $ext = strtolower($file->getClientOriginalExtension());

        try {
            $rows = in_array($ext, ['xlsx', 'xls'], true)
                ? $this->readFbrImportRowsExcel($file->getRealPath())
                : $this->readFbrImportRowsCsv($file->getRealPath());
        } catch (\Throwable $e) {
            Log::error('FBR POS product import parse failed: ' . $e->getMessage());
            return back()->with('error', __('pos.file_unreadable'));
        }

        if (count($rows) < 2) {
            return back()->with('error', __('pos.file_empty_rows'));
        }
        if (count($rows) > 5001) {
            return back()->with('error', __('pos.file_max_products'));
        }

        $header = array_map(function ($h) {
            return strtolower(trim(preg_replace('/[\x{FEFF}]/u', '', (string) $h)));
        }, $rows[0]);

        $nameIdx = $this->findFbrColumn($header, ['name', 'product name', 'product', 'item name', 'item']);
        $priceIdx = $this->findFbrColumn($header, ['price', 'sale price', 'rate', 'unit price', 'price (rs)', 'price rs', 'default price']);

        if ($nameIdx === false || $priceIdx === false) {
            return back()->with('error', __('pos.file_missing_name_price'));
        }

        $hsIdx = $this->findFbrColumn($header, ['hs code', 'hs_code', 'hscode', 'pct code', 'pct']);
        $skuIdx = $this->findFbrColumn($header, ['sku', 'code', 'item code', 'product code']);
        $barcodeIdx = $this->findFbrColumn($header, ['barcode', 'bar code', 'ean']);
        $taxIdx = $this->findFbrColumn($header, ['tax rate %', 'tax rate', 'tax_rate', 'tax', 'tax %']);
        $uomIdx = $this->findFbrColumn($header, ['unit (uom)', 'unit', 'uom']);
        $importUomDefault = \App\Services\PosUnitCatalog::defaultFor(Company::find($companyId));
        $exemptIdx = $this->findFbrColumn($header, ['tax exempt (yes/no)', 'tax exempt', 'exempt (yes/no)', 'exempt', 'tax_exempt', 'is_tax_exempt']);
        // Third Schedule column: round-trip Yes/No; blank = leave flag as-is.
        $thirdIdx = $this->findFbrColumn($header, ['third schedule (yes/no)', 'third schedule', 'third_schedule', 'is_third_schedule', 'third']);
        // MRP column (Task 1276): Third Schedule rows must carry a retail price —
        // same invariant as the product forms.
        $mrpIdx = $this->findFbrColumn($header, ['mrp (retail price)', 'mrp', 'retail price', 'retail_price']);
        // Pack Size (Peti Rate, Task 1414): pieces per carton — blank keeps the
        // product out of the peti feature. Column absent entirely ⇒ never touched.
        $packIdx = $this->findFbrColumn($header, ['pack size (peti)', 'pack size', 'pack_size', 'peti', 'peti size', 'carton size']);
        $hasPackCol = \Illuminate\Support\Facades\Schema::hasColumn('products', 'pack_size');

        // 💊 Pharmacy Mode (Task 1558): the medicine catalogue columns. Resolved
        // only for a pharmacy AND only when the column really exists, so a
        // general store's import walks exactly the code it always did, and an
        // exported pharmacy file re-imports without losing its salt names.
        $pharmacyImport = \App\Services\PosFeatureService::pharmacyLive(Company::find($companyId));
        $phIdx = [];
        if ($pharmacyImport) {
            $phAliases = [
                'generic_name' => ['generic / salt', 'generic/salt', 'generic name', 'generic', 'salt', 'salt name', 'formula'],
                'strength' => ['strength', 'potency', 'mg'],
                'dosage_form' => ['dosage form', 'dosage_form', 'form', 'type'],
                'manufacturer' => ['manufacturer', 'company', 'maker', 'brand company'],
                'drug_schedule' => ['drug schedule', 'drug_schedule', 'schedule'],
                'prescription_required' => ['prescription required (yes/no)', 'prescription required', 'prescription', 'rx', 'rx required'],
                'shelf_location' => ['shelf location', 'shelf_location', 'shelf', 'rack', 'rack location'],
                'strips_per_pack' => ['strips per pack', 'strips_per_pack', 'strips'],
                'units_per_strip' => ['units per strip', 'units_per_strip', 'tablets per strip', 'units'],
                'allow_loose_sale' => ['loose sale (yes/no)', 'loose sale', 'allow_loose_sale', 'loose'],
                // Task 1579: DRAP registration number — also an extra match alias below.
                'drap_reg_no' => ['drap reg no', 'drap reg no.', 'drap reg', 'drap registration no', 'drap registration number', 'drap_reg_no', 'reg no', 'reg. no', 'registration no', 'registration number', 'drap'],
            ];
            foreach ($phAliases as $column => $aliases) {
                if (!\Illuminate\Support\Facades\Schema::hasColumn('products', $column)) {
                    continue;
                }
                $found = $this->findFbrColumn($header, $aliases);
                if ($found !== false) {
                    $phIdx[$column] = $found;
                }
            }
        }
        /**
         * Read this row's medicine cells. A BLANK cell always means "leave it
         * alone" — never "clear it" — because the most common pharmacy import
         * is a partial price-update file, and wiping a salt name the shop typed
         * by hand would be worse than ignoring the column entirely.
         */
        $readPharmacyCells = function (array $data) use ($phIdx): array {
            $out = [];
            foreach ($phIdx as $column => $idx) {
                $raw = trim((string) ($data[$idx] ?? ''));
                if ($raw === '') {
                    continue;
                }
                if (in_array($column, ['prescription_required', 'allow_loose_sale'], true)) {
                    $out[$column] = in_array(strtolower($raw), ['yes', 'y', '1', 'true', 'haan', 'han'], true);
                } elseif (in_array($column, ['strips_per_pack', 'units_per_strip'], true)) {
                    $n = (int) round((float) preg_replace('/[^0-9.\-]/', '', $raw));
                    if ($n >= 1) {
                        $out[$column] = $n;
                    }
                } elseif ($column === 'dosage_form') {
                    $v = strtolower($raw);
                    if (in_array($v, Product::DOSAGE_FORMS, true)) {
                        $out[$column] = $v;
                    }
                } elseif ($column === 'drug_schedule') {
                    $v = strtoupper($raw);
                    if (in_array($v, Product::DRUG_SCHEDULES, true)) {
                        $out[$column] = $v;
                    }
                } elseif ($column === 'drap_reg_no') {
                    // Excel may hand back 19809.0 for "019809" — keep digits, restore the DRAP 6-digit form.
                    $digits = preg_replace('/\.0+$/', '', $raw);
                    $digits = preg_replace('/\s+/', '', $digits);
                    if ($digits !== '') {
                        $out[$column] = mb_substr(ctype_digit($digits) ? str_pad($digits, 6, '0', STR_PAD_LEFT) : $digits, 0, 30);
                    }
                } else {
                    $out[$column] = mb_substr($raw, 0, 190);
                }
            }

            return $out;
        };

        // 🔒 ATOMIC QUOTA ADMISSION (Task 361 review): the whole catalog read +
        // allowance computation + row writes run in ONE transaction under a
        // company-row lock, so two simultaneous imports serialize — the second
        // recounts AFTER the first commits and can never double-spend the cap.
        DB::beginTransaction();
        try {
        Company::where('id', $companyId)->lockForUpdate()->get();

        // Preload the whole catalog ONCE — match precedence barcode → SKU → name.
        // Maps updated after each create so a duplicate row in the same file
        // updates instead of double-creating.
        $catalog = Product::where('company_id', $companyId)->get();
        $byBarcode = []; $bySku = []; $byName = []; $byDrap = [];
        foreach ($catalog as $p) {
            if (trim((string) $p->barcode) !== '') $byBarcode[strtolower(trim($p->barcode))] = $p;
            if (trim((string) $p->sku) !== '') $bySku[strtolower(trim($p->sku))] = $p;
            $byName[strtolower(trim($p->name))] = $p;
            // Task 1579: DRAP reg no alias. One reg no can cover several packs
            // of the same brand, so the alias only matches when it is UNIQUE in
            // this shop; otherwise the row falls through to the name match.
            if (isset($phIdx['drap_reg_no']) && trim((string) ($p->drap_reg_no ?? '')) !== '') {
                $k = trim((string) $p->drap_reg_no);
                $byDrap[$k] = array_key_exists($k, $byDrap) ? false : $p;
            }
        }

        $hasThirdCol = \Illuminate\Support\Facades\Schema::hasColumn('products', 'is_third_schedule');

        // Plan product cap (Task 361): the route middleware only gates ENTRY —
        // a shop 1 under its cap could still land 5,000 rows over. Creation
        // stops at the remaining allowance; UPDATES to existing products always
        // apply. null = unlimited.
        $planRemaining = \App\Services\PlanLimitService::remainingProductAllowance((int) $companyId, 'fbr');
        $planSkipped = 0;

        $added = 0; $updated = 0; $skipped = 0; $samplesSkipped = 0;
        $errors = [];

        for ($i = 1; $i < count($rows); $i++) {
            $data = $rows[$i];
            $rowNo = $i + 1;

            $name = trim((string) ($data[$nameIdx] ?? ''));
            $priceRaw = $data[$priceIdx] ?? '';
            $rowEmpty = true;
            foreach ($data as $cell) { if (trim((string) $cell) !== '') { $rowEmpty = false; break; } }
            if ($rowEmpty) continue;

            if ($name === '') { $errors[] = "Row {$rowNo}: naam khali hai"; $skipped++; continue; }

            $price = $this->cleanFbrImportNumber($priceRaw);
            if ($price === null || $price < 0) {
                $errors[] = "Row {$rowNo}: '{$name}' ki price samajh nahi aayi (" . trim((string) $priceRaw) . ")";
                $skipped++;
                continue;
            }

            $hsCode = $hsIdx !== false ? $this->cleanFbrImportCode($data[$hsIdx] ?? null) : null;
            $sku = $skuIdx !== false ? $this->cleanFbrImportCode($data[$skuIdx] ?? null) : null;
            $barcode = $barcodeIdx !== false ? $this->cleanFbrImportCode($data[$barcodeIdx] ?? null) : null;
            $tax = $taxIdx !== false ? $this->cleanFbrImportNumber($data[$taxIdx] ?? '') : null;
            // Unit cell: tolerant resolve against the ONE catalogue (code, alias
            // or label). Unknown text is treated like a blank cell — existing
            // rows keep their unit, new rows take the shop's category default —
            // so an import can never plant a code the sale screen rejects.
            $uom = $uomIdx !== false ? (\App\Services\PosUnitCatalog::resolve((string) ($data[$uomIdx] ?? '')) ?? '') : '';

            // Third Schedule cell: Yes/No (tolerant); blank = leave flag as-is.
            $thirdSchedule = null;
            if ($thirdIdx !== false) {
                $tsRaw = strtolower(trim((string) ($data[$thirdIdx] ?? '')));
                if ($tsRaw !== '') {
                    $thirdSchedule = in_array($tsRaw, ['yes', 'y', '1', 'true', 'haan', 'han'], true);
                }
            }

            // Exempt cell: Yes/No (tolerant); blank = leave existing tax_type as-is
            // (new products default taxable). Unrecognized value → clear warning.
            $exempt = null;
            if ($exemptIdx !== false) {
                $exRaw = strtolower(trim((string) ($data[$exemptIdx] ?? '')));
                if ($exRaw !== '') {
                    if (in_array($exRaw, ['yes', 'y', '1', 'true', 'haan', 'han', 'exempt'], true)) {
                        $exempt = true;
                    } elseif (in_array($exRaw, ['no', 'n', '0', 'false', 'nahi'], true)) {
                        $exempt = false;
                    } else {
                        $errors[] = "Row {$rowNo}: '{$name}' ke Tax Exempt column mein '" . trim((string) ($data[$exemptIdx] ?? '')) . "' samajh nahi aaya — Yes ya No likhein (value ignore hui)";
                    }
                }
            }
            // Tax Rate cell must be a number; 'exempt' written there is understood
            // (flag ON, rate 0), anything else non-numeric gets a clear warning.
            if ($taxIdx !== false && $tax === null) {
                $taxRaw = trim((string) ($data[$taxIdx] ?? ''));
                if ($taxRaw !== '') {
                    if (strcasecmp($taxRaw, 'exempt') === 0) {
                        $exempt = $exempt ?? true;
                        $tax = 0.0;
                    } else {
                        $errors[] = "Row {$rowNo}: '{$name}' ka Tax Rate '{$taxRaw}' samajh nahi aaya — number likhein (masalan 18), exempt ke liye Tax Exempt column mein Yes likhein";
                    }
                }
            }

            // Untouched template sample rows never become real products.
            foreach ($templateSamples as $sample) {
                $s = $sample['signature'];
                if (strcasecmp($name, $s[0]) === 0 && abs($price - $s[1]) < 0.001 && strcasecmp((string) $sku, $s[2]) === 0) {
                    $samplesSkipped++;
                    continue 2;
                }
            }

            $existing = null;
            if ($barcode !== null && isset($byBarcode[strtolower($barcode)])) $existing = $byBarcode[strtolower($barcode)];
            if (!$existing && $sku !== null && isset($bySku[strtolower($sku)])) $existing = $bySku[strtolower($sku)];
            if (!$existing && isset($phIdx['drap_reg_no'])) {
                $drapKey = $readPharmacyCells($data)['drap_reg_no'] ?? null;
                if ($drapKey !== null && !empty($byDrap[$drapKey])) $existing = $byDrap[$drapKey];
            }
            if (!$existing && isset($byName[strtolower($name)])) $existing = $byName[strtolower($name)];

            // Third Schedule implies exempt (which implies 0 tax below) —
            // mirrors storeProduct/updateProduct's rule.
            if ($thirdSchedule === true) { $exempt = true; }

            // Third Schedule needs a positive MRP (FBR retail-price invariant,
            // Task 1276): file value first, else the existing row's MRP.
            $mrpVal = $mrpIdx !== false ? $this->cleanFbrImportNumber($data[$mrpIdx] ?? '') : null;
            if ($mrpVal !== null && $mrpVal <= 0) { $mrpVal = null; }

            // Pack Size (Peti Rate, Task 1414): parse the cell only when the
            // column is present. Blank ⇒ null (leave as-is on update / not-a-peti
            // on create); a non-empty non-positive value ⇒ warn and ignore.
            $packVal = null;         // resolved integer to write, or null to skip write
            $packProvided = false;   // did this row actually carry a pack cell?
            if ($packIdx !== false) {
                $packRaw = trim((string) ($data[$packIdx] ?? ''));
                if ($packRaw !== '') {
                    $packNum = $this->cleanFbrImportNumber($packRaw);
                    if ($packNum !== null && $packNum >= 1) {
                        $packVal = (int) round($packNum);
                        $packProvided = true;
                    } else {
                        $errors[] = "Row {$rowNo}: '{$name}' ka Pack Size '{$packRaw}' samajh nahi aaya — poora number likhein (masalan 24)";
                    }
                }
            }
            if ($thirdSchedule === true) {
                $effMrp = $mrpVal ?? (float) ($existing->mrp ?? 0);
                if ($effMrp <= 0) {
                    $errors[] = "Row {$rowNo}: '{$name}' Third Schedule hai to MRP (retail price) zaroori hai — MRP column mein value dein";
                    $skipped++;
                    continue;
                }
            }

            // tax_type/default_tax_rate resolution (FBR model: taxable=18 / exempt=0 / custom=N):
            //   exempt Yes            → exempt, 0
            //   rate given, no exempt → 18 = taxable, else custom at that rate
            //   nothing given         → existing values (update) / taxable 18 (create)
            $resolveTax = function (?string $curType, $curRate) use ($exempt, $tax) {
                if ($exempt === true) return ['exempt', 0.0];
                if ($tax !== null) {
                    if ($exempt === false && abs($tax) < 0.001) return ['custom', 0.0];
                    if (abs($tax - 18.0) < 0.001) return ['taxable', 18.0];
                    if (abs($tax) < 0.001) return ['exempt', 0.0];
                    return ['custom', (float) $tax];
                }
                if ($exempt === false && $curType === 'exempt') {
                    // Explicit No on a currently-exempt product with no rate → taxable default.
                    return ['taxable', 18.0];
                }
                return [$curType, $curRate];
            };

            if ($existing) {
                [$newType, $newRate] = $resolveTax($existing->tax_type, (float) ($existing->default_tax_rate ?? 0));
                $updateData = [
                    'name' => $name,
                    'default_price' => $price,
                    'hs_code' => $hsCode !== null ? $hsCode : $existing->hs_code,
                    'sku' => $sku !== null ? $sku : $existing->sku,
                    'barcode' => $barcode !== null ? $barcode : $existing->barcode,
                    'uom' => $uom !== '' ? $uom : $existing->uom,
                    'tax_type' => $newType ?? 'taxable',
                    'default_tax_rate' => $newRate ?? 0,
                ];
                if ($hasThirdCol) {
                    $updateData['is_third_schedule'] = $thirdSchedule !== null ? $thirdSchedule : (bool) $existing->is_third_schedule;
                }
                if ($mrpVal !== null) {
                    $updateData['mrp'] = $mrpVal;
                }
                // Peti pack size (Task 1414): only overwrite when this row
                // actually supplied a valid value — a blank cell must not wipe
                // an existing product's pack size.
                if ($hasPackCol && $packProvided) {
                    $updateData['pack_size'] = $packVal;
                }
                // 💊 Medicine catalogue (Task 1558) — blank cells leave the
                // existing values alone (see $readPharmacyCells).
                $updateData += $readPharmacyCells($data);
                $existing->update($updateData);
                $updated++;
                $product = $existing;
            } else {
                // Plan cap: stop CREATING once remaining allowance is used up
                // (updates above still apply; skipped rows counted for the flash).
                if ($planRemaining !== null && $planRemaining <= 0) {
                    $planSkipped++;
                    continue;
                }
                [$newType, $newRate] = $resolveTax(null, null);
                $createData = [
                    'company_id' => $companyId,
                    'name' => $name,
                    'default_price' => $price,
                    'hs_code' => $hsCode,
                    'sku' => $sku,
                    'barcode' => $barcode,
                    'uom' => $uom !== '' ? $uom : $importUomDefault,
                    'tax_type' => $newType ?? 'taxable',
                    'default_tax_rate' => $newRate ?? 18,
                    'is_active' => true,
                    'show_on_sale' => true, // explicit — never trust the DB default (prod drift)
                ];
                if ($hasThirdCol) {
                    $createData['is_third_schedule'] = $thirdSchedule === true;
                }
                if ($mrpVal !== null) {
                    $createData['mrp'] = $mrpVal;
                }
                // Peti pack size (Task 1414): set on create only when provided.
                if ($hasPackCol && $packProvided) {
                    $createData['pack_size'] = $packVal;
                }
                $createData += $readPharmacyCells($data);
                $product = Product::create($createData);
                $added++;
                if ($planRemaining !== null) { $planRemaining--; }
            }

            // Keep maps fresh so later rows in the same file match this product.
            if ($barcode !== null) $byBarcode[strtolower($barcode)] = $product;
            if ($sku !== null) $bySku[strtolower($sku)] = $product;
            $byName[strtolower($name)] = $product;
            if (!empty($product->drap_reg_no) && isset($phIdx['drap_reg_no'])) {
                $k = (string) $product->drap_reg_no;
                if (!array_key_exists($k, $byDrap)) $byDrap[$k] = $product;
                elseif ($byDrap[$k] !== false && $byDrap[$k]->id !== $product->id) $byDrap[$k] = false;
            }
        }

        DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $parts = [];
        if ($added > 0) $parts[] = __('pos.import_new_products_added', ['count' => $added]);
        if ($updated > 0) $parts[] = __('pos.import_updated', ['count' => $updated]);
        if ($samplesSkipped > 0) $parts[] = __('pos.import_sample_rows_skipped', ['count' => $samplesSkipped]);
        if ($skipped > 0) $parts[] = __('pos.import_rows_skipped', ['count' => $skipped]);
        if ($planSkipped > 0) $parts[] = __('pos.import_plan_limit_skipped', ['count' => $planSkipped]);
        $msg = $parts ? implode(', ', $parts) . '.' : __('pos.import_no_rows');
        if (!empty($errors)) $msg .= __('pos.import_issues', ['issues' => implode('; ', array_slice($errors, 0, 5))]) . (count($errors) > 5 ? __('pos.import_more_suffix', ['count' => count($errors) - 5]) : '');

        if ($added === 0 && $updated === 0) {
            return back()->with('error', $msg);
        }
        return back()->with('success', $msg);
    }

    private function readFbrImportRowsExcel(string $path): array
    {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getActiveSheet();

        // Row-cap BEFORE materializing the sheet — a 5MB xlsx can hold hundreds of
        // thousands of rows (zip compression); toArray() on that would OOM shared
        // cPanel PHP before the post-parse count check ever ran.
        if ($sheet->getHighestDataRow() > 5001) {
            $spreadsheet->disconnectWorksheets();
            return array_fill(0, 5002, []); // triggers the friendly >5000 error upstream
        }

        $rows = $sheet->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();
        return $rows;
    }

    private function readFbrImportRowsCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        if (!$handle) throw new \RuntimeException('Could not open file');

        // Excel (regional settings) sometimes saves CSV with ; or TAB — auto-detect
        // from the header line instead of assuming comma.
        $firstLine = fgets($handle) ?: '';
        $delims = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($delims);
        $delim = array_key_first($delims);
        if ($delims[$delim] === 0) $delim = ',';
        rewind($handle);

        $rows = [];
        while (($data = fgetcsv($handle, 0, $delim)) !== false) {
            $rows[] = $data;
            if (count($rows) > 5002) break;
        }
        fclose($handle);
        return $rows;
    }

    // "Rs 1,200", "1200.50", "16%" → float; anything non-numeric → null.
    private function cleanFbrImportNumber($raw): ?float
    {
        if (is_int($raw) || is_float($raw)) return (float) $raw;
        $s = trim((string) $raw);
        if ($s === '') return null;
        $s = str_ireplace(['rs.', 'rs', 'pkr', '%'], '', $s);
        $s = str_replace([',', ' '], '', $s);
        if (!is_numeric($s)) return null;
        return (float) $s;
    }

    // SKU/Barcode/HS-code cleaner: Excel numeric cells arrive as floats
    // (8964000112345.0) and CSV round-trips arrive as scientific notation
    // ("8.964E+12") — both restored to plain digit strings. Empty → null
    // (never overwrite with blank).
    private function cleanFbrImportCode($raw): ?string
    {
        if ($raw === null) return null;
        if (is_int($raw)) return (string) $raw;
        if (is_float($raw)) {
            // Whole number → plain digits (barcodes); fractional → keep decimals
            // (HS codes like 3401.1100 must never truncate to "3401").
            return floor($raw) == $raw
                ? sprintf('%.0f', $raw)
                : rtrim(rtrim(sprintf('%.4f', $raw), '0'), '.');
        }
        $s = trim((string) $raw);
        if ($s === '') return null;
        if (preg_match('/^\d+(\.\d+)?E\+?\d+$/i', $s)) return sprintf('%.0f', (float) $s);
        if (preg_match('/^\d+\.0+$/', $s)) return preg_replace('/\.0+$/', '', $s);
        return $s;
    }

    private function findFbrColumn(array $header, array $names): int|false
    {
        foreach ($names as $name) {
            $idx = array_search($name, $header);
            if ($idx !== false) return $idx;
        }
        return false;
    }

    public function searchProducts(Request $request)
    {
        $companyId = app('currentCompanyId');
        $q = trim((string) $request->get('q', ''));
        $like = \App\Helpers\DbCompat::like();

        // Pharmacy Mode (Task 1558): a medical store's counter must be able to
        // find a medicine by its salt, strength or manufacturer — not only by
        // the brand printed on the box — and it must see the fields it bills
        // on. Both the extra search columns and the extra returned columns are
        // pharmacy-only, so a general store's payload stays exactly as it was.
        $pharmacy = \App\Services\PosFeatureService::pharmacyLive(Company::find($companyId));
        $extraSearch = [];
        $columns = ['id', 'name', 'hs_code', 'barcode', 'sku', 'default_price', 'is_price_editable', 'default_tax_rate', 'tax_type', 'uom'];
        if ($pharmacy) {
            foreach (['generic_name', 'manufacturer', 'strength'] as $c) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('products', $c)) {
                    $extraSearch[] = $c;
                }
            }
            foreach (['generic_name', 'strength', 'dosage_form', 'manufacturer', 'drug_schedule', 'prescription_required', 'shelf_location', 'strips_per_pack', 'units_per_strip', 'allow_loose_sale', 'mrp'] as $c) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('products', $c)) {
                    $columns[] = $c;
                }
            }
        }

        // A pharmacy typing "para" wants more than 15 hits — the same salt is
        // stocked under a dozen brands.
        $limit = $pharmacy ? 40 : 15;

        $products = Product::where('company_id', $companyId)
            ->where('is_active', true)
            ->where(function ($query) use ($q, $like, $extraSearch) {
                $query->where('name', $like, "%{$q}%")
                      ->orWhere('hs_code', $like, "%{$q}%")
                      ->orWhere('barcode', $like, "%{$q}%")
                      ->orWhere('sku', $like, "%{$q}%");
                foreach ($extraSearch as $col) {
                    $query->orWhere($col, $like, "%{$q}%");
                }
            })
            ->orderBy('name')
            ->take($limit)
            ->get($columns);

        // A loose count is divided by the units in a whole stocked pack, and
        // that number is derived (strips × units), not a column. The sale
        // screen bakes it for its own products, so a searched-in product must
        // arrive carrying the same figure or the two paths would price a
        // broken strip differently.
        if ($pharmacy) {
            $products->each(function ($p) {
                $p->setAttribute('loose_units_per_pack', (int) ($p->looseUnitsPerPack() ?? 0));
            });
        }

        return response()->json($products);
    }

    /**
     * 🔄 Auto-sync API — list FBR POS bills awaiting submission.
     * Returns bills with fbr_status IN (failed, offline, pending) AND no
     * fbr_invoice_number yet. Used by both header "Failed" modal and the
     * silent 30-sec poller in fbr-pos/create.blade.php.
     */
    public function apiFailedBills(Request $request)
    {
        $companyId = app('currentCompanyId');

        // Optional FBR integration (Sep 2026): a shop running WITHOUT FBR has
        // no FBR queue — pill and counters stay at zero. Bills created while
        // OFF are plain (fbr_status NULL) and can never enter this pool.
        $fbrCompany = Company::find($companyId);
        if ($fbrCompany && !$fbrCompany->fbr_reporting_enabled) {
            return response()->json([
                'success' => true,
                'reporting_off' => true,
                'count' => 0,
                'bills' => [],
                'config_error_count' => 0,
                'config_error_bills' => [],
            ]);
        }

        $baseQuery = FbrPosTransaction::where('company_id', $companyId)
            ->where(fn ($q) => \App\Services\TaxNestConnect\NativeCollectionBinding::excludeBound($q))
            ->whereNull('fbr_invoice_number')
            ->where(function ($q) {
                $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', 'local');
            });

        // Auto-retry pool: failed/offline/pending only — config_error intentionally excluded
        // so the 30-second auto-sync loop never picks up permanently-misconfigured bills.
        $bills = (clone $baseQuery)
            ->whereIn('fbr_status', ['failed', 'offline', 'pending'])
            ->orderBy('id', 'desc')
            ->limit(100)
            ->get(['id', 'invoice_number', 'customer_name', 'total_amount', 'fbr_status', 'fbr_response_code', 'fbr_error_message', 'created_at']);

        $mapBill = fn ($b) => [
            'id'             => (int) $b->id,
            'invoice_number' => $b->invoice_number,
            'customer_name'  => $b->customer_name,
            'total_amount'   => (float) $b->total_amount,
            'fbr_status'     => $b->fbr_status,
            'error_code'     => $b->fbr_response_code,
            // Task 627: asal wajah (timeout / HTTP code / FBR message) — F11 modal.
            'error_message'  => $b->fbr_error_message,
            'created_human'  => $b->created_at?->diffForHumans(),
            'created_at'     => $b->created_at?->toDateTimeString(),
        ];

        $data = $bills->map($mapBill);

        // Config-error bills: shown separately in the F11 panel with a "Fix Settings" note.
        // These are NOT in the auto-retry pool but ARE manually retryable (apiRetryFailed accepts them).
        $configErrorBills = (clone $baseQuery)
            ->where('fbr_status', 'config_error')
            ->orderBy('id', 'desc')
            ->limit(20)
            ->get(['id', 'invoice_number', 'customer_name', 'total_amount', 'fbr_status', 'fbr_response_code', 'fbr_error_message', 'created_at'])
            ->map($mapBill);

        return response()->json([
            'success'            => true,
            'count'              => $data->count(),
            'bills'              => $data,
            'config_error_bills' => $configErrorBills,
        ]);
    }

    /**
     * 🔄 Auto-sync API — retry a single failed FBR POS bill via JSON.
     * Race-safe atomic claim prevents duplicate FBR submissions on
     * double-click / concurrent poller / queued RetryFbrPosSubmissionJob.
     *
     * Accepts an optional JSON body flag: { "manual": true }
     *  - manual=true  → explicit user action (F11 panel Retry button):
     *      resets fbr_auto_retry_count to 0, no cap check.
     *  - manual=false (default, auto-sync tick):
     *      enforces SyncFbrPosOfflineInvoicesJob::MAX_AUTO_RETRY cap;
     *      increments counter on failure.
     */
    public function apiRetryFailed(Request $request, $id)
    {
        $companyId = app('currentCompanyId');
        $isManual  = (bool) $request->json('manual', false);
        $maxRetry  = \App\Jobs\SyncFbrPosOfflineInvoicesJob::MAX_AUTO_RETRY;

        // Auto-sync cap check: if the caller is the automated 30-second loop
        // (manual=false) and this bill has already exhausted its retry budget,
        // refuse immediately so the loop can never spin past the cap.
        if (!$isManual) {
            $capCheck = FbrPosTransaction::where('company_id', $companyId)
                ->where('id', $id)
                ->where(fn ($q) => \App\Services\TaxNestConnect\NativeCollectionBinding::excludeBound($q))
                ->whereNull('fbr_invoice_number')
                ->whereIn('fbr_status', ['failed', 'offline', 'pending'])
                ->where(function ($q) {
                    $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', 'local');
                })
                ->first(['fbr_auto_retry_count', 'fbr_status']);

            if ($capCheck && $capCheck->fbr_auto_retry_count >= $maxRetry) {
                return response()->json([
                    'success' => false,
                    'retry_exhausted' => true,
                    'message' => __('pos.retry_cap_reached'),
                ], 429);
            }
        }

        // Build the update payload for the atomic claim.
        // Manual retry resets the counter; auto retry leaves it untouched here
        // (incremented below on failure).
        $claimUpdate = ['fbr_status' => 'pending', 'fbr_submission_hash' => null];
        if ($isManual) {
            $claimUpdate['fbr_auto_retry_count'] = 0;
        }

        // Atomic claim: flip from failed/offline/pending/config_error → pending only if still
        // un-submitted. Conditional UPDATE returns affected-row count;
        // 0 = another caller already claimed it.
        // config_error is included here to allow MANUAL retry after the admin fixes settings
        // (POSID / token). The auto-sync loop never picks up config_error bills (apiFailedBills
        // only returns IN ('failed','offline','pending')), so this path is manual-only.
        $claimQuery = FbrPosTransaction::where('company_id', $companyId)
            ->where('id', $id)
            ->where(fn ($q) => \App\Services\TaxNestConnect\NativeCollectionBinding::excludeBound($q))
            ->whereNull('fbr_invoice_number')
            ->whereNull('fbr_submission_hash')
            ->whereIn('fbr_status', ['failed', 'offline', 'pending', 'config_error'])
            ->where(function ($q) {
                $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', 'local');
            });

        // Auto-sync: also enforce cap in the atomic claim to close the race window
        // between the cap check above and this UPDATE.
        if (!$isManual) {
            $claimQuery->where('fbr_auto_retry_count', '<', $maxRetry);
        }

        $claimed = $claimQuery->update($claimUpdate);

        if ($claimed === 0) {
            $tx = FbrPosTransaction::where('company_id', $companyId)->where('id', $id)->first();
            if (!$tx) {
                return response()->json(['success' => false, 'message' => __('pos.bill_not_found')], 404);
            }
            if ($tx->fbr_invoice_number) {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.already_submitted_fbr_num', ['number' => $tx->fbr_invoice_number]),
                ], 422);
            }
            if ($tx->invoice_mode === 'local') {
                return response()->json(['success' => false, 'message' => __('pos.local_bill_not_submitted_design')], 422);
            }
            // Could be cap-blocked (auto-sync raced with another tick).
            if (!$isManual && $tx->fbr_auto_retry_count >= $maxRetry) {
                return response()->json([
                    'success' => false,
                    'retry_exhausted' => true,
                    'message' => __('pos.retry_cap_reached'),
                ], 429);
            }
            return response()->json([
                'success' => false,
                'message' => __('pos.cannot_retry_status_changed', ['status' => $tx->fbr_status]),
            ], 409);
        }

        $transaction = FbrPosTransaction::where('company_id', $companyId)
            ->where('id', $id)
            ->with(['items', 'company'])
            ->first();

        try {
            $fbrService = new FbrService();
            $result = $fbrService->submitFbrPosTransaction($transaction);
            $transaction->refresh();

            if (($result['status'] ?? '') === 'success') {
                // Reset counter on success (belt-and-suspenders: FbrService may have already done it).
                FbrPosTransaction::where('id', $id)->update(['fbr_auto_retry_count' => 0]);
                return response()->json([
                    'success'   => true,
                    'submitted' => true,
                    'message'   => __('pos.fbr_submission_successful_num_short', ['number' => $transaction->fbr_invoice_number ?? 'N/A']),
                    'fbr_invoice_number' => $transaction->fbr_invoice_number,
                    'id' => $transaction->id,
                ]);
            }

            // Automated call: increment counter on failure so the cap is enforced
            // over time even if page refreshes reset the session-level 3-strike cap.
            if (!$isManual) {
                FbrPosTransaction::where('id', $id)->increment('fbr_auto_retry_count');
            }

            return response()->json([
                'success' => false,
                'message' => __('pos.fbr_retry_failed_errors', ['error' => implode(', ', $result['errors'] ?? [__('pos.unknown_error')])]),
            ], 422);
        } catch (\Throwable $e) {
            if (!$isManual) {
                FbrPosTransaction::where('id', $id)->increment('fbr_auto_retry_count');
            }
            return response()->json([
                'success' => false,
                'message' => __('pos.exception_error', ['error' => $e->getMessage()]),
            ], 500);
        }
    }

    public function lookupByBarcode(Request $request)
    {
        $companyId = app('currentCompanyId');
        $code = trim((string) $request->get('code', ''));
        if ($code === '') {
            return response()->json(['found' => false]);
        }
        $product = Product::where('company_id', $companyId)
            ->where('is_active', true)
            ->where(function ($q) use ($code) {
                $q->where('barcode', $code)->orWhere('sku', $code);
            })
            ->first(['id', 'name', 'hs_code', 'barcode', 'sku', 'default_price', 'is_price_editable', 'default_tax_rate', 'tax_type', 'uom']);

        if (!$product) {
            return response()->json(['found' => false]);
        }
        return response()->json(['found' => true, 'product' => $product]);
    }

    // ═══════════════════════════════════════════════════════════════════
    // 🌐 UNIVERSAL SALE SCREEN APIs (customer + quick product)
    // Mirrors the PRA universal endpoints' JSON shapes so the ported
    // fbr-pos/universal view works without frontend shape changes.
    // All scoped by company_id; customers live in the shared pos_customers table.
    // ═══════════════════════════════════════════════════════════════════

    public function apiCustomerSearch(Request $request)
    {
        $companyId = app('currentCompanyId');
        $q = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';

        if (strlen($q) < 2) {
            return response()->json(['customers' => []]);
        }

        [$customers, $ambiguous] = \App\Services\PosCustomerPhoneIdentity::checkoutSearch(
            (int) $companyId, trim($q), ['id', 'name', 'phone', 'email', 'address', 'khata_balance']
        );

        $result = [];
        foreach ($customers as $c) {
            $agg = FbrPosTransaction::where('company_id', $companyId)
                ->where('customer_id', $c->id)
                ->where('status', 'completed')
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount),0) as total')
                ->first();
            $totalOrders = (int) ($agg->cnt ?? 0);
            $result[] = [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'address' => $c->address,
                // Retail Core (Aug 2026): udhaar balance shown on the selected-customer card.
                'khata_balance' => round((float) ($c->khata_balance ?? 0), 2),
                'stats' => [
                    'total_orders' => $totalOrders,
                    'total_spent' => round((float) ($agg->total ?? 0), 2),
                    'is_frequent' => $totalOrders >= 5,
                ],
            ];
        }

        return response()->json(['customers' => $result, 'ambiguous' => $ambiguous]);
    }

    public function apiCustomerLookup(Request $request)
    {
        $companyId = app('currentCompanyId');
        $phone = $request->validate(['phone' => 'nullable|string|max:30'])['phone'] ?? '';

        if (strlen($phone) < 4) {
            return response()->json(['found' => false]);
        }

        $matches = \App\Services\PosCustomerPhoneIdentity::exactMatches((int) $companyId, $phone);
        $blocked = \App\Services\PosCustomerPhoneIdentity::automaticMatchBlock($matches);
        if ($blocked !== null) {
            return response()->json(['found' => false, $blocked => true]);
        }
        $customer = $matches->first();

        if (!$customer) {
            $partials = \App\Services\PosCustomerPhoneIdentity::phoneSuggestions((int) $companyId, $phone);

            return response()->json(['found' => false, 'suggestions' => $partials]);
        }

        $agg = FbrPosTransaction::where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount),0) as total, MAX(created_at) as last_at')
            ->first();

        return response()->json([
            'found' => true,
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'address' => $customer->address,
            ],
            'stats' => [
                'total_orders' => (int) ($agg->cnt ?? 0),
                'total_spent' => round((float) ($agg->total ?? 0), 2),
                'last_order_at' => $agg->last_at,
                'is_frequent' => (int) ($agg->cnt ?? 0) >= 5,
            ],
        ]);
    }

    public function apiCustomerStore(Request $request)
    {
        $companyId = app('currentCompanyId');

        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+().\s-]+$/u'],
            'address' => 'nullable|string|max:500',
        ]);
        if (strlen(\App\Services\PosCustomerPhoneIdentity::searchDigits($request->phone)) < 3) {
            return response()->json(['success' => false, 'message' => __('pos.customer_contact_invalid')], 422);
        }
        $result = \App\Services\PosCustomerPhoneIdentity::findOrCreateAtCheckout(
            (int) $companyId, $request->phone, $request->only(['name', 'address'])
        );

        return response()->json($result, $result['success'] ? 200 : 409);
    }

    public function apiCustomerHistory($id)
    {
        $companyId = app('currentCompanyId');
        $customer = \App\Models\PosCustomer::where('company_id', $companyId)->find($id);
        if (!$customer) {
            return response()->json(['error' => 'Not found'], 404);
        }

        $recentOrders = FbrPosTransaction::where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->with('items')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get()
            ->map(function ($t) {
                return [
                    'id' => $t->id,
                    'order_number' => $t->invoice_number,
                    'total' => (float) $t->total_amount,
                    'date' => $t->created_at->format('M d, g:i A'),
                    'items' => $t->items->map(fn($i) => [
                        'item_id' => $i->product_id,
                        'item_type' => $i->product_id ? 'product' : 'manual',
                        'name' => $i->item_name,
                        'qty' => (float) $i->quantity,
                        'price' => (float) $i->unit_price,
                    ]),
                ];
            });

        $favorites = FbrPosTransactionItem::whereHas('transaction', function ($q) use ($companyId, $customer) {
            $q->where('company_id', $companyId)
              ->where('customer_id', $customer->id)
              ->where('status', 'completed');
        })
        ->select('item_name', DB::raw('SUM(quantity) as total_qty'))
        ->groupBy('item_name')
        ->orderByDesc('total_qty')
        ->limit(5)
        ->get();

        $agg = FbrPosTransaction::where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount),0) as total')
            ->first();

        return response()->json([
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'total_orders' => (int) ($agg->cnt ?? 0),
            'total_spent' => round((float) ($agg->total ?? 0), 2),
            'recent_orders' => $recentOrders,
            'favorites' => $favorites->map(fn($f) => ['name' => $f->item_name, 'count' => (int) $f->total_qty]),
        ]);
    }

    /**
     * ⚡ Quick-create a product from the universal sale screen search box.
     * FBR defaults: standard 18% tax, UOM 'U', price editable. Cashier sets
     * price inline right after (apiQuickUpdatePrice). HS code left empty —
     * admin can fill it later from Products; store() falls back to default rate.
     */
    public function apiQuickCreateProduct(Request $request)
    {
        $companyId = app('currentCompanyId');
        // SERVER-SIDE GATE: quick-create exists ONLY for inventory-OFF companies (the UI
        // hides it when inventory is ON, but a direct POST must be refused too — otherwise
        // stock-tracked catalogs grow rows that bypass opening-stock / movement bookkeeping).
        $gateCompany = Company::find($companyId);
        if ($gateCompany && $gateCompany->inventory_enabled) {
            return response()->json(['ok' => false, 'error' => 'Quick-create is disabled while inventory tracking is ON. Use the Products page.'], 403);
        }
        $data = $request->validate([
            'name'     => 'required|string|max:255',
            'price'    => 'required|numeric|min:0',
            'barcode'  => 'nullable|string|max:64',
            // One unit catalogue (PosUnitCatalog) — same codes every surface uses.
            'uom'      => ['nullable', 'string', \App\Services\PosUnitCatalog::rule()],
            'tax_mode' => 'nullable|in:standard,exempt,custom',
            'tax_rate' => 'nullable|required_if:tax_mode,custom|numeric|min:0|max:100',
            'hs_code'  => 'nullable|string|max:50',
            // Edit-mode (owner, Aug 2026): the popup reopens for an EXISTING unpriced
            // product — Save updates that row instead of creating/deduping a twin.
            'existing_id' => 'nullable|integer',
        ]);
        $name = trim($data['name']);
        if ($name === '') {
            return response()->json(['ok' => false, 'error' => 'Name required'], 422);
        }
        $barcode = isset($data['barcode']) ? (trim((string) $data['barcode']) ?: null) : null;
        // Tax mapping mirrors storeProduct: standard => taxable 18%, exempt => 0%, custom => given rate.
        $taxMode = $data['tax_mode'] ?? 'standard';
        $taxType = $taxMode === 'standard' ? 'taxable' : $taxMode;
        $taxRate = $taxMode === 'exempt' ? 0 : ($taxMode === 'custom' ? (float) ($data['tax_rate'] ?? 0) : 18);
        // DEDUPE (Aug 2026 scanner bug): repeated scanner Enters were quick-creating the
        // same barcode-named product on every scan. An active same-name (case-insensitive)
        // product is returned as-is instead of creating a twin row.
        // ATOMIC across concurrent requests (two terminals scanning the same unknown code
        // at the same instant): a MySQL named lock makes the check-then-insert a critical
        // section — no unique-index schema change needed (legit same-name products may
        // already exist historically). Scoped to the COMPANY (not company+name): dedupe
        // matches by name OR barcode, and two terminals scanning the same unknown barcode
        // with different typed names would otherwise take different per-name locks and
        // both insert. Quick-create is rare enough that a per-company section is free.
        // MySQL-only; the sqlite test env skips the lock (single-connection).
        // Subscription access gate (Task 362 review): the route deliberately has
        // no plan.limit middleware (the middleware 403s the whole request at cap,
        // breaking dedupe/reprice of EXISTING products for at-cap shops), so the
        // middleware's Step-1 access check is applied here instead — suspended/
        // expired/trial-ended shops are blocked before ANY write or dedupe read.
        // FAIL CLOSED: no exception swallowing. The only pass-through is the
        // narrow schema-compat guard for minimal test schemas.
        if (\Illuminate\Support\Facades\Schema::hasTable('subscriptions')) {
            $accessCompany = Company::find($companyId);
            if ($accessCompany) {
                $access = \App\Services\SubscriptionAccessService::hasAccess($accessCompany);
                if (!$access['allowed']) {
                    return response()->json(['ok' => false, 'error' => \App\Services\SubscriptionAccessService::localizedLockReason($access['reason'])], 403);
                }
            }
        }

        $lockName  = 'qc_prod_' . $companyId;
        $usingLock = DB::getDriverName() === 'mysql';
        $gotLock   = false;
        if ($usingLock) {
            $lockRow = DB::selectOne('SELECT GET_LOCK(?, 3) AS l', [$lockName]);
            $gotLock = (int) ($lockRow->l ?? 0) === 1;
            // Timed out waiting (l=0): proceed best-effort — the dedupe read below still
            // runs; behavior degrades to the pre-lock check-then-insert, never blocks a sale.
        }
        try {
            // Edit-mode: an explicit existing_id (popup reopened for an unpriced row) wins
            // over name/barcode dedupe — company-scoped, never cross-tenant.
            $existing = null;
            $viaId    = false;
            if (!empty($data['existing_id'])) {
                $existing = Product::where('company_id', $companyId)
                    ->where('is_active', true)
                    ->find((int) $data['existing_id']);
                $viaId = $existing !== null;
            }
            if (!$existing) {
                $existing = Product::where('company_id', $companyId)
                    ->where('is_active', true)
                    ->where(function ($q) use ($name, $barcode) {
                        $q->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
                        if ($barcode !== null) {
                            $q->orWhere('barcode', $barcode);
                        }
                    })
                    ->first();
            }
            if ($existing) {
                // OWNER (Aug 2026): an UNPRICED (Rs.0) row saved from the full-details popup
                // gets UPDATED — price always; missing barcode/hs filled; uom/tax taken over.
                // Priced rows are returned untouched (dedupe semantics unchanged).
                if ((float) $existing->default_price <= 0 && isset($data['price']) && (float) $data['price'] > 0) {
                    $existing->default_price    = (float) $data['price'];
                    if ($barcode !== null && !$existing->barcode) {
                        $existing->barcode = $barcode;
                    }
                    if (!empty($data['uom'])) {
                        $existing->uom = $data['uom'];
                    }
                    $existing->tax_type         = $taxType;
                    $existing->default_tax_rate = $taxRate;
                    $hsIn = isset($data['hs_code']) ? (trim((string) $data['hs_code']) ?: null) : null;
                    if ($hsIn !== null && !$existing->hs_code) {
                        $existing->hs_code = $hsIn;
                    }
                    // Name correction only in explicit edit-mode, and only when it doesn't
                    // collide with another active product (dedupe key stays trustworthy).
                    if ($viaId && $name !== '' && mb_strtolower($name) !== mb_strtolower($existing->name)) {
                        $nameClash = Product::where('company_id', $companyId)
                            ->where('is_active', true)
                            ->where('id', '!=', $existing->id)
                            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                            ->exists();
                        if (!$nameClash) {
                            $existing->name = $name;
                        }
                    }
                    $existing->save();
                }
                return response()->json([
                    'ok' => true,
                    'product' => [
                        'id'            => $existing->id,
                        'name'          => $existing->name,
                        'price'         => (float) $existing->default_price,
                        'category'      => 'Quick',
                        'type'          => 'product',
                        'image'         => null,
                        'is_tax_exempt' => $existing->tax_type === 'exempt',
                        'tax_rate'      => (float) ($existing->default_tax_rate ?? 0),
                        'hs_code'       => $existing->hs_code,
                        'uom'           => $existing->uom ?? 'U',
                        'barcode'       => $existing->barcode,
                        'sku'           => $existing->sku,
                        'hasRecipe'     => false,
                        'stockStatus'   => null,
                        'isQuickCreated'=> true,
                    ],
                ]);
            }
            // Plan product cap (Task 362): checked HERE — after dedupe/edit-mode —
            // so an at-cap shop can still scan/reprice EXISTING products via the
            // quick popup; only a genuinely NEW row is blocked. (The route-level
            // plan.limit middleware was removed for exactly this reason.)
            // 🔒 ATOMIC QUOTA ADMISSION (same pattern as importProducts): count +
            // insert run in ONE transaction under a company-row lock — the named
            // GET_LOCK above only covers MySQL; this holds on every driver.
            try {
                $product = DB::transaction(function () use ($companyId, $name, $barcode, $data, $taxRate, $taxType) {
                    Company::where('id', $companyId)->lockForUpdate()->get();
                    $remaining = \App\Services\PlanLimitService::remainingProductAllowance($companyId, 'fbr');
                    if ($remaining !== null && $remaining <= 0) {
                        throw new \App\Exceptions\PlanLimitReachedException();
                    }
                    return Product::create([
                        'company_id'       => $companyId,
                        'name'             => $name,
                        'barcode'          => $barcode,
                        'default_price'    => $data['price'] ?? 0,
                        'default_tax_rate' => $taxRate,
                        'tax_type'         => $taxType,
                        'uom'              => $data['uom'] ?? 'U',
                        'hs_code'          => isset($data['hs_code']) ? (trim((string) $data['hs_code']) ?: null) : null,
                        'sku'              => 'QC-' . substr((string) time(), -6) . '-' . strtoupper(substr(uniqid(), -3)),
                        'is_price_editable'=> true,
                        'is_active'        => true,
                    ]);
                });
            } catch (\App\Exceptions\PlanLimitReachedException $e) {
                return response()->json([
                    'ok' => false,
                    'error' => __('pos.product_limit_reached_error'),
                    'reason' => 'plan_limit',
                ], 403);
            }
            return response()->json([
                'ok' => true,
                'product' => [
                    'id'            => $product->id,
                    'name'          => $product->name,
                    'price'         => (float) $product->default_price,
                    'category'      => 'Quick',
                    'type'          => 'product',
                    'image'         => null,
                    'is_tax_exempt' => $taxType === 'exempt',
                    'tax_rate'      => (float) $taxRate,
                    'hs_code'       => $product->hs_code,
                    'uom'           => $product->uom ?? 'U',
                    'barcode'       => $product->barcode,
                    'sku'           => $product->sku,
                    'hasRecipe'     => false,
                    'stockStatus'   => null,
                    'isQuickCreated'=> true,
                ],
            ]);
        } finally {
            if ($usingLock && $gotLock) {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [$lockName]);
            }
        }
    }

    public function apiQuickUpdatePrice(Request $request, $id)
    {
        $companyId = app('currentCompanyId');
        $data = $request->validate([
            'price' => 'required|numeric|min:0',
        ]);
        $product = Product::where('company_id', $companyId)->where('id', $id)->first();
        if (!$product) {
            return response()->json(['ok' => false, 'error' => 'Not found'], 404);
        }
        $product->default_price = $data['price'];
        $product->save();
        return response()->json(['ok' => true, 'price' => (float) $product->default_price]);
    }

    // ══════════════════════ Task 1271: FBR sale-screen power pack ══════════════════════

    /**
     * POST /fbr-pos/settings/whatsapp-bill-toggle — Customize FBR POS toggle
     * (FBR twin of PosController::toggleWhatsappBill). Shares the company
     * columns pos_whatsapp_bill_enabled / pos_whatsapp_bill_auto_open (a
     * company is exactly one panel product; both flags already sit in
     * posConfigRev, so the SW-cached sale screen refreshes on toggle).
     */
    public function toggleWhatsappBill(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        // Company-wide setting exposed on the admin Customize page — require
        // an explicit admin role (posCashierBlocked() alone would wave through
        // kitchen/waiter/no-role accounts, which must never flip this).
        if (!$user || !$user->isPosAdmin()) {
            return response()->json(['success' => false, 'message' => __('pos.only_admin_change_setting')], 403);
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_whatsapp_bill_enabled')
            || !\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_whatsapp_bill_auto_open')) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_yet')], 503);
        }
        $update = [];
        if ($request->has('enabled')) {
            $update['pos_whatsapp_bill_enabled'] = $request->boolean('enabled');
        }
        if ($request->has('auto_open')) {
            $update['pos_whatsapp_bill_auto_open'] = $request->boolean('auto_open');
        }
        if (!$update) {
            return response()->json(['success' => false, 'message' => __('pos.setting_save_failed')], 422);
        }
        $companyId = app('currentCompanyId');
        // Plan gate: turning anything ON needs the plan; OFF always allowed.
        $turningOn = ($update['pos_whatsapp_bill_enabled'] ?? false)
            || ($update['pos_whatsapp_bill_auto_open'] ?? false);
        if ($turningOn && !\App\Services\PosFeatureService::planAllows(Company::find($companyId), 'whatsapp_enabled')) {
            return response()->json(['success' => false, 'message' => __('pos.wa_bill_plan_locked_api')], 403);
        }
        Company::where('id', $companyId)->update($update);
        return response()->json(['success' => true]);
    }

    /**
     * POST /fbr-pos/transaction/{id}/share-link — mint (or reuse) the public
     * share token for a FINAL bill. FBR twin of PosController::generateShareLink.
     * Provisionals (invoice_mode='local' + fbr_status='local') are still
     * editable — never mint a public token for them.
     */
    public function generateShareLink($id)
    {
        $companyId = app('currentCompanyId');
        $transaction = FbrPosTransaction::where('company_id', $companyId)->findOrFail($id);

        $company = Company::find($companyId);
        $shareOn = (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_whatsapp_bill_enabled')
                || (bool) ($company?->pos_whatsapp_bill_enabled ?? true))
            && \App\Services\PosFeatureService::planAllows($company, 'whatsapp_enabled');
        if (!$shareOn || $transaction->isDeliberateProvisional()) {
            return response()->json([
                'success' => false,
                'message' => __('pos.wa_share_not_allowed'),
            ], 422);
        }

        if (!$transaction->share_token) {
            $transaction->update([
                'share_token' => bin2hex(random_bytes(32)),
                'share_token_created_at' => now(),
            ]);
        }

        $shareUrl = url("/fbr-pos/invoice/share/{$transaction->share_token}");

        return response()->json(['url' => $shareUrl, 'token' => $transaction->share_token]);
    }

    /**
     * GET /fbr-pos/invoice/share/{token} — PUBLIC tokened bill PDF (no auth).
     * FBR twin of PosController::publicInvoicePdf. Serves the SAME A4 invoice
     * PDF the panel's Download button produces — FBR invoice number and the
     * Tax Asaan verification QR stay intact (compliance rule for this task).
     * 30-day expiry → 410; provisional → plain 404 response (never the
     * login-redirecting abort).
     */
    public function publicInvoicePdf($token)
    {
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            abort(404);
        }

        $transaction = FbrPosTransaction::where('share_token', $token)
            ->with(['items', 'creator'])
            ->firstOrFail();

        if ($transaction->share_token_created_at && $transaction->share_token_created_at < now()->subDays(30)) {
            abort(410, 'This share link has expired.');
        }

        // A deliberate provisional is still editable — even a stale token for
        // one must never render publicly. Promotion clears the local pair, so
        // the same token starts working once the bill becomes final. Direct
        // response, NOT abort(404): the global NotFound renderable would 302
        // an fbr-pos/* path to the panel login — wrong for a customer link.
        if ($transaction->isDeliberateProvisional()) {
            return response('This share link is no longer available.', 404);
        }

        $company = Company::find($transaction->company_id);
        if (!$company) {
            abort(404);
        }

        // Locale 'ur' → mPDF (Arabic OTL shaping); en/rur → DomPDF (same split
        // as downloadPdf). Public route carries no panel session — the PDF
        // renders in the company's default language.
        $locale = in_array($company->default_language ?? 'en', ['en', 'rur', 'ur'], true)
            ? $company->default_language : 'en';
        app()->setLocale($locale);
        if (app()->getLocale() === \App\Support\PosLocale::URDU_SCRIPT) {
            try {
                return \App\Support\MpdfRenderer::render(
                    'fbr-pos.invoice-pdf',
                    compact('transaction', 'company'),
                    'a4',
                    "FBR-POS-Invoice-{$transaction->invoice_number}.pdf",
                    true
                );
            } catch (\Throwable $e) {
                \Log::warning('mPDF render failed for FBR publicInvoicePdf, falling back to DomPDF Roman Urdu: ' . $e->getMessage());
            }
        }

        \App\Support\PosLocale::applyPdfSafeLocale();

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('fbr-pos.invoice-pdf', compact('transaction', 'company'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream("FBR-POS-Invoice-{$transaction->invoice_number}.pdf");
    }

    /**
     * POST /fbr-pos/products/search-mode — admin picks how the sale-screen
     * search matches names (FBR twin of PosController::productSearchMode).
     * Shared company column pos_product_search_mode (already in posConfigRev).
     */
    public function productSearchMode(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user || ($user->isPosCashier() ? $user->posCashierBlocked() : !$user->isPosAdmin())) {
            abort(403, 'Only POS administrators can change the product search mode.');
        }
        $request->validate(['mode' => 'required|in:prefix,any_word']);
        $company = Company::find(app('currentCompanyId'));
        if ($company && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_product_search_mode')) {
            $company->pos_product_search_mode = $request->input('mode');
            $company->save();
        }
        return back()->with('success', __('pos.search_mode_saved'));
    }

    /**
     * POST /fbr-pos/api/identity-switch — khufia station identity switch
     * (Ctrl+Alt+Shift+L; FBR twin of PosController::identitySwitch). The FBR
     * panel has NO billing scopes, so the trust boundary is purely the
     * owner-set counterpart link: cashier roles only, same company, active.
     * Forward = my owner-set link target; back = session memory (sanity: the
     * original must still point at me); reverse = exactly one active cashier
     * points at me. Anything else is a silent no-op.
     */
    public function identitySwitch(Request $request)
    {
        $user = Auth::guard('fbrpos')->user();
        if (!$user) {
            abort(403);
        }
        $companyId = app('currentCompanyId');
        $noop = response()->json(['switched' => false]);
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('users', 'pos_counterpart_user_id')) {
                return $noop;
            }
        } catch (\Throwable $e) {
            return $noop;
        }

        // ── Switch BACK: original ID remembered in this session ──
        $originalId = (int) session('fbr_identity_original_id', 0);
        if ($originalId > 0) {
            $original = \App\Models\User::where('company_id', $companyId)
                ->where('id', $originalId)
                ->where('pos_role', 'pos_cashier')
                ->where('is_active', true)
                ->first();
            // Sanity: the CURRENT user must be the original's linked counterpart —
            // a stale/crafted session value must never become a free login.
            if (!$original || (int) ($original->pos_counterpart_user_id ?? 0) !== (int) $user->id) {
                session()->forget('fbr_identity_original_id');

                return $noop;
            }
            $this->fbrIdentitySwitchLogin($original);
            session()->forget('fbr_identity_original_id');

            return response()->json(['switched' => true, 'direction' => 'back']);
        }

        if (!$user->isPosCashier()) {
            return $noop; // unlinked/ineligible = silent no-op
        }

        // ── Switch FORWARD: cashier with an owner-set link ──
        if ((int) ($user->pos_counterpart_user_id ?? 0)) {
            $target = \App\Models\User::where('company_id', $companyId)
                ->where('id', (int) $user->pos_counterpart_user_id)
                ->where('pos_role', 'pos_cashier') // NEVER manager/owner/admin
                ->where('is_active', true)
                ->first();
            if (!$target) {
                return $noop;
            }
            session(['fbr_identity_original_id' => $user->id]);
            $this->fbrIdentitySwitchLogin($target);

            return response()->json(['switched' => true, 'direction' => 'forward']);
        }

        // ── Switch REVERSE: the key must work from BOTH sides. A fresh login
        // on the target-side ID (no session memory) flips to the cashier that
        // points at it — but ONLY when exactly one active cashier is linked
        // (two stations sharing one target = ambiguous, silent no-op).
        $sources = \App\Models\User::where('company_id', $companyId)
            ->where('pos_counterpart_user_id', $user->id)
            ->where('pos_role', 'pos_cashier')
            ->where('is_active', true)
            ->get();
        if ($sources->count() !== 1) {
            return $noop;
        }
        $this->fbrIdentitySwitchLogin($sources->first());

        return response()->json(['switched' => true, 'direction' => 'reverse']);
    }

    /**
     * Re-login the fbrpos guard as $target WITHOUT side effects — an identity
     * switch is not a fresh staff arrival (Hazri listener is pos-guard-gated,
     * but the attribute keeps parity with the PRA flow). Session data (the
     * original-id memory) survives login()'s session migrate.
     */
    private function fbrIdentitySwitchLogin(\App\Models\User $target): void
    {
        request()->attributes->set('pos_identity_switch', true);
        Auth::guard('fbrpos')->login($target);
    }
}
