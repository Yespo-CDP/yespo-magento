<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\CheckStuckMessages;
use Yespo\Cdp\Model\Queue\StuckMessageRecovery;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CheckStuckMessagesTest extends TestCase
{
    private StuckMessageRecovery&MockObject $stuckMessageRecovery;
    private CheckStuckMessages $cron;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->stuckMessageRecovery = $this->createMock(StuckMessageRecovery::class);
        $this->cron                 = new CheckStuckMessages($this->stuckMessageRecovery);
    }

    /**
     * @return void
     */
    public function testExecuteCallsStuckMessageRecoveryCheck(): void
    {
        $this->stuckMessageRecovery->expects($this->once())->method('check');

        $this->cron->execute();
    }
}
