<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Product;

use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order\Item as OrderItem;

/**
 * Resolves the product key sent to Yespo.
 */
class ProductKeyResolver
{
    private const TYPE_CONFIGURABLE = 'configurable';

    /**
     * @param OrderItem $item
     * @return string
     */
    public function resolveFromOrderItem(OrderItem $item): string
    {
        $parentId = (int) $item->getProductId();
        if ((string) $item->getProductType() !== self::TYPE_CONFIGURABLE) {
            return (string) $parentId;
        }

        $children = $item->getChildrenItems();
        $child    = $children === [] ? null : reset($children);

        return (string) ($child instanceof OrderItem ? (int) $child->getProductId() : $parentId);
    }

    /**
     * @param QuoteItem $item
     * @return string
     */
    public function resolveFromQuoteItem(QuoteItem $item): string
    {
        if ((string) $item->getProductType() === self::TYPE_CONFIGURABLE) {
            $children = $item->getChildren();
            $child    = $children === [] ? null : reset($children);
            if ($child instanceof QuoteItem) {
                return $this->itemProductKey($child);
            }
        }

        return $this->itemProductKey($item);
    }

    /**
     * @param QuoteItem $item
     * @return string
     */
    private function itemProductKey(QuoteItem $item): string
    {
        $productId = (string) $item->getData('product_id');
        return $productId !== '' && $productId !== '0' ? $productId : (string) $item->getData('sku');
    }
}
