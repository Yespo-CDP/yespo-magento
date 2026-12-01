<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue\Consumer;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Queue\Consumer\OrderConsumer;
use Yespo\Cdp\Model\Queue\InactiveMessageHolder;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Model\Order\FailedOrdersExtractor;

class OrderConsumerTest extends TestCase
{
    private SerializerInterface&MockObject $serializer;
    private OrderFactory&MockObject $orderFactory;
    private OrderMapper&MockObject $orderMapper;
    private ApiClientInterface&MockObject $apiClient;
    private RetryQueue&MockObject $retryQueue;
    private Config&MockObject $config;
    private MonitoringLogger&MockObject $monitoringLogger;
    private DataSyncState&MockObject $dataSyncState;
    private OrderConsumer $consumer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->serializer      = $this->createMock(SerializerInterface::class);
        $this->orderFactory    = $this->createMock(OrderFactory::class);
        $this->orderMapper     = $this->createMock(OrderMapper::class);
        $this->apiClient       = $this->createMock(ApiClientInterface::class);
        $this->retryQueue      = $this->createMock(RetryQueue::class);
        $this->config          = $this->createMock(Config::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->dataSyncState   = $this->createMock(DataSyncState::class);

        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getOrdersErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);
        $this->orderMapper->method('isSyncable')->willReturn(true);
        $this->orderMapper->method('map')->willReturn(['externalOrderId' => '000000401']);
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->consumer = new OrderConsumer(
            $this->serializer,
            $this->orderFactory,
            $this->createMock(OrderResource::class),
            $this->orderMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->createMock(Logger::class),
            $this->monitoringLogger,
            $this->dataSyncState,
            new FailedOrdersExtractor(),
            $this->makeHolder(true)
        );
    }

    /**
     * @param int $id
     * @return Order&MockObject
     */
    private function makeLoadedOrder(int $id): Order&MockObject
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getId')->willReturn($id);
        $this->orderFactory->method('create')->willReturn($order);
        return $order;
    }

    /**
     * @param bool $active
     * @return InactiveMessageHolder&MockObject
     */
    private function makeHolder(bool $active): InactiveMessageHolder&MockObject
    {
        $holder = $this->createMock(InactiveMessageHolder::class);
        $holder->method('isActive')->willReturn($active);
        return $holder;
    }

    /**
     * @return void
     */
    public function testDoesNothingWhenOrderIdMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 0]);
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->consumer->processSyncMessage('{}');
    }

    /**
     * @return void
     */
    public function testMessageIsHeldForReplayWhileInactive(): void
    {
        $holder   = $this->makeHolder(false);
        $consumer = new OrderConsumer(
            $this->serializer,
            $this->orderFactory,
            $this->createMock(OrderResource::class),
            $this->orderMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->createMock(Logger::class),
            $this->monitoringLogger,
            $this->dataSyncState,
            new FailedOrdersExtractor(),
            $holder
        );

        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 6]);
        $holder->expects($this->once())->method('holdOrder')->with(401);
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');
        $this->retryQueue->expects($this->once())->method('delete')->with(6);

        $consumer->processSyncMessage('{"order_id":401,"_retry_id":6}');
    }

    /**
     * @return void
     */
    public function testHttp401AfterACompleteExportKeepsTheDataSyncSectionSuccessful(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(true);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->once())->method('logError');
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->consumer->processSyncMessage('{"order_id":401}');
    }

    /**
     * @return void
     */
    public function testHttp401DuringAnUnfinishedExportPutsTheDataSyncSectionInError(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('isContactsImportCompleteRaw')->willReturn(false);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(false);

        $this->dataSyncState->expects($this->once())->method('markActiveRowInvalidKey');

        $this->consumer->processSyncMessage('{"order_id":401}');
    }

    /**
     * @return void
     */
    public function testSyncsTheOrderAndDeletesTheRetryRowOnSuccess(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 7]);
        $this->makeLoadedOrder(401);

        $this->apiClient->expects($this->once())->method('ordersBulkUpdate')
            ->with(['orders' => [['externalOrderId' => '000000401']]]);
        $this->retryQueue->expects($this->once())->method('delete')->with(7);

        $this->consumer->processSyncMessage('{"order_id":401,"_retry_id":7}');
    }

    /**
     * @return void
     */
    public function testDropsTheMapperCachesBeforeMappingTheOrder(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401]);
        $this->makeLoadedOrder(401);

        $calls = [];
        $this->orderMapper->expects($this->once())->method('resetCaches')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'reset';
            });
        $this->apiClient->method('ordersBulkUpdate')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'send';
            return [];
        });

        $this->consumer->processSyncMessage('{"order_id":401}');

        $this->assertSame(['reset', 'send'], $calls);
    }

    /**
     * @return void
     */
    public function testOrderRejectedInFailedOrdersIsReportedAndNotLoggedAsSynced(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 7]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willReturn(['failedOrders' => [[
            'order' => ['externalOrderId' => '000000401'],
            'error' => 'At least one of externalCustomerId, email or phone is required',
        ]]]);

        $logger = $this->createMock(Logger::class);
        $logger->expects($this->never())->method('info');
        $logger->expects($this->once())->method('error')->with($this->stringContains('rejected order #401'));
        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::SEND_ORDER_FAILED,
            $this->stringContains('At least one of externalCustomerId'),
            $this->anything()
        );
        $this->retryQueue->expects($this->once())->method('delete')->with(7);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');

        $consumer = new OrderConsumer(
            $this->serializer,
            $this->orderFactory,
            $this->createMock(OrderResource::class),
            $this->orderMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $logger,
            $this->monitoringLogger,
            $this->dataSyncState,
            new FailedOrdersExtractor(),
            $this->makeHolder(true)
        );
        $consumer->processSyncMessage('{"order_id":401,"_retry_id":7}');
    }

    /**
     * @return void
     */
    public function testDeletesTheRetryRowWhenTheOrderNoLongerExists(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 999, '_retry_id' => 8]);
        $this->makeLoadedOrder(0);

        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');
        $this->retryQueue->expects($this->once())->method('delete')->with(8);

        $this->consumer->processSyncMessage('{"order_id":999,"_retry_id":8}');
    }

    /**
     * @return void
     */
    public function testHttp401IsNotRetriedAndMarksDataSyncStateAsInvalidKey(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 9]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Unauthorized', false, 401));

        $this->retryQueue->expects($this->once())->method('delete')->with(9);
        $this->retryQueue->expects($this->never())->method('recordAttemptFailure');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_ORDER_FAILED, $this->anything(), $this->anything());
        $this->dataSyncState->expects($this->once())->method('markActiveRowInvalidKey');

        $this->consumer->processSyncMessage('{"order_id":401,"_retry_id":9}');
    }

    /**
     * @return void
     */
    public function testHttp401WhenAlreadyMarkedInvalidKeyDoesNotWriteStateAgain(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabledRaw')->willReturn(true);
        $config->method('isDataSyncEnabledRaw')->willReturn(true);
        $config->method('getOrdersErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);
        $consumer = new OrderConsumer(
            $this->serializer,
            $this->orderFactory,
            $this->createMock(OrderResource::class),
            $this->orderMapper,
            $this->apiClient,
            $this->retryQueue,
            $config,
            $this->createMock(Logger::class),
            $this->monitoringLogger,
            $this->dataSyncState,
            new FailedOrdersExtractor(),
            $this->makeHolder(true)
        );

        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 9]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Unauthorized', false, 401));

        $this->dataSyncState->expects($this->never())->method('save');
        $this->dataSyncState->expects($this->never())->method('markActiveRowInvalidKey');

        $consumer->processSyncMessage('{"order_id":401,"_retry_id":9}');
    }

    /**
     * @return void
     */
    public function testNonRetryableFailureIsReportedOnceAndNotRequeued(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Bad request', false, 400));

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_ORDER_FAILED, 'Bad request', $this->anything());
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->consumer->processSyncMessage('{"order_id":401}');
    }

    /**
     * @return void
     */
    public function testRetryableFailureWithoutRetryIdCreatesAFirstFailureOnTheRealtimeProfile(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Rate limited', true, 429));

        $this->retryQueue->expects($this->once())->method('createFirstFailure')
            ->with('yespo.order.sync', ['order_id' => 401], RetryQueue::PROFILE_REALTIME);

        $this->consumer->processSyncMessage('{"order_id":401}');
    }

    /**
     * @return void
     */
    public function testRetryableFailureWithRetryIdRecordsAnAttemptOnTheRealtimeProfile(): void
    {
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 5]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Server error', true, 503));

        $this->retryQueue->expects($this->once())->method('recordAttemptFailure')
            ->with(5, EventCode::SEND_ORDER_FAILED, $this->anything(), $this->anything(), RetryQueue::PROFILE_REALTIME);
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->consumer->processSyncMessage('{"order_id":401,"_retry_id":5}');
    }

    /**
     * @return void
     */
    public function testAnUnreadableMessageIsSkippedWithoutAnException(): void
    {
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('Unable to unserialize value.'));
        $this->apiClient->expects($this->never())->method('ordersBulkUpdate');

        $this->consumer->processSyncMessage('not json');
        $this->addToAssertionCount(1);
    }

    /**
     * @param InactiveMessageHolder&MockObject $holder
     * @return OrderConsumer
     */
    private function makeConsumerWith(InactiveMessageHolder&MockObject $holder): OrderConsumer
    {
        return new OrderConsumer(
            $this->serializer,
            $this->orderFactory,
            $this->createMock(OrderResource::class),
            $this->orderMapper,
            $this->apiClient,
            $this->retryQueue,
            $this->config,
            $this->createMock(Logger::class),
            $this->monitoringLogger,
            $this->dataSyncState,
            new FailedOrdersExtractor(),
            $holder
        );
    }

    /**
     * @return void
     */
    public function testHttp401KeepsTheOrderForReplay(): void
    {
        $holder = $this->makeHolder(true);
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Unauthorized', false, 401));

        $holder->expects($this->once())->method('parkOrder')->with(401);

        $this->makeConsumerWith($holder)->processSyncMessage('{}');
    }

    /**
     * @return void
     */
    public function testTheOrderIsKeptWhenRetriesAreExhausted(): void
    {
        $holder = $this->makeHolder(true);
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 5]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Server error', true, 503));
        $this->retryQueue->method('recordAttemptFailure')->willReturn(true);

        $holder->expects($this->once())->method('parkOrder')->with(401);

        $this->makeConsumerWith($holder)->processSyncMessage('{}');
    }

    /**
     * @return void
     */
    public function testTheOrderIsNotKeptWhileRetriesRemain(): void
    {
        $holder = $this->makeHolder(true);
        $this->serializer->method('unserialize')->willReturn(['order_id' => 401, '_retry_id' => 5]);
        $this->makeLoadedOrder(401);
        $this->apiClient->method('ordersBulkUpdate')->willThrowException(new ApiException('Server error', true, 503));
        $this->retryQueue->method('recordAttemptFailure')->willReturn(false);

        $holder->expects($this->never())->method('parkOrder');

        $this->makeConsumerWith($holder)->processSyncMessage('{}');
    }
}
