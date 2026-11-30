<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Yespo\Cdp\Model\Pricing\LineAmounts;
use Magento\Sales\Model\Order\Item as OrderItem;

/**
 * Unit price of an order line net of its discounts, shared by order sync and the PurchasedItems event.
 */
class OrderItemNetPrice
{
    /**
     * @param OrderItem $item
     * @param bool $withTax
     * @return float
     */
    public static function unitPrice(OrderItem $item, bool $withTax = false): float
    {
        $price = (float) $item->getPrice();
        $qty   = (float) $item->getQtyOrdered();
        if ($qty <= 0.0) {
            return $price;
        }

        $amounts = LineAmounts::shown(
            $item->getRowTotal() !== null ? (float) $item->getRowTotal() : $price * $qty,
            (float) $item->getDiscountAmount(),
            (float) $item->getTaxAmount() + (float) $item->getDiscountTaxCompensationAmount(),
            (float) $item->getRowTotalInclTax(),
            $withTax
        );

        return round($amounts['net'] / $qty, 2);
    }
}
