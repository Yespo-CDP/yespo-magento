<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Pricing;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ShopperPriceTest extends TestCase
{
    private TaxConfig&MockObject $taxConfig;
    private CatalogHelper&MockObject $catalogHelper;
    private ShopperPrice $shopperPrice;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->taxConfig     = $this->createMock(TaxConfig::class);
        $this->catalogHelper = $this->createMock(CatalogHelper::class);
        $this->shopperPrice  = new ShopperPrice($this->taxConfig, $this->catalogHelper);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function displayTypes(): array
    {
        return [
            'excluding' => [TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX, false],
            'including' => [TaxConfig::DISPLAY_TYPE_INCLUDING_TAX, true],
            'both'      => [TaxConfig::DISPLAY_TYPE_BOTH, true],
        ];
    }

    /**
     * @dataProvider displayTypes
     * @param int $type
     * @param bool $expected
     * @return void
     */
    #[DataProvider('displayTypes')]
    public function testCatalogShowsTaxUnlessItIsExcluded(int $type, bool $expected): void
    {
        $this->taxConfig->method('getPriceDisplayType')->willReturn($type);

        $this->assertSame($expected, $this->shopperPrice->catalogIncludesTax(1));
    }

    /**
     * @dataProvider displayTypes
     * @param int $type
     * @param bool $expected
     * @return void
     */
    #[DataProvider('displayTypes')]
    public function testCartShowsTaxUnlessItIsExcluded(int $type, bool $expected): void
    {
        $this->taxConfig->method('displayCartPricesInclTax')
            ->willReturn($type === TaxConfig::DISPLAY_TYPE_INCLUDING_TAX);
        $this->taxConfig->method('displayCartPricesBoth')->willReturn($type === TaxConfig::DISPLAY_TYPE_BOTH);

        $this->assertSame($expected, $this->shopperPrice->cartIncludesTax(1));
        $this->assertFalse($this->shopperPrice->ordersIncludeTax(1));
    }

    /**
     * @dataProvider displayTypes
     * @param int $type
     * @param bool $expected
     * @return void
     */
    #[DataProvider('displayTypes')]
    public function testOrdersShowTaxUnlessItIsExcluded(int $type, bool $expected): void
    {
        $this->taxConfig->method('displaySalesPricesInclTax')
            ->willReturn($type === TaxConfig::DISPLAY_TYPE_INCLUDING_TAX);
        $this->taxConfig->method('displaySalesPricesBoth')->willReturn($type === TaxConfig::DISPLAY_TYPE_BOTH);

        $this->assertSame($expected, $this->shopperPrice->ordersIncludeTax(1));
        $this->assertFalse($this->shopperPrice->cartIncludesTax(1));
    }

    /**
     * @return void
     */
    public function testProductPriceComesFromTheCatalogHelperWithTheDisplayedTaxMode(): void
    {
        $product = $this->createMock(Product::class);
        $this->taxConfig->method('getPriceDisplayType')->willReturn(TaxConfig::DISPLAY_TYPE_INCLUDING_TAX);
        $this->catalogHelper->expects($this->once())->method('getTaxPrice')
            ->with($product, 225.0, true, null, null, null, 3)
            ->willReturn(247.5);

        $this->assertSame(247.5, $this->shopperPrice->forProduct($product, 225.0, 3));
    }
}
