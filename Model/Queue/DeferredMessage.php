<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;

/**
 * A serialized queue message held back until the open DB transaction is committed.
 */
class DeferredMessage
{
    /**
     * @param PublisherInterface $publisher
     * @param string $topic
     * @param string $message
     */
    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly string $topic,
        private readonly string $message
    ) {
    }

    /**
     * @return void
     */
    public function send(): void
    {
        $this->publisher->publish($this->topic, $this->message);
    }
}
