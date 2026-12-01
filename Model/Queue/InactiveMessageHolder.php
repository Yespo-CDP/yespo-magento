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
 * Records a real-time message for replay instead of dropping it while sync is inactive.
 */
class InactiveMessageHolder
{
    /**
     * @param Config $config
     * @param PendingResyncTracker $pendingResyncTracker
     * @param PendingDeleteTracker $pendingDeleteTracker
     * @param PendingOrderResyncTracker $pendingOrderResyncTracker
     */
    public function __construct(
        private readonly Config $config,
        private readonly PendingResyncTracker $pendingResyncTracker,
        private readonly PendingDeleteTracker $pendingDeleteTracker,
        private readonly PendingOrderResyncTracker $pendingOrderResyncTracker
    ) {
    }

    /**
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->config->isEnabledRaw() && $this->config->isDataSyncEnabledRaw();
    }

    /**
     * @param int $customerId
     * @param bool $resetAbsent
     * @return void
     */
    public function holdCustomer(int $customerId, bool $resetAbsent): void
    {
        if ($this->shouldHold()) {
            $this->pendingResyncTracker->record($customerId, $resetAbsent);
        }
    }

    /**
     * @param int $customerId
     * @param bool $erase
     * @param int $storeId
     * @return void
     */
    public function holdDelete(int $customerId, bool $erase, int $storeId): void
    {
        if ($this->config->isConnectedRaw()) {
            $this->pendingDeleteTracker->record($customerId, $erase, $storeId);
        }
    }

    /**
     * @param int $orderId
     * @return void
     */
    public function holdOrder(int $orderId): void
    {
        if ($this->shouldHold()) {
            $this->pendingOrderResyncTracker->record($orderId);
        }
    }

    /**
     * @param int $customerId
     * @param bool $resetAbsent
     * @return void
     */
    public function parkCustomer(int $customerId, bool $resetAbsent): void
    {
        if ($this->config->isConnectedRaw()) {
            $this->pendingResyncTracker->record($customerId, $resetAbsent);
        }
    }

    /**
     * @param int $orderId
     * @return void
     */
    public function parkOrder(int $orderId): void
    {
        if ($this->config->isConnectedRaw()) {
            $this->pendingOrderResyncTracker->record($orderId);
        }
    }

    /**
     * @return bool
     */
    private function shouldHold(): bool
    {
        if (!$this->config->isConnectedRaw()) {
            return false;
        }
        if (!$this->config->isEnabledRaw()) {
            return true;
        }

        return !$this->config->isOrdersImportCompleteRaw();
    }
}
