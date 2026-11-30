<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Product;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Product\BundlePriceAllocator;
use Yespo\Cdp\Model\Product\BundleSplitter;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BundleSplitterTest extends TestCase
{
    private Logger&MockObject $logger;

    /** @var array<int, float> catalog prices by product id */
    private array $catalogPrices = [];

    private BundleSplitter $splitter;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->logger = $this->createMock(Logger::class);

        $factory = $this->createMock(ProductCollectionFactory::class);
        $factory->method('create')->willReturnCallback(function (): Collection&MockObject {
            $collection = $this->createMock(Collection::class);
            $collection->method('addIdFilter')->willReturnSelf();
            $collection->method('addAttributeToSelect')->willReturnSelf();
            $products = [];
            foreach ($this->catalogPrices as $id => $price) {
                $product = $this->createMock(Product::class);
                $product->method('getId')->willReturn($id);
                $product->method('getData')->willReturn($price);
                $products[] = $product;
            }
            $collection->method('getIterator')->willReturn(new \ArrayIterator($products));
            return $collection;
        });

        $this->splitter = new BundleSplitter(new BundlePriceAllocator(), $factory, $this->logger);
    }

    /**
     * @param int $productId
     * @param float $qty
     * @param float $rowTotal
     * @param float $discount
     * @param list<OrderItem&MockObject> $children
     * @return OrderItem&MockObject
     */
    private function orderItem(
        int $productId,
        float $qty,
        float $rowTotal,
        float $discount,
        array $children = []
    ): OrderItem&MockObject {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductId')->willReturn($productId);
        $item->method('getName')->willReturn('Item ' . $productId);
        $item->method('getQtyOrdered')->willReturn($qty);
        $item->method('getRowTotal')->willReturn($rowTotal);
        $item->method('getDiscountAmount')->willReturn($discount);
        $item->method('getChildrenItems')->willReturn($children);
        return $item;
    }

    /**
     * @param int $productId
     * @param float $qty
     * @param float $rowTotal
     * @param float $discount
     * @param list<QuoteItem&MockObject> $children
     * @return QuoteItem&MockObject
     */
    private function quoteItem(
        int $productId,
        float $qty,
        float $rowTotal,
        float $discount,
        array $children = []
    ): QuoteItem&MockObject {
        $item = $this->getMockBuilder(QuoteItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getName')->willReturn('Item ' . $productId);
        $item->method('getChildren')->willReturn($children);
        $item->method('getData')->willReturnMap([
            ['product_id', null, $productId],
            ['qty', null, $qty],
            ['row_total', null, $rowTotal],
            ['discount_amount', null, $discount],
            ['quote_id', null, 7],
        ]);
        return $item;
    }

    /**
     * @param list<\Yespo\Cdp\Model\Product\BundleLine> $lines
     * @return float
     */
    private function total(array $lines): float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            $sum += $line->unitPrice * $line->qty;
        }
        return round($sum, 2);
    }

    /**
     * @return void
     */
    public function testAnItemWithoutComponentsIsNotSplit(): void
    {
        $this->assertSame([], $this->splitter->fromOrderItem($this->orderItem(255, 1.0, 100.0, 0.0)));
    }

    /**
     * @return void
     */
    public function testDynamicBundleKeepsTheComponentsOwnNetPrice(): void
    {
        $child  = $this->orderItem(254, 1.0, 450.0, 22.5);
        $bundle = $this->orderItem(255, 1.0, 450.0, 0.0, [$child]);

        $lines = $this->splitter->fromOrderItem($bundle);

        $this->assertCount(1, $lines);
        $this->assertSame(254, $lines[0]->productId);
        $this->assertSame(427.5, $lines[0]->unitPrice);
    }

    /**
     * @return void
     */
    public function testFixedPriceBundleSpreadsItsPriceOverTheComponentsByCatalogPrice(): void
    {
        $this->catalogPrices = [253 => 5.0, 254 => 10.0];
        $bundle = $this->orderItem(255, 2.0, 8100.0, 0.0, [
            $this->orderItem(253, 2.0, 0.0, 0.0),
            $this->orderItem(254, 2.0, 0.0, 0.0),
        ]);

        $lines = $this->splitter->fromOrderItem($bundle);

        $this->assertSame(1350.0, $lines[0]->unitPrice);
        $this->assertSame(2700.0, $lines[1]->unitPrice);
        $this->assertSame(8100.0, $this->total($lines));
    }

    /**
     * @return void
     */
    public function testDiscountsOnTheBundleLineLowerTheFixedPriceComponents(): void
    {
        $this->catalogPrices = [253 => 70.0, 254 => 30.0];
        $bundle = $this->orderItem(255, 1.0, 100.0, 10.0, [
            $this->orderItem(253, 1.0, 0.0, 0.0),
            $this->orderItem(254, 1.0, 0.0, 0.0),
        ]);

        $lines = $this->splitter->fromOrderItem($bundle);

        $this->assertSame(63.0, $lines[0]->unitPrice);
        $this->assertSame(27.0, $lines[1]->unitPrice);
    }

    /**
     * @return void
     */
    public function testTheLinesAddUpToTheBundleLineToTheCent(): void
    {
        $this->catalogPrices = [1 => 3.33, 2 => 6.67, 3 => 1.0];
        $bundle = $this->orderItem(255, 3.0, 100.0, 0.01, [
            $this->orderItem(1, 3.0, 0.0, 0.0),
            $this->orderItem(2, 6.0, 0.0, 0.0),
            $this->orderItem(3, 3.0, 0.0, 0.0),
        ]);

        $lines = $this->splitter->fromOrderItem($bundle);

        $this->assertSame(99.99, $this->total($lines));
    }

    /**
     * @return void
     */
    public function testLogsWhenTheLeftoverCannotBePlaced(): void
    {
        $this->catalogPrices = [1 => 1.0, 2 => 1.0];
        $bundle = $this->orderItem(255, 3.0, 10.0, 0.0, [
            $this->orderItem(1, 3.0, 0.0, 0.0),
            $this->orderItem(2, 3.0, 0.0, 0.0),
        ]);
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('order'));

        $this->splitter->fromOrderItem($bundle);
    }

    /**
     * @return void
     */
    public function testAQuoteBundleUsesTheComponentQuantityTimesTheBundleQuantity(): void
    {
        $this->catalogPrices = [253 => 5.0, 254 => 10.0];
        $bundle = $this->quoteItem(255, 2.0, 8100.0, 0.0, [
            $this->quoteItem(253, 1.0, 0.0, 0.0),
            $this->quoteItem(254, 1.0, 0.0, 0.0),
        ]);

        $lines = $this->splitter->fromQuoteItem($bundle);

        $this->assertSame(2.0, $lines[0]->qty);
        $this->assertSame(1350.0, $lines[0]->unitPrice);
        $this->assertSame(2700.0, $lines[1]->unitPrice);
    }
}
