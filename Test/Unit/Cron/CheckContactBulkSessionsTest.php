<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\CheckContactBulkSessions;
use Yespo\Cdp\Model\Contact\BulkSessionStatusChecker;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CheckContactBulkSessionsTest extends TestCase
{
    private BulkSessionStatusChecker&MockObject $bulkSessionStatusChecker;
    private CheckContactBulkSessions $cron;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->bulkSessionStatusChecker = $this->createMock(BulkSessionStatusChecker::class);
        $this->cron                     = new CheckContactBulkSessions($this->bulkSessionStatusChecker);
    }

    /**
     * @return void
     */
    public function testExecuteCallsBulkSessionStatusCheckerRun(): void
    {
        $this->bulkSessionStatusChecker->expects($this->once())->method('run');

        $this->cron->execute();
    }
}
