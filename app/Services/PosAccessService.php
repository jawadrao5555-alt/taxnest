<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * POS Team Custom Access (Task #111, owner-approved 2 Aug 2026).
 *
 * Optional per-member feature grants that OVERLAY the role defaults:
 * - NULL custom set  → role behavior bilkul unchanged (backward compatible).
 * - Custom set exists → ONLY ticked features are reachable; the rest are
 *   hidden from nav AND blocked at route level (PosAuth) — one source of truth.
 *
 * Scope rules (implementer decisions, documented per the task plan):
 * - Custom access applies ONLY to pos_cashier and pos_manager. Confined roles
 *   (pos_kitchen / pos_waiter / pos_rider / pos_delivery / archive_viewer /
 *   local_viewer) keep their PosAuth path-prefix confinement — it SUPERSEDES
 *   any stored grants (a waiter can never be custom-granted admin pages;
 *   change the role instead). The owner (company_admin / pos_admin) can never
 *   be restricted (no self-lockout).
 * - Grants EXPAND cashier access through PosAdminOnly (e.g. cashier + Customize
 *   tick passes that middleware), and RESTRICT whatever is unticked.
 * - Paths that map to NO feature key (sale screen, invoice APIs, theme/language
 *   prefs, logout...) are always reachable — billing must never break.
 */
class PosAccessService
{
    /**
     * Feature keys shown as tick-boxes on /pos/team (order = display order).
     *
     * ADDING A KEY? It MUST ship with a backfill migration in the same change.
     * customSet() intersects the stored JSON with this list, so a key added
     * here is absent from every set a shop saved earlier — a staff member who
     * could do the job yesterday quietly loses the button today, with no
     * announcement. The convention is to APPEND the new key to every saved set
     * (sets stay as permissive as they were; the owner unticks it if he wants
     * it gone). Pattern to copy:
     *   database/migrations/2026_09_04_000000_backfill_kot_reprint_custom_access.php
     *
     * tests/Feature/PosCustomAccessInvariantsTest.php FAILS until such a
     * migration exists — or until the key is listed there as a deliberate
     * "no backfill" exception with the reason written down.
     */
    public const FEATURES = [
        'dashboard',
        'orders',
        'products',
        'customers',
        'hotel',
        'hotel_housekeeping',
        'service_jobs',
        'tables',
        'kitchen',
        'deliveries',
        'riders',
        'reports',
        'tax_reports',
        'day_close',
        'order_cancel',
        // Task 1379: kitchen-ticket REPRINT / Re-send / Last Add-on.
        'kot_reprint',
        'returns',
        'inventory',
        'customize',
        'team',
    ];

    /** Roles a custom set may be attached to (all others: ignored). */
    public const CUSTOMIZABLE_ROLES = ['pos_cashier', 'pos_manager'];

    /**
     * URL prefix → feature key map (checked in order; first match wins).
     * Paths are compared without a leading slash. More-specific prefixes
     * MUST come before shorter ones (riders/{id}/settle before riders).
     */
    private const PATH_MAP = [
        // Rider cash settlement belongs to the Deliveries board (cashiers
        // receive rider cash) — NOT to the admin Riders CRUD feature.
        '#^pos/riders/\d+/settle$#' => 'deliveries',
        '#^pos/dashboard#' => 'dashboard',
        '#^pos/restaurant/dashboard#' => 'dashboard',
        '#^pos/restaurant/top-selling#' => 'reports',
        '#^pos/transactions#' => 'orders',
        // Return / credit-note flow (Task 678): its own per-staff grant —
        // MUST precede the generic transaction/ prefix or it falls into
        // 'orders' and every orders-ticked cashier could refund.
        '#^pos/transaction/\d+/return$#' => 'returns',
        // Task 681: sale-screen quick-return lookup — same per-staff grant.
        '#^pos/return-lookup$#' => 'returns',
        // Order detail / edit / receipt / retry live under the SINGULAR prefix.
        '#^pos/transaction/#' => 'orders',
        '#^pos/archive#' => 'orders',
        '#^pos/local-bills#' => 'orders',
        '#^pos/products#' => 'products',
        '#^pos/customers#' => 'customers',
        '#^pos/hotel/rooms/\d+/housekeeping$#' => 'hotel_housekeeping',
        '#^pos/hotel/housekeeping$#' => 'hotel_housekeeping',
        '#^pos/hotel/rooms$#' => 'hotel_housekeeping',
        '#^pos/hotel#' => 'hotel',
        '#^pos/work-orders#' => 'service_jobs',
        '#^pos/restaurant/tables#' => 'tables',
        '#^pos/restaurant/table-management#' => 'tables',
        '#^pos/restaurant/floors#' => 'tables',
        '#^pos/restaurant/kds#' => 'kitchen',
        '#^pos/deliveries#' => 'deliveries',
        '#^pos/riders#' => 'riders',
        '#^pos/reports#' => 'reports',
        '#^pos/tax-reports#' => 'tax_reports',
        '#^pos/day-close#' => 'day_close',
        '#^pos/inventory#' => 'inventory',
        // FBR POS stock module incl. the distributor ledger (payments,
        // statements, purchase returns — Task 1580) and Munafa: one feature
        // key, so a future FBR Custom Access rollout gates them together.
        '#^fbr-pos/stock#' => 'inventory',
        '#^fbr-pos/munafa#' => 'inventory',
        '#^pos/customize#' => 'customize',
        '#^pos/features#' => 'customize',
        // Multi-branch v1 (Task 1347): branch CRUD rides the Customize grant —
        // the controller still hard-gates it to owner/company_admin.
        '#^pos/branches#' => 'customize',
        // Customize-page POST endpoints. `settings/theme` stays OPEN — it is a
        // per-device display preference every role may change (same for
        // set-language / my-profile / whats-new, which are simply unmapped).
        '#^pos/settings/(?!theme$)#' => 'customize',
        '#^pos/restaurant/kitchen-settings#' => 'customize',
        '#^pos/restaurant/stations#' => 'customize',
        '#^pos/api/enable-pra-integration#' => 'customize',
        '#^pos/services#' => 'customize',
        '#^pos/deals#' => 'customize',
        '#^pos/promotions#' => 'customize',
        '#^pos/terminals#' => 'customize',
        '#^pos/pra-settings#' => 'customize',
        '#^pos/billing#' => 'customize',
        '#^pos/business-profile#' => 'customize',
        '#^pos/receipt-settings#' => 'customize',
        '#^pos/receipt-design-preview$#' => 'customize',
        '#^pos/printer-settings#' => 'customize',
        '#^pos/public-profile#' => 'customize',
        '#^pos/agent#' => 'customize',
        '#^pos/restaurant/ingredients#' => 'inventory',
        '#^pos/restaurant/recipes#' => 'inventory',
        '#^pos/restaurant/cancelled-orders#' => 'reports',
        '#^pos/team#' => 'team',
    ];

    /**
     * The member's custom feature set, or NULL when custom access does not
     * apply (no set saved, column missing on PROD, non-customizable role).
     */
    public static function customSet(?User $user): ?array
    {
        if (!$user || !in_array($user->pos_role ?? null, self::CUSTOMIZABLE_ROLES, true)) {
            return null;
        }
        // Owner safety: a company_admin can never be restricted.
        if (($user->role ?? null) === 'company_admin') {
            return null;
        }
        $raw = $user->pos_custom_access ?? null; // missing column → null attribute
        if ($raw === null || $raw === '') {
            return null;
        }
        // Plan gate (Aug 2026): Custom Access is Unlimited-only. When the
        // plan lacks it, stored sets go inert — member behaves as a plain
        // standard role (nobody gets locked OUT by a downgrade).
        // (Strict lazy-loading on live: never touch $user->company lazily.)
        // Checked only when a set exists AND a company can be resolved —
        // orphan users (no company_id) keep pre-gate behavior.
        if ($user->relationLoaded('company') || $user->company_id) {
            $company = $user->relationLoaded('company')
                ? $user->company
                : \App\Models\Company::find($user->company_id);
            if (!PosFeatureService::planAllows($company, 'custom_access_enabled')) {
                return null;
            }
        }
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return null; // corrupt payload → behave as "no custom set"
        }

        return array_values(array_intersect(self::FEATURES, $decoded));
    }

    /**
     * NULL = no custom set (caller falls back to the role default);
     * true/false = the custom set's explicit verdict for this feature.
     */
    public static function customAllows(?User $user, string $feature): ?bool
    {
        $set = self::customSet($user);
        if ($set === null) {
            return null;
        }
        $allowed = in_array($feature, $set, true);
        if (!$allowed && $feature === 'deliveries' && self::deliveriesFallbackOpen($user)) {
            return true;
        }
        // Front desk ('hotel') includes housekeeping. A housekeeping-only
        // saved set still maps the rooms board without opening the folio.
        if (!$allowed && $feature === 'hotel_housekeeping' && in_array('hotel', $set, true)) {
            return true;
        }

        return $allowed;
    }

    /**
     * TRUE when the company has NO active Delivery Manager account
     * (pos_role='pos_delivery') — the Deliveries board then opens up to
     * cashiers/managers whose custom set left 'deliveries' unticked.
     */
    public static function deliveriesFallbackOpen(?User $user): bool
    {
        if (!$user || !$user->company_id) {
            return false;
        }
        static $cache = [];
        $cid = (int) $user->company_id;
        if (!array_key_exists($cid, $cache)) {
            try {
                $q = User::where('company_id', $cid)->where('pos_role', 'pos_delivery');
                if (Schema::hasColumn('users', 'is_active')) {
                    $q->where('is_active', true);
                }
                $cache[$cid] = !$q->exists();
            } catch (\Throwable $e) {
                $cache[$cid] = false; // fail closed — existing gating stands
            }
        }

        return $cache[$cid];
    }

    /** Feature key a request path belongs to, or NULL (always-allowed path). */
    public static function featureForPath(string $path): ?string
    {
        $path = ltrim($path, '/');
        // Hotel Restaurant Outlet entry/exit mirrors the sale screen at the
        // Custom Access layer (always reachable). HotelShell still fail-closes
        // when restaurant_mode is OFF or the caller is housekeeping-only /
        // denied both modules — do not treat this as a Hotel front-desk grant.
        if (preg_match('#^pos/hotel/restaurant(/exit)?$#', $path)) {
            return null;
        }
        foreach (self::PATH_MAP as $pattern => $feature) {
            if (preg_match($pattern, $path)) {
                return $feature;
            }
        }

        return null;
    }

    /**
     * Day Close verdict — SINGLE source of truth for nav, dashboard links AND
     * the controller route guards (owner rule, 5 Aug 2026):
     * - Custom Access set (Unlimited/trial) → its explicit tick wins, both ways.
     * - No set + admin/manager → allowed (unchanged).
     * - No set + cashier → company switch `pos_cashier_dayclose` (default OFF —
     *   Day Close is admin/manager work; ANY plan can re-open it in Customize).
     */
    public static function dayCloseAllowed(?User $user, $company = null): bool
    {
        if (!$user) {
            return false;
        }
        $custom = self::customAllows($user, 'day_close');
        if ($custom !== null) {
            return $custom;
        }
        if (!$user->isPosCashier()) {
            return true;
        }
        try {
            $company = $company ?: \App\Models\Company::find($user->company_id);

            // hasColumn guard: PROD drift (migration not yet run) → column
            // missing → attribute null → default OFF for cashiers.
            return (bool) ($company->pos_cashier_dayclose ?? false);
        } catch (\Throwable $e) {
            return false; // fail closed — admin/manager path unaffected
        }
    }

    /**
     * Order Cancel verdict (Task #643, owner voice note 13 Aug 2026) — SINGLE
     * source of truth for the restaurant soft-cancel (board "Order Cancel",
     * bell-panel Cancel, claimed-cart Cancel) UI AND the deleteOrder server
     * gate. Same shape as dayCloseAllowed:
     * - Custom Access set (Unlimited/trial) → its explicit tick wins, both ways.
     * - No set + admin/manager → allowed (unchanged).
     * - No set + cashier → company switch `pos_cashier_order_cancel` (default
     *   OFF — cancel is owner/manager work; ANY plan can re-open it in Customize).
     */
    public static function orderCancelAllowed(?User $user, $company = null): bool
    {
        if (!$user) {
            return false;
        }
        $custom = self::customAllows($user, 'order_cancel');
        if ($custom !== null) {
            return $custom;
        }
        if (!$user->isPosCashier()) {
            return true;
        }
        try {
            $company = $company ?: \App\Models\Company::find($user->company_id);

            // hasColumn guard: PROD drift (migration not yet run) → column
            // missing → attribute null → default OFF for cashiers.
            return (bool) ($company->pos_cashier_order_cancel ?? false);
        } catch (\Throwable $e) {
            return false; // fail closed — admin/manager path unaffected
        }
    }

    /**
     * Kitchen-ticket REPRINT verdict (Task 1379, owner voice notes 20 Aug 2026)
     * — SINGLE source of truth for the sale screen's "KOT reprint / Re-send /
     * Last Add-on" buttons (bill panel, table-board menu, held + incoming
     * order lists, post-billing receipt popup) AND the server gates on the
     * kitchen-ticket render, resend and silent print-job endpoints.
     *
     * Precedence is deliberately DIFFERENT from orderCancelAllowed: here the
     * company switch is a MASTER off-switch, because that is what the old
     * "Allow KOT Reprint" toggle already meant on the two surfaces it covered.
     *   • companies.kot_reprint_enabled OFF → nobody reprints, owner included.
     *   • ON (default; missing column = ON) → a Custom Access tick decides per
     *     member; NO set = allowed for every role, i.e. today's behaviour.
     *
     * Kitchen Display accounts are exempt on purpose: the KDS *is* the kitchen
     * and its internal reprint behaviour is out of this control's scope.
     */
    public static function kotReprintAllowed(?User $user, $company = null): bool
    {
        if (!$user) {
            return false;
        }
        if (($user->pos_role ?? null) === 'pos_kitchen') {
            return true;
        }
        try {
            $company = $company ?: \App\Models\Company::find($user->company_id);
            // hasColumn guard: PROD drift (column missing) → attribute null →
            // default ON, so a stale schema can never kill kitchen printing.
            if (!(bool) ($company->kot_reprint_enabled ?? true)) {
                return false;
            }
        } catch (\Throwable $e) {
            // A company lookup failure must never silently stop the kitchen.
        }
        $custom = self::customAllows($user, 'kot_reprint');
        if ($custom !== null) {
            return $custom;
        }

        return true;
    }

    /**
     * "Aakhri Add-on KOT" verdict (owner, 25 Aug 2026).
     *
     * Pehle yehi faisla kotReprintAllowed karta tha — ek switch DONO buttons
     * par. Shop ne farq maanga aur wajah wazeh hai: poora order dobara kitchen
     * ko bhejna (Re-send) khatarnak hai — 4-5 kitchen wale hain, kisi ko pata
     * nahi chalta parcha naya hai ya pehle wala, aur cheez DOBARA pak jati hai.
     * "Aakhri Add-on" is se bilkul mukhtalif hai: wo sirf naye add-on items ka
     * parcha hai aur rozana ka jaiz kaam. Ab shop Re-send band kar ke Add-on
     * chalu rakh sakti hai — pehle yeh mumkin nahi tha (sab ya kuch bhi nahi).
     *
     * Tarteeb bilkul wohi jo kotReprintAllowed ki hai:
     *   • pos_kitchen (KDS) hamesha exempt — KDS khud kitchen hai.
     *   • companies.kot_last_addon_enabled OFF → koi nahi, malik bhi nahi.
     *   • ON (default; column ghayab = ON) → Custom Access ka wohi kot_reprint
     *     tick faisla karta hai. STAFF-level ijazat jaan boojh kar ek hi rakhi
     *     hai; sirf COMPANY-level switch alag hua hai, warna Team screen par
     *     do lagbhag ek jaise tick shop ko confuse karte.
     */
    public static function kotLastAddonAllowed(?User $user, $company = null): bool
    {
        if (!$user) {
            return false;
        }
        if (($user->pos_role ?? null) === 'pos_kitchen') {
            return true;
        }
        try {
            $company = $company ?: \App\Models\Company::find($user->company_id);
            // hasColumn guard: PROD drift (column missing) → attribute null →
            // default ON, so a stale schema can never kill kitchen printing.
            if (!(bool) ($company->kot_last_addon_enabled ?? true)) {
                return false;
            }
        } catch (\Throwable $e) {
            // A company lookup failure must never silently stop the kitchen.
        }
        $custom = self::customAllows($user, 'kot_reprint');
        if ($custom !== null) {
            return $custom;
        }

        return true;
    }

    /**
     * Return / Credit-Note verdict — SINGLE source of truth for the Return
     * buttons (bill detail + transactions list) AND the PosReturnController gate:
     * - Custom Access set (Unlimited/trial) → its explicit 'returns' tick wins,
     *   both ways (a manager/cashier with a set but no tick is blocked).
     * - No set → allowed for EVERY role, cashiers included (owner rule
     *   18 Aug 2026: "har company ke cashiers apni sales dekh kar returns
     *   bhi kar saken" — default ON company-wide; the owner restricts per
     *   staff member by saving a Custom Access set without the tick).
     *   Pre-18-Aug behavior (cashier default OFF, Task 678) was reversed
     *   by the same owner who set it.
     */
    public static function returnsAllowed(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        $custom = self::customAllows($user, 'returns');
        if ($custom !== null) {
            return $custom;
        }

        return true;
    }

    /**
     * Permission verdict for an offline Local Core command. These mappings
     * intentionally reuse the same custom-access and special predicates as the
     * live POS surfaces; commands without a reviewed mapping fail closed.
     */
    public static function localCoreActionAllowed(?User $user, $company, string $action): bool
    {
        if (!$user || !$user->is_active) {
            return false;
        }

        if (in_array($action, [
            'order.hold', 'order.open', 'order.line.add', 'order.line.consume',
            'order.claim', 'order.settle', 'staff.start', 'staff.end',
            'print.enqueue', 'print.claim', 'print.complete', 'print.fail',
        ], true)) {
            return in_array($user->pos_role, ['pos_admin', 'pos_manager', 'pos_cashier', 'pos_waiter'], true)
                || $user->isCompanyAdmin();
        }

        // Path confinement supersedes custom grants in PosAuth. Mirror that
        // invariant before consulting predicates whose live callers already
        // ran through the middleware.
        if (!$user->isPosAdmin() && !$user->isPosCashier()) {
            return false;
        }

        if ($action === 'order.line.correct') {
            return $user->isPosAdmin() && (bool) $company->restaurant_mode && self::orderCancelAllowed($user, $company);
        }
        if ($action === 'order.cancel') {
            return self::orderCancelAllowed($user, $company);
        }
        if ($action === 'refund.record') {
            return self::returnsAllowed($user);
        }
        if ($action === 'cash.close') {
            return self::dayCloseAllowed($user, $company);
        }

        $feature = match ($action) {
            'table.claim', 'table.shift', 'table.release' => 'tables',
            'stock.set', 'stock.adjust' => 'inventory',
            'customer.upsert', 'khata.debit', 'wasooli.record' => 'customers',
            'cash.open' => 'dashboard',
            'cash.expense' => 'day_close',
            default => null,
        };
        if ($feature === null) {
            return false;
        }

        $custom = self::customAllows($user, $feature);
        if ($custom !== null) {
            return $custom;
        }

        // These mutations are admin/manager work unless a reviewed custom-role
        // grant explicitly opens the corresponding live POS feature.
        return $user->isPosAdmin();
    }

    /** Whether the users.pos_custom_access column exists (PROD drift guard). */
    public static function columnReady(): bool
    {
        try {
            return Schema::hasColumn('users', 'pos_custom_access');
        } catch (\Throwable $e) {
            return false;
        }
    }
}
