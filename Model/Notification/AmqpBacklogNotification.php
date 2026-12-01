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
 * Admin notice shown when a Yespo AMQP queue has a growing backlog.
 */
class AmqpBacklogNotification implements MessageInterface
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
        return 'yespo_cdp_amqp_backlog';
    }

    /**
     * @return bool
     */
    public function isDisplayed(): bool
    {
        return $this->config->getAmqpBacklogDetectedQueueRaw() !== '';
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        $url = $this->url->getUrl('adminhtml/system_config/edit', ['section' => 'yespo_cdp']);
        return (string) __(
            'Yespo CDP amqp queue "%1" has more than %2 ready message(s) - the consumer may have '
            . 'stalled or can\'t keep up with the load. Check that the consumer process is running '
            . 'and consider adding more consumer workers. '
            . '<a href="%3">Go to Yespo CDP Settings</a>.',
            $this->config->getAmqpBacklogDetectedQueueRaw(),
            $this->config->getQueueBacklogThreshold(),
            $url
        );
    }

    /**
     * @return int
     */
    public function getSeverity(): int
    {
        return MessageInterface::SEVERITY_MINOR;
    }
}
