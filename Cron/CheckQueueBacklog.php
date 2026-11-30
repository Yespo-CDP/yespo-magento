<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\BacklogMonitor;

/**
 * Cron job: checks the database queues for a growing backlog.
 */
class CheckQueueBacklog
{
    /**
     * @param BacklogMonitor $backlogMonitor
     */
    public function __construct(
        private readonly BacklogMonitor $backlogMonitor
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->backlogMonitor->check();
    }
}
