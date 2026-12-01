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
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RealtimeSyncDispatcherTest extends TestCase
{
    private Publisher&MockObject $publisher;
    private PendingResyncTracker&MockObject $pendingResync;
    private PendingDeleteTracker&MockObject $pendingDelete;
    private PendingOrderResyncTracker&MockObject $pendingOrders;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->publisher     = $this->createMock(Publisher::class);
        $this->pendingResync = $this->createMock(PendingResyncTracker::class);
        $this->pendingDelete = $this->createMock(PendingDeleteTracker::class);
        $this->pendingOrders = $this->createMock(PendingOrderResyncTracker::class);
    }

    /**
     * @param bool $enabled
     * @param bool $paused
     * @param bool $dataSync
     * @param bool $importComplete
     * @param bool $everStarted
     * @return RealtimeSyncDispatcher
     */
    private function dispatcher(
        bool $enabled,
        bool $paused,
        bool $dataSync,
        bool $importComplete,
        bool $everStarted = true
    ): RealtimeSyncDispatcher {
        $config = $this->createMock(Config::class);
        $config->method('wasDataSyncEverStarted')->willReturn($everStarted);
        $config->method('isEnabled')->willReturn($enabled);
        $config->method('isPaused')->willReturn($paused);
        $config->method('isDataSyncEnabled')->willReturn($dataSync);
        $config->method('isOrdersImportComplete')->willReturn($importComplete);

        return new RealtimeSyncDispatcher(
            $config,
            $this->publisher,
            $this->pendingResync,
            $this->pendingDelete,
            $this->pendingOrders
        );
    }

    /**
     * @return void
     */
    public function testIsTrackingWhenEnabledOrPausedOnly(): void
    {
        $this->assertTrue($this->dispatcher(true, false, true, false)->isTracking());
        $this->assertTrue($this->dispatcher(false, true, true, false)->isTracking());
        $this->assertFalse($this->dispatcher(false, false, true, false)->isTracking());
    }

    /**
     * @return void
     */
    public function testNothingIsRecordedBeforeDataSyncWasEverEnabled(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResync->expects($this->never())->method('record');
        $this->pendingOrders->expects($this->never())->method('record');

        $dispatcher = $this->dispatcher(true, false, false, false, false);
        $dispatcher->customer(7, 2);
        $dispatcher->order(9, 2);
        $this->dispatcher(false, true, false, false, false)->customer(7, 2);
    }

    /**
     * @return void
     */
    public function testCustomerIsPublishedWhenActive(): void
    {
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 7, 'storeId' => 2, 'reset_absent' => true]);
        $this->pendingResync->expects($this->never())->method('record');

        $this->dispatcher(true, false, true, false)->customer(7, 2, true);
    }

    /**
     * @return void
     */
    public function testCustomerIsRecordedWhilePausedEvenAfterACompleteImport(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResync->expects($this->once())->method('record')->with(7, false);

        $this->dispatcher(false, true, true, true)->customer(7, 2);
    }

    /**
     * @return void
     */
    public function testCustomerIsRecordedWithDataSyncOffMidImport(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResync->expects($this->once())->method('record')->with(7, true);

        $this->dispatcher(true, false, false, false)->customer(7, 2, true);
    }

    /**
     * @return void
     */
    public function testCustomerIsSkippedWithDataSyncOffAfterACompleteImport(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResync->expects($this->never())->method('record');

        $this->dispatcher(true, false, false, true)->customer(7, 2);
    }

    /**
     * @return void
     */
    public function testDeleteIsPublishedWhenActive(): void
    {
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.delete', ['customer_id' => 9, 'erase' => true, 'storeId' => 3]);
        $this->pendingDelete->expects($this->never())->method('record');

        $this->dispatcher(true, false, true, false)->customerDelete(9, true, 3);
    }

    /**
     * @return void
     */
    public function testDeleteIsRecordedWhilePaused(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingDelete->expects($this->once())->method('record')->with(9, true, 3);

        $this->dispatcher(false, true, true, false)->customerDelete(9, true, 3);
    }

    /**
     * @return void
     */
    public function testDeleteIsRecordedWithDataSyncOffEvenAfterACompleteImport(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingDelete->expects($this->once())->method('record')->with(9, false, 3);

        $this->dispatcher(true, false, false, true)->customerDelete(9, false, 3);
    }

    /**
     * @return void
     */
    public function testOrderIsPublishedWhenActive(): void
    {
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.sync', ['order_id' => 40, 'storeId' => 1]);

        $this->dispatcher(true, false, true, false)->order(40, 1);
    }

    /**
     * @return void
     */
    public function testOrderIsRecordedWhilePaused(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingOrders->expects($this->once())->method('record')->with(40);

        $this->dispatcher(false, true, true, true)->order(40, 1);
    }

    /**
     * @return void
     */
    public function testOrderIsSkippedWithDataSyncOffAfterACompleteImport(): void
    {
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingOrders->expects($this->never())->method('record');

        $this->dispatcher(true, false, false, true)->order(40, 1);
    }
}
