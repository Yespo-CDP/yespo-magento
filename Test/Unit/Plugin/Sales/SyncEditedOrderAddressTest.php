<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Plugin\Sales;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Plugin\Sales\SyncEditedOrderAddress;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\OrderAddressRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SyncEditedOrderAddressTest extends TestCase
{
    private RealtimeSyncDispatcher&MockObject $dispatcher;
    private OrderRepositoryInterface&MockObject $orderRepository;
    private WebsiteScopeValidator&MockObject $scopeValidator;
    private Logger&MockObject $logger;
    private SyncEditedOrderAddress $plugin;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->dispatcher      = $this->createMock(RealtimeSyncDispatcher::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->scopeValidator  = $this->createMock(WebsiteScopeValidator::class);
        $this->logger          = $this->createMock(Logger::class);
        $this->plugin          = new SyncEditedOrderAddress(
            $this->dispatcher,
            $this->orderRepository,
            $this->scopeValidator,
            $this->logger
        );
    }

    /**
     * @param int|null $parentId
     * @return OrderAddressInterface&MockObject
     */
    private function address(?int $parentId): OrderAddressInterface&MockObject
    {
        $address = $this->createMock(OrderAddressInterface::class);
        $address->method('getParentId')->willReturn($parentId);
        return $address;
    }

    /**
     * @param int $storeId
     * @param int $websiteId
     * @return Order&MockObject
     */
    private function order(int $storeId, int $websiteId): Order&MockObject
    {
        $store = $this->createMock(Store::class);
        $store->method('getWebsiteId')->willReturn($websiteId);
        $order = $this->createMock(Order::class);
        $order->method('getStore')->willReturn($store);
        $order->method('getStoreId')->willReturn($storeId);
        return $order;
    }

    /**
     * @return void
     */
    public function testAnEditedAddressQueuesTheOrder(): void
    {
        $address = $this->address(40);
        $this->dispatcher->method('isTracking')->willReturn(true);
        $this->orderRepository->method('get')->with(40)->willReturn($this->order(3, 1));
        $this->scopeValidator->method('isWebsiteAllowed')->with(1)->willReturn(true);

        $this->dispatcher->expects($this->once())->method('order')->with(40, 3);

        $result = $this->plugin->afterSave($this->createMock(OrderAddressRepositoryInterface::class), $address);
        $this->assertSame($address, $result);
    }

    /**
     * @return void
     */
    public function testNothingIsQueuedWhenNotTracking(): void
    {
        $this->dispatcher->method('isTracking')->willReturn(false);

        $this->orderRepository->expects($this->never())->method('get');
        $this->dispatcher->expects($this->never())->method('order');

        $this->plugin->afterSave($this->createMock(OrderAddressRepositoryInterface::class), $this->address(40));
    }

    /**
     * @return void
     */
    public function testAnAddressWithoutAnOrderIsIgnored(): void
    {
        $this->dispatcher->method('isTracking')->willReturn(true);

        $this->orderRepository->expects($this->never())->method('get');
        $this->dispatcher->expects($this->never())->method('order');

        $this->plugin->afterSave($this->createMock(OrderAddressRepositoryInterface::class), $this->address(null));
    }

    /**
     * @return void
     */
    public function testAnOrderOfAnotherWebsiteIsIgnored(): void
    {
        $this->dispatcher->method('isTracking')->willReturn(true);
        $this->orderRepository->method('get')->willReturn($this->order(5, 2));
        $this->scopeValidator->method('isWebsiteAllowed')->with(2)->willReturn(false);

        $this->dispatcher->expects($this->never())->method('order');

        $this->plugin->afterSave($this->createMock(OrderAddressRepositoryInterface::class), $this->address(40));
    }

    /**
     * @return void
     */
    public function testAFailureIsLoggedAndTheSavedAddressReturned(): void
    {
        $address = $this->address(40);
        $this->dispatcher->method('isTracking')->willReturn(true);
        $this->orderRepository->method('get')->willThrowException(new NoSuchEntityException(__('missing')));

        $this->logger->expects($this->once())->method('error');

        $this->assertSame(
            $address,
            $this->plugin->afterSave($this->createMock(OrderAddressRepositoryInterface::class), $address)
        );
    }
}
