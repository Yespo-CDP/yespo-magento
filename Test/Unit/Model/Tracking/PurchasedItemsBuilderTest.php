<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Product\BundlePriceAllocator;
use Yespo\Cdp\Model\Product\BundleSplitter;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Yespo\Cdp\Model\Product\ProductKeyResolver;
use Yespo\Cdp\Model\Tracking\CartGuidRegistry;
use Yespo\Cdp\Model\Tracking\PurchasedItemsBuilder;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PurchasedItemsBuilderTest extends TestCase
{
    private Config&MockObject $config;
    private ProductKeyResolver&MockObject $productKeyResolver;
    private CartGuidRegistry&MockObject $cartGuidRegistry;
    private PurchasedItemsBuilder $builder;
    private ShopperPrice&MockObject $shopperPrice;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config             = $this->createMock(Config::class);
        $this->productKeyResolver = $this->createMock(ProductKeyResolver::class);
        $this->cartGuidRegistry   = $this->createMock(CartGuidRegistry::class);
        $this->shopperPrice       = $this->createMock(ShopperPrice::class);
        $this->builder            = new PurchasedItemsBuilder(
            $this->config,
            $this->productKeyResolver,
            $this->cartGuidRegistry,
            new BundleSplitter(new BundlePriceAllocator(), $this->createMock(ProductCollectionFactory::class), $this->createMock(Logger::class)),
            $this->shopperPrice
        );
    }

    /**
     * @param string $incrementId
     * @param list<OrderItem&MockObject> $items
     * @param int|null $quoteId
     * @return Order&MockObject
     */
    private function makeOrder(string $incrementId, array $items, ?int $quoteId = null): Order&MockObject
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getQuoteId')->willReturn($quoteId);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn($incrementId);
        $order->method('getAllVisibleItems')->willReturn($items);
        return $order;
    }

    /**
     * @param string $productKey
     * @param float $price
     * @param float $qty
     * @param float $discount
     * @return OrderItem&MockObject
     */
    private function makeItem(string $productKey, float $price, float $qty, float $discount = 0.0): OrderItem&MockObject
    {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getPrice')->willReturn($price);
        $item->method('getQtyOrdered')->willReturn($qty);
        $item->method('getRowTotal')->willReturn($price * $qty);
        $item->method('getDiscountAmount')->willReturn($discount);
        $item->method('getData')->willReturnMap([
            ['price', null, $price],
            ['qty_ordered', null, $qty],
        ]);
        $this->productKeyResolver->method('resolveFromOrderItem')->with($item)->willReturn($productKey);
        return $item;
    }

    /**
     * @return void
     */
    public function testBuildMapsProductsUsingRestSchemaFieldNames(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $order = $this->makeOrder('000000123', [$this->makeItem('456', 49.5, 2.0)]);

        $payload = $this->builder->build($order);

        $this->assertSame([
            ['product_id' => '456', 'unit_price' => '49.50', 'quantity' => 2],
        ], $payload['PurchasedItems']['Products']);
        $this->assertSame('000000123', $payload['PurchasedItems']['OrderNumber']);
        $this->assertSame('PurchasedItems', $payload['GeneralInfo']['eventName']);
    }

    /**
     * @return void
     */
    public function testBuildRoundsAFractionalQuantityUpToAWholeNumber(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $order = $this->makeOrder('000000125', [
            $this->makeItem('1', 10.0, 0.5),
            $this->makeItem('2', 10.0, 2.5),
        ]);

        $payload = $this->builder->build($order);

        $this->assertSame([1, 3], array_column($payload['PurchasedItems']['Products'], 'quantity'));
    }

    /**
     * @return void
     */
    public function testBuildReportsTheUnitPriceNetOfTheLineDiscount(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $order = $this->makeOrder('000000124', [$this->makeItem('27', 10.0, 2.0, 5.0)]);

        $payload = $this->builder->build($order);

        $this->assertSame('7.50', $payload['PurchasedItems']['Products'][0]['unit_price']);
    }

    /**
     * @return void
     */
    public function testBuildSkipsChildRowsLinkedOnlyByParentObject(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $parent = $this->makeItem('26849', 9.99, 1.0);
        $child = $this->makeItem('26849', 0.0, 1.0);
        $child->method('getParentItem')->willReturn($parent);
        $order = $this->makeOrder('000000017', [$parent, $child]);

        $payload = $this->builder->build($order);

        $this->assertSame([
            ['product_id' => '26849', 'unit_price' => '9.99', 'quantity' => 1],
        ], $payload['PurchasedItems']['Products']);
    }

    /**
     * @return void
     */
    public function testBuildDerivesTrackedOrderIdDeterministicallyFromIncrementId(): void
    {
        $order = $this->makeOrder('000000123', []);

        $first  = $this->builder->build($order)['TrackedOrderId'];
        $second = $this->builder->build($order)['TrackedOrderId'];

        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $first
        );
    }

    /**
     * @return void
     */
    public function testBuildDerivesDifferentTrackedOrderIdForDifferentOrders(): void
    {
        $orderA = $this->makeOrder('000000123', []);
        $orderB = $this->makeOrder('000000456', []);

        $this->assertNotSame(
            $this->builder->build($orderA)['TrackedOrderId'],
            $this->builder->build($orderB)['TrackedOrderId']
        );
    }

    /**
     * @return void
     */
    public function testBuildIncludesTheLatestCartGuidOfTheOrdersQuote(): void
    {
        $this->cartGuidRegistry->expects($this->once())->method('get')->with(55)
            ->willReturn('a1b2c3d4-e5f6-4789-a012-3456789abcde');
        $order = $this->makeOrder('000000123', [], 55);

        $payload = $this->builder->build($order);

        $this->assertSame('a1b2c3d4-e5f6-4789-a012-3456789abcde', $payload['PurchasedItems']['GUID']);
    }

    /**
     * @return void
     */
    public function testBuildOmitsCartGuidWhenTheQuoteNeverSentOne(): void
    {
        $this->cartGuidRegistry->method('get')->willReturn('');

        $payload = $this->builder->build($this->makeOrder('000000123', [], 55));

        $this->assertArrayNotHasKey('GUID', $payload['PurchasedItems']);
    }

    /**
     * @return void
     */
    public function testBuildOmitsCartGuidWhenTheOrderHasNoQuote(): void
    {
        $this->cartGuidRegistry->expects($this->never())->method('get');

        $payload = $this->builder->build($this->makeOrder('000000123', []));

        $this->assertArrayNotHasKey('GUID', $payload['PurchasedItems']);
    }

    /**
     * @return void
     */
    public function testBuildOmitsCartGuidWhenReadingItFails(): void
    {
        $this->cartGuidRegistry->method('get')->willThrowException(new \RuntimeException('db gone'));

        $payload = $this->builder->build($this->makeOrder('000000123', [], 55));

        $this->assertArrayNotHasKey('GUID', $payload['PurchasedItems']);
    }

    /**
     * @return void
     */
    public function testBuildReportsABundleAsItsComponentsPricedNetOfDiscounts(): void
    {
        $child = static function (TestCase $test, int $id, float $qty, float $row, float $discount): OrderItem&MockObject {
            $item = $test->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
            $item->method('getProductId')->willReturn($id);
            $item->method('getName')->willReturn('Item ' . $id);
            $item->method('getQtyOrdered')->willReturn($qty);
            $item->method('getRowTotal')->willReturn($row);
            $item->method('getDiscountAmount')->willReturn($discount);
            return $item;
        };
        $bundle = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $bundle->method('getProductType')->willReturn('bundle');
        $bundle->method('getOrderId')->willReturn(9);
        $bundle->method('getRowTotal')->willReturn(900.0);
        $bundle->method('getDiscountAmount')->willReturn(0.0);
        $bundle->method('getChildrenItems')->willReturn([
            $child($this, 253, 2.0, 600.0, 0.0),
            $child($this, 254, 2.0, 300.0, 45.0),
        ]);

        $payload = $this->builder->build($this->makeOrder('000000123', [$bundle]));

        $this->assertSame([
            ['product_id' => '253', 'unit_price' => '300.00', 'quantity' => 2],
            ['product_id' => '254', 'unit_price' => '127.50', 'quantity' => 2],
        ], $payload['PurchasedItems']['Products']);
    }
}
