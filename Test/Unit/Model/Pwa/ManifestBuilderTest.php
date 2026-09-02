<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Pwa;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pwa\ManifestBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class ManifestBuilderTest
 * @package Yespo\Cdp\Test\Unit\Model\Pwa
 */
class ManifestBuilderTest extends TestCase
{
    private Config&MockObject $config;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private StoreManagerInterface&MockObject $storeManager;
    private Store&MockObject $store;
    private ManifestBuilder $builder;

    protected function setUp(): void
    {
        $this->config       = $this->createMock(Config::class);
        $this->scopeConfig  = $this->createMock(ScopeConfigInterface::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->store        = $this->createMock(Store::class);

        $this->store->method('getId')->willReturn(1);
        $this->storeManager->method('getStore')->willReturnCallback(
            fn (?int $storeId = null) => $this->store
        );

        $this->builder = new ManifestBuilder($this->config, $this->scopeConfig, $this->storeManager);
    }

    public function testBuildsMinimalManifestFallingBackToStoreName(): void
    {
        $this->config->method('getPwaAppName')->willReturn('');
        $this->config->method('getPwaShortName')->willReturn('');
        $this->config->method('getPwaBackgroundColor')->willReturn('');
        $this->config->method('getPwaThemeColor')->willReturn('');
        $this->config->method('getPwaIcon')->willReturn('');
        $this->scopeConfig->method('getValue')->with('general/store_information/name', 'store', 1)
            ->willReturn('My Store');
        $this->store->method('getBaseUrl')->willReturnCallback(
            fn (string $type = '') => $type === UrlInterface::URL_TYPE_MEDIA
                ? 'https://example.com/media/'
                : 'https://example.com/'
        );

        $manifest = $this->builder->build();

        $this->assertSame('My Store', $manifest['name']);
        $this->assertSame('My Store', $manifest['short_name']);
        $this->assertSame('https://example.com/', $manifest['start_url']);
        $this->assertSame('#ffffff', $manifest['background_color']);
        $this->assertSame('#ffffff', $manifest['theme_color']);
        $this->assertArrayNotHasKey('icons', $manifest);
    }

    public function testUsesConfiguredAppNameAndIcon(): void
    {
        $this->config->method('getPwaAppName')->willReturn('Acme Shop');
        $this->config->method('getPwaShortName')->willReturn('Acme');
        $this->config->method('getPwaBackgroundColor')->willReturn('#123456');
        $this->config->method('getPwaThemeColor')->willReturn('#654321');
        $this->config->method('getPwaIcon')->willReturn('icon.png');
        $this->store->method('getBaseUrl')->willReturnCallback(
            fn (string $type = '') => $type === UrlInterface::URL_TYPE_MEDIA
                ? 'https://example.com/media/'
                : 'https://example.com/'
        );

        $manifest = $this->builder->build();

        $this->assertSame('Acme Shop', $manifest['name']);
        $this->assertSame('Acme', $manifest['short_name']);
        $this->assertSame('#123456', $manifest['background_color']);
        $this->assertSame('#654321', $manifest['theme_color']);
        $this->assertSame(
            'https://example.com/media/yespo_cdp/pwa/icon.png',
            $manifest['icons'][0]['src']
        );
    }

    public function testTruncatesAppNameForDefaultShortName(): void
    {
        $this->config->method('getPwaAppName')->willReturn('A Very Long Store Name Indeed');
        $this->config->method('getPwaShortName')->willReturn('');
        $this->config->method('getPwaBackgroundColor')->willReturn('');
        $this->config->method('getPwaThemeColor')->willReturn('');
        $this->config->method('getPwaIcon')->willReturn('');
        $this->store->method('getBaseUrl')->willReturn('https://example.com/');

        $manifest = $this->builder->build();

        $this->assertSame('A Very Long ', $manifest['short_name']);
    }
}
