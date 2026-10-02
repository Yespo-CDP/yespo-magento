<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

/**
 * Class OrderObserver
 * @package Yespo\Cdp\Observer
 */
class OrderObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.order.sync';

    /**
     * OrderObserver constructor.
     * @param Config $config
     * @param Publisher $publisher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param PendingOrderResyncTracker $pendingOrderResyncTracker
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly PendingOrderResyncTracker $pendingOrderResyncTracker
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            if (!$this->config->isEnabled()) {
                return;
            }

            $order = $observer->getEvent()->getData('order');
            if (!$order instanceof Order || !$order->getId()) {
                return;
            }
            $orderId = (int) $order->getId();

            $websiteId = (int) $order->getStore()->getWebsiteId();
            if (!$this->websiteScopeValidator->isWebsiteAllowed($websiteId)) {
                return;
            }

            if (!$this->config->isDataSyncEnabled()) {
                if (!$this->config->isOrdersImportComplete()) {
                    $this->pendingOrderResyncTracker->record($orderId);
                }
                return;
            }

            $this->publisher->publish(self::TOPIC, [
                'order_id' => $orderId,
                'storeId'  => (int) $order->getStoreId(),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('OrderObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
