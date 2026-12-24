<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\PosMenuItem;
use App\Models\PosProduct;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * P8 (F8) — Public QR business profile + menu.
 *
 * Public side: a single slug-only route (/menu/{slug}) — throttled, 404 on
 * unknown slugs, zero enumeration (slug is a random 24-char token, never an
 * id or name). Shows only the details the company chose to expose plus an
 * optional live-priced menu (prices read from pos_products at render time).
 *
 * Admin side: settings + menu builder live on the POS Business Profile page;
 * every POST is POS-admin gated (cashiers 403) per the settings-POST rule.
 */
class PublicProfileController extends Controller
{
    /** Default per-detail visibility when a company first enables the page. */
    private const DEFAULT_SETTINGS = [
        'enabled' => false,
        'show_phone' => true,
        'show_mobile' => true,
        'show_email' => false,
        'show_address' => true,
        'show_ntn' => false,
        'show_website' => true,
        'show_hours' => false,
        'hours_text' => '',
        'about_text' => '',
        'show_menu' => true,
        'customer_links' => [],
    ];

    public static function settingsFor(Company $company): array
    {
        return array_merge(self::DEFAULT_SETTINGS, $company->public_profile_settings ?? []);
    }

    /**
     * Absolute public URL for a company, or null when the page is disabled
     * or the plan lacks the QR Menu gate (Pro and above, Aug
     * 2026). Receipts (80mm/58mm) and the business-profile page all read
     * this ONE helper, so the QR block disappears everywhere at once.
     */
    public static function publicUrlFor(?Company $company): ?string
    {
        if (!$company || !$company->public_profile_slug) {
            return null;
        }
        $settings = self::settingsFor($company);
        if (!($settings['enabled'] ?? false)) {
            return null;
        }
        if (!\App\Services\PosFeatureService::planAllows($company, 'qr_menu_enabled')) {
            return null;
        }
        return url('/menu/' . $company->public_profile_slug);
    }

    // ------------------------------ PUBLIC ------------------------------

    public function show(string $slug)
    {
        // Slug-only lookup; anything else (including disabled pages) is a plain 404
        // so outsiders can't distinguish "wrong slug" from "page turned off".
        if (!preg_match('/^[a-z0-9]{16,32}$/', $slug)) {
            abort(404);
        }

        $company = Company::where('public_profile_slug', $slug)->first();
        if (!$company) {
            abort(404);
        }

        $settings = self::settingsFor($company);
        if (!($settings['enabled'] ?? false)) {
            abort(404);
        }

        // Plan gate (Aug 2026): QR Menu is Pro and above. Public
        // page — plain 404, no upgrade pitch (customers aren't the buyer).
        if (!\App\Services\PosFeatureService::planAllows($company, 'qr_menu_enabled')) {
            abort(404);
        }

        // Customer-facing page (no login) — SetPosLocale user-pref resolution
        // doesn't apply, so render in the company's default language.
        $lang = $company->default_language;
        app()->setLocale(\App\Support\PosLocale::normalize($lang));

        $menuItems = collect();
        if ($settings['show_menu'] ?? true) {
            $menuItems = PosMenuItem::where('company_id', $company->id)
                ->where('is_active', true)
                ->with('product')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                // Live prices: drop rows whose product is gone or deactivated.
                ->filter(fn ($mi) => $mi->product
                    && (int) $mi->product->company_id === (int) $company->id
                    && $mi->product->is_active)
                ->values();
        }

        return response()
            ->view('public.company-profile', [
                'company' => $company,
                'settings' => $settings,
                'menuItems' => $menuItems,
            ])
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Task 777 — GET /bill/{token}: light public bill-details page opened by
     * the QR on local/provisional receipts. Token-only lookup (unguessable
     * 64-hex share_token), no login, no expiry (customers may scan much
     * later), archived bills open too. Privacy: business name follows the
     * bill-stream receipt pref (show_business_name); NEVER any customer/
     * khata PII.
     */
    public function showBill(string $token)
    {
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            abort(404);
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'share_token')) {
            abort(404);
        }

