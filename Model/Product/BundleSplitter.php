<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Product;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Pricing\LineAmounts;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order\Item as OrderItem;

/**
 * Reports a bundle as its component products.
 */
class BundleSplitter
{
    /**
     * @param BundlePriceAllocator $allocator
     * @param ProductCollectionFactory $productCollectionFactory
     * @param Logger $logger
     */
    public function __construct(
        private readonly BundlePriceAllocator $allocator,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param OrderItem $bundle
     * @param bool $withTax
     * @return list<BundleLine>
     */
    public function fromOrderItem(OrderItem $bundle, bool $withTax = false): array
    {
        $components = [];
        foreach ($bundle->getChildrenItems() as $child) {
            /** @var OrderItem $child */
            $amounts      = $this->orderAmounts($child, $withTax);
            $components[] = [
                'productId' => (int) $child->getProductId(),
                'name'      => (string) $child->getName(),
                'qty'       => (float) $child->getQtyOrdered(),
                'row'       => $this->cents($amounts['gross']),
                'discount'  => $this->cents($amounts['gross'] - $amounts['net']),
            ];
        }

        $own = $this->orderAmounts($bundle, $withTax);

        return $this->split(
            $this->cents($own['gross']),
            $this->cents($own['gross'] - $own['net']),
            $components,
            'order ' . (int) $bundle->getOrderId()
        );
    }

    /**
     * @param QuoteItem $bundle
     * @param bool $withTax
     * @return list<BundleLine>
     */
    public function fromQuoteItem(QuoteItem $bundle, bool $withTax = false): array
    {
        $bundleQty  = (float) $bundle->getData('qty');
        $components = [];
        foreach ($bundle->getChildren() as $child) {
            /** @var QuoteItem $child */
            $amounts      = $this->quoteAmounts($child, $withTax);
            $components[] = [
                'productId' => (int) $child->getData('product_id'),
                'name'      => (string) $child->getName(),
                'qty'       => (float) $child->getData('qty') * $bundleQty,
                'row'       => $this->cents($amounts['gross']),
                'discount'  => $this->cents($amounts['gross'] - $amounts['net']),
            ];
        }

        $own = $this->quoteAmounts($bundle, $withTax);

        return $this->split(
            $this->cents($own['gross']),
            $this->cents($own['gross'] - $own['net']),
            $components,
            'quote ' . (int) $bundle->getData('quote_id')
        );
    }

    /**
     * @param int $bundleRow
     * @param int $bundleDiscount
     * @param list<array{productId: int, name: string, qty: float, row: int, discount: int}> $components
     * @param string $reference
     * @return list<BundleLine>
     */
    private function split(int $bundleRow, int $bundleDiscount, array $components, string $reference): array
    {
        if ($components === []) {
            return [];
        }

        $childRows     = array_sum(array_column($components, 'row'));
        $childDiscount = array_sum(array_column($components, 'discount'));
        $fixedPrice    = $childRows === 0;

        $gross  = $bundleRow > 0 ? $bundleRow : $childRows;
        $target = $gross - $bundleDiscount - $childDiscount;

        $prices = $fixedPrice ? $this->catalogPrices(array_column($components, 'productId')) : [];
        $lines  = [];
        foreach ($components as $component) {
            $lines[] = [
                'qty'    => $component['qty'],
                'own'    => $component['row'] - $component['discount'],
                'weight' => (int) round(($prices[$component['productId']] ?? 0) * $component['qty']),
            ];
        }

        $result = $this->allocator->allocate($target, $lines, $fixedPrice);
        if ($result['residual'] !== 0) {
            $this->logger->warning(sprintf(
                'Yespo CDP: bundle in %s is %d cent(s) off the order total -- the leftover does not divide '
                . 'over the component quantities.',
                $reference,
                $result['residual']
            ));
        }

        $out = [];
        foreach ($components as $index => $component) {
            $out[] = new BundleLine(
                $component['productId'],
                $component['name'],
                $component['qty'],
                $result['units'][$index] / 100
            );
        }

        return $out;
    }

    /**
     * @param OrderItem $item
     * @param bool $withTax
     * @return array{gross: float, net: float}
     */
    private function orderAmounts(OrderItem $item, bool $withTax): array
    {
        return LineAmounts::shown(
            (float) $item->getRowTotal(),
            (float) $item->getDiscountAmount(),
            (float) $item->getTaxAmount() + (float) $item->getDiscountTaxCompensationAmount(),
            (float) $item->getRowTotalInclTax(),
            $withTax
        );
    }

    /**
     * @param QuoteItem $item
     * @param bool $withTax
     * @return array{gross: float, net: float}
     */
    private function quoteAmounts(QuoteItem $item, bool $withTax): array
    {
        return LineAmounts::shown(
            (float) $item->getData('row_total'),
            (float) $item->getData('discount_amount'),
            (float) $item->getData('tax_amount') + (float) $item->getData('discount_tax_compensation_amount'),
            (float) $item->getData('row_total_incl_tax'),
            $withTax
        );
    }

    /**
     * @param int[] $productIds
     * @return array<int, int>
     */
    private function catalogPrices(array $productIds): array
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addIdFilter($productIds);
        $collection->addAttributeToSelect('price');

        $prices = [];
        foreach ($collection as $product) {
            $prices[(int) $product->getId()] = $this->cents($product->getData('price'));
        }

        return $prices;
    }

    /**
     * @param mixed $amount
     * @return int
     */
    private function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
