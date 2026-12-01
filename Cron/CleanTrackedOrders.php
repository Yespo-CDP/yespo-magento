<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Tracking\TrackedOrderRegistry;

/**
 * Cron job: removes old PurchasedItems markers.
 */
class CleanTrackedOrders
{
    /**
     * @param TrackedOrderRegistry $trackedOrderRegistry
     * @param Config $config
     */
    public function __construct(
        private readonly TrackedOrderRegistry $trackedOrderRegistry,
        private readonly Config $config
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->trackedOrderRegistry->deleteOlderThan($this->config->getTrackedOrderRetentionDays());
    }
}
