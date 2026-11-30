<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\OrderObserver;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderObserverTest extends TestCase
{
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private PendingOrderResyncTracker&MockObject $pendingOrderResyncTracker;
    private OrderObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        (new \ReflectionProperty(OrderObserver::class, 'queued'))->setValue(null, []);

        $this->config                    = $this->createMock(Config::class);
        $this->config->method('wasDataSyncEverStarted')->willReturn(true);
        $this->publisher                 = $this->createMock(Publisher::class);
        $this->websiteScopeValidator     = $this->createMock(WebsiteScopeValidator::class);
        $this->pendingOrderResyncTracker = $this->createMock(PendingOrderResyncTracker::class);

        $this->observer = new OrderObserver(
            new RealtimeSyncDispatcher(
                $this->config,
                $this->publisher,
                $this->createMock(PendingResyncTracker::class),
                $this->createMock(PendingDeleteTracker::class),
                $this->pendingOrderResyncTracker
            ),
            $this->createMock(Logger::class),
            $this->websiteScopeValidator
        );
    }

    /**
     * @param (Order&MockObject)|null $order
     * @return Observer
     */
    private function makeObserver(?Order $order): Observer
    {
        $event = $this->getMockBuilder(Event::class)->disableOriginalConstructor()->getMock();
        $event->method('getData')->with('order')->willReturn($order);

        $observer = $this->getMockBuilder(Observer::class)->disableOriginalConstructor()->getMock();
        $observer->method('getEvent')->willReturn($event);
        return $observer;
    }

    /**
     * @param int $id
     * @param int $websiteId
     * @return Order&MockObject
     */
    private function makeOrder(int $id = 401, int $websiteId = 1): Order&MockObject
    {
        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getWebsiteId')->willReturn($websiteId);

        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getId')->willReturn($id);
        $order->method('getStore')->willReturn($store);
        $order->method('getStoreId')->willReturn(3);
        return $order;
    }

    /**
     * @return void
     */
    public function testDoesNothingWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingOrderResyncTracker->expects($this->never())->method('record');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testDoesNothingWhenEventHasNoOrder(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver(null));
    }

    /**
     * @return void
     */
    public function testDoesNothingWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(false);

        $this->publisher->expects($this->never())->method('publish');
        $this->pendingOrderResyncTracker->expects($this->never())->method('record');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testRecordsPendingResyncWhenDataSyncDisabledAndOrderImportIncomplete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isOrdersImportComplete')->willReturn(false);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->pendingOrderResyncTracker->expects($this->once())->method('record')->with(401);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder(401)));
    }

    /**
     * @return void
     */
    public function testRecordsPendingResyncWhileIntegrationIsPaused(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('isPaused')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->pendingOrderResyncTracker->expects($this->once())->method('record')->with(402);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder(402)));
    }

    /**
     * @return void
     */
    public function testDoesNotRecordWhenDataSyncDisabledButOrderImportAlreadyComplete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isOrdersImportComplete')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->pendingOrderResyncTracker->expects($this->never())->method('record');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testPublishesToTheOrderSyncTopicWhenDataSyncEnabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->pendingOrderResyncTracker->expects($this->never())->method('record');
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.sync', ['order_id' => 401, 'storeId' => 3]);

        $this->observer->execute($this->makeObserver($this->makeOrder(401)));
    }

    /**
     * @return void
     */
    public function testSavingTheSameOrderStateAgainQueuesNothingNew(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->once())->method('publish');

        $order = $this->makeOrder(401);
        $this->observer->execute($this->makeObserver($order));
        $this->observer->execute($this->makeObserver($order));
    }

    /**
     * @return void
     */
    public function testAChangedStatusQueuesAnotherMessage(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->exactly(2))->method('publish');

        $order = $this->makeOrder(401);
        $order->method('getData')->willReturnOnConsecutiveCalls(
            ...array_merge(
                array_fill(0, 11, 'pending'),
                array_fill(0, 11, 'processing')
            )
        );
        $this->observer->execute($this->makeObserver($order));
        $this->observer->execute($this->makeObserver($order));
    }
}
