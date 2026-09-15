<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Class Publisher
 * @package Yespo\Cdp\Model\Queue
 */
class Publisher
{
    /**
     * @param PublisherInterface $publisher
     * @param SerializerInterface $serializer
     */
    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly SerializerInterface $serializer
    ) {
    }

    /**
     * @param string $topic
     * @param array<string, mixed> $data
     * @return void
     * @throws \InvalidArgumentException
     */
    public function publish(string $topic, array $data): void
    {
        $this->publisher->publish($topic, $this->serializer->serialize($data));
    }
}
