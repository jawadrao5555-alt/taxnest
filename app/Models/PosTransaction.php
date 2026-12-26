<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PosTransaction extends Model
{
    protected $hidden = ['offline_rider_claim'];

    protected $fillable = [
        'has_delivery_items', 'rider_collection_amount',
        'hotel_money_from_folio',
        'company_id', 'branch_id', 'terminal_id', 'invoice_number', 'invoice_mode', 'customer_id', 'customer_name', 'customer_phone',
        'delivery_address',
        'subtotal', 'discount_type', 'discount_value', 'discount_amount',
        'tax_rate', 'tax_amount', 'exempt_amount', 'total_amount', 'tax_inclusive', 'tax_menu_rate', 'payment_method',
        'cash_received', 'change_due',
        'fbr_service_charge',
        'status', 'locked_by_terminal_id', 'lock_time',
        'pra_invoice_number', 'pra_response_code', 'pra_error_message', 'pra_status', 'submission_hash', 'pra_qr_code', 'created_by',
        'business_date',
        'offline_uuid',
        'bill_token',
        'share_token', 'share_token_created_at',
        'receipt_printed_at', 'reprint_count',
        'notes',
        'is_archived', 'archived_at', 'archived_by_report_id',
        'rider_id', 'order_type', 'delivery_status', 'rider_settlement_id', 'rider_settled_at', 'rider_partial_paid',
        // Delivery duration stamps (3 Aug 2026) — fillable warna update() chupke se drop kar deta hai.
        'rider_assigned_at', 'rider_assignment_revision', 'delivered_at', 'returned_at',
        // Task 786: who closed an unassigned delivery bill (pos user id).
        'delivered_by',
        // Prepaid conversion audit (Task 285, Aug 2026) — cash→qr_payment correction on deliveries board.
        'prepaid_converted_at', 'prepaid_converted_by',
        // Return / credit-note flow (Task 570, Aug 2026) — 'sale' | 'return' + parent link.
        'transaction_type', 'parent_transaction_id',
        'pra_dependency_transaction_id',
        // Rider auto-return wastage flag (Task 586) — spoiled goods, stock NOT restored.
        'is_wastage',
        // Customer live tracking (Task 1105) — delivery pin + public track token.
        'customer_lat', 'customer_lng', 'track_token',
        // Private repeat-delivery place selected/confirmed for this bill.
        'customer_place_id',
    ];

    /**
     * Global scope: hide archived bills from ALL queries by default.
     * Only the dedicated PosArchiveController (and the historical Day-Close PDF) bypass
     * this via withoutGlobalScope('hide_archived'). POS admins, cashiers, dashboards,
     * transactions list, invoice search — nothing sees archived bills.
     */
    protected static function booted(): void
    {
        $enqueueWhatsApp = function (self $bill) {
            try { app(\App\Services\PosWhatsAppOutbox::class)->enqueue($bill); }
            catch (\Throwable $e) { report($e); } // Delivery must not roll back payment.
            // Persist intent inside the sale transaction; external reporting runs
            // later, after its item/payment rows are committed. No HTTP in checkout.
            try { app(\App\Services\PosFederalAutomation::class)->enqueue($bill); }
            catch (\Throwable $e) { report($e); }
        };
        static::created($enqueueWhatsApp);
        static::updated(function (self $bill) use ($enqueueWhatsApp) {
            if (($bill->wasChanged('status') && $bill->status === 'completed')
                || ($bill->wasChanged('pra_status') && $bill->getRawOriginal('pra_status') === 'local'
                    && !$bill->isDeliberateProvisional())) $enqueueWhatsApp($bill);
        });

        static::addGlobalScope('hide_archived', function (Builder $q) {
            // Only filter when the column exists (post-migration).
            if (\Schema::hasColumn('pos_transactions', 'is_archived')) {
                $q->where(function ($w) {
                    $w->where('is_archived', false)->orWhereNull('is_archived');
                });
            }
        });

        // Business-day stamp (owner rule 26 Jul 2026): set ONCE at creation, on
        // EVERY create path (sale, draft, restaurant settle, offline sync).
        // 00:00–05:59 bills belong to the previous day's business while that
        // day is still un-closed (PosBusinessDay). Seeded/synced rows with an
        // explicit created_at are bucketed by that timestamp, not by "now".
        static::creating(function (self $t) {
            try {
                if ($t->business_date === null
                    && $t->company_id
                    && \Schema::hasColumn('pos_transactions', 'business_date')) {
                    $at = $t->created_at
                        ? \Illuminate\Support\Carbon::parse($t->created_at)
                        : now();
                    $t->business_date = \App\Services\PosBusinessDay::forMoment((int) $t->company_id, $at);
                }
            } catch (\Throwable $e) {
                // Stamping must never block a sale — the migration backfill
                // repairs any missing stamps.
            }
        });

        // Task 1475 — "reported to PRA" must never be a lie.
        //
        // pra_status='submitted' with an empty pra_invoice_number is an impossible
        // state that live data proved is reachable: 8 real bills (PIZZA MASTER +
        // QA) carried it, with no pra_logs row at all — i.e. PRA had never even
        // been contacted. Both thermal receipts gate the Sahulat QR on
        // 'submitted' AND a number, so those bills silently printed the MENU QR
        // while the shop's reports counted them as reported revenue.
        //
        // The individual write paths are fixed (PraIntegrationService::storePraResponse
        // + the RestaurantPosController settle mirror); this is the backstop that
        // makes the invariant hold for every present and future Eloquent path.
        // It degrades rather than throws — a half-written status must never blow
        // up a live sale mid-settle — and it screams in the log so the real cause
        // is findable. Query-builder writes bypass model events by design; the two
        // DB::table lanes that stamp 'submitted' (AgentController heartbeat
        // self-heal + submitResult) already require a non-empty number themselves.
        static::saving(function (self $t) {
            try {
                if ($t->pra_status !== 'submitted' || trim((string) $t->pra_invoice_number) !== '') {
                    return;
                }

                $t->pra_status = 'failed';
                if (\Schema::hasColumn('pos_transactions', 'pra_error_message') && empty($t->pra_error_message)) {
                    $t->pra_error_message = 'Bill "submitted" mark hua magar PRA fiscal number nahi mila — report nahi hua. Retry karein.';
                }
                // No number means no fiscal QR was ever possible; drop any stale one
                // so the receipt cannot show a fiscal QR beside a non-fiscal status.
                if (\Schema::hasColumn('pos_transactions', 'pra_qr_code')) {
                    $t->pra_qr_code = null;
                }

                \Illuminate\Support\Facades\Log::error('Blocked half-submitted PRA bill (no fiscal number)', [
                    'transaction_id' => $t->id,
                    'company_id' => $t->company_id,
                    'invoice_number' => $t->invoice_number,
                    'pra_response_code' => $t->pra_response_code,
                ]);
            } catch (\Throwable $e) {
                // Never block a sale on the guard itself.
            }
        });
    }

    protected $casts = [
        'fbr_service_charge' => 'decimal:2',
        'has_delivery_items' => 'boolean', 'rider_collection_amount' => 'decimal:2',
        'hotel_money_from_folio' => 'boolean',
        'subtotal' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'exempt_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'cash_received' => 'decimal:2',
        'change_due' => 'decimal:2',
        'tax_inclusive' => 'boolean',
        'tax_menu_rate' => 'decimal:2',
        'lock_time' => 'datetime',
        'is_wastage' => 'boolean',
        // Archive portal (Task 1339): the archive list/detail/CSV all call
        // ->archived_at?->format(); without this cast the raw DB string blew up
        // the ONLY page an archive_viewer account can open.
        'archived_at' => 'datetime',
        // (Task 1339 follow-up) Every hand-added timestamp column gets the SAME
        // datetime cast that archived_at was missing — otherwise the next screen
        // or report that does ->format() on a raw DB string dies exactly the way
        // the archive list did (?-> only guards NULL, never a string). Callers
        // that go through Carbon::parse() are unaffected (parse() accepts a
        // Carbon instance too), and every writer already stores now() (a Carbon),
        // so the JSON/update shape is unchanged.
        'rider_assigned_at' => 'datetime',
        'delivered_at' => 'datetime',
        'returned_at' => 'datetime',
        'rider_settled_at' => 'datetime',
        'receipt_printed_at' => 'datetime',
        'share_token_created_at' => 'datetime',
        'prepaid_converted_at' => 'datetime',
        // business_date stays UNCAST ON PURPOSE: reports compare it as a plain
        // DATE string (= / >= / whereIn on the raw 'Y-m-d' and PosBusinessDay
        // strings, plus dozens of (string) $b->business_date casts). Turning it
        // into a Carbon/whereDate value would silently change those comparisons.
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function terminal()
    {
        return $this->belongsTo(PosTerminal::class, 'terminal_id');
    }

    public function rider()
    {
        return $this->belongsTo(PosRider::class, 'rider_id');
    }

    public function customerPlace()
    {
        return $this->belongsTo(PosCustomerPlace::class, 'customer_place_id')->withTrashed();
    }

    public function items()
    {
        return $this->hasMany(PosTransactionItem::class, 'transaction_id');
    }

    /** Task 792: dine-in table link — RestaurantOrder carries pos_transaction_id. */
    public function restaurantOrder()
    {
        return $this->hasOne(RestaurantOrder::class, 'pos_transaction_id');
    }

    /** Return / credit-note flow (Task 570). */
    public function parentTransaction()
    {
        return $this->belongsTo(self::class, 'parent_transaction_id');
    }

    public function returns()
    {
        return $this->hasMany(self::class, 'parent_transaction_id')
            ->where('transaction_type', 'return');
    }

    /** Schema-drift-safe check: is this row a return/credit-note bill? */
    public function isReturnBill(): bool
    {
        return ($this->transaction_type ?? 'sale') === 'return';
    }

    /**
     * Exempt stream (Task 647; HISTORICAL-ONLY since Task 760): before
     * 15 Aug 2026 an all-exempt bill was stamped pra_status='exempt_internal'
     * by PraIntegrationService/AgentController and never reported. Owner
     * decision (Task 760): exempt items are now ZERO-RATED — reported to PRA
     * at TaxRate 0 — so NEW all-exempt bills submit normally and live in the
     * PRA stream. Nothing stamps exempt_internal anymore; these helpers keep
     * the historical rows in their own stream: not PRA (no fiscal ever), not
     * Local (deliberate provisional / reporting-OFF). SINGLE SOURCE OF TRUTH —
     * report tabs, billing scope, reprint list and receipt number-style must
     * all route through the helpers below (memory rule pos-billing-scope:
     * never inline a ternary). Historical rows are never retro-submitted.
     */
    public const EXEMPT_INTERNAL = 'exempt_internal';

    /** Is this bill in the (historical) Exempt stream — pre-zero-rating, never reported? */
    public function isExemptStream(): bool
    {
        return ($this->pra_status ?? null) === self::EXEMPT_INTERNAL;
    }

    /**
     * THE stream predicate (query side) — drives the Transactions/Reports tab
     * split everywhere (PosController::applyReportFilters delegates here).
     *   'pra'    → bills in the PRA pipeline (pra_status NOT NULL or fiscal
     *              number) EXCLUDING exempt_internal.
     *   'local'  → L-series bills + reporting-OFF finals (NULL status + no
     *              fiscal). exempt_internal has a non-NULL status → excluded
     *              by construction. Bypasses hide_archived (admin-only tab).
     *   'exempt' → exempt_internal bills only.
     */
    public static function applyStreamTab($query, string $tab)
    {
        if ($tab === 'exempt') {
            $query->where('pra_status', self::EXEMPT_INTERNAL);
        } elseif ($tab === 'local') {
            // exempt_internal takes PRECEDENCE over invoice_mode: even a (data-
            // drifted) local-mode exempt row belongs ONLY to the Exempt tab.
            $query->withoutGlobalScope('hide_archived')->where(function ($sub) {
                $sub->where('invoice_mode', 'local')
                    ->orWhere(function ($s) {
                        $s->whereNull('pra_status')->whereNull('pra_invoice_number');
                    });
            })->where(function ($sub) {
                $sub->whereNull('pra_status')->orWhere('pra_status', '!=', self::EXEMPT_INTERNAL);
            });
        } else {
            $query->where(function ($sub) {
                $sub->where('invoice_mode', 'pra')->orWhereNull('invoice_mode');
            })->where(function ($sub) {
                $sub->whereNotNull('pra_status')->orWhereNotNull('pra_invoice_number');
            })->where(function ($sub) {
                $sub->whereNull('pra_status')->orWhere('pra_status', '!=', self::EXEMPT_INTERNAL);
            });
        }

        return $query;
    }

    /**
     * Billing-scope stream lock (query side) — mirrors applyStreamTab. Owner
     * decision (14 Aug 2026): exempt bills belong to NO stream, so BOTH
     * pra-scoped and local-scoped staff see them.
     */
    public static function applyBillingScopeFilter($query, string $scope)
    {
        if ($scope === 'local') {
            $query->where('invoice_mode', 'local')
                ->orWhere(function ($s) {
                    $s->whereNull('pra_status')->whereNull('pra_invoice_number');
                })
                ->orWhere('pra_status', self::EXEMPT_INTERNAL);
        } elseif ($scope === 'pra') {
            // Exempt bills are ORed in EXPLICITLY, regardless of invoice_mode —
            // exempt status always takes precedence (visible to both scopes).
            $query->where(function ($outer) {
                $outer->where(function ($w) {
                    $w->where(function ($s) {
                        $s->where('invoice_mode', '!=', 'local')->orWhereNull('invoice_mode');
                    })->where(function ($s) {
                        $s->whereNotNull('pra_status')->orWhereNotNull('pra_invoice_number');
                    });
                })->orWhere('pra_status', self::EXEMPT_INTERNAL);
            });
        }

        return $query;
    }

    /**
     * Billing-scope stream lock (row side) — may a user with this scope see
     * this bill? Exempt bills are visible to EVERY scope.
     */
    public function allowedForBillingScope(string $scope): bool
    {
        if ($scope === 'both' || $this->isExemptStream()) {
            return true;
        }

        return $scope === 'local' ? $this->isLocalBill() : !$this->isLocalBill();
    }

    /**
     * Row guard against a USER (Task 1186): effective scope + own-bill
     * exemption. On the DERIVED default scope a row the viewer created
     * themselves is ALWAYS allowed — receipt popup/reprint right after a
     * sale and returning apna hi banaya bill must never block (e.g. a
     * reporting-ON cashier's own F10 provisional lives in the local stream).
     * Explicit scopes (owner-locked) keep the strict predicate.
     */
    public function allowedForBillingScopeOf($user): bool
    {
        if (!$user) {
            return true;
        }
        if ($this->allowedForBillingScope($user->posBillingScope())) {
            return true;
        }

        return $user->posBillingScopeIsDerived()
            && $this->created_by !== null
            && (int) $this->created_by === (int) $user->id;
    }

    /**
     * Task 1197 — per-cashier sales isolation (query side): when the viewer is
     * an ISOLATED cashier (User::posSalesIsolated, company switch default ON)
     * every bill list/aggregate narrows to their own rows. ANDs with the
     * billing-scope predicates — compose, never replace. method_exists guard:
     * analytics builders may pass a lightweight stub user (tests / internal
     * callers) — treat it as not isolated.
     */
    public static function applyCashierIsolation($query, $user)
    {
        if ($user && method_exists($user, 'posSalesIsolated') && $user->posSalesIsolated()) {
            $query->where('created_by', $user->id);
        }

        return $query;
    }

    /**
     * Task 1197 — per-cashier sales isolation (row side): may this user open /
     * print / share / return THIS bill? Non-isolated viewers always pass.
     * NULL created_by counts as NOT own (strict — an unattributed bill is
     * manager/owner work, never a loophole).
     */
    public function allowedForCashierIsolationOf($user): bool
    {
        if (!$user || !method_exists($user, 'posSalesIsolated') || !$user->posSalesIsolated()) {
            return true;
        }

        return $this->created_by !== null && (int) $this->created_by === (int) $user->id;
    }

    /**
     * "Local" bill for display/tag purposes = no PRA fiscal trail at all:
     * deliberate provisionals (invoice_mode='local') OR reporting-OFF finals
     * (pra_status NULL + no fiscal number). Anything with a non-NULL pra_status
     * (pending/submitted/completed/failed/offline) or a fiscal number is in the
     * PRA pipeline and is NOT local. Mirrors the Local Invoices report-tab split.
     */
    public function isLocalBill(): bool
    {
        return $this->invoice_mode === 'local'
            || ($this->pra_status === null && empty($this->pra_invoice_number));
    }

    /**
     * Tax-inclusive per-item display amounts (whole rupees) for receipts when the
     * "Show Tax on Receipt" toggle is OFF. Uses largest-remainder allocation so the
     * item amounts ALWAYS sum exactly to round(total + discount) — i.e. line items
     * minus the printed discount reconcile to the printed grand total, avoiding
     * customer disputes over a 1-rupee rounding drift.
     *
     * @return array<int, int> item_id => inclusive display amount (int rupees)
     */
    public function inclusiveLineAmounts(): array
    {
        $raw = [];
        foreach ($this->items as $item) {
            $raw[$item->id] = (float) $item->subtotal + (float) ($item->tax_amount ?? 0);
        }
        if (empty($raw)) {
            return [];
        }

        // Target = printed TOTAL + printed discount (both rounded independently,
        // exactly as the receipt displays them in tax-hidden mode) so that
        // itemsSum - printedDiscount == printedTotal always holds.
        $target = (int) round((float) $this->total_amount) + (int) round((float) $this->discount_amount);

        $out = [];
        $fracs = [];
        foreach ($raw as $id => $v) {
            $out[$id] = (int) floor($v);
            $fracs[$id] = $v - floor($v);
        }

        $remainder = $target - array_sum($out);
        if ($remainder > 0) {
            arsort($fracs);
            $ids = array_keys($fracs);
            $n = count($ids);
            for ($i = 0; $i < $remainder; $i++) {
                $out[$ids[$i % $n]] += 1;
            }
        } elseif ($remainder < 0) {
            asort($fracs);
            $ids = array_keys($fracs);
            $n = count($ids);
            for ($i = 0; $i < -$remainder; $i++) {
                $id = $ids[$i % $n];
                if ($out[$id] > 0) {
                    $out[$id] -= 1;
                }
            }
        }

        return $out;
    }

    /**
     * Task 777 — unguessable public reference for the receipt QR's bill page.
     * Reuses the existing share_token column (64-hex, already unguessable and
     * live everywhere) instead of adding a new column; mints lazily for old
     * bills. Schema-guarded per PROD drift convention — returns null when the
     * column is missing so callers fall back to the plain-text QR payload.
     */
    public function publicBillToken(): ?string
    {
        try {
            if (!\Schema::hasColumn('pos_transactions', 'share_token')) {
                return null;
            }
            if (!$this->share_token) {
                // Direct query update — never touches other dirty attributes
                // and works on shim/read-only render paths too. whereNull =
                // concurrent-mint safe; re-read the WINNING value afterwards.
                self::withoutGlobalScope('hide_archived')
                    ->where('id', $this->id)
                    ->whereNull('share_token')
                    ->update(['share_token' => bin2hex(random_bytes(32)), 'share_token_created_at' => now()]);
                $this->share_token = self::withoutGlobalScope('hide_archived')
                    ->where('id', $this->id)
                    ->value('share_token');
            }
            return $this->share_token ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Deliberate provisional (Task 1036 finality predicate): the cashier saved
     * the bill as provisional — pra_status='local' is stamped on that flow
     * regardless of reporting mode (see storeInvoice) and is what the reprint
     * badge / Transactions tab treat as "provisional". These bills stay
     * editable/deletable until promoted, so they must NEVER be shared with a
     * customer. Reporting-OFF finals (pra_status NULL) are NOT provisional.
     */
    public function isDeliberateProvisional(): bool
    {
        return ($this->pra_status ?? null) === 'local';
    }

    /**
     * Task 1093 test hook: set to true in unit tests to simulate a
     * deploy-window class-skew that makes waBillPayload() throw BEFORE its
     * own inner catch, exercising the outer controller-level \Throwable guard.
     * Only honoured when app()->environment('testing') — zero production impact.
     */
    public static bool $__testForceWaBillThrow = false;

    /**
     * Task 1036 — WhatsApp Bill extras for FINAL-bill JSON responses.
     * Returns ['wa_phone' => ..., 'share_url' => ...]; both null when the
     * company feature is off, the bill is a deliberate provisional (still
     * editable — never hand the customer a link to it), the bill has no
     * routable customer number (PkPhone::normalize null), or the share token
     * can't be minted — the client hides the button on null, so an empty
     * wa.me can never open. Never throws: share extras must not break a pay
     * response.
     */
    public function waBillPayload(?Company $company): array
    {
        // Test hook (Task 1093): lets tests drive the outer controller catch.
        if (static::$__testForceWaBillThrow && app()->environment('testing')) {
            throw new \RuntimeException('[test] forced waBillPayload failure (Task 1093)');
        }

        $out = ['wa_phone' => null, 'share_url' => null];
        try {
            if (!$company
                || !\Schema::hasColumn('companies', 'pos_whatsapp_bill_enabled')
                || !$company->pos_whatsapp_bill_enabled
                || !\App\Services\PosFeatureService::planAllows($company, 'whatsapp_enabled')
                || $this->isDeliberateProvisional()) {
                return $out;
            }
            $wa = \App\Services\PkPhone::normalize($this->customer_phone);
            if (!$wa) {
                return $out;
            }
            $token = $this->publicBillToken();
            if (!$token) {
                return $out;
            }
            $out['wa_phone'] = $wa;
            $out['share_url'] = url('/pos/invoice/share/' . $token);
            $out['wa_customer_name'] = $this->customer_name;
        } catch (\Throwable $e) {
            // fall through with nulls
        }
        return $out;
    }

    public function payments()
    {
        return $this->hasMany(PosPayment::class, 'transaction_id');
    }

    public function praLogs()
    {
        return $this->hasMany(PraLog::class, 'transaction_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Task 799: who closed an unassigned delivery bill (no rider, direct mark-delivered).
     * delivered_by stores a pos_users.id (same User model as created_by).
     */
    public function deliveredBy()
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    public function lockedByTerminal()
    {
        return $this->belongsTo(PosTerminal::class, 'locked_by_terminal_id');
    }

    public function isLocked(): bool
    {
        if (!$this->locked_by_terminal_id) {
            return false;
        }
        if ($this->lock_time && $this->lock_time->diffInMinutes(now()) >= 5) {
            return false;
        }
        return true;
    }

    public function releaseLock(): void
    {
        $this->update([
            'locked_by_terminal_id' => null,
            'lock_time' => null,
        ]);
    }

    public function acquireLock(int $terminalId): bool
    {
        if ($this->isLocked() && $this->locked_by_terminal_id !== $terminalId) {
            return false;
        }
        $this->update([
            'locked_by_terminal_id' => $terminalId,
            'lock_time' => now(),
        ]);
        return true;
    }
}
