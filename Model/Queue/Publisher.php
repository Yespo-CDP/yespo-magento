<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Model\CallbackPool;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Serializes a message and publishes it to a Yespo queue topic once the open DB transaction is committed.
 */
class Publisher
{
    /**
     * @param PublisherInterface $publisher
     * @param SerializerInterface $serializer
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly SerializerInterface $serializer,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Publishes after the open transaction commits; a rollback drops the message.
     *
     * @param string $topic
     * @param array<string, mixed> $data
     * @return void
     */
    public function publish(string $topic, array $data): void
    {
        $message    = (string) $this->serializer->serialize($data);
        $connection = $this->resource->getConnection();

        if ($connection->getTransactionLevel() > 0) {
            CallbackPool::attach(spl_object_hash($connection), [new DeferredMessage($this->publisher, $topic, $message), 'send']);
            return;
        }

        $this->publisher->publish($topic, $message);
    }
}
