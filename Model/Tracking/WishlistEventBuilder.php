<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Magento\Catalog\Model\Product;

/**
 * Builds the AddToWishlist event.
 */
class WishlistEventBuilder extends EventBuilderBase
{
    /**
     * @param Config $config
     * @param TrackingPriceFormatter $priceFormatter
     * @param ShopperPrice $shopperPrice
     */
    public function __construct(
        private readonly Config $config,
        private readonly TrackingPriceFormatter $priceFormatter,
        private readonly ShopperPrice $shopperPrice
    ) {
    }

    /**
     * @param Product $product
     * @param int $storeId
     * @param array<string, string> $identity
     * @param string|null $scCookie
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function build(Product $product, int $storeId, array $identity = [], ?string $scCookie = null): array
    {
        $siteId = $this->config->getSiteId($storeId);

        return [
            'GeneralInfo'    => $this->buildGeneralInfo('AddToWishlist', $siteId, $identity, $scCookie),
            'AddToWishlist'  => [
                'Product' => [
                    'productKey' => (string) $product->getId(),
                    'price'      => $this->priceFormatter->format(
                        $this->shopperPrice->forProduct($product, (float) $product->getFinalPrice(), $storeId),
                        $storeId
                    ),
                    'isInStock'  => $product->isSalable() ? 1 : 0,
                ],
            ],
        ];
    }
}
