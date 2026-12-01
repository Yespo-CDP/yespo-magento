<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\DownloadablePurchasedLinksResolver;
use Yespo\Cdp\Model\Order\OrderBulkSyncService;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Order\OrderProductDataResolver;
use Yespo\Cdp\Model\Queue\Sleeper;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Model\Order\FailedOrdersExtractor;
use Yespo\Cdp\Model\Order\OrderPagePreloader;

class OrderBulkSyncServiceTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private OrderMapper&MockObject $orderMapper;
    private OrderProductDataResolver&MockObject $productDataResolver;
    private DownloadablePurchasedLinksResolver&MockObject $downloadableLinksResolver;
    private OrderCollectionFactory&MockObject $orderCollectionFactory;
    private StoreManagerInterface&MockObject $storeManager;
    private MonitoringLogger&MockObject $monitoringLogger;
    private OrderPagePreloader&MockObject $orderPagePreloader;
    private Sleeper&MockObject $sleeper;
    private OrderBulkSyncService $service;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient              = $this->createMock(ApiClientInterface::class);
        $this->config                 = $this->createMock(Config::class);
        $this->orderMapper            = $this->createMock(OrderMapper::class);
        $this->productDataResolver    = $this->createMock(OrderProductDataResolver::class);
        $this->downloadableLinksResolver = $this->createMock(DownloadablePurchasedLinksResolver::class);
        $this->orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $this->storeManager           = $this->createMock(StoreManagerInterface::class);
        $this->monitoringLogger       = $this->createMock(MonitoringLogger::class);
        $this->monitoringLogger->method('buildData')->willReturn('{}');

        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getOrdersBulkBatchSize')->willReturn(1000);
        $this->orderMapper->method('isSyncable')->willReturn(true);
        $this->orderMapper->method('map')->willReturn(['externalOrderId' => '1']);

        $this->orderPagePreloader = $this->createMock(OrderPagePreloader::class);
        $this->sleeper            = $this->createMock(Sleeper::class);
        $this->service = new OrderBulkSyncService(
            $this->apiClient,
            $this->config,
            $this->orderMapper,
            $this->productDataResolver,
            $this->downloadableLinksResolver,
            $this->orderCollectionFactory,
            $this->storeManager,
            $this->monitoringLogger,
            new FailedOrdersExtractor(),
            $this->orderPagePreloader,
            $this->sleeper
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
    public function testSendsNothingWhileTheAdminImportIsRunning(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('getDataSyncStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->assertSame('import-running', $this->service->run()['status']);
    }

    /**
     * @return void
     */
    public function testSendsNothingWhileTheIntegrationIsPaused(): void
    {
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('isPausedRaw')->willReturn(true);
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->assertSame('paused', $this->service->run()['status']);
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
     * Skipping orders with an unmapped status is not a failed sync
     *
     * @return void
     */
    public function testOnlyUnmappedStatusesAreReportedAsSkippedNotFailed(): void
    {
        $mapper = $this->createMock(OrderMapper::class);
        $mapper->method('isSyncable')->willReturn(false);
        $service = new OrderBulkSyncService(
            $this->apiClient,
            $this->config,
            $mapper,
            $this->productDataResolver,
            $this->downloadableLinksResolver,
            $this->orderCollectionFactory,
            $this->storeManager,
            $this->monitoringLogger,
            new FailedOrdersExtractor(),
            $this->orderPagePreloader,
            $this->sleeper
        );
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')
            ->willReturn($this->makeCollection([$this->makeOrder()], 1));
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->assertSame('unmapped', $service->run()['status']);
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
    public function testClearsTheProductAndLinkCachesBeforePrimingEachPage(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()], 1));

        $calls = [];
        $record = static function (string $call) use (&$calls): \Closure {
            return static function () use (&$calls, $call): void {
                $calls[] = $call;
            };
        };
        $this->productDataResolver->method('reset')->willReturnCallback($record('products.reset'));
        $this->productDataResolver->method('prime')->willReturnCallback($record('products.prime'));
        $this->downloadableLinksResolver->method('reset')->willReturnCallback($record('links.reset'));
        $this->downloadableLinksResolver->method('prime')->willReturnCallback($record('links.prime'));

        $this->service->run();

        $this->assertSame(['products.reset', 'links.reset', 'products.prime', 'links.prime'], $calls);
    }

    /**
     * @return void
     */
    public function testPreloadsThePageBeforeReadingItsItems(): void
    {
        $this->stubConnectedWebsite();
        $orders = [$this->makeOrder(), $this->makeOrder()];
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection($orders, 2));

        $calls = [];
        $this->orderPagePreloader->expects($this->once())->method('preload')->with($orders)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'preload';
            });
        $this->productDataResolver->method('prime')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'prime';
        });

        $this->service->run();

        $this->assertSame(['preload', 'prime'], $calls);
    }

    /**
     * @return void
     */
    public function testPrimesProductDataSeparatelyForEachStoreOfThePage(): void
    {
        $this->stubConnectedWebsite();
        $orders = [];
        foreach ([[1, 11, 100], [2, 12, 200]] as [$storeId, $orderId, $productId]) {
            $item = $this->createMock(\Magento\Sales\Model\Order\Item::class);
            $item->method('getProductId')->willReturn($productId);
            $item->method('getChildrenItems')->willReturn([]);
            $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
            $order->method('getId')->willReturn($orderId);
            $order->method('getStoreId')->willReturn($storeId);
            $order->method('getAllVisibleItems')->willReturn([$item]);
            $orders[] = $order;
        }
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection($orders, 2));

        $primed = [];
        $this->productDataResolver->method('prime')->willReturnCallback(
            function (array $productIds, int $storeId) use (&$primed): void {
                $primed[] = [$productIds, $storeId];
            }
        );

        $this->service->run();

        $this->assertSame([[[100], 1], [[200], 2]], $primed);
    }

    /**
     * @return void
     */
    public function testOrdersRejectedInFailedOrdersAreNotCountedAsSynced(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')
            ->willReturn($this->makeCollection([$this->makeOrder(), $this->makeOrder()], 2));
        $this->apiClient->method('ordersBulkUpdate')->willReturn(['failedOrders' => [
            ['order' => ['externalOrderId' => '1'], 'error' => 'Invalid date format'],
        ]]);
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with($this->anything(), $this->stringContains('Invalid date format'), $this->anything());

        $result = $this->service->run();

        $this->assertSame('started', $result['status']);
        $this->assertSame(1, $result['total']);
        $this->assertSame(1, $result['rejected'] ?? null);
        $this->assertInstanceOf(ApiException::class, $result['error']);
        $this->assertStringContainsString('Invalid date format', $result['error']->getMessage());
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
     * @param int $pages
     * @return OrderCollection&MockObject
     */
    private function makePagedCollection(int $pages): OrderCollection&MockObject
    {
        $collection = $this->createMock(OrderCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('setCurPage')->willReturnSelf();
        $collection->method('clear')->willReturnSelf();
        $collection->method('getSize')->willReturn($pages);
        $collection->method('getLastPageNumber')->willReturn($pages);
        $collection->method('getIterator')->willReturnCallback(fn (): \ArrayIterator => new \ArrayIterator([$this->makeOrder()]));
        return $collection;
    }

    /**
     * @return void
     */
    public function testInvalidKeyStopsAtOnceWithoutRetrying(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')->willReturn($this->makePagedCollection(3));
        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')
            ->willThrowException(new ApiException('HTTP 401', false, 401));
        $this->sleeper->expects($this->never())->method('sleep');

        $result = $this->service->run();

        $this->assertSame('failed', $result['status']);
        $this->assertInstanceOf(ApiException::class, $result['error']);
        $this->assertSame(401, $result['error']->getCode());
    }

    /**
     * @return void
     */
    public function testRateLimitedPageWaitsForTheRetryAfter(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')->willReturn($this->makePagedCollection(1));
        $this->apiClient->method('ordersBulkUpdate')->willReturnOnConsecutiveCalls(
            $this->throwException(new ApiException('HTTP 429', true, 429, null, 20)),
            []
        );
        $this->sleeper->expects($this->once())->method('sleep')->with(20);

        $this->assertSame('started', $this->service->run()['status']);
    }

    /**
     * @return void
     */
    public function testRateLimitedPageIsRetriedAndThenSent(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')->willReturn($this->makePagedCollection(1));
        $calls = 0;
        $this->apiClient->method('ordersBulkUpdate')->willReturnCallback(function () use (&$calls): array {
            if (++$calls <= 2) {
                throw new ApiException('HTTP 429', true, 429);
            }
            return [];
        });
        $this->sleeper->expects($this->exactly(2))->method('sleep')->with(3);

        $result = $this->service->run();

        $this->assertSame(3, $calls);
        $this->assertSame('started', $result['status']);
        $this->assertSame(1, $result['total']);
        $this->assertNull($result['stoppedAtPage'] ?? null);
        $this->assertNull($result['error']);
    }

    /**
     * @return void
     */
    public function testPageThatKeepsFailingStopsTheRunAndIsReported(): void
    {
        $this->stubConnectedWebsite();
        $this->orderCollectionFactory->method('create')->willReturn($this->makePagedCollection(3));
        $calls = 0;
        $this->apiClient->method('ordersBulkUpdate')->willReturnCallback(function () use (&$calls): array {
            if (++$calls === 1) {
                return [];
            }
            throw new ApiException('HTTP 503', true, 503);
        });

        $result = $this->service->run();

        $this->assertSame(6, $calls, 'page 1 once, page 2 five attempts, page 3 never');
        $this->assertSame('started', $result['status']);
        $this->assertSame(1, $result['total']);
        $this->assertSame(2, $result['stoppedAtPage'] ?? null);
        $this->assertInstanceOf(ApiException::class, $result['error']);
        $this->assertSame(503, $result['error']->getCode());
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
