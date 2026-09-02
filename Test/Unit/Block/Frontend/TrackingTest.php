<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Frontend;

use Yespo\Cdp\Block\Frontend\Tracking;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Cookie\Helper\Cookie as CookieHelper;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class TrackingTest
 * @package Yespo\Cdp\Test\Unit\Block\Frontend
 */
class TrackingTest extends TestCase
{
    private Config&MockObject $config;
    private CookieHelper&MockObject $cookieHelper;
    private StoreManagerInterface&MockObject $storeManager;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private SecureHtmlRenderer&MockObject $secureRenderer;
    private Tracking $block;

    protected function setUp(): void
    {
        $context              = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $this->config         = $this->createMock(Config::class);
        $this->cookieHelper   = $this->createMock(CookieHelper::class);
        $this->storeManager   = $this->createMock(StoreManagerInterface::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
        $this->secureRenderer = $this->createMock(SecureHtmlRenderer::class);

        $this->block = new Tracking(
            $context,
            $this->config,
            $this->cookieHelper,
            $this->storeManager,
            $this->websiteScopeValidator,
            $this->secureRenderer
        );
    }

    public function testIsCookieRestrictionModeEnabledDelegatesToHelper(): void
    {
        $this->cookieHelper->method('isCookieRestrictionModeEnabled')->willReturn(true);
        $this->assertTrue($this->block->isCookieRestrictionModeEnabled());
    }

    public function testIsCookieRestrictionModeEnabledReturnsFalse(): void
    {
        $this->cookieHelper->method('isCookieRestrictionModeEnabled')->willReturn(false);
        $this->assertFalse($this->block->isCookieRestrictionModeEnabled());
    }

    public function testGetWebsiteIdReturnsCurrentWebsiteId(): void
    {
        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getId')->willReturn('3');
        $this->storeManager->method('getWebsite')->willReturn($website);

        $this->assertSame(3, $this->block->getWebsiteId());
    }

    public function testGetWebsiteIdReturnsZeroOnException(): void
    {
        $this->storeManager->method('getWebsite')->willThrowException(new \RuntimeException('no website'));
        $this->assertSame(0, $this->block->getWebsiteId());
    }

    public function testIsDebugEnabledDelegatesToConfig(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(true);
        $this->assertTrue($this->block->isDebugEnabled());
    }

    public function testIsDebugEnabledReturnsFalseByDefault(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(false);
        $this->assertFalse($this->block->isDebugEnabled());
    }

    private function callToHtml(Tracking $block): string
    {
        $method = new \ReflectionMethod($block, '_toHtml');
        $method->setAccessible(true);
        return (string) $method->invoke($block);
    }

    public function testToHtmlRendersRegardlessOfEnabledFlag(): void
    {
        $this->config->expects($this->never())->method('isEnabled');

        $block = $this->getMockBuilder(Tracking::class)
            ->setConstructorArgs([
                $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock(),
                $this->config,
                $this->cookieHelper,
                $this->storeManager,
                $this->websiteScopeValidator,
                $this->secureRenderer,
            ])
            ->onlyMethods(['fetchView', 'getTemplateFile', 'getTemplate'])
            ->getMock();

        $block->method('getTemplate')->willReturn('Yespo_Cdp::tracking/init.phtml');
        $block->method('getTemplateFile')->willReturn('/path/to/init.phtml');
        $block->method('fetchView')->willReturn('<script>eS_init_sentinel</script>');

        $this->assertSame('<script>eS_init_sentinel</script>', $this->callToHtml($block));
    }

    public function testToHtmlReturnsEmptyWhenStoreNotAllowed(): void
    {
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(false);

        $block = new Tracking(
            $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock(),
            $this->config,
            $this->cookieHelper,
            $this->storeManager,
            $this->websiteScopeValidator,
            $this->secureRenderer
        );

        $this->assertSame('', $this->callToHtml($block));
    }

    public function testGetSiteScriptReturnsEmptyWhenConfigEmpty(): void
    {
        $this->config->method('getSiteScript')->willReturn('');
        $this->secureRenderer->expects($this->never())->method('renderTag');
        $this->assertSame('', $this->block->getSiteScript());
    }

    public function testGetSiteScriptRendersEachScriptTagAsInert(): void
    {
        $this->config->method('getSiteScript')->willReturn('<script>console.log(1);</script>');
        $this->secureRenderer->expects($this->once())
            ->method('renderTag')
            ->with('script', ['type' => 'text/plain', 'data-yespo-vendor-script' => '1'], 'console.log(1);', false)
            ->willReturn('<script type="text/plain" data-yespo-vendor-script="1">console.log(1);</script>');

        $this->assertSame(
            '<script type="text/plain" data-yespo-vendor-script="1">console.log(1);</script>',
            $this->block->getSiteScript()
        );
    }

    public function testGetWebPushPageScriptRendersMultipleScriptTags(): void
    {
        $this->config->method('getWebPushPageScript')
            ->willReturn('<script>loader();</script><script>es("pushOn");</script>');
        $this->secureRenderer->expects($this->exactly(2))
            ->method('renderTag')
            ->willReturnOnConsecutiveCalls('<script type="text/plain">loader();</script>', '<script type="text/plain">es("pushOn");</script>');

        $this->assertSame(
            '<script type="text/plain">loader();</script><script type="text/plain">es("pushOn");</script>',
            $this->block->getWebPushPageScript()
        );
    }
}
