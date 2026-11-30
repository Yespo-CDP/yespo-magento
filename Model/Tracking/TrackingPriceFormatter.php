<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Formats prices for ProductPage and AddToWishlist in the store view's default currency.
 *
 * The currency the shopper switched to is ignored: Yespo takes one currency per store view.
 */
class TrackingPriceFormatter
{
    /**
     * @param PriceCurrencyInterface $priceCurrency
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param float $basePrice
     * @param int|null $storeId
     * @return string
     * @throws NoSuchEntityException
     */
    public function format(float $basePrice, ?int $storeId = null): string
    {
        /** @var Store $store */
        $store        = $this->storeManager->getStore($storeId);
        $currencyCode = $this->displayCurrencyCode($store);
        $price = number_format(
            (float) $this->priceCurrency->convert($basePrice, $storeId, $currencyCode),
            2,
            '.',
            ''
        );
        $code  = (string) $this->priceCurrency->getCurrency($storeId, $currencyCode)->getData('currency_code');

        return $code !== '' ? $price . ' ' . $code : $price;
    }

    /**
     * @param Store $store
     * @return string
     */
    private function displayCurrencyCode(Store $store): string
    {
        $defaultCode = (string) $store->getDefaultCurrencyCode();
        try {
            $rate = $store->getBaseCurrency()->getRate($defaultCode);
        } catch (\Throwable) {
            $rate = false;
        }

        return $rate ? $defaultCode : (string) $store->getBaseCurrencyCode();
    }
}
