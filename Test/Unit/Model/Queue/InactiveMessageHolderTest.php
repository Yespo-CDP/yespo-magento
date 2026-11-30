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
use Yespo\Cdp\Model\Queue\InactiveMessageHolder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class InactiveMessageHolderTest extends TestCase
{
    private PendingResyncTracker&MockObject $pendingResync;
    private PendingDeleteTracker&MockObject $pendingDelete;
    private PendingOrderResyncTracker&MockObject $pendingOrders;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->pendingResync = $this->createMock(PendingResyncTracker::class);
        $this->pendingDelete = $this->createMock(PendingDeleteTracker::class);
        $this->pendingOrders = $this->createMock(PendingOrderResyncTracker::class);
    }

    /**
     * @param bool $connected
     * @param bool $enabled
     * @param bool $dataSync
     * @param bool $importComplete
     * @return InactiveMessageHolder
     */
    private function holder(bool $connected, bool $enabled, bool $dataSync, bool $importComplete): InactiveMessageHolder
    {
        $config = $this->createMock(Config::class);
        $config->method('isConnectedRaw')->willReturn($connected);
        $config->method('isEnabledRaw')->willReturn($enabled);
        $config->method('isDataSyncEnabledRaw')->willReturn($dataSync);
        $config->method('isOrdersImportCompleteRaw')->willReturn($importComplete);

        return new InactiveMessageHolder($config, $this->pendingResync, $this->pendingDelete, $this->pendingOrders);
    }

    /**
     * @return void
     */
    public function testIsActiveOnlyWithIntegrationAndDataSyncOn(): void
    {
        $this->assertTrue($this->holder(true, true, true, false)->isActive());
        $this->assertFalse($this->holder(true, false, true, false)->isActive());
        $this->assertFalse($this->holder(true, true, false, false)->isActive());
    }

    /**
     * @return void
     */
    public function testPausedIntegrationKeepsCustomersAndOrders(): void
    {
        $this->pendingResync->expects($this->once())->method('record')->with(5, true);
        $this->pendingOrders->expects($this->once())->method('record')->with(50);

        $holder = $this->holder(true, false, true, true);
        $holder->holdCustomer(5, true);
        $holder->holdOrder(50);
    }

    /**
     * @return void
     */
    public function testDataSyncOffMidImportKeepsCustomersAndOrders(): void
    {
        $this->pendingResync->expects($this->once())->method('record')->with(5, false);
        $this->pendingOrders->expects($this->once())->method('record')->with(50);

        $holder = $this->holder(true, true, false, false);
        $holder->holdCustomer(5, false);
        $holder->holdOrder(50);
    }

    /**
     * @return void
     */
    public function testDataSyncOffAfterACompleteImportDropsCustomersAndOrders(): void
    {
        $this->pendingResync->expects($this->never())->method('record');
        $this->pendingOrders->expects($this->never())->method('record');

        $holder = $this->holder(true, true, false, true);
        $holder->holdCustomer(5, false);
        $holder->holdOrder(50);
    }

    /**
     * @return void
     */
    public function testDeletionIsAlwaysKeptWhileConnected(): void
    {
        $this->pendingDelete->expects($this->once())->method('record')->with(5, true, 2);

        $this->holder(true, true, false, true)->holdDelete(5, true, 2);
    }

    /**
     * @return void
     */
    public function testNothingIsKeptAfterADisconnect(): void
    {
        $this->pendingResync->expects($this->never())->method('record');
        $this->pendingDelete->expects($this->never())->method('record');
        $this->pendingOrders->expects($this->never())->method('record');

        $holder = $this->holder(false, false, false, false);
        $holder->holdCustomer(5, false);
        $holder->holdDelete(5, true, 2);
        $holder->holdOrder(50);
    }

    /**
     * @return void
     */
    public function testParkKeepsChangesWhileConnectedEvenWithSyncActiveAndImportComplete(): void
    {
        $this->pendingResync->expects($this->once())->method('record')->with(7, true);
        $this->pendingOrders->expects($this->once())->method('record')->with(9);

        $holder = $this->holder(true, true, true, true);
        $holder->parkCustomer(7, true);
        $holder->parkOrder(9);
    }

    /**
     * @return void
     */
    public function testParkKeepsNothingWhenDisconnected(): void
    {
        $this->pendingResync->expects($this->never())->method('record');
        $this->pendingOrders->expects($this->never())->method('record');

        $holder = $this->holder(false, false, false, false);
        $holder->parkCustomer(7, false);
        $holder->parkOrder(9);
    }
}
