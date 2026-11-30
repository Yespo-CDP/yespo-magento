<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\ReplayPendingChanges;
use Yespo\Cdp\Model\Queue\PendingReplayTrigger;
use PHPUnit\Framework\TestCase;

class ReplayPendingChangesTest extends TestCase
{
    /**
     * @return void
     */
    public function testExecuteTriggersTheReplay(): void
    {
        $trigger = $this->createMock(PendingReplayTrigger::class);
        $trigger->expects($this->once())->method('trigger');

        (new ReplayPendingChanges($trigger))->execute();
    }
}
