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
 * Admin notice about the connection-failure pause.
 */
class ConnectionFailureNotification implements MessageInterface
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
        return 'yespo_cdp_connection_failure';
    }

    /**
     * @return bool
     */
    public function isDisplayed(): bool
    {
        return $this->config->isConnectedRaw()
            && !$this->config->isEnabledRaw()
            && $this->config->getDisabledReasonRaw() === Config::DISABLED_REASON_CONNECTION_FAILURE;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        $url = $this->url->getUrl('adminhtml/system_config/edit', ['section' => 'yespo_cdp']);
        return (string) __(
            'Yespo CDP data transfer is paused: the Yespo API cannot be reached. It will resume automatically '
            . 'once the connection is restored. <a href="%1">Go to Yespo CDP Settings</a>.',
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