        // Schema-guarded payments load — pos_payments table may not exist on
        // older installs; silently omit the breakdown rather than 500ing.
        $withRelations = ['items'];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('pos_payments')) {
                $withRelations[] = 'payments';
            }
        } catch (\Throwable $e) {
            // ignore — schema not yet applied
        }

        $transaction = \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
            ->where('share_token', $token)
            ->with($withRelations)
            ->first();
        if (!$transaction) {
            abort(404);
        }

        $company = Company::find($transaction->company_id);
        if (!$company) {
            abort(404);
        }

        // Customer-facing page (no login) — render in the company's default language.
        app()->setLocale(\App\Support\PosLocale::normalize($company->default_language));

        // Same per-stream receipt prefs the printed receipt used — name OFF on
        // the receipt means name OFF here too (ZFC issue #9 lineage).
        $rp = $company->posReceiptPrefsFor($transaction);

        // Return/refund status — schema-guarded (columns added Task 570).
        $isReturnBill = false;
        $hasReturns   = false;
        try {
            $schema = \Illuminate\Support\Facades\Schema::class;
            if ($schema::hasColumn('pos_transactions', 'transaction_type')) {
                $isReturnBill = ($transaction->transaction_type ?? 'sale') === 'return';
            }
            if (!$isReturnBill && $schema::hasColumn('pos_transactions', 'parent_transaction_id')) {
                $hasReturns = \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
                    ->where('parent_transaction_id', $transaction->id)
                    ->where('transaction_type', 'return')
                    ->exists();
            }
        } catch (\Throwable $e) {
            // Schema not yet applied — silently skip the badge.
        }

        return response()
            ->view('public.bill-details', [
                'transaction'      => $transaction,
                'company'          => $company,
                'showBusinessName' => (bool) ($rp['show_business_name'] ?? true),
                'isReturnBill'     => $isReturnBill,
                'hasReturns'       => $hasReturns,
                // Menu/public-profile link when the company has one (merged
                // behavior: bill page carries the menu link onward).
                'menuUrl'          => self::publicUrlFor($company),
            ])
            ->header('X-Robots-Tag', 'noindex');
    }

    // ------------------------------ ADMIN ------------------------------

    private function adminGate(Request $request): array
    {
        $user = $request->user('pos');
        if (!$user || $user->posCashierBlocked()) {
            abort(403, 'Only POS administrators can manage the public profile.');
        }
        $companyId = app('currentCompanyId');
        $company = Company::findOrFail($companyId);
        // Plan gate (Aug 2026): QR Menu settings are Pro and above.
        if (!\App\Services\PosFeatureService::planAllows($company, 'qr_menu_enabled')) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                back()->with('error', __('pos.qr_menu_plan_locked'))
            );
        }
        return [$user, $company];
    }

    /** POST /pos/public-profile — save toggles / enable / disable. */
    public function saveSettings(Request $request)
    {
        [, $company] = $this->adminGate($request);

        $request->validate([
            'hours_text' => 'nullable|string|max:200',
            'about_text' => 'nullable|string|max:600',
        ]);
        $links = null;
        if ($request->has('pp_links_present')) {
            $rules = ['customer_links' => 'nullable|array:whatsapp,menu,website'];
            foreach (['whatsapp', 'menu', 'website'] as $slot) {
                $rules["customer_links.$slot"] = 'nullable|array:label,url';
                $rules["customer_links.$slot.label"] = "nullable|string|max:60|required_with:customer_links.$slot.url";
                $rules["customer_links.$slot.url"] = "nullable|url:http,https|max:2048|required_with:customer_links.$slot.label";
            }
            $validated = $request->validate($rules);
            $links = array_filter($validated['customer_links'] ?? [], fn ($link) => !empty($link['url']));
        }

        // Stale-form guard (Task 1393 — same shape as the PRA Receipt Settings page,
        // Task 1377). This whole block is a wholesale rewrite driven by checkbox
        // presence, so a POST from an outdated copy of the Business Profile page
        // silently switched the public page OFF along with every line it shows.
        // Unchecked checkboxes send nothing, so a stale form and a form with
        // everything unticked look identical on the wire — only the marker can tell
        // them apart. The block is rewritten when THIS request carries it: the hidden
        // marker (freshly rendered form) or any of the block's own fields (scripted
        // and legacy POSTs keep working). Otherwise the stored settings stand.
        $showKeys  = ['show_phone', 'show_mobile', 'show_email', 'show_address', 'show_ntn', 'show_website', 'show_hours', 'show_menu'];
        $ppPresent = $request->has('pp_present') || $request->hasAny(array_merge(
            ['pp_enabled', 'hours_text', 'about_text'],
            array_map(fn ($k) => 'pp_' . $k, $showKeys)
        ));
        if (!$ppPresent && $links === null) {
            return back()->with('success', 'Public profile settings saved.');
        }

        $enabled = $ppPresent && $request->has('pp_enabled');

        DB::transaction(function () use ($company, $request, $showKeys, $enabled, $ppPresent, $links): void {
            $profile = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $settings = self::settingsFor($profile);
            if ($ppPresent) {
                $settings['enabled'] = $enabled;
                foreach ($showKeys as $key) {
                    $settings[$key] = $request->has('pp_' . $key);
                }
                $settings['hours_text'] = trim((string) $request->input('hours_text', ''));
                $settings['about_text'] = trim((string) $request->input('about_text', ''));
            }
            if ($links !== null) {
                $settings['customer_links'] = $links;
            }

            // Another enable may have already issued the permanent menu URL.
            if ($enabled && !$profile->public_profile_slug) {
                $profile->public_profile_slug = self::mintSlug();
            }
            $profile->public_profile_settings = $settings;
            $profile->save();
        });

        return back()->with('success', 'Public profile settings saved.');
    }

    /** POST /pos/public-profile/regenerate — new slug (old QR links die). */
    public function regenerateSlug(Request $request)
    {
        [, $company] = $this->adminGate($request);

        $company->public_profile_slug = self::mintSlug();
        $company->save();

        return back()->with('success', 'New public link generated — purane QR codes ab kaam nahi karenge.');
    }

    /** Bind the rendered scope to the exact saved rows and product availability. */
    public static function menuSelection(int $companyId, $pins, $available): array
    {
        $active = array_fill_keys($available->map(fn ($id) => (int) $id)->all(), true);
        $selected = $hidden = $state = [];
        foreach ($pins as $pin) {
            $id = (int) $pin->pos_product_id;
            $selectable = $pin->is_active && isset($active[$id]);
            $state[] = [(int) $pin->id, $id, (int) $pin->sort_order, $pin->is_active, isset($active[$id])];
            if ($selectable) $selected[] = $id;
            else $hidden[] = $id;
        }
        return [
            'ppSelectedIds' => $selected,
            'ppUnavailable' => $hidden,
            'ppMenuState' => hash_hmac('sha256', json_encode([$companyId, $state], JSON_THROW_ON_ERROR), config('app.key')),
        ];
    }

    public function saveMenu(Request $request)
    {
        [, $company] = $this->adminGate($request);

        $request->validate([
            'menu_product_ids' => 'nullable|array|max:300',
            'menu_product_ids.*' => 'integer',
            'menu_state' => 'sometimes|required|string|size:64',
            'prune_unavailable' => 'sometimes|accepted',
        ]);

        // Stale-form guard (Task 1393). Below, every menu row NOT listed in this
        // request is deleted — so a POST that never carried the picker wipes the
        // shop's whole QR menu. Unticked checkboxes send nothing, which makes an
        // outdated copy of the page and a deliberate "clear everything" look
        // identical on the wire. The hidden marker proves a freshly rendered
        // picker; any menu_product_ids[] value is the fallback that keeps scripted
        // and legacy POSTs working. Neither present = leave the menu untouched.
        // (Same silent no-op the profile-settings guard above uses: the shop is not
        // shown an error for a request it never knowingly made.)
        if (!$request->has('pm_present') && !$request->has('menu_product_ids')) {
            return back()->with('success', 'Public menu updated.');
        }

        $ids = collect($request->input('menu_product_ids', []))
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->values();

        DB::transaction(function () use ($company, $ids, $request) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            $pins = PosMenuItem::where('company_id', $company->id)
                ->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get();
            $available = PosProduct::where('company_id', $company->id)
                ->where('is_active', true)
                ->whereIn('id', $ids->merge($pins->pluck('pos_product_id'))->unique())
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $selection = self::menuSelection($company->id, $pins, $available);
            $prune = $request->boolean('prune_unavailable');
            if ($ids->diff($available)->isNotEmpty()
                || (($request->has('menu_state') || $prune)
                    && !hash_equals($selection['ppMenuState'], (string) $request->input('menu_state')))) {
                throw ValidationException::withMessages([
                    'menu_product_ids' => 'The product list has changed. Reload the menu and select the products again.',
                ]);
            }

            // Old forms cannot authorize pruning rows they never displayed.
            $keep = $prune ? $ids : $ids->merge($selection['ppUnavailable'])->unique();
            if ($keep->count() > 300) {
                throw ValidationException::withMessages(['menu_product_ids' => __('pos.qr_retained_limit')]);
            }
            PosMenuItem::where('company_id', $company->id)
                ->whereNotIn('pos_product_id', $keep->all())
                ->delete();

            foreach ($ids as $i => $productId) {
                PosMenuItem::updateOrCreate(
                    ['company_id' => $company->id, 'pos_product_id' => $productId],
                    ['sort_order' => $i, 'is_active' => true]
                );
            }
        });

        return back()->with('success', 'Public menu updated (' . $ids->count() . ' items).');
    }

    private static function mintSlug(): string
    {
        do {
            $slug = strtolower(Str::random(24));
        } while (Company::where('public_profile_slug', $slug)->exists());

        return $slug;
    }
}
