<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\CallbackPool;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PublisherTest extends TestCase
{
    private PublisherInterface&MockObject $publisher;
    private SerializerInterface&MockObject $serializer;
    private AdapterInterface&MockObject $connection;
    private Publisher $queuePublisher;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->publisher      = $this->createMock(PublisherInterface::class);
        $this->serializer     = $this->createMock(SerializerInterface::class);
        $this->connection     = $this->createMock(AdapterInterface::class);
        $resource             = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $this->queuePublisher = new Publisher($this->publisher, $this->serializer, $resource);
    }

    /**
     * @return void
     */
    public function testPublishSerializesPayloadAndPublishesToTopic(): void
    {
        $this->connection->method('getTransactionLevel')->willReturn(0);
        $data = ['customer_id' => 5];
        $this->serializer->expects($this->once())->method('serialize')
            ->with($data)
            ->willReturn('{"customer_id":5}');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', '{"customer_id":5}');

        $this->queuePublisher->publish('yespo.contact.sync', $data);
    }

    /**
     * @return void
     */
    public function testPublishInsideTransactionWaitsForTheCommit(): void
    {
        $this->connection->method('getTransactionLevel')->willReturn(1);
        $this->serializer->method('serialize')->willReturn('{"order_id":9}');
        $sent = [];
        $this->publisher->method('publish')->willReturnCallback(
            static function (string $topic, string $message) use (&$sent): void {
                $sent[] = [$topic, $message];
            }
        );

        $this->queuePublisher->publish('yespo.order.sync', ['order_id' => 9]);
        $this->assertSame([], $sent);

        foreach (CallbackPool::get(spl_object_hash($this->connection)) as $callback) {
            $callback();
        }
        CallbackPool::clear(spl_object_hash($this->connection));

        $this->assertSame([['yespo.order.sync', '{"order_id":9}']], $sent);
    }

    /**
     * @return void
     */
    public function testRollbackDropsTheDeferredMessage(): void
    {
        $this->connection->method('getTransactionLevel')->willReturn(1);
        $this->serializer->method('serialize')->willReturn('{}');
        $this->publisher->expects($this->never())->method('publish');

        $this->queuePublisher->publish('yespo.contact.sync', []);
        CallbackPool::clear(spl_object_hash($this->connection));

        $this->assertSame([], CallbackPool::get(spl_object_hash($this->connection)));
    }
}
