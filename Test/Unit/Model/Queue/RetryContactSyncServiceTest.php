<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryContactSyncService;
use Yespo\Cdp\Model\Queue\RetryQueue;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RetryContactSyncServiceTest extends TestCase
{
    private RetryQueue&MockObject $retryQueue;
    private Publisher&MockObject $publisher;
    private RetryContactSyncService $service;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->retryQueue = $this->createMock(RetryQueue::class);
        $this->publisher   = $this->createMock(Publisher::class);
        $this->service     = new RetryContactSyncService($this->retryQueue, $this->publisher);
    }

    /**
     * @return void
     */
    public function testRunReschedulesAndRepublishesEachDueRowWithRetryIdMerged(): void
    {
        $this->retryQueue->method('getDueRows')->with(100)->willReturn([
            ['retry_id' => 7, 'topic' => 'yespo.contact.sync', 'payload' => ['customer_id' => 5]],
            ['retry_id' => 9, 'topic' => 'yespo.contact.delete', 'payload' => ['customer_id' => 8, 'erase' => true]],
        ]);

        $rescheduledIds = [];
        $this->retryQueue->expects($this->exactly(2))->method('reschedule')->willReturnCallback(
            function (int $retryId) use (&$rescheduledIds): void {
                $rescheduledIds[] = $retryId;
            }
        );

        $publishedCalls = [];
        $this->publisher->expects($this->exactly(2))->method('publish')->willReturnCallback(
            function (string $topic, array $payload) use (&$publishedCalls): void {
                $publishedCalls[] = [$topic, $payload];
            }
        );

        $this->service->run();

        $this->assertSame([7, 9], $rescheduledIds);
        $this->assertSame([
            ['yespo.contact.sync', ['customer_id' => 5, '_retry_id' => 7]],
            ['yespo.contact.delete', ['customer_id' => 8, 'erase' => true, '_retry_id' => 9]],
        ], $publishedCalls);
    }

    /**
     * @return void
     */
    public function testRunDoesNothingWhenNoRowsDue(): void
    {
        $this->retryQueue->method('getDueRows')->willReturn([]);
        $this->retryQueue->expects($this->never())->method('reschedule');
        $this->publisher->expects($this->never())->method('publish');

        $this->service->run();
    }
}
