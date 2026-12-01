<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Pricing;

/**
 * Amounts of an order or cart line the way the shopper sees them: with or without tax.
 */
class LineAmounts
{
    /**
     * @param float $rowTotal
     * @param float $discount
     * @param float $tax
     * @param float $rowInclTax
     * @param bool $withTax
     * @return array{gross: float, net: float}
     */
    public static function shown(float $rowTotal, float $discount, float $tax, float $rowInclTax, bool $withTax): array
    {
        $discount = abs($discount);
        if (!$withTax) {
            return ['gross' => $rowTotal, 'net' => max(0.0, $rowTotal - $discount)];
        }

        $net   = max(0.0, $rowTotal + $tax - $discount);
        $gross = $rowInclTax > 0.0 ? $rowInclTax : $rowTotal + $tax;

        return ['gross' => max($gross, $net), 'net' => $net];
    }
}
