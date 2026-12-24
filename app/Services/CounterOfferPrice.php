<?php
namespace App\Services;

use App\Models\{AgentCoreScopeLease, Company, PosProduct, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/** Only a single non-stock product with no additional discount. */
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

    public static function issue(Company $company, array $offers, array $scope, AgentCoreScopeLease $lease, array $products, array $recipes): array
    {
        $products = array_column($products, null, 'id');
        $terms = self::taxTerms($company);
        foreach ($offers as &$offer) {
            $id = $offer['product_id'];
            $product = $products[$id] ?? null;
            if (!$lease->created_at || !empty($recipes[$id]) || empty($product['is_active']) || !isset($product['is_tax_exempt']) || !empty($product['is_third_schedule'])
                || $offer['unit_price'] <= 0 || $offer['percent'] <= 0 || $offer['percent'] >= 100
                || !in_array('order.settle', $lease->allowed_actions ?? [], true)) continue;
            if (!$product['is_tax_exempt']) {
                if ($terms['basis'] <= 0 || $terms['basis'] > 10000) continue;
                $offer['cash_tax'] = $terms;
            }
            $offer['cash_lease'] = (string) $lease->id;
            $offer['valid_from_ms'] = 1000 * max($lease->created_at->timestamp,
                CarbonImmutable::parse($offer['starts_at'],'UTC')->timestamp);
            $offer['cash_proof'] = self::signature($offer,$scope);
        }
        return $offers;
    }

    public static function verify(Company $company, User $user, array $event): array
    {
        $scope = $event['scope'];
        $sale = $event['payload']['sale'];
        $offer = $sale['counter_offer'];
        if (!is_array($offer) || !is_string($offer['cash_proof'] ?? null)) PosPromotions::stale();
        $signature = $offer['cash_proof'];
        unset($offer['cash_proof']);
        if (!hash_equals(self::signature($offer,$scope),$signature)
            || $offer['cash_lease'] !== (string) ($scope['_office_lease_id'] ?? $scope['_offer_lease_id'] ?? '')
            || $company->inventory_enabled || !PosPromotions::enabled($company)
            || !Schema::hasColumn('pos_transaction_items','promotion_snapshot')
            || !isset($sale['counter_reporting'],$event['occurred_at']) || $sale['payment_method'] !== 'cash'
            || !is_array($sale['items'] ?? null) || count($sale['items']) !== 1
            || !empty($sale['order_type']) || !empty($sale['online_payment_confirmed'])
            || !empty($sale['incoming_order_id']) || !empty($sale['table_id']) || !empty($sale['recalled_order_id'])
            || !empty($sale['order_id']) || !empty($sale['discount_value']) || !empty($sale['staff_discount'])
            || !empty($sale['staff_discount_request_id'])) PosPromotions::stale();
        app(AgentCoreScopeLeaseService::class)->assertRenewable($company,$user,(int)$scope['branch_id'],
            $scope['device_id'],$offer['cash_lease']);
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
        if (!$product || (bool)$product->is_tax_exempt !== $exempt || (!$exempt && $product->is_third_schedule) || (float)$product->price !== (float)$offer['unit_price']
            || (Schema::hasTable('product_recipes') && \DB::table('product_recipes')->where('company_id',$company->id)
                ->where('product_id',$product->id)->where('is_active',true)->exists())) PosPromotions::stale();
        $gross = round($qty*$offer['unit_price'],2);
        $discount = round($gross*$offer['percent']/100,2);
        $net = round($gross-$discount,2);
        $totals = $sale['totals'] ?? [];
        $inclusive = $terms['mode'] !== 'exclusive';
        if (!$exempt && ($totals['tax_inclusive'] ?? null) !== $inclusive) PosPromotions::stale();
        $rate = $terms['basis'] / 100;
        $tax = $exempt ? 0.0 : ($inclusive
            ? PosTaxMath::inclusiveHeader($net, $net, 0, $rate)['tax_amount']
            : round($net*$rate/100));
        $total = $inclusive ? $net : $net+$tax;
        if ($discount<=0 || $net<=0 || $net!==round($net) || (float)($item['line_total'] ?? -1)!==$net
            || (float)($totals['subtotal'] ?? -1)!==$net || (float)($totals['total_amount'] ?? -1)!==$total
            || (float)($totals['tax_amount'] ?? -1)!==$tax || (float)($totals['discount_amount'] ?? -1)!==0.0) PosPromotions::stale();
        return $offer + compact('gross','discount','net');
    }
}
