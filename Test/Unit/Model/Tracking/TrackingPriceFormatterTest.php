<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Tracking\TrackingPriceFormatter;
use Magento\Directory\Model\Currency;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TrackingPriceFormatterTest extends TestCase
{
    private PriceCurrencyInterface&MockObject $priceCurrency;
    private TrackingPriceFormatter $formatter;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $store               = $this->createMock(Store::class);
        $store->method('getDefaultCurrencyCode')->willReturn('UAH');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $this->formatter = new TrackingPriceFormatter($this->priceCurrency, $storeManager);
    }

    /**
     * @return void
     */
    public function testFormatConvertsBasePriceToStoreDefaultCurrencyAndAppendsCode(): void
    {
        $this->priceCurrency->method('convert')->with(10.99, 1, 'UAH')->willReturn(494.55);
        $this->priceCurrency->method('getCurrency')->with(1, 'UAH')->willReturn($this->makeCurrency('UAH'));

        $this->assertSame('494.55 UAH', $this->formatter->format(10.99, 1));
    }

    /**
     * @return void
     */
    public function testFormatOmitsCodeWhenCurrencyUnknown(): void
    {
        $this->priceCurrency->method('convert')->willReturn(10.0);
        $this->priceCurrency->method('getCurrency')->willReturn($this->makeCurrency(''));

        $this->assertSame('10.00', $this->formatter->format(10.0));
    }

    /**
     * @param string $code
     * @return Currency&MockObject
     */
    private function makeCurrency(string $code): Currency&MockObject
    {
        $currency = $this->createMock(Currency::class);
        $currency->method('getData')->with('currency_code')->willReturn($code);
        return $currency;
    }
}
