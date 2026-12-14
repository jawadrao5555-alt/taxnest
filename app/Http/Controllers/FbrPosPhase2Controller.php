<?php

namespace App\Http\Controllers;

use App\Models\FbrPosCashMovement;
use App\Models\FbrPosHeldSale;
use App\Models\FbrPosLoyaltyLedger;
use App\Models\FbrPosLoyaltySetting;
use App\Models\FbrPosPromotion;
use App\Models\FbrPosShift;
use App\Models\FbrPosTerminal;
use App\Models\FbrPosTransaction;
use App\Models\FbrPosTransactionItem;
use App\Models\PosCustomer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FbrPosPhase2Controller extends Controller
{
    use \App\Http\Controllers\Concerns\FbrPlanGate;

    private function user() { return Auth::guard('fbrpos')->user(); }
    private function companyId(): int { return (int) $this->user()->company_id; }

    /**
     * Direct return URLs must obey the same custom-access verdict as the visible
     * Return action. Otherwise an unticked cashier permission is bypassable.
     */
    private function assertReturnAllowed(): void
    {
        if (!\App\Services\PosAccessService::returnsAllowed($this->user())) {
            abort(403, __('pos.return_manager_only'));
        }
    }

    // ========================= TERMINALS =========================

    public function terminals()
    {
        $terminals = FbrPosTerminal::where('company_id', $this->companyId())
            ->orderBy('terminal_name')->get();
        $branches = \App\Models\Branch::where('company_id', $this->companyId())
            ->orderBy('name')->get();
        return view('fbr-pos.phase2.terminals', compact('terminals', 'branches'));
    }

    public function storeTerminal(Request $r)
    {
        $r->validate([
            'terminal_name' => 'required|string|max:100',
            'location' => 'nullable|string|max:100',
            'branch_id' => 'nullable|integer',
        ]);
        // Branch must belong to THIS company; anything else = main shop (null).
        $branchId = null;
        if ($r->filled('branch_id')) {
            $branchId = (int) $r->branch_id;
            if (!\App\Models\Branch::where('company_id', $this->companyId())->where('id', $branchId)->exists()) {
                $branchId = null;
            }
        }
        $code = 'FBR-' . strtoupper(Str::random(4)) . '-C' . $this->companyId();
        FbrPosTerminal::create([
            'company_id' => $this->companyId(),
            'branch_id' => $branchId,
            'terminal_name' => $r->terminal_name,
            'terminal_code' => $code,
            'location' => $r->location,
            'is_active' => true,
        ]);
        return back()->with('success', 'Counter added: ' . $code);
    }

    public function toggleTerminal($id)
    {
        $t = FbrPosTerminal::where('company_id', $this->companyId())->findOrFail($id);
        // Reactivation re-checks the counter quota — otherwise deactivate →
        // create → reactivate silently bypasses max_terminals (same pattern
        // as PRA toggleCashier).
        if (!$t->is_active) {
            $check = \App\Services\PlanLimitService::canAddFbrTerminal($this->companyId());
            if (!($check['allowed'] ?? true)) {
                return back()->with('error', $check['reason'] ?? __('pos.plan_locked_feature'));
            }
        }
        $t->update(['is_active' => !$t->is_active]);
        return back()->with('success', 'Counter ' . ($t->is_active ? 'activated' : 'deactivated'));
    }

    public function deleteTerminal($id)
    {
        $t = FbrPosTerminal::where('company_id', $this->companyId())->findOrFail($id);
        if ($t->transactions()->exists()) {
            return back()->with('error', 'Cannot delete: counter has transactions. Deactivate instead.');
        }
        $t->delete();
        return back()->with('success', 'Counter deleted');
    }

    // ========================= HELD SALES =========================

    public function holdSale(Request $r)
    {
        $r->validate([
            'hold_name' => 'required|string|max:100',
            'cart_data' => 'required|array',
        ]);

        $companyId = $this->companyId();

        // ── ORDER MATCHING TOKEN ALLOCATION ──────────────────────────────────
        // Token/code assigned ONCE at first hold; re-holds (add items then re-park)
        // must carry the original value — check cart_data first.
        // hasColumn guards: silently skip on a not-yet-migrated PROD schema.
        $tokenNo   = null;
        $orderCode = null;
        $tokenColOk = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_held_sales', 'token_no');
        $codeColOk  = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_held_sales', 'order_code');

        if ($tokenColOk || $codeColOk) {
            $company = \App\Models\Company::find($companyId);
            $style = $company->order_match_style ?? 'off';

            if ($style === 'token' && $tokenColOk) {
                // Existing token from a re-hold (recalled cart already had one)?
                $existingToken = $r->input('cart_data.token_no');
                $tokenNo = $existingToken ? (int) $existingToken
                    : \App\Services\OrderTokenService::nextToken($companyId);
            } elseif ($style === 'code' && $codeColOk) {
                $existingCode = $r->input('cart_data.order_code');
                $orderCode = $existingCode ?: strtoupper(\Illuminate\Support\Str::random(5));
            }
        }

        // Embed token/code into cart_data so recall returns them to the JS cart state,
        // enabling a re-hold to recognise the existing identifier (same-token invariant).
        $cartData = $r->cart_data;

        // Task 641: identity-autofill note discard (parity with PRA Task 636).
        // Browser autofill can dump the cashier's login identity (email/name/phone)
        // into item note / order note fields; a note that is EXACTLY such an
        // identity string is never a real kitchen instruction — discard it before
        // the cart is parked (held-sale cart_data feeds the KOT print directly).
        $noteUser = $this->user();
        if (is_array($cartData['items'] ?? null)) {
            foreach ($cartData['items'] as $k => $it) {
                if (is_array($it) && array_key_exists('special_notes', $it)) {
                    $cartData['items'][$k]['special_notes'] =
                        \App\Http\Controllers\RestaurantWaiterController::stripIdentityNote($it['special_notes'] ?? null, $noteUser);
                }
            }
        }
        if (array_key_exists('kitchen_notes', $cartData)) {
            $cartData['kitchen_notes'] =
                \App\Http\Controllers\RestaurantWaiterController::stripIdentityNote($cartData['kitchen_notes'], $noteUser);
        }

        if ($tokenNo !== null) {
            $cartData['token_no'] = $tokenNo;
        }
        if ($orderCode !== null) {
            $cartData['order_code'] = $orderCode;
        }

        $createData = [
            'company_id'    => $companyId,
            'terminal_id'   => $r->terminal_id,
            'user_id'       => $this->user()->id,
            'hold_name'     => $r->hold_name,
            'customer_name' => $r->customer_name,
            'customer_phone'=> $r->customer_phone,
            'cart_data'     => $cartData,
            'notes'         => $r->notes,
        ];
        if ($tokenColOk && $tokenNo !== null) {
            $createData['token_no'] = $tokenNo;
        }
        if ($codeColOk && $orderCode !== null) {
            $createData['order_code'] = $orderCode;
        }

        $held = FbrPosHeldSale::create($createData);

        return response()->json([
            'success'    => true,
            'id'         => $held->id,
            'token_no'   => $tokenNo,
            'order_code' => $orderCode,
        ]);
    }

    public function listHeld()
    {
        $held = FbrPosHeldSale::where('company_id', $this->companyId())
            ->orderByDesc('created_at')->limit(50)->get();
        return response()->json($held);
    }

    public function recallHeld($id)
    {
        $held = FbrPosHeldSale::where('company_id', $this->companyId())->findOrFail($id);
        $data = $held->cart_data;
        // Atomic claim — the conditional DELETE decides the winner when two
        // terminals recall the same parked cart concurrently. Only the request
        // whose delete actually removed the row gets the cart back; the loser
        // gets 409 and must refresh its held list.
        $claimed = FbrPosHeldSale::where('company_id', $this->companyId())
            ->where('id', $id)->delete();
        if (!$claimed) {
            return response()->json(['success' => false, 'message' => 'Already recalled on another terminal'], 409);
        }
        return response()->json(['success' => true, 'cart' => $data]);
    }

    public function deleteHeld($id)
    {
        FbrPosHeldSale::where('company_id', $this->companyId())->where('id', $id)->delete();
        return response()->json(['success' => true]);
    }

    // ========================= CART DRAFTS (Task 1271) =========================
    // PRA sale-screen parity, law-neutral: drafts are JSON carts in their OWN
    // table (fbr_pos_drafts) — NEVER FbrPosTransaction rows. FBR invoice
    // numbering is untouched and the submission schedulers can never see a
    // draft. Unlike held sales (recall = atomic delete-claim), drafts persist
    // until deleted and carry a user-keyed edit lock (5-min expiry) so two
    // cashiers can't edit the same draft simultaneously.

    private function draftsReady(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_drafts');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function saveDraft(Request $r)
    {
        $r->validate([
            'draft_id'       => 'nullable|integer',
            'cart_data'      => 'required|array',
            'customer_id'    => 'nullable|integer',
            'customer_name'  => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:30',
        ]);
        if (!$this->draftsReady()) {
            return response()->json(['success' => false, 'message' => __('pos.setting_not_available_try_later')], 503);
        }
        $companyId = $this->companyId();
        $user = $this->user();

        $items = $r->input('cart_data.items', []);
        $itemsCount = is_array($items) ? count($items) : 0;
        if ($itemsCount < 1) {
            return response()->json(['success' => false, 'message' => __('pos.draft_cart_empty')], 422);
        }

        return DB::transaction(function () use ($r, $companyId, $user, $itemsCount) {
            $customerId = $r->filled('customer_id') ? (int) $r->input('customer_id') : null;
            $saved = $r->filled('draft_id')
                ? \App\Models\FbrPosDraft::where('company_id', $companyId)->whereKey((int) $r->input('draft_id'))->lockForUpdate()->first()
                : null;
            if ($saved && $saved->isLockedForUser((int) $user->id)) {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.draft_locked_by_user', ['name' => $saved->lockedBy?->name ?? '—']),
                ], 423);
            }
            $savedContact = $customerId !== null && (int) ($saved->customer_id ?? 0) === $customerId ? $saved : null;
            \App\Services\PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $customerId, $r->input('customer_phone'), $savedContact);

            $payload = [
                'customer_id'    => $customerId,
                'customer_name'  => $r->input('customer_name'),
                'customer_phone' => $savedContact ? $savedContact->customer_phone : $r->input('customer_phone'),
                'cart_data'      => $r->input('cart_data'),
                'total_amount'   => (float) ($r->input('cart_data.total_amount') ?? 0),
                'items_count'    => $itemsCount,
                // Saving PARKS the draft (the UI clears the cart and drops
                // activeDraftId) — release the lock so another cashier can pick
                // it up immediately instead of waiting out the 5-min expiry.
                'locked_by_user_id' => null,
                'lock_time'         => null,
            ];

            if ($r->filled('draft_id')) {
                $draftId = (int) $r->input('draft_id');
                // Race-safe: the UPDATE itself carries the lock predicate — a
                // competing lock acquired after any read still blocks this write.
                // Bulk update bypasses Eloquent casts — encode the JSON column.
                $updated = \App\Models\FbrPosDraft::where('company_id', $companyId)
                    ->where('id', $draftId)
                    ->lockFreeFor((int) $user->id)
                    ->update(array_merge($payload, [
                        'cart_data'  => json_encode($payload['cart_data']),
                        'updated_at' => now(),
                    ]));
                if ($updated) {
                    return response()->json(['success' => true, 'id' => $draftId, 'updated' => true]);
                }
                $draft = \App\Models\FbrPosDraft::where('company_id', $companyId)
                    ->with('lockedBy:id,name')->find($draftId);
                if ($draft) {
                    // 0 affected + row exists: a live FOREIGN lock is a real block;
                    // otherwise the predicate matched but every value was already
                    // identical (same-second double-save) — that's a success.
                    if ($draft->isLockedForUser((int) $user->id)) {
                        return response()->json([
                            'success' => false,
                            'message' => __('pos.draft_locked_by_user', ['name' => $draft->lockedBy?->name ?? '—']),
                        ], 423);
                    }
                    return response()->json(['success' => true, 'id' => $draftId, 'updated' => true]);
                }
                // Stale id (deleted elsewhere) → fall through to create.
            }

            $draft = \App\Models\FbrPosDraft::create(array_merge($payload, [
                'company_id' => $companyId,
                'user_id'    => $user->id,
            ]));

            return response()->json(['success' => true, 'id' => $draft->id]);
        });
    }

    public function listDrafts()
    {
        if (!$this->draftsReady()) {
            return response()->json([]);
        }
        $userId = (int) $this->user()->id;
        $drafts = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
            ->with('lockedBy:id,name')
            ->orderByDesc('updated_at')->limit(10)->get()
            ->map(fn ($d) => [
                'id'             => $d->id,
                'customer_id'    => $d->customer_id,
                'customer_name'  => $d->customer_name,
                'customer_phone' => $d->customer_phone,
                'total_amount'   => (float) $d->total_amount,
                'items_count'    => (int) $d->items_count,
                'updated_at'     => optional($d->updated_at)->toIso8601String(),
                'locked'         => $d->isLockedForUser($userId),
                'locked_by_name' => $d->isLockedForUser($userId) ? ($d->lockedBy?->name ?? '—') : null,
            ]);
        return response()->json($drafts);
    }

    /**
     * Recall = load the draft cart AND acquire its edit lock. A second cashier
     * recalling the same draft gets 423 + the holder's name until the lock
     * expires (5 min) or is released. The row is NOT deleted — the client
     * deletes it after a successful pay, or re-saves it on changes.
     */
    public function recallDraft($id)
    {
        if (!$this->draftsReady()) {
            return response()->json(['success' => false, 'message' => __('pos.draft_not_found')], 404);
        }
        $userId = (int) $this->user()->id;
        $draft = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
            ->with('lockedBy:id,name')->find($id);
        if (!$draft) {
            return response()->json(['success' => false, 'message' => __('pos.draft_not_found')], 404);
        }
        if ($draft->isLockedForUser($userId)) {
            return response()->json([
                'success' => false,
                'message' => __('pos.draft_locked_by_user', ['name' => $draft->lockedBy?->name ?? '—']),
            ], 423);
        }
        // Race-safe claim: conditional UPDATE decides the winner when two
        // cashiers recall simultaneously (mirrors the held-sale delete-claim).
        $lockCutoff = now()->subMinutes(\App\Models\FbrPosDraft::LOCK_MINUTES);
        $claimed = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
            ->where('id', $draft->id)
            ->where(function ($q) use ($userId, $lockCutoff) {
                $q->whereNull('locked_by_user_id')
                    ->orWhere('locked_by_user_id', $userId)
                    ->orWhere('lock_time', '<', $lockCutoff)
                    ->orWhereNull('lock_time');
            })
            ->update(['locked_by_user_id' => $userId, 'lock_time' => now()]);
        if (!$claimed) {
            // 0 affected rows ≠ lost claim: MySQL reports 0 when SET values equal
            // the row (same-second re-recall by the current holder). Ownership
            // probe decides — only a live FOREIGN lock is a real conflict.
            $claimed = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
                ->where('id', $draft->id)->freshlyOwnedBy($userId)->exists();
        }
        if (!$claimed) {
            $draft->refresh()->load('lockedBy:id,name');
            return response()->json([
                'success' => false,
                'message' => __('pos.draft_locked_by_user', ['name' => $draft->lockedBy?->name ?? '—']),
            ], 423);
        }
        return response()->json([
            'success' => true,
            'id'      => $draft->id,
            'cart'    => $draft->cart_data,
            'customer_id'    => $draft->customer_id,
            'customer_name'  => $draft->customer_name,
            'customer_phone' => $draft->customer_phone,
        ]);
    }

    public function deleteDraft($id)
    {
        if (!$this->draftsReady()) {
            return response()->json(['success' => true]);
        }
        $userId = (int) $this->user()->id;
        // Race-safe: the DELETE itself carries the lock predicate, so a lock
        // acquired between any read and this statement still wins.
        $deleted = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
            ->where('id', (int) $id)
            ->lockFreeFor($userId)
            ->delete();
        if (!$deleted) {
            $draft = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
                ->with('lockedBy:id,name')->find($id);
            if ($draft) {
                return response()->json([
                    'success' => false,
                    'message' => __('pos.draft_locked_by_user', ['name' => $draft->lockedBy?->name ?? '—']),
                ], 423);
            }
            // Already gone — deleting twice is fine.
        }
        return response()->json(['success' => true]);
    }

    /**
     * Explicit lock/unlock (PRA lockInvoice/unlockInvoice parity, user-keyed —
     * the FBR sale screen has no terminal picker). Unlock is a no-op when the
     * lock belongs to someone else and hasn't expired.
     */
    public function lockDraft($id)
    {
        if (!$this->draftsReady()) {
            return response()->json(['success' => false], 503);
        }
        $userId = (int) $this->user()->id;
        // Conditional claim — identical to recall: the UPDATE's predicate
        // decides the winner when two cashiers lock simultaneously.
        $claimed = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
            ->where('id', (int) $id)
            ->lockFreeFor($userId)
            ->update(['locked_by_user_id' => $userId, 'lock_time' => now()]);
        if (!$claimed) {
            // Same-second renewal by the current holder changes nothing → MySQL
            // says 0 affected. If we hold a fresh lock, the renewal SUCCEEDED.
            $claimed = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
                ->where('id', (int) $id)->freshlyOwnedBy($userId)->exists();
        }
        if (!$claimed) {
            $draft = \App\Models\FbrPosDraft::where('company_id', $this->companyId())
                ->with('lockedBy:id,name')->find($id);
            if (!$draft) {
                return response()->json(['success' => false, 'message' => __('pos.draft_not_found')], 404);
            }
            return response()->json([
                'success' => false,
                'message' => __('pos.draft_locked_by_user', ['name' => $draft->lockedBy?->name ?? '—']),
            ], 423);
        }
        return response()->json(['success' => true]);
    }

    public function unlockDraft($id)
    {
        if (!$this->draftsReady()) {
            return response()->json(['success' => true]);
        }
        $userId = (int) $this->user()->id;
        // Releases only own/expired/absent locks; a live foreign lock keeps
        // the row untouched (predicate-guarded, no read-then-write window).
        \App\Models\FbrPosDraft::where('company_id', $this->companyId())
            ->where('id', (int) $id)
            ->lockFreeFor($userId)
            ->update(['locked_by_user_id' => null, 'lock_time' => null]);
        return response()->json(['success' => true]);
    }

    // ========================= DEALS (Task 1273) =========================
    // FBR twin of PRA PosController::deals() — admin-only fixed-price combos.
    // Same plan column as Promotions ('deals_enabled'); admin gating follows
    // the FBR in-controller convention (no PosAdminOnly middleware on fbrpos).

    /** Admin-only guard for deal management (owner/manager; cashiers never). */
    private function dealsAdminGate()
    {
        $u = $this->user();
        if (!$u || !$u->isPosAdmin()) {
            if (request()->expectsJson()) {
                abort(403, __('pos.custom_access_denied'));
            }
            return redirect()->route('fbrpos.dashboard')->with('error', __('pos.custom_access_denied'));
        }
        return null;
    }

    public function deals()
    {
        if ($resp = $this->dealsAdminGate()) return $resp;
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        $companyId = $this->companyId();
        $choiceTableOk = \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_choice_groups')
            && \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_choice_options');
        $with = $choiceTableOk ? ['items', 'choiceGroups.options'] : ['items'];
        $deals = \App\Models\FbrPosDeal::where('company_id', $companyId)
            ->with($with)
            ->orderBy('name')
            ->get();
        $products = \App\Models\Product::where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'default_price', 'sku', 'barcode']);
        // Company-scoped product-name lookup for the list cards (deal items
        // store only product_id; Product has no global company scope).
        $productNames = $products->pluck('name', 'id');
        return view('fbr-pos.deals', compact('deals', 'products', 'productNames', 'choiceTableOk'));
    }

    /**
     * Shared validation + normalization for storeDeal/updateDeal. Returns
     * [attrs, components, choiceGroups].
     */
    private function validateDealRequest(Request $request, int $companyId): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:255',
            'price' => 'required|numeric|min:1|max:10000000',
            'active_days' => 'nullable|array',
            'active_days.*' => 'integer|min:1|max:7',
            'starts_on' => 'nullable|date',
            'ends_on' => 'nullable|date|after_or_equal:starts_on',
            'deal_type' => 'nullable|in:regular,special',
            'special_start_time' => 'nullable|date_format:H:i',
            'special_end_time' => 'nullable|date_format:H:i',
            'total_deal_units_limit' => 'nullable|integer|min:1',
            'daily_deal_units_limit' => 'nullable|integer|min:1',
            'items' => 'nullable|array|max:30',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1|max:999',
            // Choice groups (Task 1531) — "pick one product" slots such as
            // "Pizza Flavor" or "Drink". Optional; a deal may keep only fixed
            // items, only choice groups, or a mix of both.
            'choice_groups' => 'nullable|array|max:10',
            'choice_groups.*.label' => 'required|string|max:100',
            'choice_groups.*.quantity' => 'required|integer|min:1|max:99',
            'choice_groups.*.product_ids' => 'required|array|min:1|max:50',
            'choice_groups.*.product_ids.*' => 'integer',
        ]);

        $items = $data['items'] ?? [];
        $choiceGroupsRaw = $data['choice_groups'] ?? [];
        if (empty($items) && empty($choiceGroupsRaw)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'items' => ['Deal mein kam az kam ek fixed item ya ek choice group hona chahiye.'],
            ]);
        }

        $dealType = $data['deal_type'] ?? 'regular';
        if ($dealType === 'special') {
            $errors = [];
            if (empty($data['starts_on'])) $errors['starts_on'] = 'Special deal ke liye start date zaroori hai.';
            if (empty($data['ends_on'])) $errors['ends_on'] = 'Special deal ke liye end date zaroori hai.';
            if (empty($data['special_start_time'])) $errors['special_start_time'] = 'Special deal ka start time zaroori hai.';
            if (empty($data['special_end_time'])) $errors['special_end_time'] = 'Special deal ka end time zaroori hai.';
            if (!empty($data['special_start_time']) && !empty($data['special_end_time'])
                && $data['special_end_time'] < $data['special_start_time']) {
                $errors['special_end_time'] = 'Special deal ka end time start time ke baad hona chahiye.';
            }
            if ($errors) {
                throw \Illuminate\Validation\ValidationException::withMessages($errors);
            }
        }

        // Tamper-safe: every component product must belong to THIS company.
        $productIds = collect($items)->pluck('product_id')->map(fn ($v) => (int) $v)->unique();
        $ownedIds = \App\Models\Product::where('company_id', $companyId)
            ->whereIn('id', $productIds)
            ->pluck('id');
        if ($ownedIds->count() !== $productIds->count()) {
            abort(422, 'Invalid product selected for this deal.');
        }

        // Merge duplicate product rows (same product picked twice → sum qty).
        $components = [];
        foreach ($items as $row) {
            $pid = (int) $row['product_id'];
            $components[$pid] = ($components[$pid] ?? 0) + (int) $row['quantity'];
        }

        // Choice groups: every eligible product across every group must also
        // belong to THIS company. An empty/ambiguous (no options) group is
        // rejected outright — the cashier could never complete the deal.
        $allChoiceProductIds = collect($choiceGroupsRaw)
            ->flatMap(fn ($g) => $g['product_ids'] ?? [])
            ->map(fn ($v) => (int) $v)->unique();
        if ($allChoiceProductIds->isNotEmpty()) {
            $ownedChoiceIds = \App\Models\Product::where('company_id', $companyId)
                ->whereIn('id', $allChoiceProductIds)
                ->pluck('id');
            if ($ownedChoiceIds->count() !== $allChoiceProductIds->count()) {
                abort(422, 'Invalid product selected for a deal choice group.');
            }
        }
        $choiceGroups = [];
        foreach ($choiceGroupsRaw as $group) {
            $label = trim((string) $group['label']);
            $pids = array_values(array_unique(array_map('intval', $group['product_ids'])));
            if ($label === '' || empty($pids)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'choice_groups' => ['Har choice group ka naam aur kam az kam ek product zaroori hai.'],
                ]);
            }
            $choiceGroups[] = [
                'label' => $label,
                'quantity' => (int) $group['quantity'],
                'product_ids' => $pids,
            ];
        }

        $attrs = [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => round((float) $data['price'], 2),
            'active_days' => array_values(array_unique(array_map('intval', $data['active_days'] ?? []))),
            'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null,
            'deal_type' => $dealType,
            'special_start_time' => $dealType === 'special' ? ($data['special_start_time'] ?? null) : null,
            'special_end_time' => $dealType === 'special' ? ($data['special_end_time'] ?? null) : null,
            'total_deal_units_limit' => $dealType === 'special' ? ($data['total_deal_units_limit'] ?? null) : null,
            'daily_deal_units_limit' => $dealType === 'special' ? ($data['daily_deal_units_limit'] ?? null) : null,
        ];

        foreach (['deal_type', 'special_start_time', 'special_end_time', 'total_deal_units_limit', 'daily_deal_units_limit'] as $column) {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_deals', $column)) {
                unset($attrs[$column]);
            }
        }

        if (!empty($choiceGroups) && !\Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_choice_groups')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'choice_groups' => ['Choice groups feature abhi upgrade ho raha hai — thodi dair mein dobara koshish karein.'],
            ]);
        }

        return [$attrs, $components, $choiceGroups];
    }

    /**
     * Replace a deal's choice groups + options with the validated set.
     * Called inside the same transaction as the deal/items write.
     */
    private function saveFbrDealChoiceGroups(\App\Models\FbrPosDeal $deal, array $choiceGroups): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_choice_groups')) {
            return;
        }
        $existingGroupIds = \App\Models\FbrPosDealChoiceGroup::where('deal_id', $deal->id)->pluck('id');
        if ($existingGroupIds->isNotEmpty()) {
            \App\Models\FbrPosDealChoiceOption::whereIn('group_id', $existingGroupIds)->delete();
            \App\Models\FbrPosDealChoiceGroup::whereIn('id', $existingGroupIds)->delete();
        }
        foreach ($choiceGroups as $i => $group) {
            $g = \App\Models\FbrPosDealChoiceGroup::create([
                'deal_id' => $deal->id,
                'label' => $group['label'],
                'quantity' => $group['quantity'],
                'sort_order' => $i,
            ]);
            foreach ($group['product_ids'] as $pid) {
                \App\Models\FbrPosDealChoiceOption::create(['group_id' => $g->id, 'product_id' => $pid]);
            }
        }
    }

    public function storeDeal(Request $request)
    {
        if ($resp = $this->dealsAdminGate()) return $resp;
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        $companyId = $this->companyId();
        [$attrs, $components, $choiceGroups] = $this->validateDealRequest($request, $companyId);

        DB::transaction(function () use ($companyId, $attrs, $components, $choiceGroups) {
            $deal = \App\Models\FbrPosDeal::create(array_merge($attrs, [
                'company_id' => $companyId,
                'is_active' => true,
            ]));
            foreach ($components as $pid => $qty) {
                \App\Models\FbrPosDealItem::create(['deal_id' => $deal->id, 'product_id' => $pid, 'quantity' => $qty]);
            }
            $this->saveFbrDealChoiceGroups($deal, $choiceGroups);
        });

        return back()->with('success', __('pos.deal_added_success'));
    }

    public function updateDeal(Request $request, $id)
    {
        if ($resp = $this->dealsAdminGate()) return $resp;
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        $companyId = $this->companyId();
        $deal = \App\Models\FbrPosDeal::where('company_id', $companyId)->findOrFail($id);
        [$attrs, $components, $choiceGroups] = $this->validateDealRequest($request, $companyId);
        $attrs['is_active'] = $request->has('is_active');

        DB::transaction(function () use ($deal, $attrs, $components, $choiceGroups) {
            $deal->update($attrs);
            $deal->items()->delete();
            foreach ($components as $pid => $qty) {
                \App\Models\FbrPosDealItem::create(['deal_id' => $deal->id, 'product_id' => $pid, 'quantity' => $qty]);
            }
            $this->saveFbrDealChoiceGroups($deal, $choiceGroups);
        });

        return back()->with('success', __('pos.deal_updated_success'));
    }

    public function deleteDeal($id)
    {
        if ($resp = $this->dealsAdminGate()) return $resp;
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        $companyId = $this->companyId();
        $deal = \App\Models\FbrPosDeal::where('company_id', $companyId)->findOrFail($id);
        DB::transaction(function () use ($deal) {
            $deal->items()->delete();
            $this->saveFbrDealChoiceGroups($deal, []);
            $deal->delete();
        });
        // Sold bills keep their own component rows + deal_* snapshot columns —
        // deleting a deal never touches historical transactions.
        return back()->with('success', __('pos.deal_deleted'));
    }

    // ========================= PROMOTIONS =========================

    public function promotions()
    {
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        $promos = FbrPosPromotion::where('company_id', $this->companyId())
            ->orderByDesc('id')->paginate(20);
        return view('fbr-pos.phase2.promotions', compact('promos'));
    }

    public function storePromotion(Request $r)
    {
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        $r->validate([
            'name' => 'required|string|max:100',
            'code' => 'nullable|string|max:50',
            'type' => 'required|in:percent,fixed',
            'value' => 'required|numeric|min:0',
            'min_amount' => 'nullable|numeric|min:0',
            'max_discount' => 'nullable|numeric|min:0',
            'valid_from' => 'nullable|date',
            'valid_until' => 'nullable|date|after_or_equal:valid_from',
            'usage_limit' => 'nullable|integer|min:1',
        ]);

        FbrPosPromotion::create([
            'company_id' => $this->companyId(),
            'name' => $r->name,
            'code' => $r->code ? strtoupper($r->code) : null,
            'type' => $r->type,
            'value' => $r->value,
            'min_amount' => $r->min_amount ?? 0,
            'max_discount' => $r->max_discount,
            'applies_to' => 'all',
            'valid_from' => $r->valid_from,
            'valid_until' => $r->valid_until,
            'usage_limit' => $r->usage_limit,
            'is_active' => true,
        ]);
        return back()->with('success', 'Promotion created');
    }

    public function togglePromotion($id)
    {
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        $p = FbrPosPromotion::where('company_id', $this->companyId())->findOrFail($id);
        $p->update(['is_active' => !$p->is_active]);
        return back()->with('success', 'Promotion ' . ($p->is_active ? 'activated' : 'deactivated'));
    }

    public function deletePromotion($id)
    {
        if ($resp = $this->fbrPlanGate('deals_enabled')) return $resp;
        FbrPosPromotion::where('company_id', $this->companyId())->where('id', $id)->delete();
        return back()->with('success', 'Promotion deleted');
    }

    public function validatePromo(Request $r)
    {
        // Operational deals gate (not just the management pages): a plan
        // without deals_enabled must not be able to APPLY promo codes either.
        if (!$this->fbrPlanAllows('deals_enabled')) {
            return response()->json(['ok' => false, 'msg' => __('pos.plan_locked_feature')]);
        }
        $r->validate(['code' => 'required|string', 'subtotal' => 'required|numeric']);
        $promo = FbrPosPromotion::where('company_id', $this->companyId())
            ->where('code', strtoupper($r->code))->first();
        if (!$promo) return response()->json(['ok' => false, 'msg' => 'Invalid promo code']);
        $check = $promo->isUsable((float) $r->subtotal);
        if (!$check['ok']) return response()->json($check);
        $disc = $promo->calcDiscount((float) $r->subtotal);
        return response()->json([
            'ok' => true, 'msg' => $promo->name,
            'discount' => round($disc, 2),
            'promotion_id' => $promo->id,
            'promotion_name' => $promo->name,
        ]);
    }

    // ========================= LOYALTY =========================

    public function loyaltySettings(Request $r)
    {
        if ($resp = $this->fbrPlanGate('loyalty_enabled')) return $resp;
        $settings = FbrPosLoyaltySetting::forCompany($this->companyId());

        if ($r->isMethod('post')) {
            $r->validate([
                'is_enabled' => 'nullable|boolean',
                'rs_per_point' => 'required|numeric|min:1',
                'point_value' => 'required|numeric|min:0.01',
                'min_redeem_points' => 'required|integer|min:1',
            ]);
            $settings->update([
                'is_enabled' => $r->boolean('is_enabled'),
                'rs_per_point' => $r->rs_per_point,
                'point_value' => $r->point_value,
                'min_redeem_points' => $r->min_redeem_points,
            ]);
            return back()->with('success', 'Loyalty settings saved');
        }

        return view('fbr-pos.phase2.loyalty', compact('settings'));
    }

    public function customerPoints($phone)
    {
        // Operational loyalty gate — mirror of validatePromo's deals gate.
        if (!$this->fbrPlanAllows('loyalty_enabled')) {
            return response()->json(['ok' => false, 'msg' => __('pos.plan_locked_feature')]);
        }
        $customer = PosCustomer::where('company_id', $this->companyId())
            ->where('phone', $phone)->first();
        if (!$customer) return response()->json(['ok' => false]);
        $settings = FbrPosLoyaltySetting::forCompany($this->companyId());
        return response()->json([
            'ok' => true,
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'points' => (int) $customer->loyalty_points,
            'point_value' => (float) $settings->point_value,
            'min_redeem' => (int) $settings->min_redeem_points,
            'enabled' => (bool) $settings->is_enabled,
        ]);
    }

    // ========================= SHIFTS =========================

    public function currentShift()
    {
        return FbrPosShift::where('company_id', $this->companyId())
            ->where('user_id', $this->user()->id)
            ->where('status', 'open')->latest('id')->first();
    }

    public function shiftsIndex()
    {
        $shifts = FbrPosShift::where('company_id', $this->companyId())
            ->orderByDesc('id')->paginate(20);
        $current = $this->currentShift();
        return view('fbr-pos.phase2.shifts', compact('shifts', 'current'));
    }

    public function openShift(Request $r)
    {
        if ($this->currentShift()) {
            return back()->with('error', 'Shift already open');
        }
        $r->validate([
            'opening_cash' => 'required|numeric|min:0',
            'terminal_id' => 'nullable|integer',
        ]);
        FbrPosShift::create([
            'company_id' => $this->companyId(),
            'terminal_id' => $r->terminal_id,
            'user_id' => $this->user()->id,
            'opened_at' => now(),
            'opening_cash' => $r->opening_cash,
            'status' => 'open',
        ]);
        return back()->with('success', 'Shift opened. Opening cash: Rs ' . number_format($r->opening_cash, 2));
    }

    public function closeShift(Request $r)
    {
        $shift = $this->currentShift();
        if (!$shift) return back()->with('error', 'No open shift');
        $r->validate(['closing_cash' => 'required|numeric|min:0']);

        $totals = $this->shiftTotals($shift);
        $cashMovements = $shift->movements()->get()->reduce(function ($carry, $m) {
            return $carry + (in_array($m->type, ['cash_in', 'float']) ? $m->amount : -$m->amount);
        }, 0);
        $expectedCash = $shift->opening_cash + $totals['cash'] + $cashMovements - $totals['returns_cash'];

        $updateData = [
            'closed_at' => now(),
            'closing_cash' => $r->closing_cash,
            'expected_cash' => $expectedCash,
            'variance' => $r->closing_cash - $expectedCash,
            'total_sales' => $totals['sales'],
            'total_cash' => $totals['cash'],
            'total_card' => $totals['card'],
            'total_other' => $totals['other'],
            'total_returns' => $totals['returns'],
            'sales_count' => $totals['sales_count'],
            'returns_count' => $totals['returns_count'],
            'notes' => $r->notes,
            'status' => 'closed',
        ];
        // total_udhaar is schema-guarded: col added by Aug 2026 migration; skip on old schema.
        if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_shifts', 'total_udhaar')) {
            $updateData['total_udhaar'] = $totals['udhaar'];
        }
        $shift->update($updateData);
        return redirect()->route('fbrpos.phase2.shift.report', $shift->id)
            ->with('success', 'Shift closed. Variance: Rs ' . number_format($shift->variance, 2));
    }

    public function shiftReport($id)
    {
        $shift = FbrPosShift::where('company_id', $this->companyId())->findOrFail($id);
        $movements = $shift->movements()->orderBy('id')->get();
        return view('fbr-pos.phase2.shift-report', compact('shift', 'movements'));
    }

    public function cashMovement(Request $r)
    {
        $shift = $this->currentShift();
        if (!$shift) return back()->with('error', 'Open a shift first');
        $r->validate([
            'type' => 'required|in:cash_in,cash_out,drop,float',
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'required|string|max:200',
        ]);
        FbrPosCashMovement::create([
            'shift_id' => $shift->id,
            'user_id' => $this->user()->id,
            'type' => $r->type,
            'amount' => $r->amount,
            'reason' => $r->reason,
        ]);
        return back()->with('success', 'Cash movement recorded');
    }

    private function shiftTotals(FbrPosShift $shift): array
    {
        $start = $shift->opened_at;
        $end = $shift->closed_at ?? now();

        $sales = FbrPosTransaction::where('company_id', $shift->company_id)
            ->where('shift_id', $shift->id)
            ->where('transaction_type', 'sale')
            ->where('status', 'completed')->get();

        $returns = FbrPosTransaction::where('company_id', $shift->company_id)
            ->where('shift_id', $shift->id)
            ->where('transaction_type', 'return')
            ->where('status', 'completed')->get();

        $cash = $card = $udhaar = $other = $returnsCash = 0;
        foreach ($sales as $s) {
            $bd = is_array($s->payment_breakdown) ? $s->payment_breakdown : [['method' => $s->payment_method, 'amount' => $s->total_amount]];
            foreach ($bd as $p) {
                $amt = (float) ($p['amount'] ?? 0);
                $m = (string) ($p['method'] ?? '');
                if ($m === 'cash') $cash += $amt;
                elseif (in_array($m, ['card', 'credit_card', 'debit_card'])) $card += $amt;
                elseif ($m === 'credit') $udhaar += $amt; // Udhaar/Khata — never in the cash drawer
                else $other += $amt;
            }
        }
        foreach ($returns as $rt) {
            // Card, store-credit and khata returns never leave the physical cash
            // drawer. Counting all refunds here made a credit adjustment look like
            // missing cash at day close.
            if (($rt->refund_method ?? $rt->payment_method) === 'cash') {
                $returnsCash += (float) $rt->total_amount;
            }
        }

        return [
            'sales' => $sales->sum('total_amount'),
            'cash' => $cash,
            'card' => $card,
            'udhaar' => $udhaar,
            'other' => $other,
            'returns' => $returns->sum('total_amount'),
            'returns_cash' => $returnsCash,
            'sales_count' => $sales->count(),
            'returns_count' => $returns->count(),
        ];
    }

    // ========================= RETURNS / REFUNDS =========================

    /**
     * Return window (owner rule 14 Aug 2026): FBR bills may only be returned
     * within this many days of the sale. Legal ceiling is 180 days (Sales Tax
     * Rules 2006 credit/debit-note limit); shop policy is set tighter at 15.
     * PUBLIC — the transactions list / show blades gate their Return buttons
     * on the same constant so UI and server never disagree.
     */
    public const RETURN_WINDOW_DAYS = 15;

    private function returnWindowExpired(FbrPosTransaction $txn): bool
    {
        return $txn->created_at && $txn->created_at->lt(now()->subDays(self::RETURN_WINDOW_DAYS));
    }

    /**
     * Quick Return lookup (Task 685) — FBR twin of PRA's
     * PosReturnController::quickLookup: sale screen se bill number likh kar
     * seedha return form kholna. JSON: { url } ya { error }.
     *
     * Accepts (case-insensitive):
     *  - full serial: FPOS-2026-00012 (padding optional: fpos-2026-12)
     *  - bare digits: 12 → FPOS-{thisYear/lastYear}-00012 (newest match wins)
     *  - FBR fiscal invoice number (exact)
     *
     * FBR gating convention: the return routes themselves carry no per-staff
     * gate (fbrpos.auth + company.approval only) — this endpoint mirrors that.
     * The redirect target (returnForm/processReturn) re-enforces everything;
     * this endpoint only navigates.
     */
    public function quickReturnLookup(Request $r)
    {
        $this->assertReturnAllowed();
        $q = strtoupper(trim((string) $r->query('q', '')));
        if ($q === '' || strlen($q) > 40) {
            return response()->json(['error' => __('pos.quick_return_enter_number')], 422);
        }

        // Candidate invoice_number strings the input could mean.
        $candidates = [$q];
        if (preg_match('/^FPOS-?(\d{4})-?(\d+)$/', $q, $m)) {
            $candidates[] = 'FPOS-' . $m[1] . '-' . str_pad($m[2], 5, '0', STR_PAD_LEFT);
        } elseif (ctype_digit($q)) {
            // Bare serial digits — this year's + last year's FPOS series
            // (generateInvoiceNumber format: FPOS-YYYY-NNNNN).
            $n = ltrim($q, '0');
            $n = $n === '' ? '0' : $n;
            foreach ([now()->format('Y'), now()->subYear()->format('Y')] as $yr) {
                $candidates[] = 'FPOS-' . $yr . '-' . str_pad($n, 5, '0', STR_PAD_LEFT);
            }
        }
        $candidates = array_values(array_unique($candidates));

        $txn = FbrPosTransaction::where('company_id', $this->companyId())
            ->where(function ($w) use ($candidates, $q) {
                $w->whereIn('invoice_number', $candidates)
                    ->orWhere('fbr_invoice_number', $q);
            })
            ->orderByDesc('created_at')
            ->first();

        if (!$txn) {
            return response()->json(['error' => __('pos.quick_return_not_found')], 404);
        }

        // Same rule returnForm enforces: only a completed original sale can be returned.
        if ($txn->transaction_type !== 'sale' || $txn->status !== 'completed') {
            return response()->json(['error' => __('pos.quick_return_not_found')], 422);
        }

        return response()->json([
            'url' => route('fbrpos.phase2.return.form', $txn->id, false),
            'invoice_number' => $txn->invoice_number,
        ]);
    }

    public function returnForm($id)
    {
        $this->assertReturnAllowed();
        $original = FbrPosTransaction::with('items')->where('company_id', $this->companyId())->findOrFail($id);
        if ($original->transaction_type !== 'sale' || $original->status !== 'completed') {
            return back()->with('error', 'Only a completed sale can be returned.');
        }
        if ($this->returnWindowExpired($original)) {
            return back()->with('error', __('pos.fbr_return_window_expired', ['days' => self::RETURN_WINDOW_DAYS]));
        }
        return view('fbr-pos.phase2.return', compact('original'));
    }

    public function processReturn(Request $r, $id)
    {
        $this->assertReturnAllowed();
        $original = FbrPosTransaction::with('items')->where('company_id', $this->companyId())->findOrFail($id);
        if ($original->transaction_type !== 'sale' || $original->status !== 'completed') {
            return back()->with('error', 'Only a completed sale can be returned.');
        }
        if ($this->returnWindowExpired($original)) {
            return back()->with('error', __('pos.fbr_return_window_expired', ['days' => self::RETURN_WINDOW_DAYS]));
        }
        $r->validate([
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|integer',
            'items.*.return_qty' => 'required|numeric|min:0',
            // 'khata' (Aug 2026 — Retail Core): refund goes into the customer's
            // udhaar ledger as a credit (balance DOWN) instead of cash out.
            'refund_method' => 'required|in:cash,card,store_credit,khata',
        ]);

        if ($r->refund_method === 'khata' && !$original->customer_id) {
            return back()->with('error', 'Khata refund ke liye bill par customer hona zaroori hai.');
        }
        // Khata refund only makes sense for udhaar bills — the customer never
        // paid cash, so the "refund" is a ledger reversal, not money out.
        if ($r->refund_method === 'khata' && $original->payment_method !== 'credit') {
            return back()->with('error', 'Khata adjust sirf udhaar (khata) bill par ho sakta hai — cash/card bill par cash ya store credit refund karein.');
        }

        return DB::transaction(function () use ($r, $id) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork($this->companyId());
            // Re-fetch UNDER LOCK — concurrent returns of the same bill must
            // serialize here or both see the same remaining quantities and
            // double-refund/double-restock.
            $original = FbrPosTransaction::where('company_id', $this->companyId())
                ->lockForUpdate()->findOrFail($id);
            $original->load('items');
            if ($original->transaction_type !== 'sale' || $original->status !== 'completed') {
                return back()->with('error', 'Only a completed sale can be returned.');
            }
            if ($this->returnWindowExpired($original)) {
                return back()->with('error', __('pos.fbr_return_window_expired', ['days' => self::RETURN_WINDOW_DAYS]));
            }
            if ($r->refund_method === 'khata' && (!$original->customer_id || $original->payment_method !== 'credit')) {
                return back()->with('error', 'Khata adjust sirf saved customer ke udhaar bill par ho sakta hai.');
            }

            $totalSubtotal = 0; $totalTax = 0; $totalDiscount = 0;
            $returnItems = [];

            foreach ($r->items as $row) {
                $qty = (float) $row['return_qty'];
                if ($qty <= 0) continue;
                $orig = $original->items->firstWhere('id', $row['item_id']);
                if (!$orig) continue;
                $remaining = (float) $orig->quantity - (float) $orig->returned_quantity;
                if ($qty > $remaining) {
                    return back()->with('error', "Item {$orig->item_name}: cannot return more than {$remaining}");
                }
                $ratio = $qty / max((float) $orig->quantity, 0.001);
                $sub = round((float) $orig->subtotal * $ratio, 2);
                $tax = round((float) $orig->tax_amount * $ratio, 2);
                $disc = round((float) ($orig->item_discount ?? 0) * $ratio, 2);

                $totalSubtotal += $sub;
                $totalTax += $tax;
                $totalDiscount += $disc;

                $returnItems[] = [
                    'parent_item_id' => $orig->id,
                    'product_id' => $orig->product_id,
                    'item_name' => $orig->item_name,
                    'hs_code' => $orig->hs_code,
                    'uom' => $orig->uom,
                    'quantity' => $qty,
                    'unit_price' => $orig->unit_price,
                    'cost_price' => $orig->cost_price,
                    'item_discount' => $disc,
                    'tax_rate' => $orig->tax_rate,
                    'tax_amount' => $tax,
                    'subtotal' => $sub,
                    'total' => $sub + $tax,
                    'is_tax_exempt' => $orig->is_tax_exempt,
                ];

                // 💊 Pharmacy Mode (Task 1558): the return record carries the same
                // batch identity the sale did, so the credit note, the printed
                // slip and any later distributor claim all name the same strip.
                foreach (['batch_id', 'batch_number', 'batch_expiry', 'loose_units'] as $bcol) {
                    if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', $bcol)
                        && !empty($orig->{$bcol})) {
                        $returnItems[count($returnItems) - 1][$bcol] = $orig->{$bcol};
                    }
                }

                // Update parent returned_quantity
                $orig->update(['returned_quantity' => (float) $orig->returned_quantity + $qty]);
            }

            if (empty($returnItems)) {
                return back()->with('error', 'No items selected for return');
            }

            // ── PARENT BILL-LEVEL DISCOUNT PRORATION ─────────────────────────────
            // Item subtotals are already net of ITEM discounts, but a bill-level
            // discount (manual/promotion) reduced what the customer actually paid.
            // Refund must carry its proportional share or we refund more than was
            // ever collected. The return row's discount_amount holds ONLY this
            // bill-level share (mirrors the sale row — payload subtracts it once).
            $billDiscShare = 0.0;
            $parentBillDisc = round((float) ($original->discount_amount ?? 0), 2);
            $parentGoods = round((float) $original->subtotal + (float) $original->tax_amount, 2);
            if ($parentBillDisc > 0 && $parentGoods > 0) {
                $ratio = ($totalSubtotal + $totalTax) / $parentGoods;
                $billDiscShare = round($parentBillDisc * min($ratio, 1), 2);
                // Across multiple partial returns, never refund more bill discount
                // than the parent ever had.
                $alreadyShared = round((float) FbrPosTransaction::where('parent_transaction_id', $original->id)
                    ->where('transaction_type', 'return')->sum('discount_amount'), 2);
                $billDiscShare = max(0.0, min($billDiscShare, round($parentBillDisc - $alreadyShared, 2)));
                $billDiscShare = min($billDiscShare, round($totalSubtotal + $totalTax, 2));
            }
            $refundTotal = round($totalSubtotal + $totalTax - $billDiscShare, 2);

            $shift = $this->currentShift();
            $invNum = \App\Services\FbrPosInvoiceSeries::issue($this->companyId(), 'RET-'.now()->format('ymd').'-');

            $return = FbrPosTransaction::create([
                'company_id' => $this->companyId(),
                'branch_id' => $original->branch_id,
                'terminal_id' => $original->terminal_id,
                'shift_id' => $shift?->id,
                'invoice_number' => $invNum,
                'invoice_mode' => $original->invoice_mode,
                'transaction_type' => 'return',
                'parent_transaction_id' => $original->id,
                'customer_name' => $original->customer_name,
                'customer_phone' => $original->customer_phone,
                'customer_ntn' => $original->customer_ntn,
                'customer_id' => $original->customer_id,
                'subtotal' => $totalSubtotal,
                'discount_amount' => $billDiscShare,
                'tax_amount' => $totalTax,
                'total_amount' => $refundTotal,
                'payment_method' => $r->refund_method,
                'payment_breakdown' => [['method' => $r->refund_method, 'amount' => $refundTotal]],
                'status' => 'completed',
                'fbr_status' => 'local',
                'created_by' => $this->user()->id,
            ]);

            // Keep the created rows by the sale line they came off: the pharmacy
            // batch restore below has to write back onto THIS return's own row
            // which batches it actually gave stock back to.
            $createdReturnRows = [];
            foreach ($returnItems as $it) {
                $it['transaction_id'] = $return->id;
                $createdRow = FbrPosTransactionItem::create($it);
                if (!empty($it['parent_item_id'])) {
                    $createdReturnRows[(int) $it['parent_item_id']] = $createdRow;
                }
            }

            // ── KHATA REFUND (Aug 2026 — Retail Core) ────────────────────────────
            // Refund credited into the customer's udhaar ledger — balance goes DOWN.
            if ($r->refund_method === 'khata') {
                app(\App\Services\FbrKhataService::class)->recordReturnAdjustment(
                    $this->companyId(),
                    (int) $original->customer_id,
                    (float) $return->total_amount,
                    (int) $return->id,
                    $invNum,
                    $this->user(),
                );
            }

            // ── STOCK RESTORE (Aug 2026 — Retail Core) ───────────────────────────
            // Returned goods go back on the shelf when stock tracking is ON.
            $company = \App\Models\Company::find($this->companyId());
            if ($company && $company->inventory_enabled) {
                // Symmetry guard: only restore products the ORIGINAL sale actually
                // deducted — if tracking was OFF at sale time there is no deduct
                // movement, and restoring would mint stock out of thin air.
                // Per-branch stock (Task 1365): the maal goes back on the shelf
                // of the branch that SOLD it — the ORIGINAL bill's branch, not
                // whichever shop the refund is being processed from.
                $restoreBranchId = \App\Services\BranchStockService::writeBranchId(
                    $this->companyId(),
                    $original->branch_id !== null ? (int) $original->branch_id : null
                );
                \App\Services\InventoryService::restoreFbrTransaction(
                    $this->companyId(),
                    $returnItems,
                    (int) $original->id,
                    'fbr_pos_return',
                    (int) $return->id,
                    $invNum,
                    $restoreBranchId,
                    $this->user()->id
                );

                // ── 💊 BATCH RESTORE (Task 1558) ─────────────────────────────
                // The aggregate restore above puts the count back on the shelf;
                // this puts it back on the RIGHT shelf. A returned medicine goes
                // to the exact batch it was sold from — never onto a blind total
                // and never onto whichever batch happens to be nearest, because
                // that would silently launder an expiring strip into a fresh one
                // and hand it to the next customer.
                //
                // A partial return unwinds the sale's own allocation in REVERSE
                // (the last batch the FEFO plan touched is the first one given
                // back), which is the only order that keeps every intermediate
                // state consistent with what was actually handed over.
                //
                // A line can come back in several partial returns, so what is
                // unwound is the OUTSTANDING split — the sale's allocation minus
                // everything earlier returns already put back. Restoring against
                // the raw sale split every time would give the same batch its
                // quantity back once per return and mint dated stock the shop
                // never had. Each return therefore records the split it restored
                // on its own row, which is what makes the subtraction possible.
                if (\App\Services\PharmacyBatchService::trackingEnabled($company)) {
                    $hasAllocCol = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'batch_allocation');
                    foreach ($returnItems as $ri) {
                        $parentItemId = (int) ($ri['parent_item_id'] ?? 0);
                        $orig = $original->items->firstWhere('id', $parentItemId);
                        if (!$orig || empty($orig->batch_allocation)) {
                            continue;
                        }
                        try {
                            $alreadyReturned = [];
                            if ($hasAllocCol && $parentItemId > 0) {
                                $alreadyReturned = FbrPosTransactionItem::where('parent_item_id', $parentItemId)
                                    ->whereNotNull('batch_allocation')
                                    ->where('transaction_id', '!=', $return->id)
                                    ->pluck('batch_allocation')
                                    ->map(fn ($a) => (array) $a)
                                    ->all();
                            }
                            $outstanding = \App\Services\PharmacyBatchService::remainingAllocation(
                                (array) $orig->batch_allocation,
                                $alreadyReturned
                            );
                            $restored = \App\Services\PharmacyBatchService::restoreAllocation(
                                $outstanding,
                                (float) $ri['quantity']
                            );
                            if ($hasAllocCol && $restored && isset($createdReturnRows[$parentItemId])) {
                                $createdReturnRows[$parentItemId]->update(['batch_allocation' => $restored]);
                            }
                        } catch (\Throwable $batchEx) {
                            // The money side of a refund is already settled; a
                            // batch bookkeeping problem must not strand it.
                            \Illuminate\Support\Facades\Log::warning('FBR pharmacy batch restore failed', [
                                'item' => $ri['parent_item_id'] ?? null,
                                'err' => $batchEx->getMessage(),
                            ]);
                        }
                    }
                }
            }

            // ── FBR CREDIT NOTE (Aug 2026 — Retail Core) ─────────────────────────
            // If the ORIGINAL bill was FBR-submitted and reporting is ON, queue this
            // return for the Desktop Agent exactly like a sale — buildFbrPosPayload
            // detects transaction_type='return' and emits InvoiceType=3 + RefUSIN with
            // POSITIVE amounts (IMS credit-note model — negative amounts are rejected
            // with Code 102, same as PRA). Without an FBR-numbered
            // parent the credit note has no RefUSIN, so it stays local.
            if ($company && $company->fbr_reporting_enabled
                && !empty($original->fbr_invoice_number)
                && $company->agentServesFbr() && $company->agent_enabled) {
                $reference = \App\Services\FbrPosReturnReference::resolve($return, $original);
                $return->update(['fbr_status' => $reference === null ? 'verification_pending' : 'pending']);
            }

            return redirect()->route('fbrpos.show', $return->id)
                ->with('success', 'Return processed: Refund Rs ' . number_format($return->total_amount, 2));
        });
    }
}
