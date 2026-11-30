<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue\Consumer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Consumer\PendingResyncConsumer;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PendingResyncConsumerTest extends TestCase
{
    private Config&MockObject $config;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private PendingDeleteTracker&MockObject $pendingDeleteTracker;
    private PendingOrderResyncTracker&MockObject $pendingOrderResyncTracker;
    private Publisher&MockObject $publisher;
    private RetryQueue&MockObject $retryQueue;
    private Logger&MockObject $logger;
    private PendingResyncConsumer $consumer;

    /**
     * @var list<array{0: string, 1: array<string, mixed>}>
     */
    private array $published = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config                    = $this->createMock(Config::class);
        $this->pendingResyncTracker      = $this->createMock(PendingResyncTracker::class);
        $this->pendingDeleteTracker      = $this->createMock(PendingDeleteTracker::class);
        $this->pendingOrderResyncTracker = $this->createMock(PendingOrderResyncTracker::class);
        $this->publisher                 = $this->createMock(Publisher::class);
        $this->logger                    = $this->createMock(Logger::class);
        $this->retryQueue                = $this->createMock(RetryQueue::class);

        $this->publisher->method('publish')->willReturnCallback(
            function (string $topic, array $payload): void {
                $this->published[] = [$topic, $payload];
            }
        );

        $this->consumer = $this->makeConsumer($this->publisher);
    }

    /**
     * @param Publisher $publisher
     * @return PendingResyncConsumer
     */
    private function makeConsumer(Publisher $publisher): PendingResyncConsumer
    {
        return new PendingResyncConsumer(
            $this->config,
            $this->pendingResyncTracker,
            $this->pendingDeleteTracker,
            $this->pendingOrderResyncTracker,
            $publisher,
            $this->retryQueue,
            new Json(),
            $this->logger
        );
    }

    /**
     * @param int $batchSize
     * @return void
     */
    private function enable(int $batchSize = 500): void
    {
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getPendingResyncBatchSize')->willReturn($batchSize);
    }

    /**
     * @return void
     */
    public function testReplaysEachKindOntoItsSyncTopicAndRemovesTheReplayedRows(): void
    {
        $this->enable();
        $this->pendingResyncTracker->method('getBatch')->with(500)->willReturn([55 => false, 56 => true]);
        $this->pendingDeleteTracker->method('getBatch')->with(500)->willReturn([
            ['customer_id' => 77, 'erase' => true, 'store_id' => 2],
        ]);
        $this->pendingOrderResyncTracker->method('getBatch')->with(500)->willReturn([88]);

        $this->pendingResyncTracker->expects($this->once())->method('deleteReplayed')->with([55 => false, 56 => true]);
        $this->pendingDeleteTracker->expects($this->once())->method('delete')->with([77]);
        $this->pendingOrderResyncTracker->expects($this->once())->method('delete')->with([88]);

        $this->consumer->process('[]');

        $this->assertSame([
            ['yespo.contact.sync', ['customer_id' => 55]],
            ['yespo.contact.sync', ['customer_id' => 56, 'reset_absent' => true]],
            ['yespo.contact.delete', ['customer_id' => 77, 'erase' => true, 'storeId' => 2]],
            ['yespo.order.sync', ['order_id' => 88]],
        ], $this->published);
    }

    /**
     * @return void
     */
    public function testQueuesTheNextBatchWhileAFullBatchWasRead(): void
    {
        $this->enable(2);
        $this->pendingResyncTracker->method('getBatch')->willReturn([55 => false, 56 => false]);
        $this->pendingDeleteTracker->method('getBatch')->willReturn([]);
        $this->pendingOrderResyncTracker->method('getBatch')->willReturn([]);

        $this->consumer->process('[]');

        $this->assertSame(['yespo.pending.resync', []], end($this->published));
    }

    /**
     * @return void
     */
    public function testStopsWhenEveryTrackerReturnedLessThanABatch(): void
    {
        $this->enable(2);
        $this->pendingResyncTracker->method('getBatch')->willReturn([55 => false]);
        $this->pendingDeleteTracker->method('getBatch')->willReturn([]);
        $this->pendingOrderResyncTracker->method('getBatch')->willReturn([88]);

        $this->consumer->process('[]');

        $this->assertNotContains(['yespo.pending.resync', []], $this->published);
    }

    /**
     * @return void
     */
    public function testKeepsThePendingRowsWhenDataSyncWasPausedAgain(): void
    {
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);

        $this->pendingResyncTracker->expects($this->never())->method('getBatch');
        $this->pendingResyncTracker->expects($this->never())->method('deleteReplayed');

        $this->consumer->process('[]');

        $this->assertSame([], $this->published);
    }

    /**
     * @return Publisher&MockObject
     */
    private function makeFailingPublisher(): Publisher&MockObject
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->method('publish')->willThrowException(new \RuntimeException('Broker unavailable'));
        return $publisher;
    }

    /**
     * @return void
     */
    public function testAFailedPublishKeepsTheBatchAndSchedulesARetryWithoutRethrowing(): void
    {
        $this->enable();
        $this->pendingResyncTracker->method('getBatch')->willReturn([55 => false]);

        $this->pendingResyncTracker->expects($this->never())->method('deleteReplayed');
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('Broker unavailable'));
        $this->retryQueue->expects($this->once())->method('createFirstFailure')->with('yespo.pending.resync', []);

        $this->makeConsumer($this->makeFailingPublisher())->process('[]');
    }

    /**
     * @return void
     */
    public function testAFailedRetryRecordsTheAttempt(): void
    {
        $this->enable();
        $this->pendingResyncTracker->method('getBatch')->willReturn([55 => false]);

        $this->retryQueue->expects($this->once())->method('recordAttemptFailure')
            ->with(9, EventCode::DATA_SYNC_FAILED, $this->stringContains('Broker unavailable'));
        $this->retryQueue->expects($this->never())->method('createFirstFailure');

        $this->makeConsumer($this->makeFailingPublisher())->process('{"_retry_id":9}');
    }

    /**
     * @return void
     */
    public function testASuccessfulRetryRemovesItsRetryRow(): void
    {
        $this->enable();
        $this->pendingResyncTracker->method('getBatch')->willReturn([]);
        $this->pendingDeleteTracker->method('getBatch')->willReturn([]);
        $this->pendingOrderResyncTracker->method('getBatch')->willReturn([]);

        $this->retryQueue->expects($this->once())->method('delete')->with(9);

        $this->consumer->process('{"_retry_id":9}');
    }
}
