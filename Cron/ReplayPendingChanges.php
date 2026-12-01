<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\PendingReplayTrigger;

/**
 * Cron: replays recorded changes.
 */
class ReplayPendingChanges
{
    /**
     * @param PendingReplayTrigger $pendingReplayTrigger
     */
    public function __construct(
        private readonly PendingReplayTrigger $pendingReplayTrigger
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->pendingReplayTrigger->trigger();
    }
}
