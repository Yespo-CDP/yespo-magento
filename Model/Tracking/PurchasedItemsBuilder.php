<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Order\OrderItemNetPrice;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Model\Product\BundleSplitter;
use Yespo\Cdp\Model\Product\ProductKeyResolver;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;

/**
 * Builds the PurchasedItems event.
 */
class PurchasedItemsBuilder extends EventBuilderBase
{
    /**
     * @param Config $config
     * @param ProductKeyResolver $productKeyResolver
     * @param CartGuidRegistry $cartGuidRegistry
     * @param BundleSplitter $bundleSplitter
     * @param ShopperPrice $shopperPrice
     */
    public function __construct(
        private readonly Config $config,
        private readonly ProductKeyResolver $productKeyResolver,
        private readonly CartGuidRegistry $cartGuidRegistry,
        private readonly BundleSplitter $bundleSplitter,
        private readonly ShopperPrice $shopperPrice
    ) {
    }

    /**
     * @param Order $order
     * @param array<string, string> $identity
     * @param string|null $scCookie
     * @return array<string, mixed>
     */
    public function build(Order $order, array $identity = [], ?string $scCookie = null): array
    {
        $siteId   = $this->config->getSiteId((int) $order->getStoreId());
        $withTax  = $this->shopperPrice->ordersIncludeTax((int) $order->getStoreId());
        $products = [];

        foreach ($order->getAllVisibleItems() as $item) {
            /** @var OrderItem $item */
            if ($item->getParentItemId() || $item->getParentItem() !== null) {
                continue;
            }

            if ((string) $item->getProductType() === 'bundle' && $item->getChildrenItems() !== []) {
                foreach ($this->bundleSplitter->fromOrderItem($item, $withTax) as $line) {
                    $products[] = [
                        'product_id' => (string) $line->productId,
                        'unit_price' => number_format($line->unitPrice, 2, '.', ''),
                        'quantity'   => $this->wholeQuantity((float) $line->qty),
                    ];
                }
                continue;
            }

            $products[] = [
                'product_id' => $this->productKeyResolver->resolveFromOrderItem($item),
                'unit_price' => number_format(OrderItemNetPrice::unitPrice($item, $withTax), 2, '.', ''),
                'quantity'   => $this->wholeQuantity((float) $item->getData('qty_ordered')),
            ];
        }

        $purchasedItems = [
            'Products'    => $products,
            'OrderNumber' => (string) $order->getIncrementId(),
        ];

        $cartGuid = $this->resolveCartGuid($order);
        if ($cartGuid !== '') {
            $purchasedItems['GUID'] = $cartGuid;
        }

        return [
            'GeneralInfo'    => $this->buildGeneralInfo('PurchasedItems', $siteId, $identity, $scCookie),
            'TrackedOrderId' => $this->resolveTrackedOrderId($order),
            'PurchasedItems' => $purchasedItems,
        ];
    }

    /**
     * @param Order $order
     * @return string
     */
    private function resolveCartGuid(Order $order): string
    {
        $quoteId = (int) $order->getQuoteId();
        if ($quoteId <= 0) {
            return '';
        }

        try {
            return $this->cartGuidRegistry->get($quoteId);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param Order $order
     * @return string
     */
    private function resolveTrackedOrderId(Order $order): string
    {
        $hash = hash('sha256', 'yespo_cdp_tracked_order:' . $order->getIncrementId());

        return sprintf(
            '%8s-%4s-%4s-%4s-%12s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 12, 4),
            substr($hash, 16, 4),
            substr($hash, 20, 12)
        );
    }
}
