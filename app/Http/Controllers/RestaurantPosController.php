<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\PosProduct;
use App\Models\PosService;
use App\Models\PosCustomer;
use App\Models\PosTaxRule;
use App\Models\PosTransaction;
use App\Models\PosTransactionItem;
use App\Models\RestaurantTable;
use App\Models\RestaurantOrder;
use App\Services\PosCustomerSpend;
use App\Services\PosSaleReplay;
use App\Services\RestaurantOrderPaymentCalculator;
use App\Support\PosFulfillment;
use App\Models\RestaurantOrderItem;
use App\Models\ProductRecipe;
use App\Models\Ingredient;
use App\Models\InventoryStock;
use App\Models\InventoryMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use App\Services\ProductImageService;
use App\Services\AuditLogService;

class RestaurantPosController extends Controller
{
    public function pos(Request $request)
    {
        // POS UNIFICATION: the dedicated restaurant sale screen is retired. Every cashier
        // now bills on the single universal screen (pos.universal), which adapts to
        // restaurant mode via company feature settings. Carry table_id through so a table
        // tap still opens the order on the universal screen with that table selected.
        return redirect()->route('pos.invoice.create', $request->only('table_id'));

        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        // Load ALL active products (including show_on_sale=false). "Hidden from sale screen"
        // products MUST stay loaded so the cashier can still SEARCH them by name and add to the
        // cart — the hidden flag only declutters the browsable grid, it never blocks search.
        $products = PosProduct::where('company_id', $companyId)
            ->where('is_active', true)
            ->get();

        $services = PosService::where('company_id', $companyId)
            ->where('is_active', true)
            ->get();

        // Category pills are built from VISIBLE products only — a category that contains only
        // hidden products should not surface an (apparently empty) browse pill.
        $categories = $products->filter(fn($p) => (bool)($p->show_on_sale ?? true))
            ->pluck('category')->filter()->unique()->sort()->values();

        $productIds = $products->pluck('id')->toArray();
        $recipeLookup = ProductRecipe::where('company_id', $companyId)
            ->whereIn('product_id', $productIds)
            ->pluck('product_id')
            ->unique()
            ->toArray();

        $tables = RestaurantTable::where('company_id', $companyId)
            ->where('is_active', true)
            ->with('floor')
            ->orderBy('sort_order')
            ->get();

        $tableId = $request->get('table_id');
        $selectedTable = $tableId ? RestaurantTable::where('company_id', $companyId)->find($tableId) : null;

        $heldOrders = RestaurantOrder::where('company_id', $companyId)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->with(['table', 'items'])
            ->orderBy('created_at', 'desc')
            ->get();

        $customers = PosCustomer::where('company_id', $companyId)->orderBy('name')->get();

        $taxRate = PosTaxRule::getRateForMethod('cash', $company);
        $taxRules = PosTaxRule::effectiveRules($company);

        // Inventory master switch — when company has inventory_enabled = false, suppress
        // ALL stock indicators (OUT/LOW dots, low-stock popup, block_out_of_stock).
        // Recipes are still loaded (for ingredient-cost reporting), but no UI badges/alerts emitted.
        $inventoryOn = (bool)($company->inventory_enabled ?? false);

        $stockStatus = [];
        $recipes = ProductRecipe::where('company_id', $companyId)
            ->with('ingredient')
            ->get()
            ->groupBy('product_id');

        if ($inventoryOn) {
            foreach ($recipes as $productId => $productRecipes) {
                $status = 'available';
                foreach ($productRecipes as $recipe) {
                    $ing = $recipe->ingredient;
                    if (!$ing || !$ing->is_active) continue;
                    if ((float)$ing->current_stock < (float)$recipe->quantity_needed) {
                        $status = 'out';
                        break;
                    } elseif ($ing->isLowStock()) {
                        $status = 'low';
                    }
                }
                $stockStatus[$productId] = $status;
            }
        }

        // block_out_of_stock is meaningless when inventory module is OFF — force false.
        $blockOutOfStock = $inventoryOn ? (bool)($company->block_out_of_stock ?? false) : false;

        $user = Auth::guard('pos')->user();
        $posRole = $user->pos_role ?? 'pos_cashier';
        $discountLimit = $posRole === 'pos_admin'
            ? (float)($company->manager_discount_limit ?? 50)
            : (float)($company->cashier_discount_limit ?? 50);
        $hasManagerPin = !empty($company->manager_override_pin);

        $ingredientCosts = [];
        foreach ($recipes as $productId => $productRecipes) {
            $cost = 0;
            foreach ($productRecipes as $recipe) {
                $ing = $recipe->ingredient;
                if ($ing) $cost += (float)$recipe->quantity_needed * (float)($ing->cost_per_unit ?? 0);
            }
            $ingredientCosts[$productId] = round($cost, 2);
        }

        // Inventory OFF → no low-stock query at all (popup cannot open).
        $lowStockAlerts = $inventoryOn
            ? Ingredient::where('company_id', $companyId)
                ->where('is_active', true)
                ->whereColumn('current_stock', '<=', 'min_stock_level')
                ->select('name', 'current_stock', 'min_stock_level', 'unit')
                ->get()
            : collect();

        // Frontend defensive double-guard — even if some downstream code populates lowStockAlerts
        // (e.g. cache rehydrate, accidental flag flip), the inventoryEnabled gate keeps the UI hidden.
        $inventoryEnabled = $inventoryOn;

        return view('pos.restaurant.pos', compact(
            'company', 'products', 'services', 'categories',
            'recipeLookup', 'tables', 'selectedTable', 'heldOrders',
            'customers', 'taxRate', 'taxRules', 'stockStatus', 'blockOutOfStock',
            'posRole', 'discountLimit', 'hasManagerPin', 'ingredientCosts',
            'lowStockAlerts', 'inventoryEnabled'
        ));
    }

