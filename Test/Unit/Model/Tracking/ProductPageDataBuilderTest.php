<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Model\Product\ConfigurableVariantResolver;
use Yespo\Cdp\Model\Tracking\ProductPageDataBuilder;
use Yespo\Cdp\Model\Tracking\TrackingPriceFormatter;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProductPageDataBuilderTest extends TestCase
{
    private ConfigurableVariantResolver&MockObject $variantResolver;
    private ProductPageDataBuilder $builder;
    private ShopperPrice&MockObject $shopperPrice;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->variantResolver = $this->createMock(ConfigurableVariantResolver::class);
        $priceFormatter        = $this->createMock(TrackingPriceFormatter::class);
        $priceFormatter->method('format')->willReturnCallback(
            static fn (float $price): string => number_format($price, 2, '.', '') . ' UAH'
        );
        $this->shopperPrice    = $this->createMock(ShopperPrice::class);
        $this->shopperPrice->method('forProduct')->willReturnArgument(1);
        $this->builder         = new ProductPageDataBuilder($this->variantResolver, $priceFormatter, $this->shopperPrice);
    }

    /**
     * @return void
     */
    public function testBuildSendsThePriceTheShopperSees(): void
    {
        $shopperPrice = $this->createMock(ShopperPrice::class);
        $shopperPrice->method('forProduct')->willReturn(247.5);
        $priceFormatter = $this->createMock(TrackingPriceFormatter::class);
        $priceFormatter->method('format')->willReturnCallback(
            static fn (float $price): string => number_format($price, 2, '.', '') . ' UAH'
        );
        $builder = new ProductPageDataBuilder($this->variantResolver, $priceFormatter, $shopperPrice);
        $product = $this->makeProduct(111, 225.0, true);
        $this->variantResolver->method('resolve')->willReturn($product);
        $this->variantResolver->method('getSuperAttributes')->willReturn([]);

        $this->assertSame('247.50 UAH', $builder->build($product)['price']);
    }

    /**
     * @return void
     */
    public function testBuildDescribesSimpleProductUnderItsOwnId(): void
    {
        $product = $this->makeProduct(279, 123.0, true);
        $this->variantResolver->method('resolve')->willReturn($product);
        $this->variantResolver->method('getSuperAttributes')->willReturn([]);

        $this->assertSame(
            ['productKey' => '279', 'price' => '123.00 UAH', 'isInStock' => 1],
            $this->builder->build($product)
        );
    }

    /**
     * @return void
     */
    public function testBuildReportsConfigurableAsDefaultVariantAndListsAllVariants(): void
    {
        $parent  = $this->makeProduct(1, 0.0, true);
        $soldOut = $this->makeProduct(11, 50.0, false, ['color' => '50']);
        $default = $this->makeProduct(12, 55.5, true, ['color' => '51']);

        $this->variantResolver->method('resolve')->with($parent)->willReturn($default);
        $this->variantResolver->method('getSuperAttributes')->willReturn(['93' => 'color']);
        $this->variantResolver->method('getVariants')->willReturn([$soldOut, $default]);

        $this->assertSame(
            [
                'productKey' => '12',
                'price'      => '55.50 UAH',
                'isInStock'  => 1,
                'parentId'   => '1',
                'variants'   => [
                    ['productKey' => '11', 'price' => '50.00 UAH', 'isInStock' => 0, 'attributes' => ['93' => '50']],
                    ['productKey' => '12', 'price' => '55.50 UAH', 'isInStock' => 1, 'attributes' => ['93' => '51']],
                ],
            ],
            $this->builder->build($parent)
        );
    }

    /**
     * @param int $id
     * @param float $finalPrice
     * @param bool $salable
     * @param array<string, string> $data
     * @return Product&MockObject
     */
    private function makeProduct(int $id, float $finalPrice, bool $salable, array $data = []): Product&MockObject
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getFinalPrice')->willReturn($finalPrice);
        $product->method('isSalable')->willReturn($salable);
        $product->method('getData')->willReturnCallback(static fn ($key = '') => $data[$key] ?? null);
        return $product;
    }
}
