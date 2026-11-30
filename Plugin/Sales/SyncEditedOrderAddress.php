<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Plugin\Sales;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\OrderAddressRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

/**
 * Re-syncs an order when its address is edited.
 */
class SyncEditedOrderAddress
{
    /**
     * @param RealtimeSyncDispatcher $syncDispatcher
     * @param OrderRepositoryInterface $orderRepository
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param Logger $logger
     */
    public function __construct(
        private readonly RealtimeSyncDispatcher $syncDispatcher,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param OrderAddressRepositoryInterface $subject
     * @param OrderAddressInterface $result
     * @return OrderAddressInterface
     */
    public function afterSave(
        OrderAddressRepositoryInterface $subject,
        OrderAddressInterface $result
    ): OrderAddressInterface {
        try {
            $orderId = (int) $result->getParentId();
            if ($orderId <= 0 || !$this->syncDispatcher->isTracking()) {
                return $result;
            }
            $order = $this->orderRepository->get($orderId);
            if (!$order instanceof Order
                || !$this->websiteScopeValidator->isWebsiteAllowed((int) $order->getStore()->getWebsiteId())
            ) {
                return $result;
            }
            $this->syncDispatcher->order($orderId, (int) $order->getStoreId());
        } catch (\Throwable $e) {
            $this->logger->error('SyncEditedOrderAddress: ' . ThrowableFormatter::describe($e));
        }
        return $result;
    }
}