    public function holdOrder(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $user = Auth::guard('pos')->user();

        $heldBillingScope = $user->posBillingScopeExplicit();

        // T006 — `manual` item_type allows cashier-typed cart lines with no product master
        // (Enter-fallback when no product matches search). item_id is null; item_name +
        // unit_price are required and bounded. For product/service, item_id remains required.
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.item_type' => 'required|in:product,service,manual',
            'items.*.item_id' => 'required_if:items.*.item_type,product,service|nullable|integer',
            'items.*.item_name' => 'required_if:items.*.item_type,manual|nullable|string|max:120',
            'items.*.unit_price' => 'required_if:items.*.item_type,manual|nullable|numeric|min:0|max:9999999',
            'items.*.quantity' => 'required|numeric|gt:0|decimal:0,2|max:999999',
            'items.*.item_discount_type' => 'nullable|in:percentage,amount',
            'items.*.item_discount_value' => 'nullable|numeric|min:0|max:999999',
            'items.*.is_tax_exempt' => 'nullable|boolean',
            // Delivery Charges jaisi line jo bill par to hai magar bawarchi ke
            // liye koi dish nahi. Sirf MANUAL lines par mana jata hai (neeche) —
            // asli product/service kabhi kitchen se chhupaya nahi ja sakta.
            'items.*.skip_kitchen' => 'nullable|boolean',
            'order_type' => 'required|in:dine_in,takeaway,delivery',
            'discount_type' => 'nullable|in:percentage,amount',
            'discount_value' => 'nullable|numeric|min:0|max:999999',
            // Task 994: per-sale-attempt idempotency key (billing pass-through only).
            'pay_uuid' => 'nullable|string|max:64',
            // Task 1001: per-hold-attempt idempotency key (standalone Hold / Send-to-Kitchen).
            'hold_uuid' => 'nullable|string|max:64',
        ]);

        \App\Support\PosFulfillment::validate($request, $company);
        $hasDeliveryPortion = \App\Support\PosFulfillment::hasDelivery($request->items, $request->order_type);

        // ── Task 1001: HOLD-ONLY RETRY-AFTER-LOST-RESPONSE short-circuit ─────
        // Standalone Hold (F5) and Send-to-Kitchen carry a hold_uuid per attempt.
        // If a RestaurantOrder already exists with that uuid the first hold
        // succeeded but the response was lost — return the original order so the
        // client doesn't create a twin (duplicate KOT + ghost in Held Orders).
        // Schema guard: deploy-before-migrate window safety.
        $holdUuid = trim((string) $request->input('hold_uuid', ''));
        if ($holdUuid !== '' && Schema::hasColumn('restaurant_orders', 'hold_uuid')) {
            $existingOrder = RestaurantOrder::where('company_id', $companyId)
                ->where('hold_uuid', $holdUuid)
                ->whereIn('status', ['held', 'preparing', 'ready'])
                ->with(['items', 'table'])
                ->first();
            if ($existingOrder) {
                abort_unless($existingOrder->allowsHeldBillingStream($heldBillingScope), 403, __('This order belongs to a different billing stream.'));
                Log::info('[HOLD] Replayed by hold_uuid — order already held', ['order_id' => $existingOrder->id, 'hold_uuid' => $holdUuid]);
                return response()->json([
                    'success'           => true,
                    'message'           => "Order {$existingOrder->order_number} held successfully",
                    'order'             => $existingOrder,
                    'kot_delta_queued'  => false,
                    'kot_void_queued'   => false,
                    'kot_void_url'      => null,
                ]);
            }
        }

        // ── Task 994: RETRY-AFTER-LOST-RESPONSE short-circuit ────────────────
        // The billing pass-through (hold → pay) rides one pay_uuid across every
        // retry of the same sale. If a bill with that uuid already exists, the
        // FIRST attempt's pay succeeded server-side and only the response was
        // lost — re-holding would mint a duplicate order (KDS ghost + duplicate
        // KOT risk) and re-paying a duplicate bill. Return the original bill as
        // `already_paid` instead; the client jumps straight to its pay-success
        // handling (receipt popup + print chain). withoutGlobalScope: archived
        // bills still dedupe. Schema guard = deploy-before-migrate window.
        $holdPayUuid = trim((string) $request->input('pay_uuid', ''));
        $holdPayUuidUsable = $holdPayUuid !== '' && Schema::hasColumn('pos_transactions', 'offline_uuid');
        if ($holdPayUuidUsable && ($paid = $this->paidHoldReplay($request, (int) $companyId, $holdPayUuid, $heldBillingScope))) {
            return $paid;
        }

        // PARKING BELONGS TO EVERY ORDER TYPE (owner, ZFC PIZZA POINT, 25 Aug 2026).
        // Hold / Send-to-Kitchen used to be a Dine-In-only procedure (rule from
        // Jul 2026). That left a delivery counter with nowhere to put a half-built
        // cart: the phone rang again mid-order and the cashier had to either bin
        // the cart or make the new caller wait. Takeaway/Delivery carts now park
        // exactly like Dine-In ones and return through the SAME Recall list, so
        // nothing becomes invisible.
        //
        // Unchanged by this: parking is still not a sale (no invoice number, no
        // stock movement, no regulator submission), provisional bills stay
        // DELIVERY-only (payOrder's own gate), a Dine-In punch still needs a
        // table (guard below), and a plain retail shop still parks in its own
        // JSON cart lane instead (retail guard below).
        $flowFeatures = \App\Services\PosFeatureService::forCompany($company);
        $typeFlowGate = ($flowFeatures->tables ?? false) || ($flowFeatures->kot ?? false) || ($flowFeatures->kitchen ?? false) || ($flowFeatures->delivery ?? false);

        // ── RETAIL CART-LOSS GUARD (owner, 23 Aug 2026) ──────────────────────
        // A plain retail shop (no tables/KOT/kitchen/delivery) has no surface
        // that can ever show a held restaurant order again — the sale screen
        // only hydrates them for restaurant-ish companies. Parking a cart here
        // therefore CLEARED the cashier's screen and lost the bill for good.
        // Retail now has its own parked-cart store (pos_held_sales), so an
        // explicit hold from retail is refused instead of swallowed. The
        // internal billing pass-through (billing_flow) is untouched.
        if (!$typeFlowGate && !$request->boolean('billing_flow')) {
            return response()->json([
                'success' => false,
                'message' => __('pos.hs_use_retail_hold'),
                'use_retail_hold' => true,
            ], 422);
        }

        // Table-required invariant (owner voice note, 9 Aug 2026): when the company
        // manages tables, a Dine-In punch — explicit Hold/KOT *or* the internal
        // billing pass-through (billing_flow) — must never create an order/KOT
        // without a table. Waiter punch path has the same guard.
        if (($flowFeatures->tables ?? false) && $request->input('order_type') === 'dine_in' && !$request->table_id) {
            return response()->json(['success' => false, 'message' => __('pos.dine_in_table_required')], 422);
        }

        if ($request->table_id) {
            $table = RestaurantTable::where('company_id', $companyId)->where('id', $request->table_id)->first();
            if (!$table) {
                return response()->json(['success' => false, 'message' => 'Invalid table'], 400);
            }
        }

        if ($request->customer_id) {
            $customer = PosCustomer::where('company_id', $companyId)->where('id', $request->customer_id)->first();
            if (!$customer) {
                return response()->json(['success' => false, 'message' => 'Invalid customer'], 400);
            }
        }

        $cartHash = md5(json_encode($request->items) . $request->table_id . $request->customer_id . $user->id);
        $cacheKey = 'hold_dedup_' . $companyId . '_' . $cartHash;
        if (cache()->has($cacheKey)) {
            return response()->json(['success' => false, 'message' => 'Duplicate order detected. Please wait.'], 429);
        }
        cache()->put($cacheKey, true, 5);

        // Deploy-before-migrate window safety (prod schema-drift memory): column
        // na ho to nishan chhod do, hold phir bhi kaam kare.
        $hasSkipKitchenCol = Schema::hasColumn('restaurant_order_items', 'skip_kitchen');

        // Poore order mein sirf EK line kitchen se chhup sakti hai (delivery fee).
        $skipKitchenUsed = false;

        $resolvedItems = [];
        foreach ($request->items as $item) {
            $qty = (float)$item['quantity'];
            if ($item['item_type'] === 'manual') {
                // T006 — cashier-typed cart line. Trust the typed price within validator bounds;
                // no product/service lookup, no recipe/stock binding, no master record created.
                $manualName = trim((string)($item['item_name'] ?? ''));
                $manualPrice = round((float)($item['unit_price'] ?? 0), 2);
                if ($manualName === '') {
                    return response()->json(['success' => false, 'message' => 'Manual line: name is required'], 400);
                }
                $lineTotal = round($qty * $manualPrice, 2);
                $itemDiscountType = $item['item_discount_type'] ?? null;
                $itemDiscountValue = (float)($item['item_discount_value'] ?? 0);
                $itemDiscountAmount = 0;
                if ($itemDiscountValue > 0 && $itemDiscountType === 'percentage') {
                    $itemDiscountAmount = round($lineTotal * min(100, $itemDiscountValue) / 100, 2);
                } elseif ($itemDiscountValue > 0 && $itemDiscountType === 'amount') {
                    $itemDiscountAmount = min($lineTotal, round($itemDiscountValue, 2));
                }
                $itemExempt = array_key_exists('is_tax_exempt', $item) ? (bool)$item['is_tax_exempt'] : false;
                // Kitchen se chhupne ka faisla SERVER ka — client ka flag sirf
                // darkhwast hai. Delivery fee ki exemption bhi server khud lagata
                // hai, warna woh shart cashier ke apne haath mein hoti.
                $skipThisLine = \App\Support\PosKitchenLines::allowSkip([
                    'skip_kitchen' => $item['skip_kitchen'] ?? false,
                    'item_type'    => 'manual',
                    'item_name'    => $manualName,
                ], $hasDeliveryPortion ? 'delivery' : $request->input('order_type'), $skipKitchenUsed);
                if ($skipThisLine) {
                    $skipKitchenUsed = true;
                    $itemExempt = true;
                }
                $manualRow = [
                    'item_type' => 'manual',
                    'item_id' => null,
                    'item_name' => $manualName,
                    'quantity' => $qty,
                    'unit_price' => $manualPrice,
                    'subtotal' => round($lineTotal - $itemDiscountAmount, 2),
                    // Task 636: cashier path gets the same identity-autofill note discard as waiter punches
                    'special_notes' => RestaurantWaiterController::stripIdentityNote($item['special_notes'] ?? null, $user),
                    'is_tax_exempt' => $itemExempt,
                    'item_discount_type' => $itemDiscountValue > 0 ? $itemDiscountType : null,
                    'item_discount_value' => $itemDiscountValue,
                    'item_discount_amount' => $itemDiscountAmount,
                ];
                if ($hasSkipKitchenCol) {
                    $manualRow['skip_kitchen'] = $skipThisLine;
                }
                $resolvedItems[] = $manualRow;
            } elseif ($item['item_type'] === 'product') {
                $product = PosProduct::where('company_id', $companyId)->where('id', $item['item_id'])->first();
                if (!$product) {
                    return response()->json(['success' => false, 'message' => "Product not found: #{$item['item_id']}"], 400);
                }
                $lineTotal = round($qty * (float)$product->price, 2);
                $itemDiscountType = $item['item_discount_type'] ?? null;
                $itemDiscountValue = (float)($item['item_discount_value'] ?? 0);
                $itemDiscountAmount = 0;
                if ($itemDiscountValue > 0 && $itemDiscountType === 'percentage') {
                    $itemDiscountAmount = round($lineTotal * min(100, $itemDiscountValue) / 100, 2);
                } elseif ($itemDiscountValue > 0 && $itemDiscountType === 'amount') {
                    $itemDiscountAmount = min($lineTotal, round($itemDiscountValue, 2));
                }
                // Tax-exempt: cashier's cart toggle wins over the product master setting.
                // If `items.*.is_tax_exempt` is sent in the payload, honor it; otherwise fall back
                // to the product's master flag. This lets the cashier mark any line ad-hoc exempt
                // (or remove a default exemption) without editing the product record.
                $itemExempt = array_key_exists('is_tax_exempt', $item)
                    ? (bool)$item['is_tax_exempt']
                    : (bool)($product->is_tax_exempt ?? false);
                $resolvedItems[] = [
                    'item_type' => 'product',
                    'item_id' => $product->id,
                    'item_name' => $product->name,
                    'quantity' => $qty,
                    'unit_price' => (float)$product->price,
                    'subtotal' => round($lineTotal - $itemDiscountAmount, 2),
                    'special_notes' => RestaurantWaiterController::stripIdentityNote($item['special_notes'] ?? null, $user),
                    'is_tax_exempt' => $itemExempt,
                    'item_discount_type' => $itemDiscountValue > 0 ? $itemDiscountType : null,
                    'item_discount_value' => $itemDiscountValue,
                    'item_discount_amount' => $itemDiscountAmount,
                ];
            } else {
                $service = PosService::where('company_id', $companyId)->where('id', $item['item_id'])->first();
                if (!$service) {
                    return response()->json(['success' => false, 'message' => "Service not found: #{$item['item_id']}"], 400);
                }
                $lineTotal = round($qty * (float)$service->price, 2);
                $itemDiscountType = $item['item_discount_type'] ?? null;
                $itemDiscountValue = (float)($item['item_discount_value'] ?? 0);
                $itemDiscountAmount = 0;
                if ($itemDiscountValue > 0 && $itemDiscountType === 'percentage') {
                    $itemDiscountAmount = round($lineTotal * min(100, $itemDiscountValue) / 100, 2);
                } elseif ($itemDiscountValue > 0 && $itemDiscountType === 'amount') {
                    $itemDiscountAmount = min($lineTotal, round($itemDiscountValue, 2));
                }
                $itemExempt = array_key_exists('is_tax_exempt', $item)
                    ? (bool)$item['is_tax_exempt']
                    : (bool)($service->is_tax_exempt ?? false);
                $resolvedItems[] = [
                    'item_type' => 'service',
                    'item_id' => $service->id,
                    'item_name' => $service->name,
                    'quantity' => $qty,
                    'unit_price' => (float)$service->price,
                    'subtotal' => round($lineTotal - $itemDiscountAmount, 2),
                    'special_notes' => RestaurantWaiterController::stripIdentityNote($item['special_notes'] ?? null, $user),
                    'is_tax_exempt' => $itemExempt,
                    'item_discount_type' => $itemDiscountValue > 0 ? $itemDiscountType : null,
                    'item_discount_value' => $itemDiscountValue,
                    'item_discount_amount' => $itemDiscountAmount,
                ];
            }
        }

        $resolvedItems = \App\Services\PosPromotions::heldRows($resolvedItems, $company, $request);

        foreach ($resolvedItems as $idx => &$resolvedLine) {
            $resolvedLine += \App\Support\PosFulfillment::fields($request->items[$idx]);
            if (!empty($resolvedLine['skip_kitchen']) && isset($resolvedLine['fulfillment'])) $resolvedLine['fulfillment'] = 'delivery';
        }
        unset($resolvedLine);

        $subtotal = array_sum(array_column($resolvedItems, 'subtotal'));
        $orderNumber = 'ORD-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

        $discountType = $request->discount_type;
        $discountValue = (float)($request->discount_value ?? 0);
        $discountAmount = (float)($request->discount_amount ?? 0);

        $maxDiscountPct = 100;
        if ($user->pos_role === 'pos_cashier') {
            $maxDiscountPct = (float)($company->cashier_discount_limit ?? 50);
        }
        if ($discountType === 'percentage' && $discountValue > 0) {
            $discountValue = min($discountValue, $maxDiscountPct);
            $discountAmount = round($subtotal * min(100, $discountValue) / 100, 2);
        } elseif ($discountType === 'amount' && $discountValue > 0) {
            // Amount discounts follow the SAME percentage cap (owner rule, Jul 2026:
            // both discount types limited alike) — cashier capped at limit% of subtotal;
            // matches the cart UI's checkDiscountLimit / maxAmountDiscount logic.
            $maxAmountFromPct = round($subtotal * min(100, $maxDiscountPct) / 100, 2);
            $discountAmount = min($subtotal, min($maxAmountFromPct, round($discountValue, 2)));
        }
        $discountAmount = max(0, $discountAmount);

        $taxableSubtotal = array_sum(array_column(array_filter($resolvedItems, fn($i) => !($i['is_tax_exempt'] ?? false)), 'subtotal'));
        $discountRatio = $subtotal > 0 ? ($subtotal - $discountAmount) / $subtotal : 1;
        $adjustedTaxable = round($taxableSubtotal * $discountRatio, 2);

        $taxRate = PosTaxRule::getRateForMethod('cash', $company);
        // Tax-Inclusive Pricing (Menu-Rate-Final): held-order totals are ESTIMATES at
        // the cash rate — final math happens in payOrder. Inclusive mode: menu price
        // IS the total, tax shown is the included portion.
        if ((bool) ($company->pos_tax_inclusive ?? false)) {
            $taxAmount = \App\Services\PosTaxMath::inclusiveLineTax((float) $adjustedTaxable, (float) $taxRate);
            $totalAmount = (float) round($subtotal - $discountAmount);
        } else {
            // Whole-rupee rounding — matches PosController::storeInvoice and the universal
            // cart's roundedTotal getter (Math.round). Pakistan POS convention: tax + bill
            // always whole rupees, no paisa. Was round(...,2) → 533.60 vs frontend 534.
            $taxAmount = (float) round($adjustedTaxable * $taxRate / 100);
            $totalAmount = (float) round($subtotal - $discountAmount + $taxAmount);
        }

        $transactionLevelBeforeHold = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $lockedPromotionCompany = Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            if ($holdPayUuidUsable && ($paid = $this->paidHoldReplay($request, (int) $companyId, $holdPayUuid, $heldBillingScope, true))) {
                DB::rollBack();

                return $paid;
            }
            \App\Services\PosPromotions::assertRowsCurrent(array_map(fn ($r) => ['type'=>$r['item_type'], 'item_id'=>$r['item_id'], 'promotion_snapshot'=>$r['promotion_snapshot'] ?? null], $resolvedItems), $lockedPromotionCompany);
            // Phase 5 — KOT tracking. If this is a re-send (recalled order)
            // carry the prior print count forward so the new ticket prints "UPDATED".
            $carriedKotCount = 0;
            $carriedOnlineAwaited = null;
            $carriedOnlineMarkedBy = null;
            // KOT delta on recall (owner, Jul 2026): recall+re-hold recreates the
            // order, which used to wipe kot_printed_at on EVERY line — the next
            // ticket re-fired all dishes. Task 778 (Pizza Master video, Aug 2026):
            // the carry used to match lines QUANTITY-INCLUSIVE, so bumping a sent
            // item's qty made the WHOLE line unprinted and the add-on slip printed
            // the CUMULATIVE qty (kitchen fired 1+2=3 bottles for a 2-bottle
            // order). Carry is now IDENTITY-based (type/id/name/notes) with
            // per-identity printed-qty chunks: an increased line is SPLIT into
            // stamped "already sent" row(s) + ONE unprinted delta row, so every
            // delta path prints only the added qty. Decreases just consume fewer
            // chunks — nothing new prints (no phantom KOT). Duplicate identical
            // lines keep the shared-pool shift behaviour.
            $printedPool = [];
            $hadPrintedRows = false;
            $oldOrder = null;
            $kotCarryKey = function ($type, $id, $name, $notes, $fulfillment = null, $uid = null) {
                return json_encode([$type, (string) $id, mb_strtolower(trim((string) $name)), trim((string) $notes), $fulfillment, $uid]);
            };
            if ($request->recalled_order_id) {
                $oldOrder = RestaurantOrder::where('id', $request->recalled_order_id)
                    ->where('company_id', $companyId)
                    ->whereIn('status', ['held', 'preparing', 'ready'])
                    ->lockForUpdate()
                    ->first();
                if (!$oldOrder) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['recalled_order_id' => 'This held order changed or is unavailable. Reload it before saving.']);
                }
                if (!$oldOrder->allowsHeldBillingStream($heldBillingScope)) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => __('This order belongs to a different billing stream.')], 403);
                }
                if ($oldOrder) {
                    $carriedKotCount = (int) ($oldOrder->kot_print_count ?? 0);
                    // Owner batch 26 Aug 2026: recall + re-hold ek NAYA row banata
                    // hai — "paise online aa rahe hain" ka nishan bhi saath jana
                    // chahiye, warna sirf item add karne se gate khamoshi se khul
                    // jata aur bill bina tasdeeq final ho jata.
                    $carriedOnlineAwaited = $oldOrder->online_payment_awaited_at ?? null;
                    $carriedOnlineMarkedBy = $oldOrder->online_payment_marked_by ?? null;
                    foreach ($oldOrder->items()->whereNotNull('kot_printed_at')->orderBy('kot_batch_no')->orderBy('id')->get() as $oi) {
                        $printedPool[$kotCarryKey($oi->item_type, $oi->item_id, $oi->item_name, $oi->special_notes, $oi->fulfillment, $oi->line_uid)][] = [
                            'qty' => (float) $oi->quantity,
                            'kot_printed_at' => $oi->kot_printed_at,
                            'kot_batch_no' => $oi->kot_batch_no,
                            // Task 794: the pool key lowercases the name (identity
                            // matching) — keep the display-cased name for the void slip.
                            'display_name' => $oi->item_name,
                        ];
                        $hadPrintedRows = true;
                    }
                    // A sent portion cannot silently become a different kitchen instruction.
                    $sentModes = Schema::hasColumn('restaurant_order_items', 'line_uid') ? $oldOrder->items()->whereNotNull('kot_printed_at')->whereNotNull('line_uid')->get()->keyBy('line_uid') : collect();
                    foreach ($resolvedItems as $line) {
                        $sent = $sentModes->get($line['line_uid'] ?? '');
                        if ($sent && ($line['fulfillment'] ?? null) !== $sent->fulfillment) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'A sent portion cannot change service type. Add a new portion or use the order cancellation flow.']);
                        }
                    }
                    if ($sentModes->isNotEmpty() && !collect($resolvedItems)->contains(fn ($line) => isset($line['fulfillment']))) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Reload this mixed-service order before editing it.']);
                    }
                    $oldOrder->items()->delete();
                    // Task 778 ORDER IDENTITY CARRY: the replacement order keeps the
                    // ORIGINAL order_number (token carried below) so the kitchen
                    // reads both slips as ONE order — the add-on slip used to get a
                    // brand-new ORD number. order_number is UNIQUE — free it by
                    // suffixing the superseded row ('~'+id stays unique + traceable;
                    // superseded rows are excluded from every report/list).
                    $orderNumber = $oldOrder->order_number;
                    // Task 506: yeh SYSTEM supersede hai (recall + re-hold), human
                    // cancel nahi — superseded_at stamp karo taake Cancelled Orders
                    // report / dashboard tile mein ghost row na bane. Status
                    // 'cancelled' hi rehta hai (blacklist queries leak-safe).
                    $supersede = [
                        'status' => 'cancelled',
                        'order_number' => mb_substr($oldOrder->order_number, 0, 30 - strlen('~' . $oldOrder->id)) . '~' . $oldOrder->id,
                    ];
                    if (Schema::hasColumn('restaurant_orders', 'superseded_at')) {
                        $supersede['superseded_at'] = now();
                    }
                    $oldOrder->update($supersede);
                    if ($oldOrder->table_id) {
                        $activeOnTable = RestaurantOrder::where('table_id', $oldOrder->table_id)
                            ->where('company_id', $companyId)
                            ->where('id', '!=', $oldOrder->id)
                            ->whereIn('status', ['held', 'preparing', 'ready'])
                            ->exists();
                        if (!$activeOnTable) {
                            RestaurantTable::where('id', $oldOrder->table_id)->update(['status' => 'available', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => null]);
                        }
                    }
                }
            }

            $estimatedCost = 0;
            $recipeLookup = ProductRecipe::where('company_id', $companyId)->with('ingredient')->get()->groupBy('product_id');
            foreach ($resolvedItems as $ri) {
                if ($ri['item_type'] === 'product' && isset($recipeLookup[$ri['item_id']])) {
                    foreach ($recipeLookup[$ri['item_id']] as $recipe) {
                        $ing = $recipe->ingredient;
                        if ($ing) $estimatedCost += (float)$recipe->quantity_needed * (float)($ing->cost_per_unit ?? 0) * $ri['quantity'];
                    }
                }
            }

            // Order Matching (Aug 2026): Daily Token allocated company-centrally
            // at ORDER birth — add-ons/KOT reprints/final bill all keep this token.
            // Task 778: a recalled order's replacement CARRIES the original token
            // (the update slip must match the first slip) — never draws a fresh one.
            $tokenNo = ($oldOrder && $oldOrder->token_no !== null)
                ? (int) $oldOrder->token_no
                : ((($company->order_match_style ?? 'off') === 'token')
                    ? \App\Services\OrderTokenService::nextToken($companyId)
                    : null);

            // Task 1001: build the create array conditionally so hold_uuid is
            // never included when the column doesn't exist yet (deploy-before-
            // migrate window OR test schemas that don't define the column).
            // Including the key with null when the column is absent causes a
            // SQL "unknown column" error — never a silent no-op.
            $selectedId = $request->filled('customer_id') ? (int) $request->customer_id : null;
            $savedContact = $selectedId !== null && (int) ($oldOrder->customer_id ?? 0) === $selectedId ? $oldOrder : null;
            \App\Services\PosCustomerPhoneIdentity::assertSelectionPhone((int) $companyId, $selectedId, $request->input('customer_phone'), $savedContact);

            $orderCreateData = [
                'company_id' => $companyId,
                'order_number' => $orderNumber,
                'token_no' => $tokenNo,
                'table_id' => $request->table_id,
                'order_type' => $request->order_type,
                'status' => 'held',
                'customer_id' => $request->customer_id,
                'customer_name' => $request->customer_name,
                'customer_phone' => $savedContact ? $savedContact->customer_phone : $request->customer_phone,
                // Task 183: delivery-address snapshot on the HELD row (FBR Task 170
                // parity) — recall restores it; pay falls back to it when the screen
                // doesn't resend one.
                'delivery_address' => ($hasDeliveryPortion && $request->filled('delivery_address'))
                    ? substr((string) $request->input('delivery_address'), 0, 500)
                    : null,
                'subtotal' => $subtotal,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'estimated_cost' => round($estimatedCost, 2),
                // Task 636: kitchen_notes on the held order header is printed on every
                // KOT — apply the same identity-autofill discard as per-item notes.
                'kitchen_notes' => RestaurantWaiterController::stripIdentityNote(
                    $request->kitchen_notes,
                    $user
                ),
                'priority' => (bool)($request->priority ?? false),
                'created_by' => $user->id,
                // Phase 5 — every held order is implicitly "sent to kitchen".
                // Carry kot_print_count forward on re-send so the ticket shows "UPDATED".
                'kot_sent_at' => now(),
                'kot_print_count' => $carriedKotCount + 1,
            ];
            // Task 1001: add hold_uuid only when the column exists AND the
            // client sent a uuid. Conditional key = no SQL error on old schemas.
            if ($holdUuid !== '' && Schema::hasColumn('restaurant_orders', 'hold_uuid')) {
                $orderCreateData['hold_uuid'] = $holdUuid;
            }
            // Nishan supersede ke baad naye row par bhi chale (dekho $carriedOnlineAwaited).
            if ($carriedOnlineAwaited && Schema::hasColumn('restaurant_orders', 'online_payment_awaited_at')) {
                $orderCreateData['online_payment_awaited_at'] = $carriedOnlineAwaited;
                if (Schema::hasColumn('restaurant_orders', 'online_payment_marked_by')) {
                    $orderCreateData['online_payment_marked_by'] = $carriedOnlineMarkedBy;
                }
            }
            if (Schema::hasColumn('restaurant_orders', 'delivery_collection_mode')) {
                $orderCreateData['delivery_collection_mode'] = $request->input('delivery_collection_mode');
            }
            if (Schema::hasColumn('restaurant_orders', 'held_billing_stream')) {
                $orderCreateData['held_billing_stream'] = $oldOrder
                    ? $oldOrder->held_billing_stream
                    : ($heldBillingScope === 'both' ? null : $heldBillingScope);
            }
            $order = RestaurantOrder::create($orderCreateData);

            foreach ($resolvedItems as $item) {
                // Task 778 QUANTITY-AWARE CARRY: consume this identity's printed
                // chunks first; any qty beyond the already-sent total becomes ONE
                // unprinted delta row — every delta path then prints just that.
                $ck = $kotCarryKey($item['item_type'], $item['item_id'], $item['item_name'], $item['special_notes'] ?? '', $item['fulfillment'] ?? null, $item['line_uid'] ?? null);
                // First edit after upgrading an old unlabelled order: consume its
                // matching original service pool once, never a new parcel/delivery.
                $legacyKey = $kotCarryKey($item['item_type'], $item['item_id'], $item['item_name'], $item['special_notes'] ?? '');
                if (empty($printedPool[$ck]) && !empty($printedPool[$legacyKey])
                    && ($item['fulfillment'] ?? null) === ($oldOrder?->order_type ?? $request->order_type)) {
                    $printedPool[$ck] = $printedPool[$legacyKey]; unset($printedPool[$legacyKey]);
                }
                $lineQty = (float) $item['quantity'];
                $chunks = [];
                $remaining = $lineQty;
                while ($remaining > 0.001 && !empty($printedPool[$ck])) {
                    $chunk = array_shift($printedPool[$ck]);
                    $use = min((float) $chunk['qty'], $remaining);
                    $chunks[] = ['qty' => $use, 'kot_printed_at' => $chunk['kot_printed_at'], 'kot_batch_no' => $chunk['kot_batch_no']];
                    if ((float) $chunk['qty'] - $use > 0.001) {
                        // Qty DECREASED: return the leftover for a possible duplicate
                        // line; unclaimed leftovers simply aren't re-created (and
                        // nothing new prints — no phantom KOT on decrease/remove).
                        $chunk['qty'] = (float) $chunk['qty'] - $use;
                        array_unshift($printedPool[$ck], $chunk);
                    }
                    $remaining -= $use;
                }
                if ($remaining > 0.001 || empty($chunks)) {
                    $chunks[] = ['qty' => max($remaining, 0), 'kot_printed_at' => null, 'kot_batch_no' => null];
                }
                // Chunks partition the line's quantity exactly. Split the money
                // columns proportionally; the LAST chunk absorbs the rounding
                // remainder so split rows always sum EXACTLY to the original line
                // (bill/system totals unchanged). Single chunk = original figures.
                $n = count($chunks);
                $lineSubtotal = (float) $item['subtotal'];
                $lineDiscAmt = (float) ($item['item_discount_amount'] ?? 0);
                $lineDiscVal = (float) ($item['item_discount_value'] ?? 0);
                $discType = $item['item_discount_type'] ?? null;
                $accSub = 0.0; $accDisc = 0.0; $accVal = 0.0; $accPromo = 0.0;
                foreach ($chunks as $ci => $chunk) {
                    $row = $item;
                    $row['quantity'] = $chunk['qty'];
                    // Only carried chunks write the stamp keys — fresh/delta rows
                    // omit them entirely (prod schema-drift safe, matches the
                    // pre-778 behaviour for plain holds).
                    if ($chunk['kot_printed_at'] !== null) {
                        $row['kot_printed_at'] = $chunk['kot_printed_at'];
                        $row['kot_batch_no'] = $chunk['kot_batch_no'];
                    }
                    if ($ci === $n - 1) {
                        $row['subtotal'] = round($lineSubtotal - $accSub, 2);
                        $row['item_discount_amount'] = round($lineDiscAmt - $accDisc, 2);
                        $row['item_discount_value'] = $discType === 'amount' ? round($lineDiscVal - $accVal, 2) : $lineDiscVal;
                    } else {
                        $ratio = $lineQty > 0 ? ($chunk['qty'] / $lineQty) : 0;
                        $row['subtotal'] = round($lineSubtotal * $ratio, 2);
                        $row['item_discount_amount'] = round($lineDiscAmt * $ratio, 2);
                        // 'amount' discounts must split too — recall maps rows back
                        // to cart lines 1:1, a full value on BOTH rows would double
                        // the discount on the next re-hold. Percentage stays as-is.
                        $row['item_discount_value'] = $discType === 'amount' ? round($lineDiscVal * $ratio, 2) : $lineDiscVal;
                        $accSub += $row['subtotal'];
                        $accDisc += $row['item_discount_amount'];
                        $accVal += $discType === 'amount' ? $row['item_discount_value'] : 0;
                    }
                    if (isset($item['promotion_snapshot'])) {
                        $row['promotion_discount'] = $ci === $n - 1 ? round($item['promotion_discount'] - $accPromo, 2) : round($item['promotion_discount'] * $chunk['qty'] / $lineQty, 2);
                        $accPromo += $row['promotion_discount'];
                        $row['promotion_snapshot'] = array_replace($item['promotion_snapshot'], ['gross'=>round($row['subtotal']+$row['promotion_discount'],2),'discount'=>$row['promotion_discount'],'net'=>$row['subtotal']]);
                    }
                    RestaurantOrderItem::create(array_merge($row, ['order_id' => $order->id]));
                }
            }

            // Task 794 VOID SLIP: leftover chunks in the carry pool = printed qty
            // the new cart did NOT re-claim (cashier removed a dish / decreased a
            // qty below what already went to the kitchen). Nothing new prints as
            // a KOT (no phantom slips) — instead the kitchen gets a small VOID
            // slip telling it to STOP making the removed qty. Collected here
            // (inside the txn, pool is fully consumed); enqueued after commit.
            $voidItems = [];
            foreach ($printedPool as $poolKey => $chunks) {
                $leftQty = 0.0;
                $displayName = null;
                foreach ($chunks as $chunk) {
                    $leftQty += (float) $chunk['qty'];
                    $displayName = $displayName ?? ($chunk['display_name'] ?? null);
                }
                if ($leftQty > 0.001) {
                    // Key format mirrors kotCarryKey(): type|id|name(lowercased)|notes.
                    $parts = json_decode($poolKey, true);
                    $voidItems[] = [
                        'item_type' => $parts[0] ?? 'product',
                        'item_id'   => (isset($parts[1]) && $parts[1] !== '') ? $parts[1] : null,
                        'item_name' => $displayName ?? ($parts[2] ?? ''),
                        'notes'     => trim(\App\Support\PosFulfillment::label($parts[4] ?? null) . ' ' . ($parts[3] ?? '')),
                        'qty'       => round($leftQty, 2),
                    ];
                }
            }

            // Task 841: persist void_items on the replacement order so the KDS
            // live-orders poll can surface a "CANCELLED" badge on the card.
            // Empty list = fresh hold or pure increase → clear any stale value.
            // hasColumn guard (prod schema-drift memory).
            if (Schema::hasColumn('restaurant_orders', 'void_items')) {
                $order->void_items = !empty($voidItems) ? json_encode($voidItems) : null;
                $order->saveQuietly();
            }

            if ($request->table_id) {
                // lockForUpdate (code review, 1 Sep 2026): settleRecalledOrder bhi
                // mez khali karne se pehle isi row ka taala leta hai. Dono ko ek
                // qataar mein rakhna zaroori hai warna settle ki "khali hai"
                // ginti aur is hold ke "occupied" likhne ke darmiyan mez chori
                // ho jati hai.
                $table = RestaurantTable::where('company_id', $companyId)->where('id', $request->table_id)->lockForUpdate()->first();
                // Int-cast both sides: some MySQL/PDO setups (emulated prepares on
                // shared hosting) return integer columns as STRINGS, so a strict !==
                // against the int user id false-positives "another user" for the SAME
                // cashier who just reserved the table.
                if ($table && $table->locked_by_user_id && (int) $table->locked_by_user_id !== (int) $user->id) {
                    // Carbon 3: now()->diffInMinutes($past) is SIGNED (negative) — the old
                    // `< 30` check made every other-user lock permanent. Compare timestamps
                    // directly instead: block only locks fresher than 30 minutes.
                    $lockIsFresh = $table->locked_at && $table->locked_at->gt(now()->subMinutes(30));
                    if ($lockIsFresh) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => "Table T-{$table->table_number} is reserved by another cashier — pick a different table or ask them to release it"], 423);
                    }
                }
                RestaurantTable::where('company_id', $companyId)
                    ->where('id', $request->table_id)
                    ->update([
                        'status' => 'occupied',
                        'locked_by_user_id' => null,
                        'locked_at' => null,
                        // Occupied timer (owner, Jul 2026): keep the ORIGINAL sit-down
                        // time when appending/recalling on an already-occupied table;
                        // stamp fresh on a new occupation.
                        'occupied_since' => ($table && $table->status === 'occupied' && $table->occupied_since)
                            ? $table->occupied_since
                            : now(),
                    ]);
            }

            DB::commit();

            // Task 753 (Pizza Master, Aug 2026): APPEND-DELTA GUARANTEE.
            // KDS-auto-print config (KDS Auto Print ON) mein Print-on-Hold aksar
            // OFF hota hai — recall+append ki chhoti (delta) KOT ka wahid raasta
            // KDS board tha; board band/idle ho to slip kahin se nahi nikalti
            // thi. Ab jab recall par pehle-se-chhapi rows carry hui hon (yaani
            // genuinely APPEND case), server khud delta job enqueue karta hai —
            // KDS/cashier ke double-fire apiCreatePrintJob + KotPrintService ke
            // 2-min in-flight dedupe mein jazb ho jate hain. Best-effort: fail
            // par hold kabhi nahi rukta; client (universal.blade.php holdOrder)
            // flag=false dekh kar apna fallback (silent → iframe) chalata hai.
            $kotDeltaQueued = false;
            try {
                if ($request->recalled_order_id && $hadPrintedRows
                    && (bool) ($company->kds_enabled ?? true) && (bool) ($company->pos_kds_auto_print ?? false)) {
                    $enq = \App\Services\KotPrintService::enqueueForOrder($company, $order, $user->id, true);
                    $kotDeltaQueued = (bool) ($enq['printed'] ?? false) && !empty($enq['job_ids'] ?? []);
                }
            } catch (\Throwable $e) {
                Log::warning('Hold-time delta KOT enqueue failed: ' . $e->getMessage(), ['order_id' => $order->id]);
            }

            // Task 794: VOID slip for removed/decreased printed items. Silent path
            // first (Desktop Agent print job); the client falls back to the iframe
            // void-ticket route when the agent didn't take it. Best-effort — a
            // failed enqueue never blocks the hold. Unlike the delta enqueue above
            // this is NOT gated on KDS auto-print: a void is a stop-work order,
            // it must reach the kitchen whenever silent printing is available.
            $kotVoidQueued = false;
            $kotVoidUrl    = null;
            if (!empty($voidItems)) {
                try {
                    $enqVoid = \App\Services\KotPrintService::enqueueVoid($company, $order, $voidItems, $user->id);
                    $kotVoidQueued = (bool) ($enqVoid['printed'] ?? false) && !empty($enqVoid['job_ids'] ?? []);
                } catch (\Throwable $e) {
                    Log::warning('Hold-time void KOT enqueue failed: ' . $e->getMessage(), ['order_id' => $order->id]);
                }
                // Iframe fallback URL — same relative-URL convention as other POS
                // fetch/print URLs (route-absolute-https trap on plain-http dev).
                $kotVoidUrl = route('pos.restaurant.void-ticket', $order->id, false)
                    . '?void_items=' . urlencode(base64_encode(json_encode($voidItems)));
            }

            try {
                $auditMeta = ['order_number' => $orderNumber, 'total' => $totalAmount, 'items_count' => count($resolvedItems)];
                if ($discountAmount > 0) {
                    $auditMeta['discount_type'] = $discountType;
                    $auditMeta['discount_value'] = $discountValue;
                    $auditMeta['discount_amount'] = $discountAmount;
                    AuditLogService::log('discount_applied', 'restaurant_order', $order->id, null, $auditMeta, $companyId, $user->id);
                }
                AuditLogService::log('order_created', 'restaurant_order', $order->id, null, $auditMeta, $companyId, $user->id);
            } catch (\Exception $e) {
                Log::warning('Audit log failed: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => "Order {$orderNumber} held successfully",
                // Item #4 (owner, Jul 2026): load table too — the Held Orders modal
                // renders "Table: T-N" via x-if="order.table"; items-only left fresh
                // holds table-less in the list until a full page reload.
                'order' => $order->load(['items', 'table', 'creator:id,name']),
                // Task 753: TRUE = server ne recall+append ki delta KOT queue kar
                // di — client dobara fire na kare (sirf toast dikhaye).
                'kot_delta_queued' => $kotDeltaQueued,
                // Task 794: void slip — queued TRUE = Desktop Agent job already
                // created (client shows a toast only); URL = iframe fallback the
                // client opens when queued is FALSE. NULL url = nothing voided.
                'kot_void_queued' => $kotVoidQueued,
                'kot_void_url'    => $kotVoidUrl,
            ]);
        } catch (\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            if (DB::transactionLevel() > $transactionLevelBeforeHold) {
                DB::rollBack();
            }
            throw $e;
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Task 1001: DUPLICATE-KEY RACE — two requests carrying the same
            // hold_uuid both passed the pre-transaction lookup (network retry
            // while first was in-flight). The first committed; the second hit
            // the unique index on hold_uuid during create(). Roll back and
            // return the winner's order as a canonical replay response instead
            // of a 500 — the client gets the same payload as a pre-lookup hit.
            DB::rollBack();
            if ($holdUuid !== '' && Schema::hasColumn('restaurant_orders', 'hold_uuid')) {
                $winner = RestaurantOrder::where('company_id', $companyId)
                    ->where('hold_uuid', $holdUuid)
                    ->whereIn('status', ['held', 'preparing', 'ready'])
                    ->with(['items', 'table'])
                    ->first();
                if ($winner) {
                    abort_unless($winner->allowsHeldBillingStream($heldBillingScope), 403, __('This order belongs to a different billing stream.'));
                    Log::info('[HOLD] Duplicate-key race resolved — returning winner', ['order_id' => $winner->id, 'hold_uuid' => $holdUuid]);
                    return response()->json([
                        'success'          => true,
                        'message'          => "Order {$winner->order_number} held successfully",
                        'order'            => $winner,
                        'kot_delta_queued' => false,
                        'kot_void_queued'  => false,
                        'kot_void_url'     => null,
                    ]);
                }
            }
            Log::error('Hold order unique-key collision (no winner found): ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to hold order. Please try again.'], 500);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Hold order failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to hold order. Please try again.'], 500);
        }
    }

    private function paidHoldReplay(Request $request, int $companyId, string $uuid, string $scope, bool $lock = false)
    {
        $bill = PosTransaction::withoutGlobalScope('hide_archived')
            ->where('company_id', $companyId)
            ->where('offline_uuid', $uuid)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if (!$bill) {
            $marker = PosSaleReplay::find('pos', $companyId, $uuid, $lock);

            return $marker ? $this->archivedPayReplay($request, $marker, $scope, true) : null;
        }

        $this->assertLivePayReplay($request, $bill, $scope);
        $originalOrder = RestaurantOrder::where('company_id', $companyId)
            ->where('pos_transaction_id', $bill->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
        abort_if($originalOrder && !$originalOrder->allowsHeldBillingStream($scope), 403, __('This order belongs to a different billing stream.'));

        return response()->json([
            'success' => true,
            'already_paid' => true,
            'order_id' => $originalOrder?->id,
            'message' => "Payment received. Invoice: {$bill->invoice_number}",
            'transaction_id' => $bill->id,
            'invoice_number' => $bill->invoice_number,
            'total_amount' => (float) $bill->total_amount,
            ...PosFulfillment::paymentResponse($bill),
            'pra_invoice_number' => $bill->pra_invoice_number,
            'pra_status' => $bill->pra_status,
        ]);
    }

    // The transfer back to the cloud can leave a completed local job on an
    // open order. Block only unresolved handoffs and unfinished kitchen voids.
    // On writes use current locking reads after locking the order, including
    // when payment opened a consistent read before a concurrent void.
    private function kitchenConflict(RestaurantOrder $order, bool $locked = true): ?\Illuminate\Http\JsonResponse
    {
        if (Schema::hasTable('agent_core_aggregate_mappings')) {
            $mappings = \App\Models\AgentCoreAggregateMapping::where('company_id', $order->company_id)
                ->where('cloud_id', $order->id)->where('cloud_type', 'restaurant_order')
                ->where('local_type', 'restaurant_order');
            if ($locked) $mappings->lockForUpdate();
            foreach ($mappings->get(['metadata']) as $mapping) {
                if (!empty($mapping->metadata['held_grant'])) {
                    return response()->json(['success'=>false,'code'=>'local_offer_reserved',
                        'message'=>'Reconcile the signed offer at the original counter.'],409);
                }
                if (!empty($mapping->metadata['void_ticket'])) {
                    return response()->json(['success' => false, 'code' => 'local_void_pending',
                        'message' => 'Confirm the kitchen void on the original counter and sync before continuing.'], 409);
                }
            }
        }
        if (\App\Services\KotPrintService::hasUnresolvedLocalHandoff($order, $locked)) {
            return response()->json(['success' => false, 'code' => 'local_kot_pending',
                'message' => 'Check the kitchen ticket on the original counter and sync before continuing.'], 409);
        }
        return null;
    }

    public function deleteOrder(Request $request, $orderId)
    {
        $companyId = app('currentCompanyId');
        if (!is_numeric($orderId) || $orderId < 1) {
            return response()->json(['success' => false, 'message' => 'Invalid order ID'], 400);
        }
        // Task #643 (owner voice note 13 Aug 2026): cancel = owner/manager work.
        // Single verdict (PosAccessService::orderCancelAllowed) drives this gate
        // AND every cancel UI entry point (board / bell panel / claimed cart).
        // Waiter self-cancel has its OWN endpoint + toggle — untouched.
        if (!\App\Services\PosAccessService::orderCancelAllowed(Auth::guard('pos')->user())) {
            return response()->json(['success' => false, 'message' => __('pos.order_cancel_not_allowed')], 403);
        }
        DB::beginTransaction();
        try {
            $order = RestaurantOrder::where('company_id', $companyId)->whereKey($orderId)->lockForUpdate()->first();
            if (!$order) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Order not found'], 404);
            }
            if ($order->status === 'completed') {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Cannot delete a completed order'], 400);
            }
            if ($order->status === 'cancelled') {
                DB::commit();
                return response()->json(['success' => true, 'message' => 'Order already cancelled',
                    'kot_void_queued' => false, 'kot_void_url' => null]);
            }

            if ($conflict = $this->kitchenConflict($order)) {
                DB::rollBack();
                return $conflict;
            }

            $company = Company::find($companyId);
            $printedItems = $order->items()->whereNotNull('kot_printed_at')->get();
            $voidItems = [];
            foreach ($printedItems as $oi) {
                $voidItems[] = [
                    'item_type' => $oi->item_type ?? 'product',
                    'item_id' => $oi->item_id,
                    'item_name' => $oi->item_name ?? '',
                    'notes' => trim(\App\Support\PosFulfillment::label($oi->fulfillment) . ' ' . ($oi->special_notes ?? '')),
                    'qty' => (float) $oi->quantity,
                ];
            }

            $orderData = ['order_number' => $order->order_number, 'total_amount' => $order->total_amount, 'status' => $order->status];
            $tableId = $order->table_id;
            // ZFC (2 Aug 2026): cancel = SOFT cancel. Order + items mehfooz rehte
            // hain (status='cancelled') taake Cancelled Orders report ban sake.
            // Har active-order query pehle se held/preparing/ready ya completed
            // par filter karti hai, is liye cancelled kahin leak nahi hota.
            \App\Services\PosCancellationEvidence::record($order, $request);
            $order->status = 'cancelled';
            if (Schema::hasColumn('restaurant_orders', 'cancelled_at')) {
                $order->cancelled_at = now();
            }
            if (Schema::hasColumn('restaurant_orders', 'cancelled_by')) {
                $order->cancelled_by = Auth::guard('pos')->id();
            }
            $order->save();
            // F3 (Jul 2026): deleting a held order frees its table — unless another
            // active order is still parked on the same table.
            if ($tableId) {
                $stillActive = RestaurantOrder::where('company_id', $companyId)
                    ->where('table_id', $tableId)
                    ->whereIn('status', ['held', 'preparing', 'ready'])
                    ->exists();
                if (!$stillActive) {
                    RestaurantTable::where('company_id', $companyId)->where('id', $tableId)
                        ->update(['status' => 'available', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => null]);
                }
            }
            try {
                if (class_exists(\App\Services\AuditLogService::class)) {
                    \App\Services\AuditLogService::log('order_deleted', 'restaurant_order', $orderId, $orderData, ['status' => 'cancelled', 'reason' => $order->cancellation_reason, 'prepared_quantities' => $request->input('prepared_quantities'), 'made_item_ids' => $request->input('made_item_ids')], $companyId, Auth::guard('pos')->id());
                }
            } catch (\Exception $auditEx) {
            }
            DB::commit();

            // Task 840 — post-commit void enqueue. Best-effort: a failed enqueue
            // never affects the cancel itself. Desktop Agent silent path first;
            // client falls back to the iframe void-ticket route when queued=false.
            $kotVoidQueued = false;
            $kotVoidUrl    = null;
            if (!empty($voidItems) && $company) {
                try {
                    $enqVoid = \App\Services\KotPrintService::enqueueVoid($company, $order, $voidItems, Auth::guard('pos')->id());
                    $kotVoidQueued = (bool) ($enqVoid['printed'] ?? false) && !empty($enqVoid['job_ids'] ?? []);
                } catch (\Throwable $e) {
                    Log::warning('deleteOrder void KOT enqueue failed: ' . $e->getMessage(), ['order_id' => $order->id]);
                }
                // Iframe fallback URL — same relative-URL convention as holdOrder's
                // void path (route-absolute-https trap on plain-http dev, see
                // route-absolute-https-fetch.md in memory).
                $kotVoidUrl = route('pos.restaurant.void-ticket', $order->id, false)
                    . '?void_items=' . urlencode(base64_encode(json_encode($voidItems)));
            }

            return response()->json([
                'success'          => true,
                'message'          => 'Order deleted',
                'kot_void_queued'  => $kotVoidQueued,
                'kot_void_url'     => $kotVoidUrl,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Failed to delete order: ' . $e->getMessage()], 500);
        }
    }

    // ── Table Shift (owner batch, 26 Jul 2026) ─────────────────────────────
    // Move a HELD order to another AVAILABLE table. Har POS role kar sakta hai
    // (owner: "har ID se ho"). Rules: target khali ho, timer (occupied_since)
    // chalta rahe, KOT dobara NAHI — kot_* columns untouched. Race-safe:
    // lockForUpdate on order + BOTH tables, 409 if anything changed under us.
    public function shiftTable(Request $request, $orderId)
    {
        $companyId = app('currentCompanyId');
        if (!is_numeric($orderId) || $orderId < 1) {
            return response()->json(['success' => false, 'message' => 'Invalid order ID'], 400);
        }
        $request->validate(['table_id' => 'required|integer|min:1']);
        $targetTableId = (int) $request->input('table_id');

        DB::beginTransaction();
        try {
            $order = RestaurantOrder::where('company_id', $companyId)
                ->lockForUpdate()->find($orderId);
            if (!$order) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Order nahi mila'], 404);
            }
            if ($order->status !== 'held') {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Order ab held nahi — shift possible nahi'], 409);
            }
            if ((int) $order->table_id === $targetTableId) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Order isi table par hai'], 422);
            }

            $target = RestaurantTable::where('company_id', $companyId)
                ->where('is_active', true)
                ->lockForUpdate()->find($targetTableId);
            if (!$target) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Table nahi mila'], 404);
            }
            // Sirf KHALI table par shift (owner rule). Reserved/occupied = block.
            // Defense-in-depth: koi active order us table par parked na ho.
            $targetBusy = RestaurantOrder::where('company_id', $companyId)
                ->where('table_id', $target->id)
                ->whereIn('status', ['held', 'preparing', 'ready'])
                ->exists();
            if ($target->status !== 'available' || $targetBusy) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'T-' . $target->table_number . ' khali nahi hai'], 409);
            }

            $oldTableId = $order->table_id;
            $oldTable = $oldTableId
                ? RestaurantTable::where('company_id', $companyId)->lockForUpdate()->find($oldTableId)
                : null;

            // Timer continue: purane table ka occupied_since carry karo
            // (fallback order creation time — bina-table held order shift case).
            $since = ($oldTable && $oldTable->occupied_since) ? $oldTable->occupied_since : $order->created_at;

            RestaurantTable::where('company_id', $companyId)->where('id', $target->id)->update([
                'status' => 'occupied',
                'locked_by_user_id' => null,
                'locked_at' => null,
                'occupied_since' => $since,
            ]);

            $order->table_id = $target->id;
            $order->save();

            // Purana table free — magar sirf tab jab koi AUR active order us par na ho.
            if ($oldTableId) {
                $stillActive = RestaurantOrder::where('company_id', $companyId)
                    ->where('table_id', $oldTableId)
                    ->whereIn('status', ['held', 'preparing', 'ready'])
                    ->exists();
                if (!$stillActive) {
                    RestaurantTable::where('company_id', $companyId)->where('id', $oldTableId)
                        ->update(['status' => 'available', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => null]);
                }
            }

            try {
                if (class_exists(AuditLogService::class)) {
                    AuditLogService::log(
                        'order_table_shifted',
                        'restaurant_order',
                        $order->id,
                        ['table_id' => $oldTableId, 'table_number' => $oldTable?->table_number],
                        ['table_id' => $target->id, 'table_number' => $target->table_number, 'order_number' => $order->order_number],
                        $companyId,
                        Auth::guard('pos')->id()
                    );
                }
            } catch (\Exception $auditEx) {
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Order T-' . $target->table_number . ' par shift ho gaya',
                'table' => ['id' => $target->id, 'table_number' => $target->table_number],
            ]);
        } catch (\Illuminate\Validation\ValidationException $ve) {
            DB::rollBack();
            throw $ve;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Table shift failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Shift nahi hua — dobara koshish karein'], 500);
        }
    }

    public function paymentQuote(Request $request, $orderId)
    {
        $validated = $request->validate([
            'payment_method' => 'required|string|in:cash,card,debit_card,credit_card,qr_payment,online,split',
        ]);

        if (!is_numeric($orderId) || (int) $orderId < 1) {
            return response()->json(['success' => false, 'message' => 'Invalid order ID'], 400);
        }

        $companyId = (int) app('currentCompanyId');
        $company = Company::findOrFail($companyId);
        $order = RestaurantOrder::where('company_id', $companyId)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->with('items')
            ->findOrFail((int) $orderId);

        abort_unless($order->allowsHeldBillingStream(auth('pos')->user()?->posBillingScopeExplicit() ?? 'both'), 403, __('This order belongs to a different billing stream.'));
        \App\Services\PosPromotions::assertHeldCurrent($order, $company);
        $quote = RestaurantOrderPaymentCalculator::calculate($order, $company, $validated['payment_method']);
        $cash = [];
        if ($quote['payment_method'] === 'cash') {
            $mode = $order->delivery_collection_mode ?? ($order->order_type === 'delivery' ? 'rider' : 'counter');
            $riderDue = 0;
            if (Schema::hasColumn('pos_transactions', 'has_delivery_items')
                && PosFulfillment::hasDelivery($order->items, $order->order_type)
                && PosFulfillment::isExplicit($order->items)) {
                $riderDue = PosFulfillment::collectionAmount(
                    $quote['total_amount'],
                    $order->items,
                    $mode,
                    max(0, $quote['discount_ratio']),
                    $quote['tax_rate'],
                    $quote['tax_inclusive']
                );
            }
            $cash = [
                'delivery_collection_mode' => $mode,
                'counter_cash_due' => round($quote['total_amount'] - $riderDue, 2),
            ];
        }

        return response()->json([
            'success' => true,
            'order_id' => (int) $order->id,
            'payment_method' => $quote['payment_method'],
            'tax_rate' => $quote['tax_rate'],
            'subtotal' => $quote['subtotal'],
            'discount_amount' => $quote['discount_amount'],
            'tax_amount' => $quote['tax_amount'],
            'total_amount' => $quote['total_amount'],
            'fbr_service_charge' => $quote['fbr_service_charge'],
            ...$cash,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    public function payOrder(Request $request, $orderId)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $user = Auth::guard('pos')->user();

        Log::info('[PAY] Incoming', [
            'order_id' => $orderId,
            'company_id' => $companyId,
            'user_id' => $user?->id,
            'payment_method' => $request->input('payment_method'),
            'payload' => $request->all(),
        ]);

        if (!is_numeric($orderId) || $orderId < 1) {
            return response()->json(['success' => false, 'message' => 'Invalid order ID'], 400);
        }

        try {
            $request->validate([
                // Task 407: MUST mirror PosController::storeInvoice's accepted set.
                // The Delivery Prepaid toggle (Task 287) overrides the method to
                // 'qr_payment' on EVERY submit path — rejecting it here 422'd every
                // Cash/Card/PAY/Provisional press on prepaid delivery bills at a
                // live shop (ZFC Pizza Point, 10 Aug 2026). Legacy 'online'/'split'
                // kept for old tabs still open on the previous build.
                'payment_method' => 'nullable|string|in:cash,card,debit_card,credit_card,qr_payment,online,split',
                'delivery_collection_mode' => 'nullable|in:counter,rider',
                // Task 994: per-sale-attempt idempotency key (client reuses it on
                // every retry of the SAME sale) — mirrors storeInvoice's offline_uuid.
                'pay_uuid' => 'nullable|string|max:64',
                // Task 1349: counter (terminal) the billing device is set to —
                // mirrors storeInvoice so restaurant pay-orders land on the same
                // counter-wise reports. Invalid ids are dropped, never blocked.
                'terminal_id' => 'nullable|integer',
            ]);
        } catch (\Illuminate\Validation\ValidationException $ve) {
            Log::warning('[PAY] Validation failed', ['errors' => $ve->errors(), 'input' => $request->all()]);
            return response()->json([
                'success' => false,
                'message' => 'Validation: ' . collect($ve->errors())->flatten()->implode(' | '),
                'errors' => $ve->errors(),
            ], 422);
        }

        // ── Task 994: RETRY-AFTER-LOST-RESPONSE replay guard ─────────────────
        // Owner report (16 Aug 2026): a slow pay request errored late client-side
        // but had SUCCEEDED server-side; the retry re-held the cart (the original
        // order was already 'completed', so recall found nothing) and paid a brand
        // new order → duplicate bill + duplicate KOT. The client now rides the same
        // pay_uuid on every retry of one sale attempt; if a bill with that uuid
        // already exists, return the ORIGINAL success payload instead of paying
        // again. Checked BEFORE the order lookup/'already paid' guard on purpose:
        // on a retry the $orderId here may be a freshly-created ghost order — the
        // replay must win and the ghost gets tidied up (cancelled, table freed).
        // withoutGlobalScope: an already-archived bill (day-close ran between
        // attempts) must still dedupe. Schema guard = deploy-before-migrate window.
        $payUuid = trim((string) $request->input('pay_uuid', ''));
        $payUuidUsable = $payUuid !== '' && \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'offline_uuid');
        if ($payUuidUsable && ($replay = $this->replayPayByUuid($request, (int) $companyId, $payUuid, $orderId))) {
            return $replay;
        }

        $order = RestaurantOrder::where('company_id', $companyId)
            ->with('items')
            ->findOrFail($orderId);

        $billingScope = $user?->posBillingScopeExplicit() ?? 'both';
        if (!$order->allowsHeldBillingStream($billingScope)) {
            return response()->json(['success' => false, 'message' => __('This order belongs to a different billing stream.')], 403);
        }

        if ($order->status === 'completed') {
            // Task 994 review fix: a same-order retry can land here when the
            // first request committed AFTER the early replay lookup above ran —
            // if OUR uuid produced the bill, replay it instead of a dead 400.
            if ($payUuidUsable && ($replay = $this->replayPayByUuid($request, (int) $companyId, $payUuid, $orderId))) {
                return $replay;
            }
            return response()->json(['success' => false, 'message' => 'Order already paid'], 400);
        }

        if ($conflict = $this->kitchenConflict($order, false)) return $conflict;

        // ── ONLINE-PAYMENT GATE (owner batch, 26 Aug 2026) ───────────────────
        // An order marked "paisay online aa rahay hain" is NOT final until a
        // human at the counter has actually seen the money land (customer's
        // screenshot / bank alert). The sale screen asks that question and
        // rides the answer on the retry; any caller that skips the question —
        // a stale tab, the table board, a crafted POST — is refused here, so
        // an unpaid table can never be closed by accident.
        \App\Services\PosOnlinePaymentPolicy::assertAllowed(auth('pos')->user(), (int) $companyId, $request->input('payment_method'), $request->boolean('online_payment_confirmed'));

        if ($order->awaitingOnlinePayment() && !$request->boolean('online_payment_confirmed')) {
            $onlineQuote = RestaurantOrderPaymentCalculator::calculate($order, $company, 'qr_payment');
            return response()->json([
                'success'  => false,
                'code'     => 'online_payment_awaited',
                'message'  => __('pos.online_confirm_body'),
                'online_total_amount' => $onlineQuote['total_amount'],
            ], 422);
        }

        // Monthly bill quota (paid-plan package limits, Jul 2026) — paying a
        // restaurant order creates a FINAL bill, same gate as storeInvoice.
        // Task 215: provisional settles are quota-FREE (mirrors storeInvoice's
        // save_as_provisional skip) so a quota-full shop can still park delivery
        // orders as provisionals mid-day instead of deadlocking. The quota is
        // charged later at promote time (retryPra / apiPromoteProvisional).
        if (!$request->boolean('save_as_provisional')) {
            $quota = \App\Services\PlanLimitService::canCreatePosBill($companyId);
            if (!($quota['allowed'] ?? true)) {
                // Task 216: tell the sale screen this 403 is the QUOTA gate and whether a
                // provisional retry would pass the flow rules (delivery-only on restaurant-ish
                // companies — mirrors the $saveAsProvisional gate further down). The UI then
                // offers a one-click "save as provisional" retry instead of a dead-end error.
                $flowFeatures = \App\Services\PosFeatureService::forCompany($company);
                $restaurantish = ($flowFeatures->tables ?? false) || ($flowFeatures->kot ?? false) || ($flowFeatures->kitchen ?? false) || ($flowFeatures->delivery ?? false);
                $provisionalAllowed = !$restaurantish || $order->order_type === 'delivery';
                return response()->json([
                    'success' => false,
                    'message' => \App\Services\SubscriptionAccessService::localizedLockReason($quota['reason']),
                    'quota_full' => true,
                    'provisional_allowed' => $provisionalAllowed,
                ], 403);
            }
        }

        $paymentMethod = $request->input('payment_method', 'cash');
        // A confirmed online transfer is money already received, not a request
        // to collect Cash/Card again.  Older tabs still submit whichever payment
        // button opened the confirmation dialog, so make the server authoritative
        // and preserve the marked order's payment state.
        if ($order->awaitingOnlinePayment() && $request->boolean('online_payment_confirmed')) {
            $paymentMethod = 'qr_payment';
        }
        // Normalize aliases → canonical stored buckets (mirrors storeInvoice):
        // 'card'/'online' front-end aliases become 'debit_card' so PosTaxRule,
        // PRA PaymentMode mapping, and cash/card aggregations all see one bucket.
        \App\Services\PosPromotions::assertHeldCurrent($order, $company);
        $payment = RestaurantOrderPaymentCalculator::calculate($order, $company, $paymentMethod);
        $paymentMethod = $payment['payment_method'];
        $taxRate = $payment['tax_rate'];
        $subtotal = $payment['subtotal'];
        $discountAmount = $payment['discount_amount'];
        $discountRatio = $payment['discount_ratio'];
        $taxableSubtotal = $payment['taxable_subtotal'];
        $taxInclusive = $payment['tax_inclusive'];
        $taxInclusiveColumnExists = $payment['tax_inclusive_column_exists'];
        $menuRateColumnExists = $payment['menu_rate_column_exists'];
        $menuRate = $payment['menu_rate'];
        $inc = $payment['inclusive_header'];
        $taxAmount = $payment['tax_amount'];
        $totalAmount = $payment['total_amount'];
        $totalItemDiscounts = $order->items->sum('item_discount_amount');

        // PROVISIONAL BILL FLOW — when cashier saves as provisional, the bill is created
        // with pra_status='local' regardless of company.pra_reporting_enabled, and PRA
        // submission is skipped entirely. The bill remains editable / deletable until
        // promoted to final via PosController::retryPra (the "Submit to PRA — Make Final"
        // button on the transaction-show provisional card).
        $saveAsProvisional = (bool) $request->input('save_as_provisional', false);
        // Order-type flow rules (owner, Jul 2026): provisional bills are DELIVERY-only on
        // restaurant-ish companies — Dine-In/Takeaway held orders must settle as FINAL bills.
        if ($saveAsProvisional && $order->order_type !== 'delivery') {
            $flowFeatures = \App\Services\PosFeatureService::forCompany($company);
            if (($flowFeatures->tables ?? false) || ($flowFeatures->kot ?? false) || ($flowFeatures->kitchen ?? false) || ($flowFeatures->delivery ?? false)) {
                return response()->json(['success' => false, 'message' => 'Provisional bills are for Delivery orders only — this held order must be paid as a final bill.'], 422);
            }
        }
        // Per-cashier toggle (owner rule Jul 2026): the ACTING user's own reporting switch.
        $praEnabled = (bool) auth('pos')->user()?->praReportingEnabled($company) && !$saveAsProvisional;
        // Reporting-OFF Finals Invariant — three-branch (mirrors PosController::storeInvoice):
        // provisional → local/'local'; reporting-ON final → pra/'pending';
        // reporting-OFF FINAL → pra/NULL (NEVER 'local' — local mode hides the bill from
        // the normal panel and pollutes the F10 provisional modal where cashiers could
        // edit/delete a final bill).
        if ($saveAsProvisional) {
            $invoiceMode = 'local';
            $initialPraStatus = 'local';
        } elseif ($praEnabled) {
            $invoiceMode = 'pra';
            $initialPraStatus = 'pending';
        } else {
            $invoiceMode = 'pra';
            $initialPraStatus = null;
        }

        // Calculator includes the final-bill fee in its payment quote. A
        // deliberate provisional must not collect a final FBR reporting fee.
        $fbrServiceCharge = $praEnabled ? (float)($payment['fbr_service_charge'] ?? 0) : 0;
        $totalAmount = round($totalAmount - (float)($payment['fbr_service_charge'] ?? 0) + $fbrServiceCharge, 2);

        // ── Billing Scope (owner request 07 Aug 2026) — mirrors storeInvoice ──
        // PRA stream = pra_status 'pending' at birth; local stream = provisionals
        // AND reporting-OFF finals. Guards direct POSTs; UI hides the buttons.
        // Task 1186: EXPLICIT scope only — the derived default (visibility)
        // must never block a sale-time write (hold/pay/provisional).
        if ($billingScope === 'pra' && $initialPraStatus !== 'pending') {
            return response()->json(['success' => false, 'message' => __('pos.billing_scope_pra_only')], 403);
        }
        if ($billingScope === 'local' && $initialPraStatus === 'pending') {
            return response()->json(['success' => false, 'message' => __('pos.billing_scope_local_only')], 403);
        }

        // ── Bill Number Style (owner request 07 Aug 2026) — mirrors storeInvoice ──
        $billTokenFields = [];
        $billStream = $initialPraStatus === 'pending' ? 'pra' : 'local';
        if (!$order->allowsHeldBillingStream($billStream)) {
            return response()->json(['success' => false, 'message' => __('This order belongs to a different billing stream.')], 403);
        }
        $transactionLevelBeforePay = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $lockedPromotionCompany = Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            // Company-level lock is shared with direct POS sale writes. Re-check
            // the durable marker before paying even if the retry re-held another order.
            if ($payUuidUsable && PosSaleReplay::find('pos', (int) $companyId, $payUuid, true)) {
                DB::rollBack();

                return $this->replayPayByUuid($request, (int) $companyId, $payUuid, $orderId);
            }
            \App\Services\PosStaffDiscount::assertOrderAvailable((int) $companyId, (int) $orderId);
            // ── Single-winner guard (Table Board, Jul 2026) ──────────────────
            // Cross-terminal pays are first-class now (sale-screen Table Board):
            // re-fetch the order under a ROW LOCK and re-check status INSIDE the
            // txn — without this, two terminals settling the same held order both
            // pass the pre-txn status check and create DUPLICATE final bills (and
            // duplicate PRA submissions). Loser gets 409 + a refresh hint.
            $freshOrder = RestaurantOrder::where('company_id', $companyId)
                ->with('items')
                ->lockForUpdate()
                ->find($orderId);
            if (!$freshOrder || in_array($freshOrder->status, ['completed', 'cancelled'], true)) {
                DB::rollBack();
                // Task 994 review fix: LOCK-AWARE replay re-check. A retry that
                // arrived while the first (slow) pay of the SAME uuid was mid-txn
                // waits on the row lock above; by the time it wakes the order is
                // 'completed'. Without this re-check the retry would 409 — which
                // is exactly the lost-response window pay_uuid exists to close.
                // The winner has committed (lock released), so the uuid lookup
                // now sees its bill and replays the original success payload.
                if ($payUuidUsable && ($replay = $this->replayPayByUuid($request, (int) $companyId, $payUuid, $orderId))) {
                    return $replay;
                }
                return response()->json([
                    'success' => false,
                    'message' => 'This order was already settled or cancelled on another terminal — refresh the table board.',
                ], 409);
            }
            if ($conflict = $this->kitchenConflict($freshOrder)) {
                DB::rollBack();
                return $conflict;
            }
            if (!$freshOrder->allowsHeldBillingStream($billStream)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => __('This order belongs to a different billing stream.')], 403);
            }
            if (!$request->boolean('save_as_provisional')) \App\Services\ProspectiveQuotaGuard::assertPra((int)$companyId);
            // ONLINE-PAYMENT GATE, RE-CHECKED UNDER THE LOCK. The pre-txn check
            // above read a STALE row: another terminal (or the table board) can
            // stamp "paisay online aa rahay hain" in the window between that read
            // and this lock, and the bill would go final without anyone seeing the
            // money. The locked row is the only trustworthy answer.
            if ($freshOrder->awaitingOnlinePayment() && !$request->boolean('online_payment_confirmed')) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'code'    => 'online_payment_awaited',
                    'message' => __('pos.online_confirm_body'),
                ], 422);
            }
            // Drift guard: header amounts were computed from the PRE-lock read. If a
            // waiter appended/edited lines in between, those amounts are stale — bail
            // out instead of writing a bill whose header doesn't match its lines.
            $freshSubtotal = round((float) $freshOrder->items->sum('subtotal'), 2);
            if ($freshSubtotal !== round((float) $subtotal, 2) || $freshOrder->items->count() !== $order->items->count()) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Order was just updated (new items) — refresh and try again.',
                ], 409);
            }
            \App\Services\PosPromotions::assertHeldCurrent($freshOrder, $lockedPromotionCompany);
            $order = $freshOrder;
            $imsDecision = \App\Services\PosImsOnlineFee::finalize($lockedPromotionCompany, $request, $praEnabled, $order->branch_id ?? null);
            if ($praEnabled && ($imsDecision !== null || \App\Services\PosImsOnlineFee::enabled())) {
                // This endpoint settles cloud orders only. Never interpret client
                // offline fields as previously collected money on a fresh pay.
                $fee = (float) ($imsDecision['fee_rupees'] ?? \App\Services\PosImsFee::quote((int) $companyId));
                \App\Services\PosImsFee::assertQuotedAmount($request, $fee);
                $totalAmount = round($totalAmount - $fbrServiceCharge + $fee, 2);
                $fbrServiceCharge = $fee;
            }

            $stockErrors = $this->validateStockForOrder($companyId, $order, true);
            if (!empty($stockErrors)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'stock_error' => true,
                    'message' => 'Insufficient stock: ' . implode(', ', $stockErrors),
                ], 400);
            }
            $billStyleCol = $billStream === 'pra' ? 'pra_number_style' : 'local_number_style';
            if (\App\Support\PosBillNumberStyle::needsToken($company->{$billStyleCol} ?? 'serial')
                && \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'bill_token')) {
                $payBillToken = \App\Services\OrderTokenService::nextBillToken($companyId, $billStream);
                if ($payBillToken !== null) {
                    $billTokenFields = ['bill_token' => $payBillToken];
                }
            }

            // Serial split (owner rule Jul 2026): POS fiscal serials only for bills
            // actually reported to PRA; provisionals AND reporting-OFF finals use
            // the L-series (mirrors PosController::storeInvoice).
            $invoiceNumber = $praEnabled
                ? $this->generateInvoiceNumber($companyId)
                : $this->generateLocalInvoiceNumber($companyId);

            $submissionHash = hash('sha256', $companyId . '|' . $invoiceNumber . '|' . $totalAmount . '|' . now()->timestamp);

            $transactionData = [
                'company_id' => (int) $companyId,
                'invoice_number' => $invoiceNumber,
                'invoice_mode' => $invoiceMode,
                'customer_id' => $order->customer_id ? (int) $order->customer_id : null,
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                // Item #1 (Jul 2026): delivery-address SNAPSHOT sent with the PAY
                // request; frozen on the bill. Task 183: the held row now stores its
                // own snapshot too — fall back to it when a held DELIVERY order is
                // paid directly (no recall), so the address isn't silently dropped.
                'delivery_address' => $request->filled('delivery_address')
                    ? substr((string) $request->input('delivery_address'), 0, 500)
                    : ((\App\Support\PosFulfillment::hasDelivery($order->items, $order->order_type) && !empty($order->delivery_address))
                        ? substr((string) $order->delivery_address, 0, 500)
                        : null),
                'subtotal' => $taxInclusive ? $inc['subtotal_col'] : (float) $subtotal,
                'discount_type' => $order->discount_type ?? 'amount',
                'discount_value' => (float)($order->discount_value ?? 0),
                'discount_amount' => (float) $discountAmount,
                'tax_rate' => (float) $taxRate,
                'tax_amount' => (float) $taxAmount,
                'exempt_amount' => $taxInclusive ? $inc['exempt_amount'] : (float) ($subtotal - $taxableSubtotal),
                'total_amount' => (float) $totalAmount,
                'payment_method' => $paymentMethod,
                // Cash Received / Wapsi (owner request, Jul 2026): optional cashier
                // input from the pay modal — parity with PosController::storeInvoice.
                'cash_received' => $paymentMethod === 'cash' ? ((float) $request->input('cash_received') ?: $totalAmount) : null,
                'change_due' => $paymentMethod === 'cash' && (float) $request->input('cash_received') > 0 ? max(0, round((float) $request->input('cash_received') - (float) $totalAmount, 2)) : null,
                'status' => 'completed',
                'pra_status' => $initialPraStatus,
                'submission_hash' => $submissionHash,
                'created_by' => (int) $user->id,
                'notes' => $order->kitchen_notes,
            ] + $billTokenFields + \App\Services\PosImsFee::fields($fbrServiceCharge);
            if ($taxInclusiveColumnExists) {
                $transactionData['tax_inclusive'] = $taxInclusive;
            }
            // Multi-branch v1 (Task 1347): the restaurant pay path never stamped a
            // branch, so dine-in / delivery bills fell out of every branch report.
            // stampBranchId() resolves a REAL branch even while the owner is in the
            // company-wide view — a bill must never be branch-less once branches exist.
            if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'branch_id')) {
                $transactionData['branch_id'] = app(\App\Services\BranchContextService::class)->stampBranchId();
            }
            if ($menuRateColumnExists) {
                $transactionData['tax_menu_rate'] = $menuRate;
            }
            // Task 1349: counter attribution on the restaurant pay path too —
            // the sale screen sends its device counter with the pay request.
            // Company-scoped + active only; anything else stamps NULL (a stale
            // remembered counter must never fail a payment).
            if ($request->filled('terminal_id') && \Illuminate\Support\Facades\Schema::hasTable('pos_terminals')) {
                $transactionData['terminal_id'] = \App\Models\PosTerminal::where('company_id', $companyId)
                    ->where('id', (int) $request->input('terminal_id'))
                    ->where('is_active', true)
                    ->value('id');
            }
            // Task 994: stamp the retry-idempotency key on the bill — the replay
            // guard above (and the UNIQUE(company_id, offline_uuid) index as the
            // race-window safety net) dedupes any retry of this same sale attempt.
            if ($payUuidUsable) {
                $transactionData['offline_uuid'] = $payUuid;
            }
            // Delivery Riders (Jul 2026): snapshot the held order's type + optional
            // rider from the PAY request. Delivery-only; invalid rider ids silently
            // dropped (never block a payment). invoice_mode three-branch untouched.
            if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'rider_id')) {
                $payRiderId = null;
                // Plan gate (Aug 2026): riders is Pro+ — silently drop (never block payment).
                if (\App\Support\PosFulfillment::hasDelivery($order->items, $order->order_type) && $request->filled('rider_id')
                    && \App\Services\PosFeatureService::planAllows($company, 'riders_enabled')) {
                    $payRiderId = \App\Models\PosRider::where('company_id', $companyId)
                        ->where('id', (int) $request->input('rider_id'))
                        ->where('is_active', true)
                        ->value('id');
                }
                $transactionData['order_type'] = $order->order_type;
                $transactionData['rider_id'] = $payRiderId;
                $transactionData['delivery_status'] = $payRiderId ? 'assigned' : null;
                if ($payRiderId && \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'rider_assigned_at')) {
                    $transactionData['rider_assigned_at'] = now();
                }
                if ($payRiderId && \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'rider_assignment_revision')) {
                    $transactionData['rider_assignment_revision'] = (string) \Illuminate\Support\Str::uuid();
                }
            }
            if (Schema::hasColumn('pos_transactions', 'has_delivery_items')) {
                $transactionData['has_delivery_items'] = \App\Support\PosFulfillment::hasDelivery($order->items, $order->order_type);
                if ($transactionData['has_delivery_items'] && \App\Support\PosFulfillment::isExplicit($order->items)) {
                    $collectionMode = $request->input('delivery_collection_mode') ?? $order->delivery_collection_mode ?? ($order->order_type === 'delivery' ? 'rider' : 'counter');
                    // A non-cash bill is already paid, never cash-on-delivery.
                    if ($paymentMethod !== 'cash') $collectionMode = 'counter';
                    $due = \App\Support\PosFulfillment::collectionAmount((float) $totalAmount, $order->items, $collectionMode, max(0, $discountRatio), (float) $taxRate, $taxInclusive);
                    $transactionData['rider_collection_amount'] = $due;
                    if ($paymentMethod === 'cash') {
                        $counterDue = round($totalAmount - $due, 2);
                        $transactionData['cash_received'] = $request->filled('cash_received') ? max(0, (float) $request->cash_received) : $counterDue;
                        $transactionData['change_due'] = max(0, round($transactionData['cash_received'] - $counterDue, 2));
                    }
                }
            }
            $transaction = PosTransaction::create($transactionData);
            \App\Services\PosImsOnlineFee::freeze($imsDecision, $transaction);

            // Task 778: KOT qty-carry may have SPLIT an increased line into
            // stamped + delta rows (kitchen bookkeeping only). The customer bill
            // must show ONE line per dish — consolidate identical rows before
            // creating transaction items. Sums are exact by construction.
            $costIds = $order->items->where('item_type', 'product')->pluck('item_id')->filter();
            $costProducts = $costIds->isEmpty() || !Schema::hasTable('pos_products') ? collect() : PosProduct::where('company_id', $companyId)->whereIn('id', $costIds)->get()->keyBy('id');
            $productCosts = \App\Services\PosProductCost::map($companyId, $costProducts);
            foreach ($this->consolidateBillLines($order->items) as $item) {
                $lineAfterOrderDisc = $subtotal > 0 ? round($item->subtotal * max(0, $discountRatio), 2) : $item->subtotal;
                $lineTax = $item->is_tax_exempt ? 0 : ($taxInclusive
                    ? \App\Services\PosTaxMath::inclusiveLineTax((float) $lineAfterOrderDisc, (float) $taxRate, $menuRate)
                    : round($lineAfterOrderDisc * $taxRate / 100, 2));
                $itemQty = (float) $item->quantity;
                $fiscalAllocation=\App\Services\PosDealAllocation::lineFields(
                    is_array($item->deal_snapshot) ? $item->deal_snapshot : null,
                    (float)$item->subtotal,round((float)$item->subtotal-(float)$lineAfterOrderDisc,2),
                    (float)$taxRate,$taxInclusive,$menuRate,(bool)$item->is_tax_exempt);
                PosTransactionItem::create([
                    'transaction_id' => (int) $transaction->id,
                    'item_type' => $item->item_type,
                    // T006 — manual lines carry NULL item_id (no product/service master).
                    'item_id' => $item->item_id !== null ? (int) $item->item_id : null,
                    'item_name' => (string) $item->item_name,
                    // Owner voice note (23 Aug 2026): per-item comment ("no onions")
                    // lived only on the restaurant_order_item — the bill row was
                    // created without it, so the customer receipt could never print
                    // it. Consolidation keys ON the note, so merged lines share one.
                    ...(Schema::hasColumn('pos_transaction_items', 'fulfillment') ? ['fulfillment' => $item->fulfillment, 'line_uid' => $item->line_uid] : []),
                    ...(Schema::hasColumn('pos_transaction_items', 'skip_kitchen') ? ['skip_kitchen' => (bool) $item->skip_kitchen] : []),
                    'special_notes' => $item->special_notes ?: null,
                    ...(Schema::hasColumn('pos_transaction_items', 'cost_price') ? ['cost_price'=>$item->item_type === 'product' ? ($productCosts[$item->item_id] ?? null) : null] : []),
                    ...(Schema::hasColumn('pos_transaction_items', 'reporting_snapshot') ? ['reporting_snapshot'=>['category'=>$costProducts[$item->item_id]->category ?? null,'size'=>$costProducts[$item->item_id]->size ?? null,'uom'=>$costProducts[$item->item_id]->uom ?? null]] : []),
                    'quantity' => $itemQty,
                    'unit_price' => (float) $item->unit_price,
                    'subtotal' => (float) $item->subtotal,
                    'is_tax_exempt' => (bool) $item->is_tax_exempt,
                    'tax_rate' => $item->is_tax_exempt ? 0 : (float) $taxRate,
                    'tax_amount' => (float) $lineTax,
                    ...\App\Services\PosFiscalLineFacts::fields((float)$lineAfterOrderDisc,(float)$lineTax,$taxInclusive,(bool)$item->is_tax_exempt),
                    'item_discount_type' => $item->item_discount_type ?? 'percentage',
                    'item_discount_value' => (float) ($item->item_discount_value ?? 0),
                    'item_discount_amount' => (float) ($item->item_discount_amount ?? 0),
                    ...(Schema::hasColumn('pos_transaction_items', 'promotion_snapshot') ? ['promotion_snapshot'=>$item->promotion_snapshot, 'promotion_discount'=>$item->promotion_discount] : []),
                    ...$fiscalAllocation,
                ]);
            }

            $completionFields = [
                'status' => 'completed',
                'payment_method' => $paymentMethod,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'pos_transaction_id' => $transaction->id,
            ];
            // The online-payment wait is over the moment the bill is final.
            if (Schema::hasColumn('restaurant_orders', 'online_payment_awaited_at')) {
                $completionFields['online_payment_awaited_at'] = null;
            }
            $order->update($completionFields);

            // Per-branch stock (Task 1354): the bill carries the branch, the
            // held order does not — pass it down so the goods leave the right shop.
            $this->deductInventoryForOrder($companyId, $order, $transaction->id, $invoiceNumber, $user->id, $transaction->branch_id ?? null);

            if ($order->table_id) {
                $otherActive = RestaurantOrder::where('company_id', $companyId)
                    ->where('table_id', $order->table_id)
                    ->where('id', '!=', $order->id)
                    ->whereNotIn('status', ['completed', 'cancelled'])
                    ->exists();

                if (!$otherActive) {
                    RestaurantTable::where('company_id', $companyId)->where('id', $order->table_id)->update([
                        'status' => 'available',
                        'locked_by_user_id' => null,
                        'locked_at' => null,
                        'occupied_since' => null,
                    ]);
                }
            }

            if ($order->customer_id) {
                $this->updateCustomerStats($order->customer_id, $totalAmount);
            }

            if ($payUuidUsable) {
                PosSaleReplay::remember('pos', $transaction, $payUuid);
            }

            DB::commit();

            // Slow-bill diagnosis (ZFC video, 1 Aug 2026: "30 sec Creating bill"):
            // time the PRA leg + whole request; warn when a settle is slow so we
            // can tell PRA/network delay apart from server work in live logs.
            $praMs = null;
            if ($praEnabled) {
                $praT0 = microtime(true);
                // Agent Sync / Fiscal Device (Task 631, ZFC video 13 Aug 2026): NEVER
                // direct-submit from the server on the settle path — the US server's
                // curl to PRA cloud times out after 8s (confirmed live: txn 1786
                // "Operation timed out after 8002 milliseconds"), freezing the
                // cashier's "Creating bill" spinner for the full timeout before the
                // bill fell back to 'pending' anyway. Mirrors PosController::storeInvoice:
                // the bill is already 'pending' at birth — the desktop agent polls it
                // within seconds and submits from the shop PC's Pakistani IP.
                if ($company->agentHandlesPra()) {
                    // bill stays 'pending'; nothing to do — settle returns instantly.
                } else {
                    try {
                        $praService = new \App\Services\PraIntegrationService($company);
                        $praResult = $praService->sendInvoice($transaction);
                        // Task 760: exempt items now report at 0%, so all-exempt
                        // bills submit like any other — sendInvoice no longer
                        // returns the old exempt_only flag (kept in the guard for
                        // safety: success without a real submission must never be
                        // stamped 'submitted' with an empty fiscal number — live
                        // bug precedent: ZFC bills 1787/1791, 13 Aug 2026).
                        // Task 1475: the `?? null` here was the live bug — a success
                        // without a fiscal number re-stamped the row 'submitted' with an
                        // empty number, which prints a menu QR on a bill the shop
                        // believes was reported. sendInvoice() has already written the
                        // correct status/number via storePraResponse(); only mirror it
                        // when a real fiscal number actually came back.
                        $praFiscalNumber = trim((string) ($praResult['pra_invoice_number'] ?? ''));
                        if ($praResult && !empty($praResult['success']) && empty($praResult['exempt_only']) && $praFiscalNumber !== '') {
                            $transaction->update([
                                'pra_status' => 'submitted',
                                'pra_invoice_number' => $praFiscalNumber,
                                'pra_response_code' => $praResult['response_code'] ?? null,
                            ]);
                        }
                    } catch (\Throwable $e) {
                        $transaction->update(['pra_status' => 'offline']);
                        Log::warning('PRA submission failed: ' . $e->getMessage());
                    }
                }
                $praMs = (int) round((microtime(true) - $praT0) * 1000);
                if ($praMs > 3000) {
                    Log::warning('Slow settle: PRA leg took ' . $praMs . 'ms', [
                        'company_id' => $companyId,
                        'transaction_id' => $transaction->id,
                    ]);
                }
            }

            try {
                AuditLogService::log('order_paid', 'restaurant_order', $order->id, null, [
                    'order_number' => $order->order_number,
                    'invoice_number' => $invoiceNumber,
                    'total' => $totalAmount,
                    'payment_method' => $paymentMethod,
                    'discount_amount' => (float)($order->discount_amount ?? 0),
                ], $companyId, $user->id);
            } catch (\Exception $e) {
                Log::warning('Audit log failed: ' . $e->getMessage());
            }

            // Task 1036: WhatsApp Bill extras ride the pay response (no extra
            // client fetch) — nulls when feature off / no routable number.
            // Task 1092: the bill is COMMITTED at this point — receipt extras
            // must never fail the pay (live 17 Aug 2026: deploy-window class
            // skew made waBillPayload() momentarily undefined and 500'd a
            // completed bill). Catch \Throwable (incl. \Error) and degrade.
            try {
                $waShare = $transaction->waBillPayload($company);
            } catch (\Throwable $waE) {
                Log::warning('[PAY] waBillPayload failed post-commit (degraded to null extras): ' . $waE->getMessage());
                $waShare = ['wa_phone' => null, 'share_url' => null];
            }
            // Task 1356 — final-bill KOT safety net. TRUE = this bill has lines the
            // kitchen has NEVER seen (line-level kot_printed_at, never kot_sent_at),
            // so the sale screen must fire a delta ticket even for dine-in. A held
            // order whose KOT already printed reports false → no second slip.
            $kotPending = \App\Services\KotPrintService::pendingForFinal($company, $order);

            return response()->json([
                'success' => true,
                'message' => "Payment received. Invoice: {$invoiceNumber}",
                'transaction_id' => $transaction->id,
                'invoice_number' => $invoiceNumber,
                ...\App\Support\PosFulfillment::paymentResponse($transaction),
                'total_amount' => $totalAmount,
                'pra_invoice_number' => $transaction->pra_invoice_number ?? null,
                'pra_status' => $transaction->pra_status ?? null,
                'kot_pending' => $kotPending,
                'kot_order_id' => $kotPending ? $order->id : null,
                'wa_phone' => $waShare['wa_phone'],
                'share_url' => $waShare['share_url'],
                'wa_customer_name' => $waShare['wa_customer_name'] ?? null,
            ]);
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > $transactionLevelBeforePay) {
                DB::rollBack();
            }
            if ($e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $e;
            }
            // Task 994 review fix: DUPLICATE-KEY RECOVERY. Two same-uuid pays can
            // both pass the pre-create checks when they target DIFFERENT order
            // rows (original + a ghost re-hold — the row lock can't serialize
            // those). The UNIQUE(company_id, offline_uuid) index makes the loser
            // throw right here; recover it into the winner's canonical success
            // payload (tidying the ghost) instead of surfacing a 500.
            if ($payUuidUsable
                && $e instanceof \Illuminate\Database\QueryException
                && str_contains($e->getMessage(), 'offline_uuid')) {
                try {
                    if ($replay = $this->replayPayByUuid($request, (int) $companyId, $payUuid, $orderId)) {
                        Log::info('[PAY] Duplicate pay_uuid insert recovered into replay', ['pay_uuid' => $payUuid, 'order_id' => $orderId]);
                        return $replay;
                    }
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $re) {
                    throw $re;
                } catch (\Throwable $re) {
                    Log::warning('[PAY] Duplicate-key replay recovery failed: ' . $re->getMessage());
                }
            }
            $errorDetail = $e->getMessage() ?: '(empty message)';
            $errorClass = get_class($e);
            $errorWhere = basename($e->getFile()) . ':' . $e->getLine();
            if ($e->getPrevious()) {
                $errorDetail .= ' | PREVIOUS: ' . $e->getPrevious()->getMessage();
            }
            if ($e instanceof \Illuminate\Database\QueryException) {
                $errorDetail .= ' | SQL: ' . $e->getSql() . ' | Bindings: ' . json_encode($e->getBindings());
            }
            Log::error('[PAY] Failed order ' . $orderId . ' [' . $errorClass . ' @ ' . $errorWhere . ']: ' . $errorDetail, [
                'payment_method' => $request->input('payment_method'),
                'company_id' => $companyId,
                'trace_top' => collect(explode("\n", $e->getTraceAsString()))->take(5)->implode(' | '),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Payment failed [' . class_basename($errorClass) . ' @ ' . $errorWhere . ']: ' . $errorDetail,
            ], 500);
        }
    }

    /**
     * Task 994: canonical replay response for a pay_uuid that already produced
     * a bill (retry after a lost/timed-out response). Returns null when no bill
     * with that uuid exists yet. Called from FOUR spots in payOrder: the early
     * pre-lookup guard, the pre-txn completed check, the post-lock 409 branch,
     * and duplicate-key recovery — all must return the SAME payload shape.
     * withoutGlobalScope: an already-archived bill (day-close ran between
     * attempts) must still dedupe.
     */
    private function replayPayByUuid(Request $request, int $companyId, string $payUuid, $retryOrderId = null)
    {
        $existingTxn = PosTransaction::withoutGlobalScope('hide_archived')
            ->where('company_id', $companyId)
            ->where('offline_uuid', $payUuid)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())
            ->first();
        $scope = $request->user('pos')?->posBillingScopeExplicit() ?? 'both';
        if (!$existingTxn) {
            $marker = PosSaleReplay::find('pos', $companyId, $payUuid);

            return $marker ? $this->archivedPayReplay($request, $marker, $scope) : null;
        }

        $this->assertLivePayReplay($request, $existingTxn, $scope);
        $originalOrder = RestaurantOrder::where('company_id', $companyId)
            ->where('pos_transaction_id', $existingTxn->id)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())
            ->first();
        if ($originalOrder && !$originalOrder->allowsHeldBillingStream($scope)) {
            return response()->json(['success' => false, 'message' => __('This order belongs to a different billing stream.')], 403);
        }
        // Ghost tidy (best-effort, never blocks the replay): the retry's re-hold
        // may have minted a duplicate 'held' order — cancel it and free its table
        // so it doesn't linger on KDS / the held list / the table board.
        try {
            if ($retryOrderId && (int) $retryOrderId !== (int) ($originalOrder->id ?? 0)) {
                $ghost = RestaurantOrder::where('company_id', $companyId)
                    ->whereIn('status', ['held', 'preparing', 'ready'])
                    ->find($retryOrderId);
                if ($ghost && $ghost->allowsHeldBillingStream($scope)
                    && ($ghost->held_billing_stream === null || $ghost->held_billing_stream === $originalOrder?->held_billing_stream)) {
                    $ghost->update(['status' => 'cancelled']);
                    if ($ghost->table_id) {
                        $otherActive = RestaurantOrder::where('company_id', $companyId)
                            ->where('table_id', $ghost->table_id)
                            ->where('id', '!=', $ghost->id)
                            ->whereNotIn('status', ['completed', 'cancelled'])
                            ->exists();
                        if (!$otherActive) {
                            RestaurantTable::where('company_id', $companyId)->where('id', $ghost->table_id)
                                ->update(['status' => 'available', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => null]);
                        }
                    }
                    Log::info('[PAY] Replay guard cancelled ghost retry order', ['ghost_order_id' => $ghost->id, 'original_txn_id' => $existingTxn->id]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[PAY] Replay ghost tidy failed: ' . $e->getMessage());
        }
        Log::info('[PAY] Replayed by pay_uuid', ['transaction_id' => $existingTxn->id, 'pay_uuid' => $payUuid]);
        // Task 1036: replay = the SAME canonical success payload — WhatsApp
        // extras included so a lost-response retry still offers the button.
        // Task 1092: replay path is post-commit too — never let extras fail it.
        try {
            $waShare = $existingTxn->waBillPayload(Company::find($companyId));
        } catch (\Throwable $waE) {
            Log::warning('[PAY] waBillPayload failed on replay (degraded to null extras): ' . $waE->getMessage());
            $waShare = ['wa_phone' => null, 'share_url' => null];
        }
        // Task 1356: replay must carry the SAME safety-net signal — the lost
        // attempt's print chain never ran, so the ticket is still owed. Read live
        // stamps: if the ticket DID print before the response was lost, this is
        // false and the replay prints nothing.
        $replayKotPending = \App\Services\KotPrintService::pendingForFinal(
            Company::find($companyId), $originalOrder
        );

        return response()->json([
            'success' => true,
            'replayed' => true,
            'order_id' => $originalOrder?->id,
            'kot_pending' => $replayKotPending,
            'kot_order_id' => $replayKotPending ? $originalOrder?->id : null,
            'message' => "Payment received. Invoice: {$existingTxn->invoice_number}",
            'transaction_id' => $existingTxn->id,
            'invoice_number' => $existingTxn->invoice_number,
            'total_amount' => (float) $existingTxn->total_amount,
            ...\App\Support\PosFulfillment::paymentResponse($existingTxn),
            'pra_invoice_number' => $existingTxn->pra_invoice_number,
            'pra_status' => $existingTxn->pra_status,
            'wa_phone' => $waShare['wa_phone'],
            'share_url' => $waShare['share_url'],
            'wa_customer_name' => $waShare['wa_customer_name'] ?? null,
        ]);
    }

    private function assertLivePayReplay(Request $request, PosTransaction $bill, string $scope): void
    {
        PosSaleReplay::assertBranch($bill->branch_id === null ? null : (int) $bill->branch_id, $request);
        abort_unless($bill->allowedForBillingScope($scope) && $bill->allowedForCashierIsolationOf($request->user('pos')), 403);
    }

    private function archivedPayReplay(Request $request, object $marker, string $scope, bool $hold = false)
    {
        // A durable marker does not retarget an order, reprint, or expose a
        // purged bill. Apply the same bill stream/cashier checks as live replay.
        $accepted = new PosTransaction;
        $accepted->forceFill([
            'invoice_mode' => $marker->invoice_mode,
            'pra_status' => $marker->fiscal_status,
            'created_by' => $marker->created_by,
        ]);
        abort_unless($accepted->allowedForBillingScope($scope) && $accepted->allowedForCashierIsolationOf($request->user('pos')), 403);

        $response = PosSaleReplay::respond($request, $marker, 'pos.transactions');
        if ($hold && $response instanceof \Illuminate\Http\JsonResponse) {
            $response->setData($response->getData(true) + ['already_paid' => true]);
        }

        return $response;
    }

    private function validateStockForOrder($companyId, $order, $lock = false)
    {
        $items = $order->items->map(fn ($item) => [
            'type' => $item->item_type,
            'item_id' => $item->item_id,
            'quantity' => (float) $item->quantity,
        ])->all();
        // One validator for universal sales and held-order settlement. This
        // also subtracts branch-matching prepared returns before checking fresh
        // kitchen stock.
        return \App\Services\RecipeInventoryService::stockErrors(
            (int) $companyId,
            $items,
            app(\App\Services\BranchContextService::class)->stampBranchId()
        );
    }

    private function deductInventoryForOrder($companyId, $order, $transactionId, $invoiceNumber, $userId, $branchId = null)
    {
        $items = $order->items->map(fn ($item) => [
            'type' => $item->item_type,
            'item_id' => $item->item_id,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price,
        ])->all();
        // Keep one canonical deduction implementation.  The old restaurant
        // implementation created a second recipe movement shape and could
        // diverge from universal POS on retries and prepared returns.
        \App\Http\Controllers\PosInventoryController::deductStockForInvoice(
            $companyId, $items, $transactionId, $invoiceNumber, $userId, $branchId
        );
    }

    private function updateCustomerStats($customerId, $amount)
    {
        $customer = PosCustomer::find($customerId);
        if (!$customer) return;

        $companyId = $customer->company_id;
        $totalOrders = PosTransaction::where('company_id', $companyId)->where('customer_id', $customerId)->where('status', 'completed')->count();
        $restaurantOrders = RestaurantOrder::where('company_id', $companyId)->where('customer_id', $customerId)->where('status', 'completed')->count();

        $totalVisits = $totalOrders + $restaurantOrders;
        if ($totalVisits >= 5 && $customer->type !== 'frequent') {
            $customer->update(['type' => 'frequent']);
        }
    }

    /**
     * Next FINAL (PRA-stream) serial — short "P-036" since 25 Aug 2026.
     * Shares PosFinalSeries with the retail sale path; see that service for the
     * monotonic rule and why legacy POS-YYYY-NNNNN rows still reserve numbers.
     */
    private function generateInvoiceNumber($companyId)
    {
        return \App\Services\PosFinalSeries::issueNext((int) $companyId);
    }

    /**
     * Restaurant pay path — the next local bill number (T004, L-NNN).
     *
     * Retail and restaurant share ONE sequence per company, so this must never
     * be a second copy of the rule: \App\Services\PosLocalSeries owns it and the
     * retail sale path plus the read-only Customize POS preview call the very
     * same helper (Task 1373).
     * issueNext() takes the FOR UPDATE lock — call inside the pay transaction.
     */
    private function generateLocalInvoiceNumber($companyId)
    {
        return \App\Services\PosLocalSeries::issueNext((int) $companyId);
    }

    public function customerSearch(Request $request)
    {
        $companyId = app('currentCompanyId');
        $q = $request->validate(['q'=>['nullable','string','max:100']])['q'] ?? '';

        if (strlen($q) < 2) {
            return response()->json(['customers' => []]);
        }

        [$customers, $ambiguous] = \App\Services\PosCustomerPhoneIdentity::checkoutSearch(
            (int) $companyId, trim($q), ['id', 'name', 'phone', 'email', 'address']
        );

        $result = [];
        foreach ($customers as $c) {
            $posOrders = PosTransaction::where('company_id', $companyId)
                ->where('customer_id', $c->id)
                ->where('status', 'completed')
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount),0) as total')
                ->first();
            $restOrders = RestaurantOrder::where('company_id', $companyId)
                ->where('customer_id', $c->id)
                ->where('status', 'completed')
                ->count();
            $totalOrders = ($posOrders->cnt ?? 0) + $restOrders;
            $totalSpent = round((float) ($posOrders->total ?? 0) + PosCustomerSpend::deletedLocalTotal((int) $companyId, $c), 2);
            $result[] = [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'address' => $c->address,
                'stats' => [
                    'total_orders' => $totalOrders,
                    'total_spent' => $totalSpent,
                    'is_frequent' => $totalOrders >= 5,
                ],
            ];
        }

        return response()->json(['customers' => $result, 'ambiguous' => $ambiguous]);
    }

    public function customerStore(Request $request)
    {
        $companyId = app('currentCompanyId');

        // Name is OPTIONAL (owner request, Jul 2026): shops always capture the phone
        // number, but asking every walk-in for a name is awkward. Blank name = the
        // phone number doubles as the display name (pos_customers.name is NOT NULL,
        // and receipts/ledgers expect a printable name).
        $request->validate([
            'name' => 'nullable|string|max:255',
            'phone' => ['required','string','max:30','regex:/^[0-9+().\s-]+$/u'],
            'address' => 'nullable|string|max:500',
            'email' => 'nullable|email|max:255',
        ]);

        if (strlen(\App\Services\PosCustomerPhoneIdentity::searchDigits($request->phone)) < 3) {
            return response()->json(['success' => false, 'message' => __('pos.customer_contact_invalid')], 422);
        }
        $result = \App\Services\PosCustomerPhoneIdentity::findOrCreateAtCheckout(
            (int) $companyId, $request->phone, $request->only(['name', 'address', 'email'])
        );

        return response()->json($result, $result['success'] ? 200 : 409);
    }

    /**
     * Task 899: live held-orders feed for cross-terminal sync.
     * Returns the same JSON shape as the baked $heldOrdersJson so the JS
     * loadHeldOrders() can hot-swap this.heldOrders every 25 s, making a
     * cancel on Terminal B visible on Terminal A within one poll cycle.
     */
    public function listHeldOrders(\Illuminate\Http\Request $request)
    {
        $companyId = app('currentCompanyId');
        $stream = auth('pos')->user()?->posBillingScopeExplicit() ?? 'both';
        $visibleOrders = $this->ordersForBillingStream($companyId, $stream)
            ->whereIn('status', ['held', 'preparing', 'ready']);

        // ── Fast-path: If-None-Match ETag (Task 1097) ────────────────────────
        // A composite fingerprint across both orders AND items covers every
        // case that a plain MAX(updated_at) misses:
        //   • Two orders land in the same second  → different MAX(id) on orders.
        //   • An order is cancelled               → different COUNT.
        //   • KOT stamp (kot_printed_at bumped by a raw query-builder update
        //     that does NOT touch updated_at)     → different MAX(kot_printed_at).
        //   • New item added same second           → different MAX(id) on items.
        $etag = $this->heldOrdersEtag($visibleOrders->toBase(), $companyId, $stream);
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];
        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        // creator: the held-orders window prints the staff name on every row
        // (owner batch 26 Aug 2026). Eager-loaded — live throws on lazy loads.
        $orders = $visibleOrders->with(['table', 'items', 'creator:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Offline orders (Sep 2026): an order that was punched on the shop PC
        // during an outage is shown on the counter from the Local Core
        // projection under its local uuid until the cloud copy exists. The
        // cloud copy carries that uuid back as local_order_id so the counter
        // can replace the local row instead of showing the order twice.
        $localIds = [];
        $agentIds = $orders->where('source', 'agent_core')->pluck('id');
        if ($agentIds->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('agent_core_aggregate_mappings')) {
            $localIds = \Illuminate\Support\Facades\DB::table('agent_core_aggregate_mappings')
                ->where('company_id', $companyId)
                ->where('local_type', 'restaurant_order')
                ->whereIn('cloud_id', $agentIds)
                ->pluck('local_aggregate_id', 'cloud_id')
                ->all();
        }

        $json = $orders->map(function ($o) use ($localIds) {
            return [
                'id'              => $o->id,
                'order_number'    => $o->order_number,
                'local_order_id'  => isset($localIds[$o->id]) ? (string) $localIds[$o->id] : null,
                'token_no'        => $o->token_no ?? null,
                'status'          => $o->status,
                'source'          => $o->source,
                'order_type'      => $o->order_type,
                'priority'        => (bool) ($o->priority ?? false),
                'staff_name'      => $o->creator?->name,
                'online_payment_awaited_at' => $o->online_payment_awaited_at ? $o->online_payment_awaited_at->toJSON() : null,
                'online_payment_mark_revision' => $o->online_payment_awaited_at ? $o->online_payment_mark_revision : null,
                'created_at'      => $o->created_at ? $o->created_at->toJSON() : null,
                'customer_id'     => $o->customer_id,
                'customer_name'   => $o->customer_name,
                'customer_phone'  => $o->customer_phone,
                'kitchen_notes'   => $o->kitchen_notes,
                'delivery_address'=> $o->delivery_address ?? null,
                'delivery_collection_mode' => $o->delivery_collection_mode,
                'discount_type'   => $o->discount_type,
                'discount_value'  => (float) ($o->discount_value ?? 0),
                'discount_amount' => (float) ($o->discount_amount ?? 0),
                'total_amount'    => (float) ($o->total_amount ?? 0),
                'kot_sent_at'     => $o->kot_sent_at ? $o->kot_sent_at->toJSON() : null,
                'table'           => $o->table ? [
                    'id'            => $o->table->id,
                    'table_number'  => $o->table->table_number,
                    'occupied_since'=> optional($o->table->occupied_since)->toJSON(),
                ] : null,
                'items'           => $o->items->map(fn ($i) => [
                    'id'                  => $i->id,
                    'item_id'             => $i->item_id,
                    'item_type'           => $i->item_type,
                    'item_name'           => $i->item_name,
                    'quantity'            => (float) $i->quantity,
                    'unit_price'          => (float) $i->unit_price,
                    'subtotal'            => (float) $i->subtotal,
                    'fulfillment' => $i->fulfillment, 'line_uid' => $i->line_uid,
                    'kot_printed_at' => $i->kot_printed_at,
                    'skip_kitchen' => (bool) $i->skip_kitchen,
                    'special_notes'       => $i->special_notes,
                    'is_tax_exempt'       => (bool) ($i->is_tax_exempt ?? false),
                    'item_discount_type'  => $i->item_discount_type,
                    'item_discount_value' => (float) ($i->item_discount_value ?? 0),
                ])->values(),
            ];
        })->values();

        return response()->json($json, 200, $headers);
    }

    private function ordersForBillingStream(int $companyId, string $stream): \Illuminate\Database\Eloquent\Builder
    {
        $orders = RestaurantOrder::where('company_id', $companyId);
        if ($stream !== 'both' && Schema::hasColumn('restaurant_orders', 'held_billing_stream')) {
            $orders->where(fn ($query) => $query->whereNull('held_billing_stream')
                ->orWhere('held_billing_stream', $stream));
        }
        return $orders;
    }

    /**
     * Task 1097 — collision-resistant ETag for the held-orders poll.
     *
     * Requirements for correctness:
     *  • New order arrives (including same second)   → different fingerprint.
     *  • Order status changes / cancelled            → different fingerprint.
     *  • ANY item changes (including a non-max row)  → different fingerprint.
     *  • KOT stamp (raw query-builder, no updated_at bump) → different fingerprint.
     *  • Non-max item deleted                        → different fingerprint.
     *
     * MAX-only aggregates fail on non-max row changes.  The only aggregate
     * that is sensitive to every row is a SUM-of-row-hashes — but that
     * requires DB-specific functions.
     *
     * Instead we fetch the minimal columns needed for the digest (3 columns,
     * no relations, ordered by id) and hash in PHP.  This is one subquery-scoped
     * query per table, much cheaper than the full eager-load they replace when
     * nothing has changed.
     */
    private function heldOrdersEtag(\Illuminate\Database\Query\Builder $visibleOrders, int $companyId, string $stream): string
    {
        $orderRows = (clone $visibleOrders)->orderBy('id')->get(['id', 'status', 'updated_at']);

        $itemRows = DB::table('restaurant_order_items')
            ->whereIn('order_id', (clone $visibleOrders)->select('id'))
            ->orderBy('id')
            ->get(['id', 'updated_at', 'kot_printed_at']);

        $payload =
            $orderRows->map(fn($r) => $r->id . ':' . $r->status . ':' . $r->updated_at)->join(',')
            . '|'
            . $itemRows->map(fn($r) => $r->id . ':' . ($r->updated_at ?? '') . ':' . ($r->kot_printed_at ?? ''))->join(',');

        return '"held-' . $companyId . '-' . $stream . '-' . md5($payload) . '"';
    }

    public function getOrdersByTable($tableId)
    {
        $companyId = app('currentCompanyId');
        $stream = auth('pos')->user()?->posBillingScopeExplicit() ?? 'both';

        $orders = $this->ordersForBillingStream($companyId, $stream)
            ->where('table_id', $tableId)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->with('items')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($orders);
    }

    /**
     * Proof Bill (Pizza Master feedback, Jul 2026): a thermal PRE-BILL the
     * cashier can hand to the customer WITHOUT finalizing — no PosTransaction,
     * no serial, no PRA reporting; the restaurant order stays open on its table.
     */
    public function proofBill($orderId, ?Request $request = null)
    {
        $request = $request ?? request();
        $validated = $request->validate(['payment_method' => 'nullable|string|in:cash,card,debit_card,credit_card,qr_payment,online,split']);
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        $stream = auth('pos')->user()?->posBillingScopeExplicit() ?? 'both';
        $order = $this->ordersForBillingStream($companyId, $stream)
            ->whereNotIn('status', ['cancelled'])
            ->with(['items', 'table', 'creator'])
            ->findOrFail($orderId);

        // Task 778: customer-facing pre-bill — merge KOT-split rows into one
        // line per dish (display-only; DB rows keep their print stamps).
        $order = \App\Services\RestaurantProofBill::prepare($order, $company, $validated['payment_method'] ?? null);

        return response()->view('pos.restaurant.proof-bill', compact('order', 'company'))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * "Paisay ONLINE aa rahay hain" marker (owner batch, 26 Aug 2026).
     *
     * Sets/clears a stamp on an OPEN order. Two consequences, both read from
     * this one stamp: the Proof Bill prints "PAYMENT ONLINE — NOT RECEIVED"
     * instead of the cash-style NOT PAID, and payOrder refuses to finalize the
     * bill until the counter confirms the money actually arrived.
     *
     * The order's status is untouched on purpose — KDS, table board, pending
     * bills and the day-close blocker all keep working exactly as before.
     */
    public function markOnlinePayment(\Illuminate\Http\Request $request, $orderId)
    {
        $companyId = app('currentCompanyId');

        $stream = auth('pos')->user()?->posBillingScopeExplicit() ?? 'both';
        $awaited = $request->boolean('awaited');

        return DB::transaction(function () use ($companyId, $stream, $orderId, $awaited, $request) {
            $order = $this->ordersForBillingStream($companyId, $stream)
                ->whereIn('status', ['held', 'preparing', 'ready'])
                ->lockForUpdate()
                ->find($orderId);

            if (!$order) {
                return response()->json(['success' => false, 'message' => __('pos.online_mark_failed')], 404);
            }

            if ($conflict = $this->kitchenConflict($order)) return $conflict;

            if (!Schema::hasColumns('restaurant_orders', ['online_payment_awaited_at', 'online_payment_mark_revision'])) {
                // Deploy-before-migrate window: fail loudly instead of pretending
                // the mark was saved (an optimistic switch must never lie).
                return response()->json(['success' => false, 'message' => __('pos.online_mark_failed')], 503);
            }

            $validated = $request->validate([
                'expected_awaited_at' => 'sometimes|required|string|max:64',
                'expected_mark_revision' => 'nullable|uuid',
            ]);
            $currentStamp = $order->online_payment_awaited_at?->toJSON();
            $currentRevision = $currentStamp === null ? null : $order->online_payment_mark_revision;
            $expectedStamp = $validated['expected_awaited_at'] ?? null;
            $expectedRevision = $validated['expected_mark_revision'] ?? null;
            if (!$awaited && ($expectedStamp !== $currentStamp || $expectedRevision !== $currentRevision)) {
                return response()->json([
                    'success' => false,
                    'code' => 'online_mark_changed',
                    'online_payment_awaited_at' => $currentStamp,
                    'online_payment_mark_revision' => $currentRevision,
                    'message' => __('pos.proof_online_mark_changed'),
                ], 409);
            }

            $order->online_payment_awaited_at = $awaited ? now()->startOfSecond() : null;
            $order->online_payment_mark_revision = $awaited ? (string) \Illuminate\Support\Str::uuid() : null;
            if (Schema::hasColumn('restaurant_orders', 'online_payment_marked_by')) {
                $order->online_payment_marked_by = $awaited ? Auth::guard('pos')->id() : null;
            }
            $order->save();

            return response()->json([
                'success' => true,
                'awaited' => $awaited,
                'online_payment_awaited_at' => $order->online_payment_awaited_at?->toJSON(),
                'online_payment_mark_revision' => $order->online_payment_mark_revision,
                'message' => $awaited ? __('pos.online_mark_saved') : __('pos.online_mark_cleared'),
            ]);
        });
    }

    /**
     * Task 778 — customer bill line consolidation; single truth lives in
     * PosBillLineConsolidator (shared with AgentController's proof job path).
     */
    private function consolidateBillLines($items)
    {
        return \App\Services\PosBillLineConsolidator::consolidate($items);
    }

    public function kitchenSettings()
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        // Counter/Station routing (owner, Jul 2026): stations claim product
        // categories; unmatched items fall to the main Kitchen.
        $stations = \App\Models\PosStation::where('company_id', $companyId)
            ->orderBy('sort')->orderBy('id')->get();
        $categories = \App\Models\PosProduct::where('company_id', $companyId)
            ->whereNotNull('category')->where('category', '!=', '')
            ->distinct()->orderBy('category')->pluck('category');
        // Task 1194 — union picker: every counter's reported printers, each
        // labeled with its owning counter (value "uid::name"); single-counter
        // shops get today's plain company-wide list back.
        $printerOptions = \App\Models\PosAgentDevice::kotPrinterOptions($company);
        $deviceLabels = collect();
        try {
            if (\App\Http\Controllers\AgentController::deviceRoutingReady()) {
                $deviceLabels = \App\Models\PosAgentDevice::where('company_id', $companyId)->get()
                    ->mapWithKeys(fn ($d) => [$d->device_uid => $d->label()]);
            }
        } catch (\Throwable $e) { /* registry hiccup — labels are cosmetic */ }

        // Task 767: opening this page counts as "notified" — the in-page
        // Task 761 warning takes over from here (it persists while centering
        // stays explicitly ON), so clear the one-time layout banner stamp.
        if ($company
            && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'kot_center_notice_at')
            && $company->kot_center_notice_at !== null) {
            \Illuminate\Support\Facades\DB::table('companies')
                ->where('id', $company->id)
                ->update(['kot_center_notice_at' => null]);
        }

        return view('pos.restaurant.kitchen-settings', compact('company', 'stations', 'categories', 'printerOptions', 'deviceLabels'));
    }

    /**
     * Counter/Station CRUD (admin-only). Validation rule: a category may be
     * claimed by at most ONE active station per company — overlapping claims
     * would make item routing ambiguous.
     */
    private function validateStationRequest(Request $request, int $companyId, ?int $ignoreStationId = null): array
    {
        $validated = $request->validate([
            'name' => 'required|string|max:60',
            'categories' => 'nullable|array',
            'categories.*' => 'string|max:100',
            // Task 1194: may arrive union-encoded ("uid::name") — wider cap.
            'printer_name' => 'nullable|string|max:340',
            'is_active' => 'nullable|boolean',
        ]);

        $isActive = $request->boolean('is_active');
        $categories = collect($validated['categories'] ?? [])
            ->map(fn ($c) => trim((string) $c))->filter()->unique()->values();

        // Duplicate counter names would merge sections on an unfiltered full
        // ticket (routing by id stays correct, but the header reads wrong).
        $name = trim($validated['name']);
        $dupe = \App\Models\PosStation::where('company_id', $companyId)
            ->when($ignoreStationId, fn ($q) => $q->where('id', '!=', $ignoreStationId))
            ->get()
            ->first(fn ($s) => mb_strtolower(trim($s->name)) === mb_strtolower($name));
        if ($dupe) {
            abort(redirect()->back()->withErrors([
                'name' => "A counter named \"{$name}\" already exists.",
            ])->withInput());
        }

        // Overlap check only matters when THIS station is active.
        if ($isActive && $categories->isNotEmpty()) {
            $others = \App\Models\PosStation::where('company_id', $companyId)
                ->where('is_active', true)
                ->when($ignoreStationId, fn ($q) => $q->where('id', '!=', $ignoreStationId))
                ->get();
            $claimed = \App\Models\PosStation::categoryMap($others); // catKey => station_id
            foreach ($categories as $cat) {
                $key = \App\Models\PosStation::catKey($cat);
                if (isset($claimed[$key])) {
                    $ownerName = optional($others->firstWhere('id', $claimed[$key]))->name ?? 'another counter';
                    abort(redirect()->back()->withErrors([
                        'categories' => "Category \"{$cat}\" is already assigned to counter \"{$ownerName}\". A category can belong to only one active counter.",
                    ])->withInput());
                }
            }
        }

        // Printer must be one the agent actually reported (or blank = use company
        // KOT printer). Unknown name = loud error, NOT a silent null — otherwise
        // the admin believes a dedicated printer is set when it isn't.
        // Task 1194: the union picker may submit a device-owned value
        // ("uid::name") — resolvePick validates it against THAT counter's own
        // reported list; plain names keep the legacy company-wide check.
        $company = Company::find($companyId);
        $raw = trim((string) ($validated['printer_name'] ?? ''));
        $pick = \App\Models\PosAgentDevice::resolvePick($company, $raw);
        if ($raw !== '' && !$pick['valid']) {
            abort(redirect()->back()->withErrors([
                'printer_name' => "Printer \"{$pick['name']}\" is not known to the Desktop Agent. Refresh the agent's printer list or leave blank to use the company KOT printer.",
            ])->withInput());
        }

        $data = [
            'name' => $name,
            'categories' => $categories->all(),
            'printer_name' => $pick['name'],
            'is_active' => $isActive,
        ];
        // Column-guarded: prod may run this code before migrate --force.
        if (\Illuminate\Support\Facades\Schema::hasColumn('pos_stations', 'printer_device_uid')) {
            $data['printer_device_uid'] = $pick['device_uid'];
        }
        return $data;
    }

    public function storeStation(Request $request)
    {
        $user = auth('pos')->user();
        if (!$user || $user->posCashierBlocked()) {
            abort(403, 'Only POS administrators can manage counters.');
        }
        $companyId = app('currentCompanyId');

        $data = $this->validateStationRequest($request, $companyId);
        $data['company_id'] = $companyId;
        $data['sort'] = ((int) \App\Models\PosStation::where('company_id', $companyId)->max('sort')) + 1;
        \App\Models\PosStation::create($data);

        return back()->with('success', 'Counter added.');
    }

    public function updateStation(Request $request, $id)
    {
        $user = auth('pos')->user();
        if (!$user || $user->posCashierBlocked()) {
            abort(403, 'Only POS administrators can manage counters.');
        }
        $companyId = app('currentCompanyId');
        $station = \App\Models\PosStation::where('company_id', $companyId)->findOrFail($id);

        $station->update($this->validateStationRequest($request, $companyId, (int) $station->id));

        return back()->with('success', 'Counter updated.');
    }

    public function deleteStation(Request $request, $id)
    {
        $user = auth('pos')->user();
        if (!$user || $user->posCashierBlocked()) {
            abort(403, 'Only POS administrators can manage counters.');
        }
        $companyId = app('currentCompanyId');
        \App\Models\PosStation::where('company_id', $companyId)->findOrFail($id)->delete();

        return back()->with('success', 'Counter removed. Its categories now print with the main Kitchen.');
    }

    /** Explicit note-editor opt-in; never rewrite the other kitchen settings. */
    public function enableKitchenNotes(Request $request)
    {
        $user = auth('pos')->user();
        $companyId = (int) app('currentCompanyId');
        $customize = \App\Services\PosAccessService::customAllows($user, 'customize');
        abort_unless($user && (int) $user->company_id === $companyId
            && ($customize === true || ($customize === null && $user->isPosAdmin())), 403);
        abort_unless(Schema::hasColumn('companies', 'kot_show_kitchen_notes'), 409);

        // Idempotent enable, not a toggle: double taps / retries cannot turn notes off.
        $company = Company::findOrFail($companyId);
        $company->update(['kot_show_kitchen_notes' => true]);

        return response()->json(['success' => true, 'enabled' => true]);
    }

    public function updateKitchenSettings(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        // Stale-form guard, one marker per PANEL (Task 1393 — same shape as the PRA
        // Receipt Settings page, Task 1377). Both panels below are WHOLESALE rewrites
        // driven by checkbox presence, so a POST from an outdated copy of this page
        // silently switched OFF every kitchen option the copy did not carry. Unchecked
        // checkboxes send nothing, so a stale form and a form with everything unticked
        // are identical on the wire — only the marker can tell them apart. A panel is
        // rewritten when THIS request carries it: the hidden marker (freshly rendered
        // form) or any of that panel's own fields (scripted and legacy POSTs keep
        // working). Otherwise the stored panel is left exactly as it is.
        $ksPresent = $request->has('ks_present');
        $flowFields = ['kds_enabled', 'kitchen_printer_enabled', 'print_on_hold', 'print_on_pay',
            'dine_in_auto_kot', 'pos_kot_full_mode', 'delivery_kot_after_payment', 'kot_on_final_if_unsent'];
        $styleFields = ['kot_compact', 'kot_show_customer', 'kot_show_orderby', 'kot_show_barcode',
            'kot_show_footer', 'kot_show_kitchen_notes', 'kot_align_center', 'kot_left_margin_mm'];
        $flowPresent  = $ksPresent || $request->hasAny($flowFields);
        // The short form can contain one style field alongside the flow controls.
        // Even a category change between render and save must not reset other styles.
        $barcodeOnly = !$ksPresent && $flowPresent && $request->has('kot_show_barcode')
            && !$request->hasAny(array_diff($styleFields, ['kot_show_barcode']));
        $stylePresent = !$barcodeOnly && ($ksPresent || $request->hasAny($styleFields));

        $updates = [];
        if ($flowPresent) {
            $updates['kds_enabled'] = (bool) $request->kds_enabled;
            $updates['kitchen_printer_enabled'] = (bool) $request->kitchen_printer_enabled;
            $updates['print_on_hold'] = (bool) $request->print_on_hold;
            $updates['print_on_pay'] = (bool) $request->print_on_pay;
            // Dine-In Auto KOT (owner, Jul 2026): table select auto-holds + fires KOT.
            // hasColumn guard = prod self-heal parity (code may land before migrate --force).
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'dine_in_auto_kot')) {
                $updates['dine_in_auto_kot'] = (bool) $request->dine_in_auto_kot;
            }
            // KOT Full Mode (ZFC feedback, Jul 2026) — hasColumn guard = prod self-heal parity.
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_kot_full_mode')) {
                $updates['pos_kot_full_mode'] = (bool) $request->pos_kot_full_mode;
            }
            // Delivery: payment pehle, KOT baad (customer voice note, 1 Aug 2026) —
            // provisional delivery bills par KOT promote/finalize tak ruki rahti hai.
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'delivery_kot_after_payment')) {
                $updates['delivery_kot_after_payment'] = (bool) $request->delivery_kot_after_payment;
            }
            // Task 1356: bill final ho aur kitchen ne lines dekhi hi na hon to ticket
            // khud chali jaye (default ON). hasColumn guard = prod self-heal parity.
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'kot_on_final_if_unsent')) {
                $updates['kot_on_final_if_unsent'] = (bool) $request->kot_on_final_if_unsent;
            }
        }
        // 25 Aug 2026: KOT re-send + "aakhri add-on" ke switch ab is page par bhi
        // hain (shop yahi dhoondti hai). DELIBERATELY panel-marker se nahi bandhe:
        // is page ki PURANI (browser mein khuli) copy ks_present to bhejti hai
        // magar yeh do field nahi — marker par chalte to woh copy save karte hi
        // dono switch OFF kar deti. Har taaza form hidden 0 + checkbox 1 bhejta
        // hai, is liye FIELD ki maujoodgi hi sahi sawal hai.
        foreach (['kot_reprint_enabled', 'kot_last_addon_enabled'] as $kotGate) {
            if ($request->has($kotGate) && \Illuminate\Support\Facades\Schema::hasColumn('companies', $kotGate)) {
                $updates[$kotGate] = (bool) $request->input($kotGate);
            }
        }
        // KOT Print Style (customer feedback 27 Jul 2026): paper-saving toggles +
        // print position. hasColumn guards = prod self-heal parity.
        if ($stylePresent) {
            foreach (['kot_compact', 'kot_show_customer', 'kot_show_orderby', 'kot_show_barcode', 'kot_show_footer', 'kot_show_kitchen_notes', 'kot_align_center'] as $kotFlag) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', $kotFlag)) {
                    $updates[$kotFlag] = (bool) $request->input($kotFlag);
                }
            }
        }
        // Receipt fallback guard (Task 718): receipt_80mm/58mm + proof-bill fall
        // back to kot_align_center while receipt_align_center is NULL. This save
        // writes kot_align_center EXPLICITLY (center is pre-selected for the new
        // Pizza Master default), so freeze the receipt position at its CURRENT
        // effective value first — a kitchen-settings save must only move the KOT,
        // never the customer receipt.
        if (array_key_exists('kot_align_center', $updates)
            && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'receipt_align_center')
            && $company->receipt_align_center === null) {
            $updates['receipt_align_center'] = (bool) ($company->kot_align_center ?? false);
        }
        if ($stylePresent && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'kot_left_margin_mm')) {
            $updates['kot_left_margin_mm'] = max(0, min(30, (int) $request->input('kot_left_margin_mm', 0)));
        }
        // A kitchen-only barcode control must never trigger the legacy full style panel rewrite.
        if ($barcodeOnly
            && !\App\Services\PosFeatureService::moduleRelevant($company, 'barcode')
            && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'kot_show_barcode')) {
            $request->validate(['kot_show_barcode' => 'required|boolean']);
            $updates['kot_show_barcode'] = $request->boolean('kot_show_barcode');
        }
        // Task 767: a kitchen-settings save is an explicit verify — clear the
        // one-time "centering still ON" layout banner stamp (belt & braces:
        // the GET already clears it when the page is opened).
        if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'kot_center_notice_at')) {
            $updates['kot_center_notice_at'] = null;
        }
        $company->update($updates);

        return back()->with('success', 'Kitchen settings updated successfully.');
    }

    /**
     * Parked (recalled) restaurant order ko bill ke saath band karo.
     *
     * ZFC (1 Sep 2026): delivery order ab hold ho sakta hai. Delivery fee ek
     * manual line hai, is liye us cart ki adaigi restaurant ke apne payOrder se
     * nahi balke universal storeInvoice se guzarti hai — aur wahan pehle parked
     * order band karne ka koi raasta nahi tha. Nateeja: bill ban jata, order
     * khula reh jata, aur khula order rozana ka day-close hard-block kar deta.
     *
     * settleWaiterOrder ka bhai hai magar DOOSRE stream ke liye:
     *  - sirf cashier ke apne parked orders (source 'waiter' ko haath nahi lagata
     *    — woh apne sakht assignment guard ke sath usi apne raste se band hota
     *    hai; yahan se guzarna us guard ko chura lena hota).
     *  - claim ATOMIC hai (aik hi UPDATE), is liye do counter aik hi order do
     *    baar band nahi kar sakte; nakami par caller apna poora bill roll back
     *    kar deta hai.
     *  - online-adaigi ka nishan bhi wahin claim par lagta hai, warna race window
     *    mein laga hua nishan chup chaap nazar-andaz ho jata.
     *
     * @return bool false = order pehle hi band/ghaib (caller bill roll back kare)
     */
    public static function settleRecalledOrder(int $companyId, int $orderId, \App\Models\PosTransaction $txn, ?\App\Models\User $user, bool $onlineConfirmed = false): bool
    {
        if (!$user || $orderId <= 0) {
            return false;
        }

        $claim = RestaurantOrder::where('company_id', $companyId)
            ->where('id', $orderId)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->where(function ($w) {
                $w->whereNull('source')->orWhere('source', '!=', 'waiter');
            });

        if (Schema::hasColumn('restaurant_orders', 'held_billing_stream')) {
            $stream = $txn->pra_status === 'pending' ? 'pra' : 'local';
            $claim->where(function ($query) use ($stream) {
                $query->whereNull('held_billing_stream')->orWhere('held_billing_stream', $stream);
            });
        }

        if (!$onlineConfirmed && Schema::hasColumn('restaurant_orders', 'online_payment_awaited_at')) {
            $claim->whereNull('online_payment_awaited_at');
        }

        $fields = [
            'status' => 'completed',
            'pos_transaction_id' => $txn->id,
            'payment_method' => $txn->payment_method,
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('restaurant_orders', 'online_payment_awaited_at')) {
            $fields['online_payment_awaited_at'] = null;
        }

        if (!$claim->update($fields)) {
            return false;
        }

        // Mez khali karo — sirf tab jab us par koi aur zinda order na bacha ho.
        // Ghair-zaroori kaam hai, is liye try/catch: iski nakami se bill ka
        // transaction kabhi roll back na ho (settleWaiterOrder wala hi usool).
        $order = RestaurantOrder::where('company_id', $companyId)->find($orderId);
        if ($order && $order->table_id) {
            try {
                // MEZ KI QATAAR (code review, 1 Sep 2026): pehle mez ki row par
                // taala, phir ginti. Bina taale ke ek doosra counter isi lamhe
                // usi mez par naya hold laga sakta tha — hamari "koi zinda order
                // nahi" ginti us se pehle guzar jati aur hum ZINDA mez ko khali
                // likh dete (mez dobara kisi aur ko de di jati). holdOrder bhi
                // isi row ka taala leta hai, is liye dono ek qataar mein hain.
                RestaurantTable::where('id', $order->table_id)->lockForUpdate()->first();
                $stillActive = RestaurantOrder::where('company_id', $companyId)
                    ->where('table_id', $order->table_id)
                    ->where('id', '!=', $order->id)
                    ->whereIn('status', ['held', 'preparing', 'ready'])
                    ->exists();
                if (!$stillActive) {
                    RestaurantTable::where('id', $order->table_id)
                        ->update(['status' => 'available', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => null]);
                }
            } catch (\Throwable $e) {
                Log::warning('settleRecalledOrder: table-free failed (non-fatal)', [
                    'order_id' => $orderId,
                    'table_id' => $order->table_id,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return true;
    }

    public function kitchenTicket(Request $request, $orderId)
    {
        $companyId = app('currentCompanyId');
        $order = RestaurantOrder::where('company_id', $companyId)
            ->with(['items', 'table', 'creator'])
            ->findOrFail($orderId);

        $company = Company::find($companyId);

        if ($request->boolean('kds_auto') && $order->source === 'waiter'
            && \App\Services\KotPrintService::waiterSnapshotsCover($order)) {
            return response('', 204);
        }

        // Delivery Charges (aur aaindah koi bhi non-kitchen line) KOT par kabhi
        // nahi jati — bawarchi ke liye woh koi dish nahi hai. Chhant-phatak
        // YAHIN, sab kuch hone se PEHLE: agar isay neeche prepareTicket par
        // chhoda jata to yeh row kabhi kot_printed_at stamp na khati aur
        // "hamesha unprinted" ban kar KOT Full Mode ka delta har baar poora
        // ticket dobara chhapwa deta. Column na ho (purana schema) to null →
        // false, yani purana bartao jyon ka tyon.
        \App\Support\PosKitchenLines::pruneOrder($order);
        // Bawarchi ke liye is order par kuch hai hi nahi (sirf delivery fee) —
        // koi parcha nahi. Khali render bhejna matlab agent/browser ke paas ek
        // bemani slip; blank-print guard usay waise bhi phenk deta hai.
        if ($order->items->isEmpty()) {
            return response('', 204);
        }

        // P7 (F6) delta-KOT: ?delta=1 renders ONLY not-yet-printed items (appended
        // rows) so the kitchen never re-fires dishes already on the pass.
        // KOT Full Mode (ZFC feedback, Jul 2026): company opts into COMPLETE
        // tickets — a delta request with new rows prints the WHOLE order (new
        // rows flagged NEW); a delta request with NOTHING new keeps the empty
        // render so the blank-print guard still skips duplicates.
        $delta = $request->query('delta') == '1';
        $fullMode = (bool) ($company->pos_kot_full_mode ?? false);
        $unprinted = $order->items->whereNull('kot_printed_at');
        // Task 753 MISSED-DELTA RECOVERY: ?batch=last — akhri chhapi KOT batch
        // ki rows (+ jo rows ab tak unprinted hain) ko delta-style CLEAN ticket
        // ke tor par dobara render karo. Physical print fail par add-on slip
        // wapas mil jati hai; neeche wala stamp whereNull-guarded hai is liye
        // chhapi hui rows kabhi re-number/re-consume nahi hotin. Batch data hi
        // na ho (legacy rows) to poora ticket render hota hai.
        $batchLast = $request->query('batch') === 'last';

        // Task 1379 — REPRINT permission gate. Hiding the buttons is not a
        // block: a blocked staffer must not get the ticket by pasting the URL,
        // reusing an old tab or firing it from the mobile shell. Only REPRINTS
        // are gated (see KotPrintService::isReprintRender) — a first fire and
        // every delta stay open, and unauthenticated renders (Desktop Agent
        // print jobs, which are gated at enqueue time) pass through untouched.
        // Owner 25 Aug 2026: ab do alag company switch hain. "Aakhri Add-on"
        // (batch=last) sirf naye items ka parcha hai — jaiz rozana ka kaam; poora
        // Re-send DOBARA-PAKNE wali khatarnak cheez hai. Is liye har render apne
        // apne switch se guzarta hai, warna Re-send band karne par Add-on bhi mar
        // jata (aur ulta bhi).
        $kotUser = Auth::guard('pos')->user();
        if ($kotUser
            && \App\Services\KotPrintService::isReprintRender($order, $delta, $batchLast)
            && !($batchLast
                ? \App\Services\PosAccessService::kotLastAddonAllowed($kotUser, $company)
                : \App\Services\PosAccessService::kotReprintAllowed($kotUser, $company))) {
            abort(403, __('pos.kot_reprint_not_allowed'));
        }

        if ($batchLast) {
            $delta = true;
            $maxBatch = (int) $order->items->max('kot_batch_no');
            $ticketItems = $order->items
                ->filter(fn ($i) => $i->kot_printed_at === null || ($maxBatch > 0 && (int) $i->kot_batch_no === $maxBatch))
                ->values();
            if ($ticketItems->isEmpty()) {
                $ticketItems = $order->items;
            }
        } elseif ($delta && $fullMode && $unprinted->isNotEmpty()) {
            $ticketItems = $order->items;
        } else {
            $ticketItems = $delta ? $unprinted->values() : $order->items;
        }
        $newItemIds = ($fullMode && !$batchLast) ? $unprinted->pluck('id') : collect();

        // Counter/Station routing (owner, Jul 2026): optional ?station= filter
        // (numeric id, 0 = main Kitchen). Zero configured stations => legacy
        // raw-category grouping, no filter. Grouping resolved HERE (bulk lookup)
        // — the blade never queries per item.
        $prep = \App\Models\PosStation::prepareTicket($companyId, $ticketItems, $request->query('station'));
        $ticketItems = $prep['items'];
        $grouped = $prep['grouped'];
        $stationLabel = $prep['stationLabel'];

        // Item #6 (owner, Jul 2026): every print BATCH carries a stable "KOT #N".
        // Reprints/plain views show the batch already stamped on the rendered rows.
        $kotBatchNo = $ticketItems->max('kot_batch_no');

        // Stamp on ACTUAL print renders only (auto_print=1) — plain views never
        // consume the delta. Full prints stamp everything they render too, so a
        // later delta covers only genuinely new rows. kot_batch_no is stamped in
        // the SAME update as kot_printed_at (deterministic, reprint-stable —
        // render-time kot_print_count+1 would renumber on races/reprints).
        if ($request->query('auto_print') == '1' && $ticketItems->whereNull('kot_printed_at')->isNotEmpty()) {
            $nextBatch = ((int) \App\Models\RestaurantOrderItem::where('order_id', $order->id)->max('kot_batch_no')) + 1;
            \App\Models\RestaurantOrderItem::whereIn('id', $ticketItems->pluck('id'))
                ->whereNull('kot_printed_at')
                ->update(['kot_printed_at' => now(), 'kot_batch_no' => $nextBatch]);
            $kotBatchNo = $nextBatch;
        }

        return view('pos.restaurant.kitchen-ticket', compact('order', 'company', 'ticketItems', 'delta', 'kotBatchNo', 'grouped', 'stationLabel', 'newItemIds'));
    }

    /**
     * Task 794 — GET /pos/restaurant/orders/{id}/void-ticket
     * VOID / CANCEL slip: items removed (or qty decreased) from a running order
     * AFTER their KOT already fired — the kitchen must STOP making them.
     * void_items = base64(json([{item_type, item_id, item_name, notes, qty}]))
     * built by holdOrder from the leftover carry-pool chunks. Iframe fallback
     * path; the silent Desktop Agent path renders the same view via its
     * kot_void print job (AgentController::printJobContent).
     */
    public function voidTicket(Request $request, $orderId)
    {
        $companyId = app('currentCompanyId');
        $order = RestaurantOrder::where('company_id', $companyId)
            ->with(['table', 'creator'])
            ->findOrFail($orderId);
        $company = Company::find($companyId);

        $voidItems = collect();
        if ($request->query('void_items')) {
            $decoded = json_decode(base64_decode((string) $request->query('void_items'), true) ?: '', true);
            if (is_array($decoded)) {
                $voidItems = collect($decoded);
            }
        }

        return view('pos.restaurant.kitchen-ticket', [
            'order'        => $order,
            'company'      => $company,
            'void'         => true,
            'voidItems'    => $voidItems,
            'ticketItems'  => collect(),
            'grouped'      => collect(),
            'stationLabel' => null,
            'delta'        => false,
            'kotBatchNo'   => null,
            'newItemIds'   => collect(),
        ]);
    }

    /**
     * Delivery KOT from a TRANSACTION (ZFC, 28 Jul 2026): delivery bills saved
     * straight from the cart (provisional rider-khata bills + manual-cart
     * finals) have NO restaurant order, so the order-based KOT never fires and
     * the kitchen gets nothing. Render the SAME kitchen ticket from the
     * transaction's items via an unsaved RestaurantOrder shim. Shared by the
     * HTTP route and the Agent print-job content endpoint.
     */
    public static function renderTransactionKot(int $companyId, int $transactionId): ?string
    {
        $transaction = \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
            ->where('company_id', $companyId)
            ->with(['items', 'creator'])
            ->find($transactionId);
        if (!$transaction || $transaction->items->isEmpty()) {
            return null;
        }
        $company = Company::find($companyId);

        $order = new RestaurantOrder([
            'order_number' => $transaction->invoice_number ?: ('TXN-' . $transaction->id),
            'order_type' => $transaction->order_type ?: 'delivery',
            'customer_name' => $transaction->customer_name ?? null,
        ]);
        $order->created_at = $transaction->created_at;
        $order->kot_print_count = 1; // never a "REPRINT" banner
        $order->priority = false;
        // Aug 2026 (review catch): txn bills DO carry the cashier's bill note
        // (PosTransaction.notes) — map it onto the KOT so promoted delivery
        // tickets print the (multi-line, numbered) notes like order KOTs do.
        $order->kitchen_notes = $transaction->notes ?: null;
        $order->setRelation('table', null);
        $order->setRelation('creator', $transaction->creator);

        // Wahi qaida jo order-KOT par hai: Delivery Charges kitchen ki parchi
        // par nahi chhapti (bill par bilkul rehti hai).
        $ticketItems = \App\Support\PosKitchenLines::only($transaction->items)
            ->map(function ($it) {
            $row = new \App\Models\RestaurantOrderItem([
                'item_type' => $it->item_type,
                'item_id' => $it->item_id,
                'item_name' => $it->item_name,
                'quantity' => $it->quantity,
                'unit_price' => $it->unit_price,
                'fulfillment' => $it->fulfillment, 'line_uid' => $it->line_uid,
                'special_notes' => $it->special_notes,
            ]);
            $row->id = $it->id; // stable keys for the blade loops
            return $row;
        })->values();

        // Same station grouping resolver as order KOTs (no station filter —
        // one full ticket; multi-station splitting stays an order-KOT feature).
        $prep = \App\Models\PosStation::prepareTicket($companyId, $ticketItems, null);

        // Task 777 (ZFC, 16 Aug 2026): when this bill's STREAM number style is
        // 'token' (same predicate as receipts — local = isLocalBill/exempt),
        // the shim KOT prints the bill token big with the serial as small ref,
        // so the kitchen slip matches the receipt's calling number. Both the
        // browser route and the Agent print path go through this render.
        $shimBillToken = \App\Support\PosBillNumberStyle::bigNumber($company, $transaction);

        // "Payment First, Then KOT" v2 (Aug 2026): stamp the txn the first time its
        // kitchen ticket is rendered — the F10 "Send KOT" button and the promote-time
        // auto-KOT both check this so the kitchen never gets the same ticket twice.
        if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'kot_sent_at') && !$transaction->kot_sent_at) {
            PosTransaction::where('id', $transaction->id)->update(['kot_sent_at' => now()]);
        }

        return view('pos.restaurant.kitchen-ticket', [
            'order' => $order,
            'company' => $company,
            'ticketItems' => $prep['items'],
            'grouped' => $prep['grouped'],
            'stationLabel' => $prep['stationLabel'],
            'delta' => false,
            'kotBatchNo' => null,
            'newItemIds' => collect(),
            'shimBillToken' => $shimBillToken,
            'designBill' => $transaction,
        ])->render();
    }

    /** GET /pos/transactions/{id}/kitchen-ticket — iframe/popup KOT for order-less bills. */
    public function transactionKitchenTicket(Request $request, $transactionId)
    {
        $companyId = (int) app('currentCompanyId');

        // Task 1379 — REPRINT gate. renderTransactionKot stamps kot_sent_at on
        // the FIRST render, so an already-stamped bill = reprint. The first
        // send (F10 "Payment First, Then KOT" release) always stays open.
        $kotUser = Auth::guard('pos')->user();
        if ($kotUser) {
            $txn = PosTransaction::withoutGlobalScope('hide_archived')
                ->where('company_id', $companyId)
                ->find((int) $transactionId);
            if (\App\Services\KotPrintService::isTransactionReprint($txn)
                && !\App\Services\PosAccessService::kotReprintAllowed($kotUser)) {
                abort(403, __('pos.kot_reprint_not_allowed'));
            }
        }

        $html = self::renderTransactionKot($companyId, (int) $transactionId);
        abort_if($html === null, 404);

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * Phase 5 — Re-send an existing held order to the kitchen.
     * Increments kot_print_count and refreshes kot_sent_at so the next
     * printed ticket is marked "UPDATED". Does NOT touch items, totals,
     * payment, PRA, or invoice numbers — pure KOT bookkeeping.
     */
    public function resendKitchen($orderId)
    {
        $companyId = app('currentCompanyId');

        // Task 1379 — Re-send IS a reprint by definition (it exists to hand the
        // kitchen the same ticket again), so it is gated unconditionally. Same
        // verdict as the buttons; a hidden button must also be a dead URL.
        $kotUser = Auth::guard('pos')->user();
        if ($kotUser && !\App\Services\PosAccessService::kotReprintAllowed($kotUser)) {
            return response()->json(['success' => false, 'message' => __('pos.kot_reprint_not_allowed')], 403);
        }

        // Atomic single-statement update — protects against lost increments
        // when two cashiers click "Re-send" on the same order at once.
        $affected = RestaurantOrder::where('company_id', $companyId)
            ->where('id', $orderId)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->update([
                'kot_sent_at' => now(),
                'kot_print_count' => DB::raw('COALESCE(kot_print_count, 0) + 1'),
                'updated_at' => now(),
            ]);

        if (!$affected) {
            return response()->json(['success' => false, 'message' => 'Order not found or already completed'], 404);
        }

        $fresh = RestaurantOrder::where('company_id', $companyId)->find($orderId);

        return response()->json([
            'success' => true,
            'order_id' => $fresh->id,
            'kot_print_count' => (int) $fresh->kot_print_count,
            'message' => 'Re-sent to kitchen',
        ]);
    }

    public function checkStock(Request $request)
    {
        $companyId = app('currentCompanyId');
        $productId = $request->get('product_id');

        if (!$productId) {
            return response()->json(['status' => 'unknown']);
        }

        $recipes = ProductRecipe::where('company_id', $companyId)
            ->where('product_id', $productId)
            ->with('ingredient')
            ->get();

        if ($recipes->isEmpty()) {
            return response()->json(['status' => 'available', 'has_recipe' => false]);
        }

        $qty = max(1, (float)$request->get('quantity', 1));
        $status = 'available';
        $details = [];

        foreach ($recipes as $recipe) {
            $ingredient = $recipe->ingredient;
            if (!$ingredient || !$ingredient->is_active) continue;

            $needed = $recipe->quantity_needed * $qty;
            $available = (float)$ingredient->current_stock;

            $itemStatus = 'available';
            if ($available < $needed) {
                $itemStatus = 'out';
                $status = 'out';
            } elseif ($available <= $ingredient->min_stock_level) {
                $itemStatus = 'low';
                if ($status !== 'out') $status = 'low';
            }

            $details[] = [
                'name' => $ingredient->name,
                'needed' => round($needed, 2),
                'available' => round($available, 2),
                'unit' => $ingredient->unit,
                'status' => $itemStatus,
            ];
        }

        return response()->json([
            'status' => $status,
            'has_recipe' => true,
            'details' => $details,
        ]);
    }

    public function customerLookup(Request $request)
    {
        $companyId = app('currentCompanyId');
        $phone = $request->validate(['phone'=>['nullable','string','max:30']])['phone'] ?? '';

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

        $totalOrders = PosTransaction::where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->count();

        $totalSpent = PosTransaction::where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->sum('total_amount');
        $totalSpent += PosCustomerSpend::deletedLocalTotal((int) $companyId, $customer);

        $lastOrder = PosTransaction::where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->orderBy('created_at', 'desc')
            ->first();

        $restaurantOrders = RestaurantOrder::where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->count();

        $totalVisits = $totalOrders + $restaurantOrders;

        return response()->json([
            'found' => true,
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'email' => $customer->email,
                'address' => $customer->address,
            ],
            'stats' => [
                'total_orders' => $totalVisits,
                'total_spent' => round($totalSpent, 2),
                'is_frequent' => $totalVisits >= 5,
                'last_order_date' => $lastOrder ? $lastOrder->created_at->format('M d, Y') : null,
                'last_order_amount' => $lastOrder ? round($lastOrder->total_amount, 2) : null,
            ],
        ]);
    }

    public function refreshProductImage(Request $request, $productId)
    {
        $companyId = app('currentCompanyId');
        $newImage = ProductImageService::refreshImage($productId, $companyId);

        if ($newImage) {
            return response()->json([
                'success' => true,
                'image_url' => asset('storage/products/' . $newImage),
            ]);
        }

        return response()->json(['success' => false, 'message' => 'Could not fetch image']);
    }

    public function topSelling(Request $request)
    {
        $user = auth('pos')->user();
        abort_unless($user && $user->isPosAdmin(), 403);
        $companyId = (int) app('currentCompanyId');
        $today = \App\Services\PosBusinessDay::current($companyId);
        $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'item' => 'nullable|string|max:255',
        ]);
        $from = $request->input('from') ?: $today;
        $to = $request->input('to') ?: $from;
        abort_if(\Carbon\Carbon::parse($from)->gt(\Carbon\Carbon::parse($to))
            || \Carbon\Carbon::parse($from)->diffInDays(\Carbon\Carbon::parse($to)) > 366, 422);
        [$start, $until] = \App\Services\PosBusinessDay::windowFor($companyId, $from, $to);
        $items = \App\Services\RestaurantTopSelling::summary($companyId, $start, $until)->paginate(50)->withQueryString();
        $selectedItem = $request->input('item');
        $lines = $selectedItem === null ? null : \App\Services\RestaurantTopSelling::query($companyId, $start, $until)
            ->where('item_name', $selectedItem)->with('order.posTransaction')
            ->orderByDesc('id')->paginate(50, ['*'], 'details_page')->withQueryString();
        return view('pos.restaurant.top-selling', compact('items', 'lines', 'selectedItem', 'from', 'to'));
    }

    public function dashboard()
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        $user = auth('pos')->user();

        // Hotel / Guest House: restaurant dashboard must not replace Front Desk.
        // Outlet staff without Hotel tick go to the sale engine instead.
        if (\App\Services\HotelShell::isNativeCategory($company)) {
            if (\App\Services\HotelAccessService::canFrontDesk($user)) {
                return redirect()->route('pos.hotel.dashboard');
            }
            if (\App\Services\HotelShell::canOpenRestaurantOutlet($user, $company)) {
                return redirect()->route('pos.hotel.restaurant-outlet');
            }
            if (\App\Services\HotelAccessService::canHousekeeping($user)) {
                return redirect()->route('pos.hotel.housekeeping');
            }
        }

        // Admin/manager/owner ONLY — cashiers (and every other role) are
        // redirected to the sale screen, so the company-wide figures below are
        // never exposed to an isolated cashier (Task 1197): no per-cashier
        // filtering is needed on this dashboard by construction.
        if ($user && !in_array($user->pos_role, ['pos_admin', 'pos_manager'], true) && $user->role !== 'company_admin') {
            return redirect('/pos/invoice/create');
        }

        // Business-day window (ZFC, 2 Aug 2026: dashboard sab Rs 0 dikhata tha
        // aadhi raat ke baad): "aaj" = current BUSINESS day — cutoff (default
        // 06:00) se ab tak. restaurant_orders ka business_date column nahi,
        // is liye time-window se wahi grouping banti hai jo day-close ki hai.
        $bizDate = \App\Services\PosBusinessDay::current($companyId);
        $cutoff = \App\Services\PosBusinessDay::cutoffFor($companyId);
        $today = \Carbon\Carbon::parse($bizDate . ' ' . $cutoff, config('app.timezone'));
        $yesterday = $today->copy()->subDay();

        $todaySales = RestaurantOrder::where('company_id', $companyId)
            ->where('status', 'completed')
            ->where('created_at', '>=', $today)
            ->sum('total_amount');

        $yesterdaySales = RestaurantOrder::where('company_id', $companyId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$yesterday, $today])
            ->sum('total_amount');

        $todayOrders = RestaurantOrder::where('company_id', $companyId)
            ->where('created_at', '>=', $today)
            ->where('status', '!=', 'cancelled')
            ->tap(fn($q)=>app(\App\Services\BranchContextService::class)->applyToQuery($q,'branch_id'))
            ->count();

        $heldCount = RestaurantOrder::where('company_id', $companyId)
            ->where('created_at', '>=', $today)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->count();

        $completedCount = RestaurantOrder::where('company_id', $companyId)
            ->where('created_at', '>=', $today)
            ->where('status', 'completed')
            ->tap(fn ($query) => app(\App\Services\BranchContextService::class)->applyToQuery($query, 'branch_id'))
            ->count();

        // Task 109 (ZFC, 2 Aug 2026): Pending Bills tile — dashboard se hi pata
        // chal jaye ke kitne bills abhi FINAL nahi hue.
        // (a) Provisional delivery bills: pos_transactions triple-filter
        //     (completed + invoice_mode='local' + pra_status='local'), current
        //     BUSINESS day; hide_archived global scope already excludes archived.
        $pendingProvisional = PosTransaction::where('company_id', $companyId)
            ->where('status', 'completed')
            ->where('invoice_mode', 'local')
            ->where('pra_status', 'local')
            ->where('business_date', $bizDate)
            ->count();
        // (b) Open dine-in/held orders: still un-settled regardless of when they
        //     were opened — a table left open from before the cutoff is still pending.
        //     Task 507 diagnosis (11 Aug 2026, ZFC Pizza Point "ghost 1"): a lone
        //     count here with zero provisionals = a genuinely ABANDONED held order
        //     (no paid txn attached), NOT a pay-path bug. It's actionable: the
        //     Tables page lists every open order (even table-less / deleted-table)
        //     and day-close hard-blocks while any remain — so the count always
        //     leads somewhere staff can settle or cancel.
        $openOrdersCount = RestaurantOrder::where('company_id', $companyId)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->count();
        // Task 644 (ZFC video, 13 Aug 2026): EXCEPTION to the note above —
        // TABLELESS waiter ("counter") orders are DELIBERATELY invisible on the
        // Tables page (owner rule 5 Aug 2026: counter orders surface ONLY in the
        // sale screen's incoming-orders bell panel). Lumping them under "Open
        // orders → Tables page" made the tile a DEAD END ("bill khulta hi
        // nahi"). Split them out: the tile shows this slice as its own chip that
        // opens the sale screen with the bell panel auto-opened
        // (?open_incoming=1); claiming stays on the atomic claim path.
        $counterOrdersCount = RestaurantOrder::where('company_id', $companyId)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->where('source', 'waiter')
            ->whereNull('table_id')
            ->count();
        // 25 Aug 2026 (shop video): ab CASHIER bhi takeaway/delivery park karta
        // hai. Un bina-table held orders ka bhi Tables page par koi ghar nahi —
        // apna chip chahiye jo sale screen ka Held window khole (?open_held=1),
        // warna dashboard ki ginti phir se dead-end ban jati hai.
        $heldNoTableCount = RestaurantOrder::where('company_id', $companyId)
            ->whereIn('status', ['held', 'preparing', 'ready'])
            ->where(function ($q) {
                $q->where('source', '!=', 'waiter')->orWhereNull('source');
            })
            ->whereNull('table_id')
            ->count();

        // Task 113 (ZFC, 2 Aug 2026): Cancelled Orders tile — current BUSINESS
        // day's cancelled count, same cutoff window the dashboard's "today"
        // metrics use ($today = bizDate + cutoff).
        // Task 506: genuineCancelled scope — recall-supersede ghosts excluded,
        // same predicate as the Cancelled Orders report.
        // Owner (1 Sep 2026): counted by the order's OWN punch time, not by
        // when cancel was pressed — otherwise last night's order cancelled
        // after this morning's cutoff was counted against today.
        // Both bounds come from the SAME helper the report uses, so the tile and
        // the report can never disagree (an open-ended ">= today" also let a
        // future-dated row into the tile that the report itself excluded).
        [$cxFrom, $cxTo] = \App\Services\PosBusinessDay::windowFor(
            $companyId,
            \Illuminate\Support\Carbon::parse($today)->toDateString(),
            \Illuminate\Support\Carbon::parse($today)->toDateString()
        );
        $cancelledTodayCount = RestaurantOrder::where('company_id', $companyId)
            ->genuineCancelled()
            ->where('created_at', '>=', $cxFrom)
            ->where('created_at', '<', $cxTo)
            ->count();

        $totalTables = RestaurantTable::where('company_id', $companyId)->count();
        $occupiedTables = RestaurantTable::where('company_id', $companyId)->where('status', 'occupied')->count();

        $topProducts = \App\Services\RestaurantTopSelling::summary($companyId, $cxFrom, $cxTo)->limit(8)->get();
        // Full list must use these same order items and the business-day window.
        $topItemsReportUrl = route('pos.restaurant.top-selling');

        // Inventory master switch — when company has inventory_enabled = false,
        // the dashboard low-stock badge/section must stay empty.
        $inventoryOn = (bool)($company->inventory_enabled ?? false);
        $lowStockItems = $inventoryOn
            ? Ingredient::where('company_id', $companyId)
                ->where('is_active', true)
                ->whereColumn('current_stock', '<=', 'min_stock_level')
                ->orderBy('current_stock')
                ->limit(10)
                ->get()
            : collect();

        $recentOrders = RestaurantOrder::where('company_id', $companyId)
            // The dashboard presents the order number and, separately, its
            // finalized invoice.  This must be eager loaded: invoice identity
            // is never inferred from the order id.
            ->with(['items', 'table', 'posTransaction'])
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', $today)
            ->orderBy('created_at', 'desc')
            ->limit(15)
            ->get();

        // 7-din chart: har bar ek BUSINESS day hai (cutoff→cutoff window), taa ke
        // 00:00–cutoff ki sales pichle din ke bar mein aayen — day-close report
        // ke figures se match karein. $bizDate/$cutoff upar set ho chuke hain.
        $salesChartLabels = [];
        $salesChartData = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = \Carbon\Carbon::parse($bizDate, config('app.timezone'))->subDays($i);
            $windowStart = \Carbon\Carbon::parse($day->toDateString() . ' ' . $cutoff, config('app.timezone'));
            $windowEnd = $windowStart->copy()->addDay();
            $salesChartLabels[] = $day->format('D');
            $salesChartData[] = (float) RestaurantOrder::where('company_id', $companyId)
                ->where('status', 'completed')
                ->where('created_at', '>=', $windowStart)
                ->where('created_at', '<', $windowEnd)
                ->sum('total_amount');
        }

        $orderTypeCounts = RestaurantOrder::where('company_id', $companyId)
            ->where('created_at', '>=', $today->copy()->subDays(7))
            ->where('status', 'completed')
            ->select('order_type', DB::raw('count(*) as cnt'))
            ->groupBy('order_type')
            ->pluck('cnt', 'order_type')
            ->toArray();

        if (empty($orderTypeCounts)) {
            $orderTypeCounts = ['dine_in' => 0, 'takeaway' => 0, 'delivery' => 0];
        }

        $peakHour = null;
        $peakData = RestaurantOrder::where('company_id', $companyId)
            ->where('status', 'completed')
            ->where('created_at', '>=', $today)
            ->select(DB::raw(\App\Helpers\DbCompat::extractHour('created_at') . ' as hr'), DB::raw('SUM(total_amount) as total'))
            ->groupBy('hr')
            ->orderByDesc('total')
            ->first();
        if ($peakData && $peakData->total > 0) {
            $h = (int) $peakData->hr;
            $peakHour = date('g:00 A', mktime($h)) . ' - ' . date('g:00 A', mktime($h + 1));
        }

        $todayTax = RestaurantOrder::where('company_id', $companyId)
            ->where('status', 'completed')
            ->where('created_at', '>=', $today)
            ->sum('tax_amount');

        $todayDiscount = RestaurantOrder::where('company_id', $companyId)
            ->where('status', 'completed')
            ->where('created_at', '>=', $today)
            ->sum('discount_amount');

        $todayCost = RestaurantOrder::where('company_id', $companyId)
            ->where('status', 'completed')
            ->where('created_at', '>=', $today)
            ->sum('estimated_cost');
        $todayProfit = $todaySales - $todayCost;

        $allowedStyles = ['default', 'toast', 'lightspeed', 'clover', 'oscar', 'shopify', 'saaf'];
        $dashboardStyle = in_array($company->pos_dashboard_style, $allowedStyles) ? $company->pos_dashboard_style : 'default';
        $isRestaurant = true;
        $isAdmin = in_array($user->pos_role ?? $user->role ?? '', ['pos_admin', 'pos_manager', 'company_admin']);
        $praStatus = (bool) $user?->praReportingEnabled($company);
        $isCashier = ($user->pos_role ?? 'pos_admin') === 'pos_cashier';

        // ─── Kitchen Efficiency (owner, Jul 2026) ─────────────────────────
        // Derived from KDS timestamps (kot_sent → started → ready → cleared),
        // stamped by RestaurantKdsController::kitchenStatus. All averages are
        // null (view shows "—") until the kitchen actually uses the KDS.
        // Carbon 3: diffInMinutes is SIGNED — always pass absolute=true.
        $kdsRows = RestaurantOrder::where('company_id', $companyId)
            ->whereNotNull('kot_sent_at')
            ->where('created_at', '>=', $today->copy()->subDays(7))
            ->get(['id', 'created_at', 'kot_sent_at', 'kitchen_started_at', 'kitchen_ready_at', 'kitchen_cleared_at']);

        $prepPairs = $kdsRows->filter(fn ($o) => $o->kot_sent_at && $o->kitchen_ready_at);
        $todayPrep = $prepPairs->filter(fn ($o) => $o->created_at >= $today)
            ->map(fn ($o) => $o->kot_sent_at->diffInMinutes($o->kitchen_ready_at, true));
        $weekPrep = $prepPairs->map(fn ($o) => $o->kot_sent_at->diffInMinutes($o->kitchen_ready_at, true));
        $todayClear = $kdsRows->filter(fn ($o) => $o->kitchen_ready_at && $o->kitchen_cleared_at && $o->created_at >= $today)
            ->map(fn ($o) => $o->kitchen_ready_at->diffInMinutes($o->kitchen_cleared_at, true));

        $kitchenStats = [
            'avg_prep_today'  => $todayPrep->count() ? round($todayPrep->avg(), 1) : null,
            'avg_prep_week'   => $weekPrep->count() ? round($weekPrep->avg(), 1) : null,
            'avg_clear_today' => $todayClear->count() ? round($todayClear->avg(), 1) : null,
            'cleared_today'   => $kdsRows->filter(fn ($o) => $o->kitchen_cleared_at && $o->kitchen_cleared_at >= $today)->count(),
            'in_kitchen_now'  => RestaurantOrder::where('company_id', $companyId)
                ->whereIn('status', ['held', 'preparing', 'ready'])
                ->whereNotNull('kot_sent_at')
                ->whereNull('kitchen_cleared_at')
                ->count(),
        ];

        // Task 666 parity (14 Aug 2026, Malik Chicken Broast): restaurant-mode
        // dashboard is a SEPARATE page — the "Aaj ka Khaata" card was only on
        // the retail dashboard, so restaurant owners never saw it. Same shared
        // builder + partial as PosController::dashboard.
        // Task 1347 (multi-branch v1): same active-branch predicate the retail
        // dashboard uses — a restaurant with two branches must not read the
        // other branch's takings on its headline cards.
        $dashBranchSvc = app(\App\Services\BranchContextService::class);
        $dashBranch = function ($q) use ($dashBranchSvc) { $dashBranchSvc->applyToQuery($q, 'branch_id'); };

        $todayKhata = \App\Services\PosTodayKhata::build($companyId, $bizDate, $user, null, $dashBranch);

        // Task 988 (owner video, 16 Aug 2026, PIZZA POINT): the Today's Revenue
        // card must show the TOTAL sale — PRA + Local (+ exempt) combined from
        // pos_transactions, i.e. the sum of the ledger figures this user can
        // see (video: card said Rs 80 while the ledger showed Local Rs 410).
        // Scope-aware — no local-stream leak. Chart / profit / order tiles
        // keep the RestaurantOrder-based $todaySales.
        $todayTotalSale = \App\Services\PosTodayKhata::combinedSale($companyId, $user, $bizDate, $bizDate, null, $dashBranch);
        // Yesterday delta compares like-with-like (combined vs combined).
        $yesterdayBizDate = \Carbon\Carbon::parse($bizDate, config('app.timezone'))->subDay()->toDateString();
        $yesterdayTotalSale = \App\Services\PosTodayKhata::combinedSale($companyId, $user, $yesterdayBizDate, $yesterdayBizDate, null, $dashBranch);

        // Task 988: "New Customers" card (replaces Avg. Order — owner voice
        // note): customers added in the current BUSINESS day (window starts at
        // $today = bizDate + cutoff) + this calendar month.
        // hasTable drift guard (PROD schema-drift policy): a schema without
        // pos_customers must still render the dashboard — counts show 0.
        $hasCustomersTable = \Schema::hasTable('pos_customers');
        $newCustomersToday = $hasCustomersTable
            ? PosCustomer::where('company_id', $companyId)
                ->where('created_at', '>=', $today)->count()
            : 0;
        $newCustomersMonth = $hasCustomersTable
            ? PosCustomer::where('company_id', $companyId)
                ->where('created_at', '>=', now()->startOfMonth())->count()
            : 0;

        // Task 1161: "Purane customer khamosh hain" — same shared partial +
        // cached service as the retail dashboard (admin/manager-only card).
        $inactiveRegulars = $isAdmin ? \App\Services\PosRepeatCustomerAlert::listFor($companyId) : collect();

        // Owner (25 Aug 2026, voice note): rider ki pari hui settlement bhi is
        // dashboard par — delivery karne wali shop yahi khol kar baithti hai,
        // aur day-close ki report mein wo tabhi jati hai jab din band karna ho.
        // Wahi service jo retail dashboard parhta hai (cashier gate andar hai).
        $riderPending = \App\Services\PosRiderKhataAlert::pending($companyId, $company);
        // Chip ke liye poora summary (bina-rider delivery cash bhi isi mein).
        $riderChip = \App\Services\PosRiderKhataAlert::summary((int) $companyId, $company);

        $hotelOccupancy = app(\App\Services\HotelStayService::class)->occupancyForViewer(
            auth('pos')->user(),
            $company,
            app(\App\Services\BranchContextService::class)->getActiveBranchId()
        );

        return view('pos.restaurant.dashboard', compact(
            'company', 'todaySales', 'yesterdaySales', 'todayOrders',
            'heldCount', 'completedCount', 'totalTables', 'occupiedTables',
            'topProducts', 'lowStockItems', 'recentOrders',
            'topItemsReportUrl',
            'salesChartLabels', 'salesChartData', 'orderTypeCounts',
            'peakHour', 'todayTax', 'todayDiscount',
            'todayCost', 'todayProfit', 'kitchenStats',
            'dashboardStyle', 'isRestaurant', 'isAdmin', 'praStatus', 'isCashier',
            'pendingProvisional', 'openOrdersCount', 'cancelledTodayCount',
            'counterOrdersCount', 'heldNoTableCount', 'todayKhata',
            'todayTotalSale', 'yesterdayTotalSale', 'newCustomersToday', 'newCustomersMonth',
            'inactiveRegulars', 'riderPending', 'riderChip', 'hotelOccupancy'
        ));
    }

    public function receipt($transactionId)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);

        $transaction = PosTransaction::where('company_id', $companyId)
            ->with(['items', 'payments', 'creator', 'terminal'])
            ->findOrFail($transactionId);

        // Task 1197: per-cashier isolation — an isolated cashier can't render
        // another cashier's receipt via this restaurant reprint path either
        // (parity with PosController::receipt's billingScopeAllowsRow guard).
        abort_unless($transaction->allowedForCashierIsolationOf(auth('pos')->user()), 403);

        // Restaurant POS sale-time + reprint now use the SAME beautiful
        // typewriter-style thermal receipt as the universal Reports flow
        // (pos.receipts.receipt_80mm / receipt_58mm). Single source of truth
        // — a single template change updates both flows. The order/KOT
        // linkage stays separate (KOT prints via pos.restaurant.kitchen-ticket).
        $printerSize = $company->receipt_printer_size ?? '80mm';
        $receiptView = $printerSize === '58mm' ? 'pos.receipts.receipt_58mm' : 'pos.receipts.receipt_80mm';

        return view($receiptView, compact('transaction', 'company'));
    }

    public function verifyManagerPin(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $pin = $request->input('pin');
        if (!$company->manager_override_pin) {
            return response()->json(['success' => false, 'message' => 'Manager PIN not configured'], 400);
        }
        if (password_verify($pin, $company->manager_override_pin)) {
            return response()->json(['success' => true]);
        }
        return response()->json(['success' => false, 'message' => 'Invalid PIN'], 403);
    }

    public function markReceiptPrinted(Request $request, $transactionId)
    {
        $companyId = app('currentCompanyId');
        $txn = PosTransaction::where('company_id', $companyId)->findOrFail($transactionId);
        // Cashier sales isolation (Task 1197): an isolated cashier can't view
        // another cashier's receipt, so they must not be able to mutate its
        // printed/reprint status via a direct POST either.
        abort_unless($txn->allowedForCashierIsolationOf(auth('pos')->user()), 403);
        if ($txn->receipt_printed_at) {
            $txn->increment('reprint_count');
            return response()->json(['success' => true, 'reprint' => true, 'count' => $txn->reprint_count]);
        }
        $txn->update(['receipt_printed_at' => now()]);
        return response()->json(['success' => true, 'reprint' => false]);
    }

    /**
     * Sale-screen customer history (ZFC PIZZA POINT, 31 Aug 2026).
     *
     * Pehle yeh sirf RestaurantOrder parhti thi, is liye counter par kata hua
     * har bill — LOCAL (L-series), reporting-OFF final, aur koi bhi retail sale
     * jo kabhi restaurant order bani hi nahi — grahak ki history se ghayab tha.
     * Owner ko lagta tha "local bill delete ho jate hain"; asal wajah yeh thi ke
     * source hi ghalat table tha (owner wale History PAGE par sab theek dikhta
     * raha, sirf sale screen ka popup adhoora tha).
     *
     * Ab wohi source hai jo owner ke history page ka hai: PosTransaction —
     * customer_id YA phone se milan (walk-in sale par sirf phone hota hai), aur
     * company ki "spend persist" setting ON ho to day-close ke ARCHIVED local
     * bills bhi shamil (warna woh bhi ghayab rehte the).
     *
     * Jawab ki shakl bilkul wohi hai jo pehle thi — sale screen ka modal aur
     * Reorder button bina kisi tabdeeli ke chalte hain.
     */
    public function customerHistory($customerId)
    {
        $companyId = app('currentCompanyId');
        $customer = PosCustomer::where('company_id', $companyId)->findOrFail($customerId);

        $company = Company::find($companyId);
        $persist = (bool) ($company->pos_customer_spend_persist ?? true);

        // Aik hi jagah se milan ka qaida (id YA phone) — dono jagah bilkul
        // barabar rehna chahiye, warna popup aur history page alag alag ginti
        // dikhane lagte hain.
        $match = function ($q) use ($customer) {
            $q->where('customer_id', $customer->id);
            if (\App\Services\PosCustomerPhoneIdentity::uniquelyIdentifies($customer)) {
                $q->orWhere(function ($phoneQuery) use ($customer) {
                        $phoneQuery->whereNull('customer_id')
                            ->where(fn ($legacyPhone) => \App\Services\PosCustomerPhoneIdentity::constrain($legacyPhone, 'customer_phone', $customer->phone, false));
                    });
            }
        };

        $baseQuery = function () use ($companyId, $match, $persist) {
            $q = PosTransaction::where('company_id', $companyId)
                ->where('status', 'completed')
                ->where($match);
            if ($persist) {
                $q->withoutGlobalScope('hide_archived');
            }

            return $q;
        };

        // 'items' eager-loaded: live par lazy-loading STRICT hai.
        $recentOrders = $baseQuery()
            ->with('items')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(function ($t) {
                return [
                    // Modal ki :key aur receipt link — dono transaction id par.
                    'id' => (int) $t->id,
                    'order_number' => $t->invoice_number,
                    'txn_id' => (int) $t->id,
                    'invoice_number' => $t->invoice_number,
                    'total' => (float) $t->total_amount,
                    'date' => $t->created_at->format('M d, g:i A'),
                    'items' => $t->items->map(fn($i) => [
                        'item_id' => $i->item_id,
                        'item_type' => $i->item_type,
                        'name' => $i->item_name,
                        'qty' => (float) $i->quantity,
                        'price' => (float) $i->unit_price,
                    ])->values(),
                ];
            });

        $favorites = PosTransactionItem::whereIn(
            'transaction_id',
            $baseQuery()->select('id')
        )
        // Manual/synthetic lines (delivery charge waghera) "pasandeeda dish"
        // nahi hain — inhen favourites se bahar rakho.
        ->whereIn('item_type', ['product', 'service', 'deal'])
        ->select('item_id', 'item_type', 'item_name', DB::raw('SUM(quantity) as total_qty'), DB::raw('COUNT(*) as order_count'))
        ->groupBy('item_id', 'item_type', 'item_name')
        ->orderByDesc('total_qty')
        ->limit(5)
        ->get();

        $totalOrders = $baseQuery()->count();
        $totalSpent = (float) $baseQuery()->sum('total_amount');
        // Mite hue local bills sirf lifetime kharch mein jurte hain — ginti,
        // average ya "aakhri order" ko nahi chhoote (history page ka wohi qaida).
        $totalSpent += PosCustomerSpend::deletedLocalTotal((int) $companyId, $customer);

        return response()->json([
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'total_orders' => $totalOrders,
            'total_spent' => round((float) $totalSpent, 2),
            'recent_orders' => $recentOrders,
            'favorites' => $favorites->map(fn($f) => ['name' => $f->item_name, 'count' => (int) $f->total_qty]),
        ]);
    }

    public function saveManagerPin(Request $request)
    {
        $companyId = app('currentCompanyId');
        $user = Auth::guard('pos')->user();
        if (!in_array($user->pos_role, ['pos_admin', 'pos_manager'], true) && $user->role !== 'company_admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }
        $request->validate([
            'pin' => 'nullable|digits_between:4,6',
            'cashier_discount_limit' => 'nullable|numeric|min:0|max:100',
            'manager_discount_limit' => 'nullable|numeric|min:0|max:100',
        ]);
        $updates = [];
        if ($request->pin) {
            $updates['manager_override_pin'] = bcrypt($request->pin);
        }
        if ($request->has('cashier_discount_limit')) {
            $updates['cashier_discount_limit'] = $request->cashier_discount_limit;
        }
        if ($request->has('manager_discount_limit')) {
            $updates['manager_discount_limit'] = $request->manager_discount_limit;
        }
        if (!empty($updates)) {
            $oldValues = Company::where('id', $companyId)->first(['cashier_discount_limit', 'manager_discount_limit'])?->toArray();
            Company::where('id', $companyId)->update($updates);
            try {
                $logUpdates = $updates;
                unset($logUpdates['manager_override_pin']);
                if ($request->pin) $logUpdates['pin_changed'] = true;
                AuditLogService::log('settings_updated', 'company', $companyId, $oldValues, $logUpdates, $companyId, $user->id);
            } catch (\Exception $e) {
                Log::warning('Audit log failed: ' . $e->getMessage());
            }
        }
        return response()->json(['success' => true, 'message' => 'Settings saved']);
    }

    // ── Cancelled Orders report (ZFC, 2 Aug 2026) ──────────────────────────
    // Cancel ab soft hai (status='cancelled'), is liye report ban sakti hai.
    // Filters: from/to date (default: aakhri 7 din). Admin/manager only.

    /** Shared query builder + gate for the report page/CSV/PDF. */
    private function cancelledOrdersQuery(Request $request, ?string &$from = null, ?string &$to = null)
    {
        $companyId = app('currentCompanyId');
        // Owner (26 Aug 2026): the page used to open on the last 7 days, so
        // today's screen showed a week's cancellations and the shop could not
        // tell what happened TODAY. It now opens on today; the 7 / 30 day quick
        // buttons (and any explicit range) are one click away.
        // "Today" must be the current BUSINESS day, not the calendar date, or a
        // shop still trading at 02:00 opens this page on an empty tomorrow.
        $todayBiz = \App\Services\PosBusinessDay::current($companyId);
        $from = $request->query('from') ?: $todayBiz;
        $to = $request->query('to') ?: $todayBiz;
        // Guard: swapped/garbage dates → sane defaults
        if (!is_string($from) || !\Illuminate\Support\Carbon::canBeCreatedFromFormat($from, 'Y-m-d') || !\Illuminate\Support\Carbon::hasFormat($from, 'Y-m-d')) $from = $todayBiz;
        if (!is_string($to) || !\Illuminate\Support\Carbon::canBeCreatedFromFormat($to, 'Y-m-d') || !\Illuminate\Support\Carbon::hasFormat($to, 'Y-m-d')) $to = $todayBiz;
        if ($from > $to) { [$from, $to] = [$to, $from]; }

        // Owner (1 Sep 2026): a cancelled order belongs to the business day it
        // was PUNCHED on — NOT the moment someone pressed cancel. Orders rung up
        // on 31 Aug and cancelled during the next morning's day-close were
        // landing on 1 Sep, so this report (and its Rs total) contradicted the
        // day-close and the sale figures it exists to explain.
        // restaurant_orders has no business_date column, so the window is
        // derived from created_at via the one shared helper.
        [$dayStart, $dayEnd] = \App\Services\PosBusinessDay::windowFor($companyId, $from, $to);

        return RestaurantOrder::where('company_id', $companyId)
            // Task 506: sirf asli (human) cancels — recall+re-hold ke
            // system-supersede ghosts is shared scope se bahar rehte hain.
            ->genuineCancelled()
            ->where('created_at', '>=', $dayStart)
            ->where('created_at', '<', $dayEnd)
            ->with(['items', 'table', 'creator', 'canceller'])
            ->orderByDesc('created_at');
    }

    private function cancelledOrdersGate()
    {
        $user = auth('pos')->user();
        if ($user && !in_array($user->pos_role, ['pos_admin', 'pos_manager'], true) && $user->role !== 'company_admin') {
            return redirect('/pos/invoice/create');
        }
        // Strict plan binding (owner, 9 Aug 2026): cancelled-orders & kitchen-waste
        // report is a Pro plan-card promise — restaurant-module gate (Pro+ or trial).
        $company = Company::find(app('currentCompanyId'));
        if (!\App\Services\PosFeatureService::restaurantAllowed($company)) {
            return redirect()->route('pos.billing')->with('error', __('pos.plan_locked_feature'));
        }
        return null;
    }

    public function cancelledOrders(Request $request)
    {
        if ($gate = $this->cancelledOrdersGate()) return $gate;
        $company = Company::find(app('currentCompanyId'));
        $orders = $this->cancelledOrdersQuery($request, $from, $to)->paginate(50)->withQueryString();
        $summary = \App\Services\PosCancellationEvidence::summary($this->cancelledOrdersQuery($request));
        // The quick-range links must be anchored on the current BUSINESS day too,
        // or before the cutoff the "Today" button asks for a different day than
        // the one the page just opened on.
        $todayBiz = \App\Services\PosBusinessDay::current(app('currentCompanyId'));
        return view('pos.cancelled-orders', compact('company', 'orders', 'from', 'to', 'summary', 'todayBiz'));
    }

    public function cancelledOrdersCsv(Request $request)
    {
        if ($gate = $this->cancelledOrdersGate()) return $gate;
        $orders = $this->cancelledOrdersQuery($request, $from, $to)->limit(5000)->get();
        $filename = "cancelled-orders-{$from}-to-{$to}.csv";
        return response()->streamDownload(function () use ($orders) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM (Excel)
            fputcsv($out, ['Order #', 'Order Date/Time', 'Table', 'Order Type', 'Items (made state)', 'Recorded prepared sale value (Rs)', 'Amount (Rs)', 'KOT Sent', 'Punched By', 'Cancelled By', 'Cancelled At', 'Cancellation reason', 'Unknown preparation lines', 'Stage', 'Order ID']);
            foreach ($orders as $o) {
                $items = $o->items->map(fn ($i) => $i->quantity . 'x ' . $i->item_name . ' [' . $i->madeStateLabel() . ']')->implode('; ');
                $waste = $o->items->sum(fn ($i) => $i->preparedSaleValue() ?? 0);
                fputcsv($out, [
                    $o->order_number,
                    optional($o->created_at)->format('Y-m-d H:i'),
                    $o->table?->table_number ? 'T-' . $o->table->table_number : '-',
                    $o->order_type,
                    $items,
                    number_format($waste, 2, '.', ''),
                    (int) round($o->total_amount),
                    $o->kot_sent_at ? 'YES' : 'no',
                    $o->creator?->name ?? '-',
                    $o->canceller?->name ?? 'System',
                    optional($o->cancelled_at ?? $o->updated_at)->format('Y-m-d H:i'),
                    $o->cancellation_reason ?? 'Not recorded',
                    $o->items->filter(fn ($i) => $i->preparedSaleValue() === null)->count(),
                    'Cancelled open order (no sale or refund)',
                    $o->id,
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function cancelledOrdersPdf(Request $request)
    {
        if ($gate = $this->cancelledOrdersGate()) return $gate;
        $company = Company::find(app('currentCompanyId'));
        $orders = $this->cancelledOrdersQuery($request, $from, $to)->limit(2000)->get();
        $summary = \App\Services\PosCancellationEvidence::summary($this->cancelledOrdersQuery($request));
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pos.cancelled-orders-pdf', compact('company', 'orders', 'from', 'to', 'summary'));
        return $pdf->download("cancelled-orders-{$from}-to-{$to}.pdf");
    }
}
