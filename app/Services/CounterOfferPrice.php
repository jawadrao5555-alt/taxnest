<?php
namespace App\Services;

use App\Models\{AgentCoreEvent, AgentCoreScopeLease, Company, PosProduct, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/** Signed scheduled prices for primary cash sales. */
final class CounterOfferPrice
{
    private static function signature(array $quote, array $scope): string
    {
        $identity = array_map(fn ($k) => (string) ($scope[$k] ?? ''),
            ['company_id','branch_id','device_id','user_id']);
        return hash_hmac('sha256', 'pos.counter.offer.v1|'.AgentCoreEventInboxService::canonicalJson([$identity,$quote]),
            app('encrypter')->getKey());
    }

    private static function taxTerms(Company $company): array
    {
        return [
            'basis' => (int) round(\App\Models\PosTaxRule::getRateForMethod('cash', $company) * 100),
            'mode' => Schema::hasColumn('pos_transactions','tax_inclusive') ? $company->posTaxPricingMode() : 'exclusive',
        ];
    }

    public static function issue(Company $company, array $offers, array $scope, AgentCoreScopeLease $lease, array $products, array $recipes, string $journal, string $day, array $delegates = [], array &$delegated = []): array
    {
        $lots = $company->inventory_enabled ? CounterOfferStock::lots($lease,$journal,$day) : [];
        $office = ($scope['branch_id'] ?? null) === '0';
        if ($lots && ((string)$lease->branch_id !== ($scope['branch_id'] ?? null)
            || (string)$lease->company_id !== (string)$company->id
            || (string)$company->id !== ($scope['company_id'] ?? null)
            || (string)$lease->user_id !== ($scope['user_id'] ?? null)
            || $lease->device_uid !== ($scope['device_id'] ?? null))) PosPromotions::stale();
        if ($lots && $office) {
            AgentCoreHeadOffice::assertEligible($company,User::where('company_id',$company->id)->findOrFail($lease->user_id));
        }
        $held = $lots && $company->restaurant_mode && ($lease->branch_id > 0 || $office)
            && Schema::hasTable('pos_counter_offer_holds')
            && !array_diff(['order.hold','order.line.correct','order.settle'], $lease->allowed_actions ?? [])
            && ($actor = User::where('company_id',$company->id)->find($lease->user_id))
            && $actor->role === 'company_admin' && $actor->is_active
            && PosAccessService::localCoreActionAllowed($actor,$company,'order.line.correct');
        $products = array_column($products, null, 'id');
        $terms = self::taxTerms($company);
        // Plain menu rows are signed only for their reserved lots, never
        // instead of a selected promotion or beyond a scheduled price change.
        $scheduled = array_column($offers, null, 'product_id');
        // Each scheduled quote already ends by the next possible offer
        // start and lease expiry. A regular row can only travel with one.
        $validBefore = $scheduled ? max(array_column($scheduled,'valid_before_ms')) : null;
        foreach ($lots as $id => $lot) {
            if (!$validBefore || isset($scheduled[$id]) || !isset($products[$id]) || $lot->offer_version !== 'regular-v1') continue;
            $offers[] = ['id'=>0,'version'=>'regular-v1','percent'=>0,'product_id'=>(int)$id,
                'unit_price'=>(float)$products[$id]['price'],
                'starts_at'=>CarbonImmutable::parse($lot->created_at)->utc()->format('Y-m-d H:i:s'),
                'valid_before_ms'=>min($lease->expires_at->getTimestampMs(),$validBefore)];
        }
        $primary = [];
        foreach ($offers as $offer) {
            $signer = $scope;
            $assigned = $lots[$offer['product_id']]->delegate_lease_id ?? null;
            if ($assigned === null) {
                $primary[] = $offer;
            } elseif (!$held || !isset($delegates[$assigned])) {
                continue;
            }
            $id = $offer['product_id'];
            $product = $products[$id] ?? null;
            if (!$lease->created_at || (!$company->inventory_enabled && !empty($recipes[$id])) || empty($product['is_active']) || !isset($product['is_tax_exempt']) || !empty($product['is_third_schedule'])
                || $offer['unit_price'] <= 0 || ($offer['percent'] <= 0 && $offer['id'] !== 0) || $offer['percent'] >= 100
                || !in_array('order.settle', $lease->allowed_actions ?? [], true)) continue;
            if ($company->inventory_enabled) {
                $lot = $lots[$id] ?? null;
                if (!$lot || $lot->offer_version !== $offer['version']
                    || (float)$lot->price !== (float)$offer['unit_price'] || (float)$lot->percent !== (float)$offer['percent']) continue;
                $parts = CounterRecipeStock::frozen($lot);
                if ($parts != ($recipes[$id] ?? [])) continue;
                if ($office) $offer['head_office'] = true;
                if ($lot->partial_allowed ?? false) $offer['partial_allowed'] = true;
                if ($parts) $offer['recipe'] = $parts;
                $offer += ['lot'=>(int)$lot->id,'units'=>(int)$lot->units,'journal'=>$journal,'day'=>$day,'stock_mode'=>$terms['mode']];
            }
            if (!$product['is_tax_exempt']) {
                if ($terms['basis'] <= 0 || $terms['basis'] > 10000) continue;
                $offer['cash_tax'] = $terms;
            }
            $offer['cash_lease'] = (string) $lease->id;
            $offer['valid_from_ms'] = 1000 * max($lease->created_at->timestamp,
                CarbonImmutable::parse($offer['starts_at'],'UTC')->timestamp);
            if ($held && !empty($offer['partial_allowed'])
                && trim($product['name'] ?? '') !== '') {
                $offer['valid_from_ms'] = max($offer['valid_from_ms'],
                    CarbonImmutable::parse($lot->created_at)->getTimestampMs());
                $offer['product_name'] = trim($product['name']);
                if ($assigned !== null) {
                    $peer = AgentCoreScopeLease::findOrFail($assigned);
                    $offer['delegate'] = ['primary_user'=>(string)$lease->user_id] + array_diff_key($delegates[$assigned],['name'=>1]);
                    CounterOfferDelegate::assertGrant($company,$offer);
                    $signer['user_id'] = $offer['delegate']['user_id'];
                    $offer['valid_from_ms'] = max($offer['valid_from_ms'],$peer->created_at->getTimestampMs());
                    $offer['valid_before_ms'] = min($offer['valid_before_ms'],$peer->expires_at->getTimestampMs());
                    if ($offer['valid_from_ms'] >= $offer['valid_before_ms']) continue;
                }
                $offer['basket_rule'] = 'allocated-mix-v1';
                $offer['basket_proof'] = self::signature(['basket'=>$offer],$signer);
                // The companion SKU never receives standalone discount authority.
                if ($offer['id'] > 0 && $offer['percent'] > 0) {
                    $offer['held_rule'] = 'allocated-v1';
                    $offer['held_proof'] = self::signature(['held'=>$offer],$signer);
                }
            }
            if ($assigned !== null && !isset($offer['delegate'])) continue;
            $offer['cash_proof'] = self::signature($offer,$signer);
            if ($assigned === null) $primary[array_key_last($primary)] = $offer;
            else $delegated[] = $offer;
        }
        return $primary;
    }

    /** Verify at the signed Hold or edit time, never at a renderer-supplied price timestamp. */
    public static function verifyHeld(Company $company, AgentCoreEvent $event, array $line, string $day): array
    {
        self::checkDelegateHold($event,[$line]);
        $user = self::heldActor($company,$event);
        return self::heldTerms($company,$user,$event->event_scope,$line,$day,$event->occurred_at->toIso8601String());
    }

    public static function verifyBasket(Company $company, AgentCoreEvent $event, array $lines, string $day): array
    {
        $user = self::heldActor($company,$event);
        self::checkDelegateHold($event,$lines);
        return self::basketTerms($company,$user,$event->event_scope,$lines,$day,$event->occurred_at->toIso8601String());
    }

    private static function checkDelegateHold(AgentCoreEvent $event, array $lines): void
    {
        foreach ($lines as $line) {
            $delegate = $line['held_offer']['delegate'] ?? null;
            if ($delegate !== null && (($event->payload['command_type'] ?? '') !== 'order.hold'
                || ($delegate['drawer'] ?? null) !== (string)($event->payload['data']['order_snapshot']['terminal_id'] ?? ''))) {
                PosPromotions::stale();
            }
        }
    }

    private static function heldActor(Company $company, AgentCoreEvent $event): User
    {
        $scope = (array)$event->event_scope;
        if (!$event->occurred_at || !in_array($event->payload['command_type'] ?? '', ['order.hold','order.line.correct'], true)
            || ($scope['device_id'] ?? null) !== $event->device_uid) PosPromotions::stale();
        app(AgentCoreScopeLeaseService::class)->assertStored($company,$event);
        $user = User::where('company_id',$company->id)->find($scope['user_id'] ?? 0);
        if (!$user) PosPromotions::stale();
        return $user;
    }

    private static function basketTerms(Company $company, User $user, array $scope, array $lines, string $day, string $at): array
    {
        if (!array_is_list($lines) || count($lines)<2 || count($lines)>200) PosPromotions::stale();
        $grants = $ids = $products = $lots = [];
        $terms = self::taxTerms($company);
        foreach ($lines as $line) {
            if (!is_array($line) || !is_string($line['line_id'] ?? null) || trim($line['line_id']) === ''
                || isset($ids[$line['line_id']]) || !empty($line['promotion_quote']) || !empty($line['promotion_snapshot'])
                || !empty($line['_manual']) || !empty($line['item_discount_value'])) PosPromotions::stale();
            $grant = self::heldTerms($company,$user,$scope,$line,$day,$at,true);
            if (isset($products[$grant['product_id']]) || isset($lots[$grant['lot']])
                || ($grants && ($grant['journal'] !== $grants[0]['journal'] || $grant['cash_lease'] !== $grants[0]['cash_lease']))
                || (isset($line['item_id']) && (string)$line['item_id'] !== (string)$grant['product_id'])) PosPromotions::stale();
            $ids[$line['line_id']] = $products[$grant['product_id']] = $lots[$grant['lot']] = true;
            $grants[] = $grant + ['line_id'=>$line['line_id']];
        }
        return ['grants'=>$grants,'cash_lease'=>$grants[0]['cash_lease'],'stock_mode'=>$terms['mode'],
            'authorized_at'=>$at] + self::stockHeader($grants,$terms);
    }

    private static function heldTerms(Company $company, User $user, array $scope, array $line, string $day, string $at, bool $basket = false): array
    {
        $q = $line['held_offer'] ?? null;
        $qty = $line['quantity'] ?? 0;
        if (!is_array($q)) PosPromotions::stale();
        if ($basket) {
            $unsigned = array_diff_key($q,['basket_proof'=>1,'held_proof'=>1,'held_rule'=>1,'cash_proof'=>1]);
            if (($q['basket_rule'] ?? '') !== 'allocated-mix-v1' || !is_string($q['basket_proof'] ?? null)
                || !hash_equals(self::signature(['basket'=>$unsigned],$scope),$q['basket_proof'])) PosPromotions::stale();
        } elseif (($q['held_rule'] ?? '') !== 'allocated-v1' || !is_string($q['held_proof'] ?? null)
            || !hash_equals(self::signature(['held'=>array_diff_key($q,['held_proof'=>1,'cash_proof'=>1])],$scope),$q['held_proof'])
            || $q['percent'] <= 0) PosPromotions::stale();
        $delegate = $q['delegate'] ?? null;
        if ($delegate !== null) {
            if (($delegate['user_id'] ?? null) !== (string)$user->id) PosPromotions::stale();
            CounterOfferDelegate::assertGrant($company,$q);
        } elseif ($user->role !== 'company_admin' || !PosAccessService::localCoreActionAllowed($user,$company,'order.line.correct')) {
            PosPromotions::stale();
        }
        if (!$company->restaurant_mode || !$company->inventory_enabled || !$user->is_active
            || !Schema::hasTable('pos_counter_offer_holds') || !isset($scope['branch_id'])
            || ($q['partial_allowed'] ?? false) !== true || $q['day'] !== $day
            || ($delegate['lease_id'] ?? $q['cash_lease']) !== (string)($scope['_lease_id'] ?? '') || !is_int($qty) || $qty < 1 || $qty > $q['units']
            || ($line['item_type'] ?? null) !== 'product' || ($line['name'] ?? null) !== $q['product_name']
            || ($line['unit_price_cents'] ?? null) !== (int)round($q['unit_price']*100)
            || (string)($line['product_id'] ?? '') !== (string)$q['product_id']
            || !empty($line['skip_kitchen']) || !empty($line['deal_snapshot']) || !empty($line['direct_consumption_snapshot'])
            || !empty($line['item_discount']['value']) || !empty($line['item_discount']['amount_cents'])
            || ($line['has_recipe'] ?? null) !== !empty($q['recipe'])
            || AgentCoreEventInboxService::canonicalJson($line['recipe_snapshot'] ?? []) !== AgentCoreEventInboxService::canonicalJson($q['recipe'] ?? [])) PosPromotions::stale();
        $terms = self::taxTerms($company);
        $inclusive = $terms['mode'] !== 'exclusive';
        $basis = $q['cash_tax']['basis'] ?? 0;
        $facts = $line['tax_snapshot'] ?? [];
        if ($q['stock_mode'] !== $terms['mode'] || ($facts['exempt'] ?? null) !== !isset($q['cash_tax'])
            || ($facts['rate_basis_points'] ?? null) !== $basis || !empty($facts['third_schedule'])
            || ($facts['inclusive'] ?? null) !== $inclusive
            || ($facts['menu_rate_basis_points'] ?? null) !== ($terms['mode']==='inclusive_card_save' && $basis ? $basis : null)) PosPromotions::stale();

        $gross = round($q['unit_price']*$qty,2);
        $net = round($gross-round($gross*$q['percent']/100,2),2);
        // Share the normal price/recipe/tax checks, without trusting a client
        // to present a held grant on the immediate-sale endpoint.
        $scope['_offer_lease_id'] = $scope['_lease_id'];
        $validated = self::verifyPrice($company,$user,['scope'=>$scope,'occurred_at'=>$at,'payload'=>['sale'=>[
            'counter_offer'=>$q,'counter_reporting'=>$user->praReportingEnabled($company),'payment_method'=>'cash',
            'items'=>[['type'=>'product','item_id'=>$q['product_id'],'quantity'=>$qty,
                'unit_price'=>$q['unit_price'],'line_total'=>$net,'is_tax_exempt'=>!isset($q['cash_tax'])]],
        ]]],true,true);
        if ($basket) return $q + $validated + ['quantity'=>$qty,'authorized_at'=>$at];
        $tax = $inclusive ? PosTaxMath::inclusiveHeader($net,$net,0,$basis/100)['tax_amount'] : round($net*$basis/10000);
        $total = $inclusive ? $net : $net+$tax;
        return $q + $validated + ['quantity'=>$qty,'tax'=>$tax,'total'=>$total,'authorized_at'=>$at];
    }

    /** Only the restaurant projector passes the persisted, verified grant.
     * The hold totals show a gross line and its discount. Invoice persistence
     * stores the promotion on the net line, without a second bill discount. */
    public static function heldCash(Company $company, User $user, array $scope, array &$sale, array $approved): array
    {
        $basket = isset($approved['grants']);
        if (!is_array($sale['items'] ?? null) || !$sale['items'] || (!$basket && count($sale['items']) !== 1)
            || empty($sale['order_id']) || ($sale['payment_method'] ?? '') !== 'cash'
            || ($sale['payment']['method'] ?? '') !== 'cash' || !isset($sale['counter_reporting'])
            || ($sale['order_type'] ?? null) !== 'takeaway' || !empty($sale['table_id']) || !empty($sale['online_payment_confirmed'])
            || !empty($sale['customer_credit']) || !empty($sale['provisional']) || !empty($sale['staff_discount'])
            || !empty($sale['incoming_order_id']) || !empty($sale['recalled_order_id']) || !empty($sale['staff_discount_request_id'])
            || !empty($sale['counter_offer']) || !is_string($approved['authorized_at'] ?? null)) PosPromotions::stale();
        $verified = $basket
            ? self::basketTerms($company,$user,$scope,$sale['items'],$sale['business_date'] ?? '',$approved['authorized_at'])
            : self::heldTerms($company,$user,$scope,$sale['items'][0],$sale['business_date'] ?? '',$approved['authorized_at']);
        if (AgentCoreEventInboxService::canonicalJson($verified) !== AgentCoreEventInboxService::canonicalJson($approved)
            || ($sale['totals']['tax_inclusive'] ?? null) !== ($verified['stock_mode'] !== 'exclusive')
            || !is_numeric($sale['cash_received'] ?? null) || (float)$sale['cash_received'] < $verified['total']
            || (isset($sale['payment']['cash_received_cents']) && $sale['payment']['cash_received_cents'] !== (int)round($sale['cash_received']*100))
            || !in_array((float)($sale['discount_value'] ?? 0), [0.0,(float)$verified['discount']],true)) PosPromotions::stale();
        foreach (['subtotal'=>'gross','tax'=>'tax','discount'=>'discount','total'=>'total'] as $key=>$term) {
            $amount = $key === 'subtotal' ? $key : $key.'_amount';
            if (($sale['totals'][$key.'_cents'] ?? null) !== (int)round($verified[$term]*100)
                || (float)($sale['totals'][$amount] ?? -1) !== (float)$verified[$term]) PosPromotions::stale();
        }
        $lots = $basket ? $verified['grants'] : [$verified];
        foreach ($lots as $i=>$lot) {
            $line = $sale['items'][$i];
            if (!empty($line['item_discount_value']) || !empty($line['promotion_quote']) || !empty($line['_manual'])
                || ($line['type'] ?? null) !== 'product' || (string)($line['item_id'] ?? '') !== (string)$lot['product_id']
                || (float)($line['unit_price'] ?? -1) !== (float)$lot['unit_price']
                || (float)($line['line_total'] ?? -1) !== (float)$lot['gross']
                || ($line['is_tax_exempt'] ?? null) !== !isset($lot['cash_tax'])) PosPromotions::stale();
            unset($lots[$i]['cash_proof'],$lots[$i]['held_proof'],$lots[$i]['basket_proof']);
        }
        foreach ($lots as $i=>$lot) $sale['items'][$i]['line_total'] = $lot['net'];
        $sale['totals']['subtotal'] = $verified['net'];
        $sale['totals']['subtotal_cents'] = (int)round($verified['net']*100);
        $sale['discount_value'] = $sale['totals']['discount_amount'] = $sale['totals']['discount_cents'] = 0;
        if (!$basket) return $lots[0];
        $verified['grants'] = $lots;
        return $verified;
    }

    public static function verifyStock(Company $company, User $user, array $event): array
    {
        $sale = $event['payload']['sale'];
        $quotes = $sale['counter_offer'];
        $terms = self::taxTerms($company);
        $inclusive = $terms['mode'] !== 'exclusive';
        if (!$company->inventory_enabled || ($sale['totals']['tax_inclusive'] ?? null) !== $inclusive || !is_array($quotes) || !array_is_list($quotes) || !$quotes ||
            !is_array($sale['items'] ?? null) || count($quotes) !== count($sale['items']) || count($quotes)>200) PosPromotions::stale();
        $verified = [];
        foreach ($quotes as $index => $quote) {
            $line = $sale['items'][$index] ?? null;
            if (!is_array($line) || !is_array($quote) || !isset($quote['lot'],$quote['units'],$quote['day'])
                || $quote['day'] !== ($sale['business_date'] ?? null) || ($line['quantity'] ?? 0) > $quote['units']
                || (($quote['partial_allowed'] ?? false) !== true && ($line['quantity'] ?? null) !== $quote['units'])
                || ($quote['stock_mode'] ?? 'exclusive') !== $terms['mode']
                || ($line['tax_snapshot']['exempt'] ?? null) !== !isset($quote['cash_tax'])
                || ($line['tax_snapshot']['rate_basis_points'] ?? null) !== ($quote['cash_tax']['basis'] ?? 0)
                || ($line['tax_snapshot']['inclusive'] ?? null) !== $inclusive
                || !empty($line['tax_snapshot']['third_schedule'])
                || ($line['tax_snapshot']['menu_rate_basis_points'] ?? null) !==
                    ($terms['mode']==='inclusive_card_save' && isset($quote['cash_tax']) ? $terms['basis'] : null)
                || ($line['has_recipe'] ?? null) !== !empty($quote['recipe']) || ($line['recipe_snapshot'] ?? null) !== ($quote['recipe'] ?? [])) PosPromotions::stale();
            $part = $event;
            $part['payload']['sale']['counter_offer'] = $quote;
            $part['payload']['sale']['items'] = [$line];
            $offer = self::verify($company,$user,$part,true);
            if (isset($verified[$offer['product_id']])) PosPromotions::stale();
            $verified[$offer['product_id']] = $offer;
        }
        $header = self::stockHeader($verified,$terms);
        foreach (['subtotal'=>$header['net'],'total_amount'=>$header['total'],'tax_amount'=>$header['tax'],'discount_amount'=>0] as $key=>$value) {
            if (!is_numeric($sale['totals'][$key] ?? null) || (float)$sale['totals'][$key] !== (float)$value) PosPromotions::stale();
        }
        return array_values($verified);
    }

    private static function stockHeader(array $grants, array $terms): array
    {
        $gross = round(array_sum(array_column($grants,'gross')),2);
        $discount = round(array_sum(array_column($grants,'discount')),2);
        if ($discount <= 0) PosPromotions::stale();
        $subtotal = $taxable = 0;
        foreach ($grants as $grant) {
            $subtotal += $grant['net'];
            if (isset($grant['cash_tax'])) $taxable += $grant['net'];
        }
        $inclusive = $terms['mode'] !== 'exclusive';
        // Compute once on the taxable net basket. Rounding individual lines
        // would diverge from the cash invoice and its Day Close split.
        $rate = $terms['basis']/100;
        $tax = $inclusive ? PosTaxMath::inclusiveHeader($subtotal,$taxable,0,$rate)['tax_amount']
            : round($taxable*$rate/100);
        $total = $inclusive ? $subtotal : $subtotal+$tax;
        return ['net'=>$subtotal] + compact('gross','discount','tax','total');
    }

    public static function verify(Company $company, User $user, array $event, bool $stock = false): array
    {
        return self::verifyPrice($company,$user,$event,$stock,false);
    }

    private static function verifyPrice(Company $company, User $user, array $event, bool $stock, bool $held): array
    {
        $scope = $event['scope'];
        $sale = $event['payload']['sale'];
        $offer = $sale['counter_offer'];
        if (!is_array($offer) || !is_string($offer['cash_proof'] ?? null)) PosPromotions::stale();
        if ($stock && (($scope['branch_id'] ?? null) === '0') !== (($offer['head_office'] ?? null) === true)) PosPromotions::stale();
        if ($stock && ($scope['branch_id'] ?? null) === '0') {
            AgentCoreHeadOffice::assertEligible($company,$user);
        }
        if (isset($offer['delegate']) && (!$held || !$stock)) PosPromotions::stale();
        $lease = $offer['delegate']['lease_id'] ?? $offer['cash_lease'] ?? '';
        $signature = $offer['cash_proof'];
        unset($offer['cash_proof']);
        if (!hash_equals(self::signature($offer,$scope),$signature)
            || $lease !== (string) ($scope['_office_lease_id'] ?? $scope['_offer_lease_id'] ?? '')
            || (bool)$company->inventory_enabled !== $stock || isset($offer['lot']) !== $stock || !PosPromotions::enabled($company)
            || !Schema::hasColumn('pos_transaction_items','promotion_snapshot')
            || !isset($sale['counter_reporting'],$event['occurred_at']) || $sale['payment_method'] !== 'cash'
            || !is_array($sale['items'] ?? null) || count($sale['items']) !== 1
            || !empty($sale['order_type']) || !empty($sale['online_payment_confirmed'])
            || !empty($sale['incoming_order_id']) || !empty($sale['table_id']) || !empty($sale['recalled_order_id'])
            || !empty($sale['order_id']) || !empty($sale['discount_value']) || !empty($sale['staff_discount'])
            || !empty($sale['staff_discount_request_id'])) PosPromotions::stale();
        app(AgentCoreScopeLeaseService::class)->assertRenewable($company,$user,(int)$scope['branch_id'],
            $scope['device_id'],$lease);
        $at = CarbonImmutable::parse($event['occurred_at'])->getTimestampMs();
        $item = $sale['items'][0] ?? [];
        $qty = $item['quantity'] ?? null;
        // Existing receipts without signed tax terms must remain exempt only.
        $exempt = !isset($offer['cash_tax']);
        $terms = self::taxTerms($company);
        if (!$exempt && (($offer['cash_tax']['basis'] ?? null) !== $terms['basis']
            || ($offer['cash_tax']['mode'] ?? null) !== $terms['mode'])) PosPromotions::stale();
        if ($at < $offer['valid_from_ms'] || $at >= $offer['valid_before_ms'] || $at > now()->getTimestampMs()+30000
            || !is_array($item) || ($item['type'] ?? null) !== 'product' || !empty($item['_manual']) || ($item['is_tax_exempt'] ?? null) !== $exempt
            || !empty($item['item_discount_value']) || !empty($item['promotion_quote'])
            || (int) ($item['item_id'] ?? 0) !== $offer['product_id'] || !is_int($qty) || $qty<1 || $qty>9999
            || (float) ($item['unit_price'] ?? -1) !== (float)$offer['unit_price']) PosPromotions::stale();
        $product = PosProduct::where('company_id',$company->id)->where('is_active',true)->find($offer['product_id']);
        if (!$product || ($stock && $product->branch_id && (int)$product->branch_id !== (int)$scope['branch_id'])
            || (bool)$product->is_tax_exempt !== $exempt || (($stock || !$exempt) && $product->is_third_schedule) || (float)$product->price !== (float)$offer['unit_price']
            || (Schema::hasTable('product_recipes') && CounterRecipeStock::current($company->id,$product->id) != ($offer['recipe'] ?? []))) PosPromotions::stale();
        $gross = round($qty*$offer['unit_price'],2);
        $discount = round($gross*$offer['percent']/100,2);
        $net = round($gross-$discount,2);
        $regular = $stock && $offer['id'] === 0 && $offer['version'] === 'regular-v1' && $offer['percent'] == 0;
        if ((!$regular && $discount<=0) || $net<=0 || $net!==round($net)
            || (float)($item['line_total'] ?? -1)!==$net) PosPromotions::stale();
        if ($stock) return $offer + compact('gross','discount','net');
        $totals = $sale['totals'] ?? [];
        $inclusive = $terms['mode'] !== 'exclusive';
        if (!$exempt && ($totals['tax_inclusive'] ?? null) !== $inclusive) PosPromotions::stale();
        $rate = $terms['basis'] / 100;
        $tax = $exempt ? 0.0 : ($inclusive
            ? PosTaxMath::inclusiveHeader($net, $net, 0, $rate)['tax_amount']
            : round($net*$rate/100));
        $total = $inclusive ? $net : $net+$tax;
        if ((float)($totals['subtotal'] ?? -1)!==$net || (float)($totals['total_amount'] ?? -1)!==$total
            || (float)($totals['tax_amount'] ?? -1)!==$tax || (float)($totals['discount_amount'] ?? -1)!==0.0) PosPromotions::stale();
        return $offer + compact('gross','discount','net');
    }
}
