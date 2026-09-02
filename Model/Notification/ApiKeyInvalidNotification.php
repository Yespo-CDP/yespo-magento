<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Notification;

use Yespo\Cdp\Model\Config;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;

/**
 * Class ApiKeyInvalidNotification
 * @package Yespo\Cdp\Model\Notification
 */
class ApiKeyInvalidNotification implements MessageInterface
{
    /**
     * ApiKeyInvalidNotification constructor.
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
        return $this->config->getApiKey() !== ''
            && !$this->config->isEnabled()
            && $this->config->getDisabledReason() === Config::DISABLED_REASON_INVALID_KEY;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        $url = $this->url->getUrl('adminhtml/system_config/edit', ['section' => 'yespo_cdp']);
        return (string) __(
            'Yespo CDP integration has been disabled due to an invalid or expired API key. '
            . '<a href="%1">Go to Yespo CDP Settings</a> to reconnect.',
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
