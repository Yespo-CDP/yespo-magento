<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Notification;

use Yespo\Cdp\Model\Config;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;

/**
 * Admin notice shown when a Yespo AMQP queue has no running consumer.
 */
class AmqpNoConsumerNotification implements MessageInterface
{
    /**
     * @param Config $config
     * @param UrlInterface $url
     */
    public function __construct(
        private readonly Config $config,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @return string
     */
    public function getIdentity(): string
    {
        return 'yespo_cdp_amqp_no_consumer';
    }

    /**
     * @return bool
     */
    public function isDisplayed(): bool
    {
        return $this->config->getAmqpNoConsumerDetectedQueueRaw() !== '';
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        $url = $this->url->getUrl('adminhtml/system_config/edit', ['section' => 'yespo_cdp']);
        return (string) __(
            'Yespo CDP amqp queue "%1" has had no consumer listening for over %2 minute(s) - even if a '
            . '<code>queue:consumers:start</code> process looks alive in the process list, it is not '
            . 'actually registered with RabbitMQ. Restart that specific consumer process. '
            . '<a href="%3">Go to Yespo CDP Settings</a>.',
            $this->config->getAmqpNoConsumerDetectedQueueRaw(),
            $this->config->getAmqpNoConsumerThresholdMinutes(),
            $url
        );
    }

    /**
     * @return int
     */
    public function getSeverity(): int
    {
        return MessageInterface::SEVERITY_MAJOR;
    }
}
