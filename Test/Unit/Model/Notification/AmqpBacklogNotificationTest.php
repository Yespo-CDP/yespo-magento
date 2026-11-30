<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Notification;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Notification\AmqpBacklogNotification;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AmqpBacklogNotificationTest extends TestCase
{
    private Config&MockObject $config;
    private UrlInterface&MockObject $url;
    private AmqpBacklogNotification $notification;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->url    = $this->createMock(UrlInterface::class);

        $this->notification = new AmqpBacklogNotification($this->config, $this->url);
    }

    /**
     * @return void
     */
    public function testGetIdentityReturnsExpectedKey(): void
    {
        $this->assertSame('yespo_cdp_amqp_backlog', $this->notification->getIdentity());
    }

    /**
     * @return void
     */
    public function testGetSeverityIsMinor(): void
    {
        $this->assertSame(MessageInterface::SEVERITY_MINOR, $this->notification->getSeverity());
    }

    /**
     * @return void
     */
    public function testIsDisplayedWhenQueueIsSet(): void
    {
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('yespo.order.sync');

        $this->assertTrue($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenNoQueueDetected(): void
    {
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testGetTextContainsQueueThresholdAndSettingsLink(): void
    {
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('yespo.order.sync');
        $this->config->method('getQueueBacklogThreshold')->willReturn(500);
        $this->url->method('getUrl')->willReturn('http://example.com/admin/system_config/edit/section/yespo_cdp');

        $text = $this->notification->getText();

        $this->assertStringContainsString('yespo.order.sync', $text);
        $this->assertStringContainsString('500', $text);
        $this->assertStringContainsString('system_config/edit/section/yespo_cdp', $text);
    }
}
