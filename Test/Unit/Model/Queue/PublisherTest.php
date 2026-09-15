<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PublisherTest extends TestCase
{
    private PublisherInterface&MockObject $publisher;
    private SerializerInterface&MockObject $serializer;
    private Publisher $queuePublisher;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->publisher      = $this->createMock(PublisherInterface::class);
        $this->serializer     = $this->createMock(SerializerInterface::class);
        $this->queuePublisher = new Publisher($this->publisher, $this->serializer);
    }

    /**
     * @return void
     */
    public function testPublishSerializesPayloadAndPublishesToTopic(): void
    {
        $data = ['customer_id' => 5];
        $this->serializer->expects($this->once())->method('serialize')
            ->with($data)
            ->willReturn('{"customer_id":5}');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', '{"customer_id":5}');

        $this->queuePublisher->publish('yespo.contact.sync', $data);
    }
}
