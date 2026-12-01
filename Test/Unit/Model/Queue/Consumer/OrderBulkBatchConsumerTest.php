<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue\Consumer;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Order\DownloadablePurchasedLinksResolver;
use Yespo\Cdp\Model\Order\OrderProductDataResolver;
use Yespo\Cdp\Model\Queue\Consumer\OrderBulkBatchConsumer;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Model\Order\FailedOrdersExtractor;
use Yespo\Cdp\Model\Order\OrderPagePreloader;
use Yespo\Cdp\Model\Queue\BulkPageCursor;

class OrderBulkBatchConsumerTest extends TestCase
{
    private BulkPageCursor&MockObject $pageCursor;
    private SerializerInterface&MockObject $serializer;
    private OrderCollectionFactory&MockObject $orderCollectionFactory;
    private StoreManagerInterface&MockObject $storeManager;
    private OrderMapper&MockObject $orderMapper;
    private OrderProductDataResolver&MockObject $productDataResolver;
    private DownloadablePurchasedLinksResolver&MockObject $downloadableLinksResolver;
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private Publisher&MockObject $publisher;
    private RetryQueue&MockObject $retryQueue;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private OrderPagePreloader&MockObject $orderPagePreloader;
    private OrderBulkBatchConsumer $consumer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->pageCursor = $this->createMock(BulkPageCursor::class);
        $this->serializer             = $this->createMock(SerializerInterface::class);
        $this->orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $this->storeManager           = $this->createMock(StoreManagerInterface::class);
        $this->orderMapper            = $this->createMock(OrderMapper::class);
        $this->productDataResolver    = $this->createMock(OrderProductDataResolver::class);
        $this->downloadableLinksResolver = $this->createMock(DownloadablePurchasedLinksResolver::class);
        $this->apiClient              = $this->createMock(ApiClientInterface::class);
        $this->config                 = $this->createMock(Config::class);
        $this->dataSyncState          = $this->createMock(DataSyncState::class);
        $this->publisher              = $this->createMock(Publisher::class);
        $this->retryQueue             = $this->createMock(RetryQueue::class);
        $this->monitoringLogger       = $this->createMock(MonitoringLogger::class);
        $this->logger                 = $this->createMock(Logger::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getOrdersRunBatchSize')->willReturn(1000);
        $this->config->method('getOrdersSynchronized')->willReturn(0);
        $this->config->method('getOrdersSuccess')->willReturn(0);
        $this->config->method('getOrdersFailed')->willReturn(0);
        $this->config->method('getDataSyncRunId')->willReturn(7);
        $this->orderMapper->method('isSyncable')->willReturn(true);
        $this->orderMapper->method('map')->willReturn(['externalOrderId' => '1']);

        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getStoreIds')->willReturn([1]);
        $this->storeManager->method('getWebsite')->willReturn($website);

        $this->orderPagePreloader = $this->createMock(OrderPagePreloader::class);
        $this->consumer = $this->makeConsumer();
    }

    /**
     * @return OrderBulkBatchConsumer
     */
    private function makeConsumer(): OrderBulkBatchConsumer
    {
        return new OrderBulkBatchConsumer(
            $this->serializer,
            $this->orderCollectionFactory,
            $this->storeManager,
            $this->orderMapper,
            $this->productDataResolver,
            $this->downloadableLinksResolver,
            $this->apiClient,
            $this->config,
            $this->dataSyncState,
            $this->publisher,
            $this->retryQueue,
            $this->monitoringLogger,
            $this->logger,
            new FailedOrdersExtractor(),
            $this->orderPagePreloader,
            $this->pageCursor
        );
    }

