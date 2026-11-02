<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\CatalogInventory\Model\ResourceModel\Stock\StatusFactory as StockStatusFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;

/**
 * Picks the simple variant of a configurable product.
 */
class ConfigurableVariantResolver
{
    /** @var \WeakMap<Product, array<int, Product>> children per product object, loaded once */
    private \WeakMap $variants;

    /**
     * @param StockStatusFactory $stockStatusFactory
     */
    public function __construct(
        private readonly StockStatusFactory $stockStatusFactory
    ) {
        $this->variants = new \WeakMap();
    }

    /**
     * @param Product $product
     * @return bool
     */
    public function isConfigurable(Product $product): bool
    {
        return $product->getTypeId() === Configurable::TYPE_CODE
            && $product->getTypeInstance() instanceof Configurable;
    }

    /**
     * @param Product $product
     * @return array<int, Product>
     */
    public function getVariants(Product $product): array
    {
        if (!$this->isConfigurable($product)) {
            return [];
        }

        if (isset($this->variants[$product])) {
            return $this->variants[$product];
        }

        /** @var Configurable $typeInstance */
        $typeInstance = $product->getTypeInstance();

        $collection = $typeInstance->getUsedProductCollection($product);
        $this->stockStatusFactory->create()->addStockDataToCollection($collection, false);
        $collection->setFlag('has_stock_status_filter', true);
        $collection
            ->addAttributeToSelect(array_merge(
                ['name', 'price', 'special_price', 'special_from_date', 'special_to_date', 'status'],
                array_values($this->getSuperAttributes($product))
            ))
            ->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED])
            ->addFilterByRequiredOptions()
            ->setStoreId($product->getStoreId());

        $variants = [];
        foreach ($collection->getItems() as $child) {
            if ($child instanceof Product) {
                $variants[] = $child;
            }
        }

        return $this->variants[$product] = $variants;
    }

    /**
     * @param Product $product
     * @return array<string, string>
     */
    public function getSuperAttributes(Product $product): array
    {
        if (!$this->isConfigurable($product)) {
            return [];
        }
        /** @var Configurable $typeInstance */
        $typeInstance = $product->getTypeInstance();

        $attributes = [];
        foreach ($typeInstance->getConfigurableAttributes($product) as $attribute) {
            $productAttribute = $attribute->getProductAttribute();
            if ($productAttribute !== null) {
                $attributes[(string) $productAttribute->getId()] = (string) $productAttribute->getAttributeCode();
            }
        }
        return $attributes;
    }

    /**
     * The cheapest salable variant (matches the storefront's "As low as"), else the first one.
     *
     * @param Product $product
     * @return Product|null
     */
    public function getDefaultVariant(Product $product): ?Product
    {
        $variants = $this->getVariants($product);
        $salable  = array_values(array_filter($variants, static fn (Product $variant): bool => $variant->isSalable()));

        $cheapest = null;
        foreach ($salable !== [] ? $salable : $variants as $variant) {
            if ($cheapest === null || (float) $variant->getFinalPrice() < (float) $cheapest->getFinalPrice()) {
                $cheapest = $variant;
            }
        }

        return $cheapest;
    }

    /**
     * @param Product $product
     * @param array<int|string, mixed> $superAttributes
     * @return Product
     */
    public function resolve(Product $product, array $superAttributes = []): Product
    {
        if (!$this->isConfigurable($product)) {
            return $product;
        }

        $attributes = $this->getSuperAttributes($product);
        if ($attributes !== [] && count(array_intersect_key($superAttributes, $attributes)) === count($attributes)) {
            foreach ($this->getVariants($product) as $variant) {
                if ($this->matches($variant, $attributes, $superAttributes)) {
                    return $variant;
                }
            }
        }

        return $this->getDefaultVariant($product) ?? $product;
    }

    /**
     * @param Product $variant
     * @param array<string, string> $attributes
     * @param array<int|string, mixed> $superAttributes
     * @return bool
     */
    private function matches(Product $variant, array $attributes, array $superAttributes): bool
    {
        foreach ($attributes as $attributeId => $code) {
            if ((string) $variant->getData($code) !== (string) $superAttributes[$attributeId]) {
                return false;
            }
        }
        return true;
    }
}
