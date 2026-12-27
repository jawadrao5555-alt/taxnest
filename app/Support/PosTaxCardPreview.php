<?php

namespace App\Support;

use App\Services\PosTaxMath;

final class PosTaxCardPreview
{
    /** One fully taxable example before discounts, payments and fees. */
    public static function total(float $price, string $mode, float $cashRate, float $rate): float
    {
        if ($mode === 'exclusive') {
            return round($price + round($price * $rate / 100));
        }

        $menuRate = $mode === 'inclusive_card_save' ? $cashRate : null;

        return PosTaxMath::inclusiveHeader($price, $price, 0, $rate, $menuRate)['total_amount'];
    }
}
