<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Notification;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Notification\ApiKeyInvalidNotification;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class ApiKeyInvalidNotificationTest
 * @package Yespo\Cdp\Test\Unit\Model\Notification
 */
class ApiKeyInvalidNotificationTest extends TestCase
{
    private Config&MockObject $config;
    private UrlInterface&MockObject $url;
    private ApiKeyInvalidNotification $notification;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->url    = $this->createMock(UrlInterface::class);

        $this->notification = new ApiKeyInvalidNotification($this->config, $this->url);
    }

    /**
     * @return void
     */
    public function testGetIdentityReturnsExpectedKey(): void
    {
        $this->assertSame('yespo_cdp_api_key_invalid', $this->notification->getIdentity());
    }

    /**
     * @return void
     */
    public function testGetSeverityIsMajor(): void
    {
        $this->assertSame(MessageInterface::SEVERITY_MAJOR, $this->notification->getSeverity());
    }

    /**
     * @return void
     */
    public function testIsDisplayedWhenApiKeySetDisabledAndReasonIsInvalidKey(): void
    {
        $this->config->method('getApiKey')->willReturn('some-api-key');
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('getDisabledReason')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

        $this->assertTrue($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenApiKeyEmpty(): void
    {
        $this->config->method('getApiKey')->willReturn('');
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('getDisabledReason')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenModuleEnabled(): void
    {
        $this->config->method('getApiKey')->willReturn('some-api-key');
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getDisabledReason')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenDisabledReasonIsConnectionFailure(): void
    {
        $this->config->method('getApiKey')->willReturn('some-api-key');
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('getDisabledReason')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testGetTextContainsSettingsLink(): void
    {
        $this->url->method('getUrl')->with('adminhtml/system_config/edit', ['section' => 'yespo_cdp'])
            ->willReturn('http://example.com/admin/system_config/edit/section/yespo_cdp');

        $text = $this->notification->getText();

        $this->assertStringContainsString('system_config/edit/section/yespo_cdp', $text);
        $this->assertStringContainsString('Yespo CDP', $text);
    }
}
