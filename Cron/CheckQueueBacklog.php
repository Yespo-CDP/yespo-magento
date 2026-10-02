<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\BacklogMonitor;

/**
 * Class CheckQueueBacklog
 * @package Yespo\Cdp\Cron
 */
class CheckQueueBacklog
{
    /**
     * CheckQueueBacklog constructor.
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
