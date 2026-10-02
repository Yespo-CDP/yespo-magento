<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\DownloadablePurchasedLinksResolver;
use Yespo\Cdp\Model\Order\OrderBulkSyncService;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Order\OrderProductDataResolver;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderBulkSyncServiceTest extends TestCase
{
    private ApiClient&MockObject $apiClient;
    private Config&MockObject $config;
    private OrderMapper&MockObject $orderMapper;
    private OrderProductDataResolver&MockObject $productDataResolver;
    private DownloadablePurchasedLinksResolver&MockObject $downloadableLinksResolver;
    private OrderCollectionFactory&MockObject $orderCollectionFactory;
    private StoreManagerInterface&MockObject $storeManager;
    private OrderBulkSyncService $service;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient              = $this->createMock(ApiClient::class);
        $this->config                 = $this->createMock(Config::class);
        $this->orderMapper            = $this->createMock(OrderMapper::class);
        $this->productDataResolver    = $this->createMock(OrderProductDataResolver::class);
        $this->downloadableLinksResolver = $this->createMock(DownloadablePurchasedLinksResolver::class);
        $this->orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $this->storeManager           = $this->createMock(StoreManagerInterface::class);
        $monitoringLogger             = $this->createMock(MonitoringLogger::class);
        $monitoringLogger->method('buildData')->willReturn('{}');

        $this->config->method('getOrdersBulkBatchSize')->willReturn(1000);
        $this->orderMapper->method('map')->willReturn(['externalOrderId' => '1']);

        $this->service = new OrderBulkSyncService(
            $this->apiClient,
            $this->config,
            $this->orderMapper,
            $this->productDataResolver,
            $this->downloadableLinksResolver,
            $this->orderCollectionFactory,
            $this->storeManager,
            $monitoringLogger
        );
    }

    /**
     * @param list<Order&MockObject> $pageOrders
     * @param int $size
     * @return OrderCollection&MockObject
     */
    private function makeCollection(array $pageOrders, int $size): OrderCollection&MockObject
    {
        $collection = $this->createMock(OrderCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('setCurPage')->willReturnSelf();
        $collection->method('clear')->willReturnSelf();
        $collection->method('getSize')->willReturn($size);
        $collection->method('getLastPageNumber')->willReturn($size > 0 ? 1 : 0);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($pageOrders));
        return $collection;
    }

    /**
     * @return void
     */
    private function stubConnectedWebsite(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getStoreIds')->willReturn([1, 2]);
        $this->storeManager->method('getWebsite')->willReturn($website);
    }

    /**
     * @return Order&MockObject
     */
    private function makeOrder(): Order&MockObject
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getAllVisibleItems')->willReturn([]);
        $order->method('getStoreId')->willReturn(1);
        return $order;
    }

    /**
     * @return void
     */
    public function testReturnsNotConnectedWhenNoConnectedWebsite(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(null);

        $this->assertSame('not-connected', $this->service->run()['status']);
    }

    /**
     * @return void
     */
    public function testReturnsNotConnectedWhenWebsiteHasNoStores(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getStoreIds')->willReturn([]);
        $this->storeManager->method('getWebsite')->willReturn($website);

        $this->assertSame('not-connected', $this->service->run()['status']);
    }

    /**
     * @return void
     */
    public function testReturnsEmptyWhenNoOrdersMatch(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([], 0));

        $this->assertSame('empty', $this->service->run()['status']);
    }

    /**
     * @return void
     */
    public function testReturnsStartedAndCountsSyncedOrdersOnHappyPath(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')
            ->willReturn($this->makeCollection([$this->makeOrder(), $this->makeOrder()], 2));

        $this->productDataResolver->expects($this->once())->method('prime');
        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')
            ->with(['orders' => [['externalOrderId' => '1'], ['externalOrderId' => '1']]]);

        $result = $this->service->run();

        $this->assertSame('started', $result['status']);
        $this->assertSame(2, $result['total']);
    }

    /**
     * @return void
     */
    public function testReturnsFailedWhenANonRetryableApiErrorStopsTheFirstPage(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')
            ->willReturn($this->makeCollection([$this->makeOrder()], 1));
        $this->apiClient->method('ordersBulkUpdate')
            ->willThrowException(new ApiException('Bad request', false, 400));

        $result = $this->service->run();

        $this->assertSame('failed', $result['status']);
        $this->assertInstanceOf(ApiException::class, $result['error']);
    }

    /**
     * @return void
     */
    public function testBatchSizeOverrideIsCappedAt1000(): void
    {
        $this->stubConnectedWebsite();
        $collection = $this->makeCollection([$this->makeOrder()], 1);
        $collection->expects($this->once())->method('setPageSize')->with(1000)->willReturnSelf();
        $this->orderCollectionFactory->method('create')->willReturn($collection);

        $this->service->run(5000);
    }
}
