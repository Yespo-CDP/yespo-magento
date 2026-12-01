<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Model\Tracking\TrackingPriceFormatter;
use Yespo\Cdp\Model\Tracking\WishlistEventBuilder;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WishlistEventBuilderTest extends TestCase
{
    private Config&MockObject $config;
    private WishlistEventBuilder $builder;
    private ShopperPrice&MockObject $shopperPrice;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config  = $this->createMock(Config::class);
        $priceFormatter = $this->createMock(TrackingPriceFormatter::class);
        $priceFormatter->method('format')->willReturnCallback(
            static fn (float $price, ?int $storeId = null): string => number_format($price * 45, 2, '.', '') . ' UAH'
        );
        $this->shopperPrice = $this->createMock(ShopperPrice::class);
        $this->shopperPrice->method('forProduct')->willReturnArgument(1);
        $this->builder = new WishlistEventBuilder($this->config, $priceFormatter, $this->shopperPrice);
    }

    /**
     * @return void
     */
    public function testBuildMapsProductAsInStock(): void
    {
        $this->config->method('getSiteId')->with(1)->willReturn('4E75283');
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->getMock();
        $product->method('getId')->willReturn(456);
        $product->method('getFinalPrice')->willReturn(49.5);
        $product->method('isSalable')->willReturn(true);

        $payload = $this->builder->build($product, 1);

        $this->assertSame('AddToWishlist', $payload['GeneralInfo']['eventName']);
        $this->assertSame([
            'productKey' => '456',
            'price'      => '2227.50 UAH',
            'isInStock'  => 1,
        ], $payload['AddToWishlist']['Product']);
    }

    /**
     * @return void
     */
    public function testBuildMapsOutOfStockProduct(): void
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->getMock();
        $product->method('getId')->willReturn(456);
        $product->method('getFinalPrice')->willReturn(49.5);
        $product->method('isSalable')->willReturn(false);

        $payload = $this->builder->build($product, 1);

        $this->assertSame(0, $payload['AddToWishlist']['Product']['isInStock']);
    }
}
