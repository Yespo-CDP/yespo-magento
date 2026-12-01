<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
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
    private Currency&MockObject $baseCurrency;
    private TrackingPriceFormatter $formatter;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $store               = $this->createMock(Store::class);
        $this->baseCurrency  = $this->createMock(Currency::class);
        $store->method('getDefaultCurrencyCode')->willReturn('UAH');
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getBaseCurrency')->willReturn($this->baseCurrency);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $this->formatter = new TrackingPriceFormatter($this->priceCurrency, $storeManager);
    }

    /**
     * @return void
     */
    public function testFormatConvertsBasePriceToStoreDefaultCurrencyAndAppendsCode(): void
    {
        $this->baseCurrency->method('getRate')->with('UAH')->willReturn(45.0);
        $this->priceCurrency->method('convert')->with(10.99, 1, 'UAH')->willReturn(494.55);
        $this->priceCurrency->method('getCurrency')->with(1, 'UAH')->willReturn($this->makeCurrency('UAH'));

        $this->assertSame('494.55 UAH', $this->formatter->format(10.99, 1));
    }

    /**
     * @return void
     */
    public function testFormatFallsBackToBaseCurrencyWithoutRate(): void
    {
        $this->baseCurrency->method('getRate')->with('UAH')->willReturn(false);
        $this->priceCurrency->method('convert')->with(10.99, 1, 'USD')->willReturn(10.99);
        $this->priceCurrency->method('getCurrency')->with(1, 'USD')->willReturn($this->makeCurrency('USD'));

        $this->assertSame('10.99 USD', $this->formatter->format(10.99, 1));
    }

    /**
     * @return void
     */
    public function testFormatOmitsCodeWhenCurrencyUnknown(): void
    {
        $this->baseCurrency->method('getRate')->willReturn(1.0);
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
