<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pricing\LineAmounts;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Model\Product\BundleSplitter;
use Yespo\Cdp\Model\Product\ProductKeyResolver;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;

/**
 * Builds the StatusCart event.
 */
class CartEventBuilder extends EventBuilderBase
{
    /**
     * @param Config $config
     * @param ProductKeyResolver $productKeyResolver
     * @param CartGuidRegistry $cartGuidRegistry
     * @param BundleSplitter $bundleSplitter
     * @param ShopperPrice $shopperPrice
     * @param Logger $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ProductKeyResolver $productKeyResolver,
        private readonly CartGuidRegistry $cartGuidRegistry,
        private readonly BundleSplitter $bundleSplitter,
        private readonly ShopperPrice $shopperPrice,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param Quote $quote
     * @param array<string, string> $identity
     * @param string|null $scCookie
     * @param bool $empty
     * @return array<string, mixed>
     * @throws \Exception
     */
    public function build(Quote $quote, array $identity = [], ?string $scCookie = null, bool $empty = false): array
    {
        $siteId       = $this->config->getSiteId((int) $quote->getStoreId());
        $currencyCode = (string) $quote->getQuoteCurrencyCode();
        $withTax      = $this->shopperPrice->cartIncludesTax((int) $quote->getStoreId());
        $products     = [];

        foreach ($empty ? [] : $quote->getAllVisibleItems() as $item) {
            /** @var QuoteItem $item */
            if ((string) $item->getProductType() === 'bundle' && $item->getChildren() !== []) {
                foreach ($this->bundleSplitter->fromQuoteItem($item, $withTax) as $line) {
                    $component = [
                        'productKey' => (string) $line->productId,
                        'price'      => number_format($line->unitPrice, 2, '.', ''),
                        'discount'   => number_format(0.0, 2, '.', ''),
                        'quantity'   => $this->wholeQuantity((float) $line->qty),
                    ];
                    if ($currencyCode !== '') {
                        $component['price_currency_code'] = $currencyCode;
                    }
                    $products[] = $component;
                }
                continue;
            }

            $qty = (float) $item->getData('qty');
            $unitPrice    = (float) $item->getData('price');
            $unitDiscount = $qty > 0 ? (float) $item->getData('discount_amount') / $qty : 0.0;
            if ($withTax && $qty > 0) {
                $amounts      = LineAmounts::shown(
                    (float) $item->getData('row_total'),
                    (float) $item->getData('discount_amount'),
                    (float) $item->getData('tax_amount') + (float) $item->getData('discount_tax_compensation_amount'),
                    (float) $item->getData('row_total_incl_tax'),
                    true
                );
                $unitPrice    = $amounts['gross'] / $qty;
                $unitDiscount = ($amounts['gross'] - $amounts['net']) / $qty;
            }
            $product = [
                'productKey' => $this->productKeyResolver->resolveFromQuoteItem($item),
                'price'      => number_format($unitPrice, 2, '.', ''),
                'discount'   => number_format($unitDiscount, 2, '.', ''),
                'quantity'   => $this->wholeQuantity($qty),
            ];
            if ($currencyCode !== '') {
                $product['price_currency_code'] = $currencyCode;
            }
            $products[] = $product;
        }

        return [
            'GeneralInfo' => $this->buildGeneralInfo('StatusCart', $siteId, $identity, $scCookie),
            'StatusCart'  => [
                'GUID'     => $this->resolveGuid($quote),
                'Products' => $products,
            ],
        ];
    }

    /**
     * @param Quote $quote
     * @return string
     * @throws \Exception
     */
    private function resolveGuid(Quote $quote): string
    {
        $guid    = $this->generateGuid();
        $quoteId = (int) $quote->getId();
        if ($quoteId > 0) {
            try {
                $this->cartGuidRegistry->save($quoteId, $guid);
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf('Cart GUID for quote %d was not saved: %s', $quoteId, $e->getMessage()));
            }
        }
        return $guid;
    }

    /**
     * @return string
     * @throws \Exception
     */
    private function generateGuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff)
        );
    }
}
