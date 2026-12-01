<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;

/**
 * Queues a real-time customer/order change or records it for later replay.
 */
class RealtimeSyncDispatcher
{
    public const TOPIC_CONTACT_SYNC   = 'yespo.contact.sync';
    public const TOPIC_CONTACT_DELETE = 'yespo.contact.delete';
    public const TOPIC_ORDER_SYNC     = 'yespo.order.sync';

    /**
     * @param Config $config
     * @param Publisher $publisher
     * @param PendingResyncTracker $pendingResyncTracker
     * @param PendingDeleteTracker $pendingDeleteTracker
     * @param PendingOrderResyncTracker $pendingOrderResyncTracker
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly PendingResyncTracker $pendingResyncTracker,
        private readonly PendingDeleteTracker $pendingDeleteTracker,
        private readonly PendingOrderResyncTracker $pendingOrderResyncTracker
    ) {
    }

    /**
     * @return bool
     */
    public function isTracking(): bool
    {
        return $this->config->isEnabled() || $this->config->isPaused();
    }

    /**
     * @param int $customerId
     * @param int $storeId
     * @param bool $resetAbsent
     * @return void
     */
    public function customer(int $customerId, int $storeId, bool $resetAbsent = false): void
    {
        if ($this->shouldRecord()) {
            $this->pendingResyncTracker->record($customerId, $resetAbsent);
            return;
        }
        if (!$this->config->isDataSyncEnabled()) {
            return;
        }

        $message = ['customer_id' => $customerId, 'storeId' => $storeId];
        if ($resetAbsent) {
            $message['reset_absent'] = true;
        }
        $this->publisher->publish(self::TOPIC_CONTACT_SYNC, $message);
    }

    /**
     * @param int $customerId
     * @param bool $erase
     * @param int $storeId
     * @return void
     */
    public function customerDelete(int $customerId, bool $erase, int $storeId): void
    {
        if ($this->config->isPaused() || !$this->config->isDataSyncEnabled()) {
            $this->pendingDeleteTracker->record($customerId, $erase, $storeId);
            return;
        }

        $this->publisher->publish(self::TOPIC_CONTACT_DELETE, [
            'customer_id' => $customerId,
            'erase'       => $erase,
            'storeId'     => $storeId,
        ]);
    }

    /**
     * @param int $orderId
     * @param int $storeId
     * @return void
     */
    public function order(int $orderId, int $storeId): void
    {
        if ($this->shouldRecord()) {
            $this->pendingOrderResyncTracker->record($orderId);
            return;
        }
        if (!$this->config->isDataSyncEnabled()) {
            return;
        }

        $this->publisher->publish(self::TOPIC_ORDER_SYNC, ['order_id' => $orderId, 'storeId' => $storeId]);
    }

    /**
     * @return bool
     */
    private function shouldRecord(): bool
    {
        if (!$this->config->wasDataSyncEverStarted()) {
            return false;
        }
        if ($this->config->isPaused()) {
            return true;
        }

        return !$this->config->isDataSyncEnabled() && !$this->config->isOrdersImportComplete();
    }
}
