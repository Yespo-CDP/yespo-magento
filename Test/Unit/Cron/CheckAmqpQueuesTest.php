<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\CheckAmqpQueues;
use Yespo\Cdp\Model\Queue\AmqpQueueMonitor;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CheckAmqpQueuesTest extends TestCase
{
    private AmqpQueueMonitor&MockObject $amqpQueueMonitor;
    private CheckAmqpQueues $cron;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->amqpQueueMonitor = $this->createMock(AmqpQueueMonitor::class);
        $this->cron             = new CheckAmqpQueues($this->amqpQueueMonitor);
    }

    /**
     * @return void
     */
    public function testExecuteCallsAmqpQueueMonitorCheck(): void
    {
        $this->amqpQueueMonitor->expects($this->once())->method('check');

        $this->cron->execute();
    }
}
