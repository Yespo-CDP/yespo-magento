<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Notification;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Notification\ConnectionFailureNotification;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectionFailureNotificationTest extends TestCase
{
    private Config&MockObject $config;
    private UrlInterface&MockObject $url;
    private ConnectionFailureNotification $notification;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->url    = $this->createMock(UrlInterface::class);

        $this->notification = new ConnectionFailureNotification($this->config, $this->url);
    }

    /**
     * @return void
     */
    public function testGetIdentityReturnsExpectedKey(): void
    {
        $this->assertSame('yespo_cdp_connection_failure', $this->notification->getIdentity());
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
    public function testIsDisplayedWhenApiKeySetDisabledAndReasonIsConnectionFailure(): void
    {
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(false);
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);

        $this->assertTrue($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenApiKeyEmpty(): void
    {
        $this->config->method('isConnectedRaw')->willReturn(false);
        $this->config->method('isEnabledRaw')->willReturn(false);
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenModuleEnabled(): void
    {
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenDisabledReasonIsInvalidKey(): void
    {
        $this->config->method('isConnectedRaw')->willReturn(true);
        $this->config->method('isEnabledRaw')->willReturn(false);
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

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
