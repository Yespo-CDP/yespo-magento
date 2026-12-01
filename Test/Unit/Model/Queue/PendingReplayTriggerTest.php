<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\PendingReplayTrigger;
use Yespo\Cdp\Model\Queue\Publisher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PendingReplayTriggerTest extends TestCase
{
    private Publisher&MockObject $publisher;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->publisher = $this->createMock(Publisher::class);
    }

    /**
     * @param bool $enabled
     * @param bool $dataSync
     * @param array<int, bool> $customers
     * @param list<array{customer_id: int, erase: bool, store_id: int}> $deletes
     * @param int[] $orders
     * @return PendingReplayTrigger
     */
    private function trigger(bool $enabled, bool $dataSync, array $customers, array $deletes, array $orders): PendingReplayTrigger
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabledRaw')->willReturn($enabled);
        $config->method('isDataSyncEnabledRaw')->willReturn($dataSync);
        $resync = $this->createMock(PendingResyncTracker::class);
        $resync->method('getBatch')->willReturn($customers);
        $delete = $this->createMock(PendingDeleteTracker::class);
        $delete->method('getBatch')->willReturn($deletes);
        $order = $this->createMock(PendingOrderResyncTracker::class);
        $order->method('getBatch')->willReturn($orders);

        return new PendingReplayTrigger($config, $resync, $delete, $order, $this->publisher);
    }

    /**
     * @return void
     */
    public function testQueuesTheReplayWhenAPendingDeletionWaits(): void
    {
        $this->publisher->expects($this->once())->method('publish')->with('yespo.pending.resync', []);

        $this->assertTrue(
            $this->trigger(true, true, [], [['customer_id' => 3, 'erase' => true, 'store_id' => 1]], [])->trigger()
        );
    }

    /**
     * @return void
     */
    public function testQueuesTheReplayWhenAPendingOrderWaits(): void
    {
        $this->publisher->expects($this->once())->method('publish');

        $this->assertTrue($this->trigger(true, true, [], [], [40])->trigger());
    }

    /**
     * @return void
     */
    public function testQueuesNothingWithoutPendingChanges(): void
    {
        $this->publisher->expects($this->never())->method('publish');

        $this->assertFalse($this->trigger(true, true, [], [], [])->trigger());
    }

    /**
     * @return void
     */
    public function testQueuesNothingWhilePausedOrWithDataSyncOff(): void
    {
        $this->publisher->expects($this->never())->method('publish');

        $this->assertFalse($this->trigger(false, true, [5 => false], [], [])->trigger());
        $this->assertFalse($this->trigger(true, false, [5 => false], [], [])->trigger());
    }
}
