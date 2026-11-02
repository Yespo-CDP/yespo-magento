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
 * Queues an order sync when an order is saved.
 */
class OrderObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.order.sync';

    private const QUEUED_CAP = 10000;

    /**
     * @var string[]
     */
    private const SYNCED_FIELDS = [
        'state',
        'status',
        'grand_total',
        'shipping_amount',
        'shipping_incl_tax',
        'discount_amount',
        'tax_amount',
        'total_item_count',
        'total_qty_ordered',
        'customer_email',
        'shipping_description',
    ];

    /**
     * @var array<int, string>
     */
    private static array $queued = [];

    /**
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

            if ($this->isQueuedAlready($order)) {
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

    /**
     * @param Order $order
     * @return bool
     */
    private function isQueuedAlready(Order $order): bool
    {
        $orderId     = (int) $order->getId();
        $fingerprint = $this->fingerprint($order);
        if ((self::$queued[$orderId] ?? null) === $fingerprint) {
            return true;
        }
        if (count(self::$queued) >= self::QUEUED_CAP) {
            self::$queued = [];
        }
        self::$queued[$orderId] = $fingerprint;

        return false;
    }

    /**
     * @param Order $order
     * @return string
     */
    private function fingerprint(Order $order): string
    {
        $values = [];
        foreach (self::SYNCED_FIELDS as $field) {
            $values[$field] = $order->getData($field);
        }

        return hash('sha256', (string) json_encode($values));
    }
}