    /**
     * @param list<Order&MockObject> $pageOrders
     * @param int $totalSize
     * @return OrderCollection&MockObject
     */
    private function makeCollection(array $pageOrders, int $totalSize = 100000): OrderCollection&MockObject
    {
        $collection = $this->createMock(OrderCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('setCurPage')->willReturnSelf();
        $collection->method('getSize')->willReturn($totalSize);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($pageOrders));
        return $collection;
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

    public function testProcessBatchDoesNothingWhenDataSyncDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->consumer = $this->makeConsumer();
        $this->orderCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchDoesNothingWhenBatchNumberMissingOrZero(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 0]);
        $this->orderCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{}');
    }

    public function testProcessBatchSkipsWhenContactImportIsNotCompleteYet(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(false);
        $this->consumer = $this->makeConsumer();
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);

        $this->orderCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchSkipsStaleRunAndDeletesRetryRowWhenPresent(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, 'run_id' => 5, '_retry_id' => 9]);

        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->orderCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->consumer->processBatch('{"batch":2,"run_id":5,"_retry_id":9}');
    }

    public function testProcessBatchDoesNothingWhenNoConnectedWebsite(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);
        $this->consumer = $this->makeConsumer();
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);

        $this->orderCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchFinishesImportWhenNoOrderIsLeftAfterTheLastSent(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([], 0));
        $this->config->method('getOrdersTotalRaw')->willReturn(500);

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'orders_all_batches_dispatched' => true,
            'orders_row_state'              => Config::DATA_SYNC_STATE_SUCCESS,
            'orders_import_complete'        => true,
            'data_sync_state'               => Config::DATA_SYNC_STATE_SUCCESS,
        ]);
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":2}');
    }

    public function testProcessBatchFinishesImportAndDeletesRetryRowWhenPageIsEmpty(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 3, '_retry_id' => 4]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([], 100000));

        $this->retryQueue->expects($this->once())->method('delete')->with(4);
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'orders_all_batches_dispatched' => true,
            'orders_row_state'              => Config::DATA_SYNC_STATE_SUCCESS,
            'orders_import_complete'        => true,
            'data_sync_state'               => Config::DATA_SYNC_STATE_SUCCESS,
        ]);

        $this->consumer->processBatch('{"batch":3,"_retry_id":4}');
    }

    /**
     * @return void
     */
    public function testProcessBatchPagesAfterTheLastSentOrderAndStoresTheNewPosition(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 3]);
        $this->pageCursor->expects($this->once())->method('ordersAfterId')
            ->with(3, [1], $this->anything())->willReturn(900);
        $order = $this->makeOrder();
        $order->method('getId')->willReturn(955);

        $collection = $this->makeCollection([$order]);
        $filters    = [];
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, mixed $condition) use (&$filters, $collection): OrderCollection {
                $filters[$field] = $condition;
                return $collection;
            }
        );
        $collection->expects($this->never())->method('getSize');
        $this->orderCollectionFactory->method('create')->willReturn($collection);
        $this->apiClient->method('ordersBulkUpdate')->willReturn([]);

        $progress = [];
        $this->dataSyncState->method('saveProgress')->willReturnCallback(
            function (array $values) use (&$progress): void {
                $progress = $values;
            }
        );

        $this->consumer->processBatch('{"batch":3}');

        $this->assertSame(['gt' => 900], $filters['entity_id'] ?? null);
        $this->assertSame('955', $progress['orders_last_id'] ?? null);
        $this->assertSame('4', $progress['orders_next_batch'] ?? null);
    }

    public function testProcessBatchDispatchesNextBatchImmediatelyAfterSuccessfulPost(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2]);
        $orders = [$this->makeOrder(), $this->makeOrder()];
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection($orders));

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')->willReturn(['failedOrders' => []]);

        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['orders_next_batch' => '3', 'orders_last_id' => '0']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['orders_synchronized' => 2, 'orders_success' => 2, 'orders_failed' => 0]);
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::SEND_ORDERS_BULK_SUCCESS, $this->anything());
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.bulk_batch', ['batch' => 3]);

        $this->consumer->processBatch('{"batch":2}');
    }

    public function testProcessBatchPreloadsThePageOnce(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $orders = [$this->makeOrder(), $this->makeOrder()];
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection($orders));
        $this->apiClient->method('ordersBulkUpdate')->willReturn([]);

        $this->orderPagePreloader->expects($this->once())->method('preload')->with($orders);

        $this->consumer->processBatch('{"batch":1}');
    }

    /**
     * @return void
     */
    public function testProcessBatchClearsTheProductAndLinkCachesBeforePrimingThePage(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));
        $this->apiClient->method('ordersBulkUpdate')->willReturn([]);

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

        $this->consumer->processBatch('{"batch":1}');

        $this->assertSame(['products.reset', 'links.reset', 'products.prime', 'links.prime'], $calls);
    }

    public function testProcessBatchChainsNextBatchCarryingTheRunId(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, 'run_id' => 7]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));
        $this->apiClient->method('ordersBulkUpdate')->willReturn(['failedOrders' => []]);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.bulk_batch', ['batch' => 3, 'run_id' => 7]);

        $this->consumer->processBatch('{"batch":2,"run_id":7}');
    }

    public function testProcessBatchCountsFailedOrdersFromSynchronousResponse(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $orders = [$this->makeOrder(), $this->makeOrder()];
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection($orders));

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getOrdersRunBatchSize')->willReturn(1000);
        $this->config->method('getOrdersSynchronized')->willReturn(0);
        $this->config->method('getOrdersSuccess')->willReturn(10);
        $this->config->method('getOrdersFailed')->willReturn(3);
        $this->consumer = $this->makeConsumer();

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')->willReturn([
            'failedOrders' => [
                ['order' => ['externalOrderId' => '9'], 'error' => 'invalid data'],
            ],
        ]);

        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with(['orders_next_batch' => '2', 'orders_last_id' => '0']);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['orders_synchronized' => 2, 'orders_success' => 1, 'orders_failed' => 1]);

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchDoesNotPublishNextBatchWhenDisabledBetweenBatches(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));
        $this->apiClient->method('ordersBulkUpdate')->willReturn(['failedOrders' => []]);

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturnOnConsecutiveCalls(true, false);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getOrdersRunBatchSize')->willReturn(1000);
        $this->config->method('getOrdersSynchronized')->willReturn(0);
        $this->config->method('getOrdersSuccess')->willReturn(0);
        $this->config->method('getOrdersFailed')->willReturn(0);
        $this->consumer = $this->makeConsumer();

        $this->dataSyncState->expects($this->once())->method('saveProgress')
            ->with($this->arrayHasKey('orders_next_batch'));
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchDefersRetryableFailureInsteadOfRetryingInProcess(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')
            ->willThrowException(new ApiException('Rate limited', true, 429));

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.order.bulk_batch', ['batch' => 1], \Yespo\Cdp\Model\Queue\RetryQueue::PROFILE_BULK);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchSucceedsOnRedeliveredRetryAndDeletesTheRetryRow(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, '_retry_id' => 42]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')->willReturn(['failedOrders' => []]);

        $this->retryQueue->expects($this->once())->method('delete')->with(42);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.bulk_batch', ['batch' => 2]);

        $this->consumer->processBatch('{"batch":1,"_retry_id":42}');
    }

    public function testProcessBatchFailsOnceRetryQueueReportsAttemptsExhausted(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, '_retry_id' => 42]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')
            ->willThrowException(new ApiException('Server error', true, 503));
        $this->retryQueue->method('recordAttemptFailure')->willReturn(true);

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1,"_retry_id":42}');
    }

    public function testProcessBatchStopsImmediatelyOnHttp400WithoutRetry(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')
            ->willThrowException(new ApiException('Bad request', false, 400));
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_HTTP_400,
        ]);
        $this->dataSyncState->expects($this->never())->method('saveProgress');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    public function testProcessBatchSetsInvalidKeyErrorTypeOnHttp401WithoutRetry(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')
            ->willThrowException(new ApiException('Unauthorized', false, 401));

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":1}');
    }

    /**
     * @return void
     */
    public function testARetriedBatchThatThrowsDropsItsRetryRow(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, '_retry_id' => 77]);
        $this->orderCollectionFactory->method('create')->willThrowException(new \RuntimeException('boom'));

        $this->retryQueue->expects($this->once())->method('delete')->with(77);
        $this->dataSyncState->expects($this->once())->method('save')
            ->with($this->callback(static fn (array $values): bool =>
                $values['orders_row_state'] === Config::DATA_SYNC_STATE_ERROR));

        $this->consumer->processBatch('{"batch":1,"_retry_id":77}');
    }

    public function testProcessBatchCatchesUnexpectedExceptionAndSavesErrorState(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->orderCollectionFactory->method('create')->willThrowException(new \RuntimeException('boom'));

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('order bulk batch #1 failed'));
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_ORDERS_BULK_FAILED, $this->stringContains('boom'), $this->anything());

        $this->consumer->processBatch('{"batch":1}');
    }

    /**
     * @return void
     */
    public function testAnUnreadableBatchMessageIsSkippedWithoutAnException(): void
    {
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('Unable to unserialize value.'));
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->consumer->processBatch('not json');
        $this->addToAssertionCount(1);
    }

    /**
     * @return void
     */
    public function testProcessBatchDropsTheRetryRowWhenDataSyncDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->consumer = $this->makeConsumer();
        $this->serializer->method('unserialize')->willReturn(['batch' => 3, 'run_id' => 1, '_retry_id' => 12]);

        $this->retryQueue->expects($this->once())->method('delete')->with(12);
        $this->orderCollectionFactory->expects($this->never())->method('create');

        $this->consumer->processBatch('{}');
    }

    /**
     * @return void
     */
    public function testProcessBatchIsDeferredWithoutSpendingAnAttemptWhilePausedByConnectionFailures(): void
    {
        $this->config->method('isPausedRaw')->willReturn(true);
        $this->serializer->method('unserialize')->willReturn(['batch' => 3, 'run_id' => 7]);

        $this->retryQueue->expects($this->once())->method('createDeferred')
            ->with('yespo.order.bulk_batch', ['batch' => 3, 'run_id' => 7]);
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->orderCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->consumer->processBatch('{}');
    }

    /**
     * @return void
     */
    public function testARedeliveredBatchKeepsItsLeasedRetryRowWhilePaused(): void
    {
        $this->config->method('isPausedRaw')->willReturn(true);
        $this->serializer->method('unserialize')->willReturn(['batch' => 3, 'run_id' => 7, '_retry_id' => 12]);

        $this->retryQueue->expects($this->never())->method('createDeferred');
        $this->retryQueue->expects($this->never())->method('delete');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->consumer->processBatch('{}');
    }

    /**
     * @return void
     */
    public function testProcessBatchDoesNotRecordProgressWhenDisconnectedWhileTheRequestWasInFlight(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, 'run_id' => 7]);
        $this->orderCollectionFactory->method('create')->willReturn($this->makeCollection([$this->makeOrder()]));

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isConnectedRaw')->willReturn(false);
        $this->config->method('getDataSyncRunId')->willReturnOnConsecutiveCalls(7, 0);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('getOrdersRunBatchSize')->willReturn(1000);
        $this->consumer = $this->makeConsumer();

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')->willReturn(['failedOrders' => []]);
        $this->dataSyncState->expects($this->never())->method('saveProgress');
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":2,"run_id":7}');
    }

    /**
     * @return void
     */
    public function testProcessBatchSkipsABatchThatWasAlreadyDispatched(): void
    {
        $this->serializer->method('unserialize')->willReturn(['batch' => 2, '_retry_id' => 31]);

        $this->config = $this->createMock(Config::class);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('getOrdersNextBatch')->willReturn(3);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('getOrdersRunBatchSize')->willReturn(1000);
        $this->consumer = $this->makeConsumer();

        $this->orderCollectionFactory->expects($this->never())->method('create');
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');
        $this->retryQueue->expects($this->once())->method('delete')->with(31);
        $this->publisher->expects($this->never())->method('publish');

        $this->consumer->processBatch('{"batch":2}');
    }
}
