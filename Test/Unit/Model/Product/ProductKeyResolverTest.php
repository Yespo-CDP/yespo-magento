<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Product;

use Yespo\Cdp\Model\Product\ProductKeyResolver;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProductKeyResolverTest extends TestCase
{
    private ProductKeyResolver $resolver;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->resolver = new ProductKeyResolver();
    }

    /**
     * @param int $productId
     * @param string $type
     * @param list<OrderItem&MockObject> $children
     * @return OrderItem&MockObject
     */
    private function makeOrderItem(int $productId, string $type, array $children = []): OrderItem&MockObject
    {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductId')->willReturn($productId);
        $item->method('getProductType')->willReturn($type);
        $item->method('getChildrenItems')->willReturn($children);
        return $item;
    }

    /**
     * @return void
     */
    public function testResolveFromOrderItemReturnsOwnIdForSimpleItem(): void
    {
        $item = $this->makeOrderItem(789, 'simple');
        $this->assertSame('789', $this->resolver->resolveFromOrderItem($item));
    }

    /**
     * @return void
     */
    public function testResolveFromOrderItemReturnsChildIdForConfigurableItem(): void
    {
        $child  = $this->makeOrderItem(456, 'simple');
        $parent = $this->makeOrderItem(123, 'configurable', [$child]);
        $this->assertSame('456', $this->resolver->resolveFromOrderItem($parent));
    }

    /**
     * @return void
     */
    public function testResolveFromOrderItemFallsBackToParentIdWhenConfigurableHasNoChildren(): void
    {
        $parent = $this->makeOrderItem(123, 'configurable', []);
        $this->assertSame('123', $this->resolver->resolveFromOrderItem($parent));
    }

    /**
     * @param int|string|null $productId
     * @param string $type
     * @param list<QuoteItem&MockObject> $children
     * @param string $sku
     * @return QuoteItem&MockObject
     */
    private function makeQuoteItem(
        int|string|null $productId,
        string $type,
        array $children = [],
        string $sku = ''
    ): QuoteItem&MockObject {
        $item = $this->getMockBuilder(QuoteItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductType')->willReturn($type);
        $item->method('getChildren')->willReturn($children);
        $item->method('getData')->willReturnMap([
            ['product_id', null, $productId],
            ['sku', null, $sku],
        ]);
        return $item;
    }

    /**
     * @return void
     */
    public function testResolveFromQuoteItemReturnsOwnIdForSimpleItem(): void
    {
        $item = $this->makeQuoteItem(789, 'simple');
        $this->assertSame('789', $this->resolver->resolveFromQuoteItem($item));
    }

    /**
     * @return void
     */
    public function testResolveFromQuoteItemReturnsChildIdForConfigurableItem(): void
    {
        $child  = $this->makeQuoteItem(456, 'simple');
        $parent = $this->makeQuoteItem(123, 'configurable', [$child]);
        $this->assertSame('456', $this->resolver->resolveFromQuoteItem($parent));
    }

    /**
     * @return void
     */
    public function testResolveFromQuoteItemFallsBackToParentIdWhenConfigurableHasNoChildren(): void
    {
        $parent = $this->makeQuoteItem(123, 'configurable', []);
        $this->assertSame('123', $this->resolver->resolveFromQuoteItem($parent));
    }

    /**
     * @return void
     */
    public function testResolveFromQuoteItemFallsBackToSkuWhenProductIdMissing(): void
    {
        $item = $this->makeQuoteItem(null, 'simple', [], 'demo-sku');
        $this->assertSame('demo-sku', $this->resolver->resolveFromQuoteItem($item));
    }
}
