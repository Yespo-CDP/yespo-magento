<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\AmqpQueueMonitor;

/**
 * Class CheckAmqpQueues
 * @package Yespo\Cdp\Cron
 */
class CheckAmqpQueues
{
    /**
     * CheckAmqpQueues constructor.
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
