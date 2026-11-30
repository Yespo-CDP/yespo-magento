<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Fixture;

use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Publisher that sends at once: a test runs in a transaction that is never committed, so a deferred message would be lost.
 */
class ImmediatePublisher extends Publisher
{
    /**
     * @param PublisherInterface $queuePublisher
     * @param SerializerInterface $messageSerializer
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly PublisherInterface $queuePublisher,
        private readonly SerializerInterface $messageSerializer,
        ResourceConnection $resource
    ) {
        parent::__construct($queuePublisher, $messageSerializer, $resource);
    }

    /**
     * @param string $topic
     * @param array<string, mixed> $data
     * @return void
     */
    public function publish(string $topic, array $data): void
    {
        $this->queuePublisher->publish($topic, (string) $this->messageSerializer->serialize($data));
    }
}
