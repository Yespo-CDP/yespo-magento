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
use Yespo\Cdp\Model\Queue\Consumer\PendingResyncConsumer;

/**
 * Queues the replay of recorded changes.
 */
class PendingReplayTrigger
{
    /**
     * @param Config $config
     * @param PendingResyncTracker $pendingResyncTracker
     * @param PendingDeleteTracker $pendingDeleteTracker
     * @param PendingOrderResyncTracker $pendingOrderResyncTracker
     * @param Publisher $publisher
     */
    public function __construct(
        private readonly Config $config,
        private readonly PendingResyncTracker $pendingResyncTracker,
        private readonly PendingDeleteTracker $pendingDeleteTracker,
        private readonly PendingOrderResyncTracker $pendingOrderResyncTracker,
        private readonly Publisher $publisher
    ) {
    }

    /**
     * @return bool
     */
    public function trigger(): bool
    {
        if (!$this->config->isEnabledRaw() || !$this->config->isDataSyncEnabledRaw() || !$this->hasPending()) {
            return false;
        }

        $this->publisher->publish(PendingResyncConsumer::TOPIC, []);
        return true;
    }

    /**
     * @return bool
     */
    private function hasPending(): bool
    {
        return $this->pendingResyncTracker->getBatch(1) !== []
            || $this->pendingDeleteTracker->getBatch(1) !== []
            || $this->pendingOrderResyncTracker->getBatch(1) !== [];
    }
}
