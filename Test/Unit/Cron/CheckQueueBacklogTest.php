<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\CheckQueueBacklog;
use Yespo\Cdp\Model\Queue\BacklogMonitor;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CheckQueueBacklogTest extends TestCase
{
    private BacklogMonitor&MockObject $backlogMonitor;
    private CheckQueueBacklog $cron;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->backlogMonitor = $this->createMock(BacklogMonitor::class);
        $this->cron           = new CheckQueueBacklog($this->backlogMonitor);
    }

    /**
     * @return void
     */
    public function testExecuteCallsBacklogMonitorCheck(): void
    {
        $this->backlogMonitor->expects($this->once())->method('check');

        $this->cron->execute();
    }
}
