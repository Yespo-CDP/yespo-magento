<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class WebsiteResolverTest
 * @package Yespo\Cdp\Test\Unit\Model
 */
class WebsiteResolverTest extends TestCase
{
    private StoreManagerInterface&MockObject $storeManager;
    private WebsiteResolver $resolver;

    protected function setUp(): void
    {
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->resolver      = new WebsiteResolver($this->storeManager);
    }

    public function testGetWebsiteNameReturnsName(): void
    {
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getName')->willReturn('Main Website');
        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);

        $this->assertSame('Main Website', $this->resolver->getWebsiteName(1));
    }

    public function testGetWebsiteNameEmptyWhenWebsiteDoesNotExist(): void
    {
        $this->storeManager->method('getWebsite')->willThrowException(new \RuntimeException('no such website'));
        $this->assertSame('', $this->resolver->getWebsiteName(999));
    }

    public function testGetDomainExtractsHostFromDefaultStoreBaseUrl(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example.com/');

        $website = $this->createMock(Website::class);
        $website->method('getDefaultStore')->willReturn($store);

        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);

        $this->assertSame('shop.example.com', $this->resolver->getDomain(1));
    }

    public function testGetDomainEmptyWhenWebsiteDoesNotExist(): void
    {
        $this->storeManager->method('getWebsite')->willThrowException(new \RuntimeException('no such website'));
        $this->assertSame('', $this->resolver->getDomain(999));
    }

    public function testGetDomainEmptyWhenBaseUrlIsEmpty(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('');

        $website = $this->createMock(Website::class);
        $website->method('getDefaultStore')->willReturn($store);

        $this->storeManager->method('getWebsite')->willReturn($website);

        $this->assertSame('', $this->resolver->getDomain(1));
    }
}
