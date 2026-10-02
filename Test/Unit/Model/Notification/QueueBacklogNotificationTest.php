<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Notification;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Notification\QueueBacklogNotification;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class QueueBacklogNotificationTest extends TestCase
{
    private Config&MockObject $config;
    private UrlInterface&MockObject $url;
    private QueueBacklogNotification $notification;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->url    = $this->createMock(UrlInterface::class);

        $this->notification = new QueueBacklogNotification($this->config, $this->url);
    }

    /**
     * @return void
     */
    public function testGetIdentityReturnsExpectedKey(): void
    {
        $this->assertSame('yespo_cdp_queue_backlog', $this->notification->getIdentity());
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
    public function testIsDisplayedWhenBacklogQueueIsSet(): void
    {
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('yespo.order.sync');

        $this->assertTrue($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenNoBacklogDetected(): void
    {
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('');

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testGetTextContainsQueueNameThresholdAndSettingsLink(): void
    {
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('yespo.order.sync');
        $this->config->method('getQueueBacklogThreshold')->willReturn(500);
        $this->url->method('getUrl')->with('adminhtml/system_config/edit', ['section' => 'yespo_cdp'])
            ->willReturn('http://example.com/admin/system_config/edit/section/yespo_cdp');

        $text = $this->notification->getText();

        $this->assertStringContainsString('yespo.order.sync', $text);
        $this->assertStringContainsString('500', $text);
        $this->assertStringContainsString('system_config/edit/section/yespo_cdp', $text);
    }
}
