<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\AmqpQueueMonitor;

/**
 * Cron job: checks the AMQP queues for missing consumers and backlog.
 */
class CheckAmqpQueues
{
    /**
     * @param AmqpQueueMonitor $amqpQueueMonitor
     */
    public function __construct(
        private readonly AmqpQueueMonitor $amqpQueueMonitor
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->amqpQueueMonitor->check();
    }
}
