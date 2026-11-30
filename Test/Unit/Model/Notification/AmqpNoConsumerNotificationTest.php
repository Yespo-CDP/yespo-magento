<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Notification;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Notification\AmqpNoConsumerNotification;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AmqpNoConsumerNotificationTest extends TestCase
{
    private Config&MockObject $config;
    private UrlInterface&MockObject $url;
    private AmqpNoConsumerNotification $notification;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->url    = $this->createMock(UrlInterface::class);

        $this->notification = new AmqpNoConsumerNotification($this->config, $this->url);
    }

    /**
     * @return void
     */
    public function testGetIdentityReturnsExpectedKey(): void
    {
        $this->assertSame('yespo_cdp_amqp_no_consumer', $this->notification->getIdentity());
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
    public function testIsDisplayedWhenQueueIsSet(): void
    {
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('yespo.contact.sync');

        $this->assertTrue($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testNotDisplayedWhenNoQueueDetected(): void
    {
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');

        $this->assertFalse($this->notification->isDisplayed());
    }

    /**
     * @return void
     */
    public function testGetTextContainsQueueThresholdAndSettingsLink(): void
    {
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('yespo.contact.sync');
        $this->config->method('getAmqpNoConsumerThresholdMinutes')->willReturn(5);
        $this->url->method('getUrl')->willReturn('http://example.com/admin/system_config/edit/section/yespo_cdp');

        $text = $this->notification->getText();

        $this->assertStringContainsString('yespo.contact.sync', $text);
        $this->assertStringContainsString('5', $text);
        $this->assertStringContainsString('system_config/edit/section/yespo_cdp', $text);
    }
}
