<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\RetryContactSync;
use Yespo\Cdp\Model\Queue\RetryContactSyncService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RetryContactSyncTest extends TestCase
{
    private RetryContactSyncService&MockObject $retryContactSyncService;
    private RetryContactSync $cron;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->retryContactSyncService = $this->createMock(RetryContactSyncService::class);
        $this->cron                    = new RetryContactSync($this->retryContactSyncService);
    }

    /**
     * @return void
     */
    public function testExecuteCallsRetryContactSyncServiceRun(): void
    {
        $this->retryContactSyncService->expects($this->once())->method('run');

        $this->cron->execute();
    }
}
