<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

    /**
     * @return void
     */
    public function testGetDomainUsesTheSecureBaseUrlHost(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturnCallback(
            static fn (string $type = UrlInterface::URL_TYPE_LINK, ?bool $secure = null): string =>
                $secure === true ? 'https://www.shop.example.com/' : 'http://shop.example.com/'
        );

        $website = $this->createMock(Website::class);
        $website->method('getDefaultStore')->willReturn($store);

        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);

        $this->assertSame('www.shop.example.com', $this->resolver->getDomain(1));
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

    /**
     * @return array<string, array{string, string}>
     */
    public static function basePathProvider(): array
    {
        return [
            'root'          => ['https://shop.example.com/', '/'],
            'subfolder'     => ['https://example.com/shop/', '/shop/'],
            'deep, no slash' => ['https://example.com/a/shop', '/a/shop/'],
            'unresolved'    => ['', '/'],
        ];
    }

    /**
     * @param string $baseUrl
     * @param string $expected
     * @return void
     * @dataProvider basePathProvider
     */
    #[DataProvider('basePathProvider')]
    public function testGetBasePathIsThePathOfTheSecureBaseUrl(string $baseUrl, string $expected): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->with(UrlInterface::URL_TYPE_WEB, true)->willReturn($baseUrl);
        $website = $this->createMock(Website::class);
        $website->method('getDefaultStore')->willReturn($store);
        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);

        $this->assertSame($expected, $this->resolver->getBasePath(1));
    }
}
