<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Pricing;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Tax\Model\Config as TaxConfig;

/**
 * Tells whether the shop shows prices with tax and prices a product the way the catalog shows it.
 */
class ShopperPrice
{
    /**
     * @param TaxConfig $taxConfig
     * @param CatalogHelper $catalogHelper
     */
    public function __construct(
        private readonly TaxConfig $taxConfig,
        private readonly CatalogHelper $catalogHelper
    ) {
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function catalogIncludesTax(?int $storeId = null): bool
    {
        return (int) $this->taxConfig->getPriceDisplayType($storeId) !== TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX;
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function cartIncludesTax(?int $storeId = null): bool
    {
        return $this->taxConfig->displayCartPricesInclTax($storeId)
            || $this->taxConfig->displayCartPricesBoth($storeId);
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function ordersIncludeTax(?int $storeId = null): bool
    {
        return $this->taxConfig->displaySalesPricesInclTax($storeId)
            || $this->taxConfig->displaySalesPricesBoth($storeId);
    }

    /**
     * @param Product $product
     * @param float $price
     * @param int|null $storeId
     * @return float
     */
    public function forProduct(Product $product, float $price, ?int $storeId = null): float
    {
        return (float) $this->catalogHelper->getTaxPrice(
            $product,
            $price,
            $this->catalogIncludesTax($storeId),
            null,
            null,
            null,
            $storeId
        );
    }
}
