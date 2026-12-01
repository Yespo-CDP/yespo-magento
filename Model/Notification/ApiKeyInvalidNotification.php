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
 * Admin notice shown when Yespo rejects the saved API key.
 */
class ApiKeyInvalidNotification implements MessageInterface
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
        return 'yespo_cdp_api_key_invalid';
    }

    /**
     * @return bool
     */
    public function isDisplayed(): bool
    {
        return $this->config->isConnectedRaw()
            && !$this->config->isEnabledRaw()
            && $this->config->getDisabledReasonRaw() === Config::DISABLED_REASON_INVALID_KEY;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        $url = $this->url->getUrl('adminhtml/system_config/edit', ['section' => 'yespo_cdp']);
        return (string) __(
            'Invalid API key. <a href="%1">Disable integration</a> and try again using a valid API key with '
            . 'Full access permissions. The configuration will restart, but any data already transferred '
            . 'will not be lost.',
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
