<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Cron;

use Yespo\Cdp\Cron\CleanTrackedOrders;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Tracking\TrackedOrderRegistry;
use PHPUnit\Framework\TestCase;

class CleanTrackedOrdersTest extends TestCase
{
    /**
     * @return void
     */
    public function testDeletesMarkersOlderThanTheRetention(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getTrackedOrderRetentionDays')->willReturn(30);
        $registry = $this->createMock(TrackedOrderRegistry::class);

        $registry->expects($this->once())->method('deleteOlderThan')->with(30)->willReturn(4);

        (new CleanTrackedOrders($registry, $config))->execute();
    }
}
