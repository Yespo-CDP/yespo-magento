<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Observer\OrderPlacedObserver;
use Yespo\Cdp\Observer\OrderPlaceFlagObserver;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;

class OrderPlaceFlagObserverTest extends TestCase
{
    /**
     * @return void
     */
    public function testMarksThePlacedOrder(): void
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $event = $this->createMock(Event::class);
        $event->method('getData')->with('order')->willReturn($order);
        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        (new OrderPlaceFlagObserver())->execute($observer);

        $this->assertTrue($order->getData(OrderPlacedObserver::PLACED_FLAG));
    }
}
