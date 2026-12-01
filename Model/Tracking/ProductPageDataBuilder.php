<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Model\Product\ConfigurableVariantResolver;
use Magento\Catalog\Model\Product;

/**
 * Builds the ProductPage event data.
 */
class ProductPageDataBuilder
{
    /**
     * @param ConfigurableVariantResolver $variantResolver
     * @param TrackingPriceFormatter $priceFormatter
     * @param ShopperPrice $shopperPrice
     */
    public function __construct(
        private readonly ConfigurableVariantResolver $variantResolver,
        private readonly TrackingPriceFormatter $priceFormatter,
        private readonly ShopperPrice $shopperPrice
    ) {
    }

    /**
     * @param Product $product
     * @return array{productKey: string, price: string, isInStock: int, parentId?: string, variants?: list<array{productKey: string, price: string, isInStock: int, attributes: array<string, string>}>}
     */
    public function build(Product $product): array
    {
        $data = $this->describe($this->variantResolver->resolve($product));

        $attributes = $this->variantResolver->getSuperAttributes($product);
        if ($attributes === []) {
            return $data;
        }

        $variants = [];
        foreach ($this->variantResolver->getVariants($product) as $variant) {
            $values = [];
            foreach ($attributes as $attributeId => $code) {
                $values[$attributeId] = (string) $variant->getData($code);
            }
            $variants[] = $this->describe($variant) + ['attributes' => $values];
        }
        $data['parentId'] = (string) $product->getId();
        $data['variants'] = $variants;

        return $data;
    }

    /**
     * @param Product $product
     * @return array{productKey: string, price: string, isInStock: int}
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function describe(Product $product): array
    {
        return [
            'productKey' => (string) $product->getId(),
            'price'      => $this->priceFormatter->format($this->shopperPrice->forProduct($product, (float) $product->getFinalPrice())),
            'isInStock'  => $product->isSalable() ? 1 : 0,
        ];
    }
}
