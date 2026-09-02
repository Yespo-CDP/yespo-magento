<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class ConfigTest
 * @package Yespo\Cdp\Test\Unit\Model
 */
class ConfigTest extends TestCase
{
    private ScopeConfigInterface&MockObject $scopeConfig;
    private EncryptorInterface&MockObject $encryptor;
    private Config $config;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->encryptor   = $this->createMock(EncryptorInterface::class);
        $this->config      = new Config($this->scopeConfig, $this->encryptor);
    }

    /**
     * @return void
     */
    public function testIsEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isEnabled());
    }

    /**
     * @return void
     */
    public function testIsEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isEnabled());
    }

    /**
     * @return void
     */
    public function testIsDebugEnabledReturnsTrueWhenFlagSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->assertTrue($this->config->isDebugEnabled());
    }

    /**
     * @return void
     */
    public function testIsDebugEnabledReturnsFalseWhenFlagNotSet(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->assertFalse($this->config->isDebugEnabled());
    }

    /**
     * @return void
     */
    public function testGetApiKeyDecryptsValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('encrypted_value');
        $this->encryptor->expects($this->once())->method('decrypt')->with('encrypted_value')->willReturn('plain_key');
        $this->assertSame('plain_key', $this->config->getApiKey());
    }

    /**
     * @return void
     */
    public function testGetApiKeyReturnsEmptyStringWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->encryptor->expects($this->never())->method('decrypt');
        $this->assertSame('', $this->config->getApiKey());
    }

    /**
     * @return void
     */
    public function testGetConnectedWebsiteIdReturnsIdWhenSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('3');
        $this->assertSame(3, $this->config->getConnectedWebsiteId());
    }

    /**
     * @return void
     */
    public function testGetConnectedWebsiteIdReturnsNullWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertNull($this->config->getConnectedWebsiteId());
    }

    /**
     * @return void
     */
    public function testGetOrgIdReturnsStringValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('12345');
        $this->assertSame('12345', $this->config->getOrgId());
    }

    /**
     * @return void
     */
    public function testGetRateLimitDefaultReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('120');
        $this->assertSame(120, $this->config->getRateLimitDefault());
    }

    /**
     * @return void
     */
    public function testGetRateLimitEventV3ReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('275');
        $this->assertSame(275, $this->config->getRateLimitEventV3());
    }

    /**
     * @return void
     */
    public function testGetRateLimitTrackerReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('40');
        $this->assertSame(40, $this->config->getRateLimitTracker());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureThresholdReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('10');
        $this->assertSame(10, $this->config->getConnectionFailureThreshold());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureThresholdFallsBackTo5WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(5, $this->config->getConnectionFailureThreshold());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureCountReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('3');
        $this->assertSame(3, $this->config->getConnectionFailureCount());
    }

    /**
     * @return void
     */
    public function testGetConnectionFailureCountReturnsZeroWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame(0, $this->config->getConnectionFailureCount());
    }

    /**
     * @return void
     */
    public function testGetDisabledReasonReturnsStoredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);
        $this->assertSame(Config::DISABLED_REASON_CONNECTION_FAILURE, $this->config->getDisabledReason());
    }

    /**
     * @return void
     */
    public function testGetDisabledReasonReturnsEmptyStringWhenNotSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame('', $this->config->getDisabledReason());
    }

    /**
     * @return void
     */
    public function testGetOptionsCacheLifetimeReturnsValueWhenPositive(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('7200');
        $this->assertSame(7200, $this->config->getOptionsCacheLifetime());
    }

    /**
     * @return void
     */
    public function testGetOptionsCacheLifetimeFallsBackTo3600WhenZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');
        $this->assertSame(3600, $this->config->getOptionsCacheLifetime());
    }

    /**
     * @return void
     */
    public function testGetBaseUrlTrimsTrailingSlash(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('https://api.esputnik.com/');
        $this->assertSame('https://api.esputnik.com', $this->config->getBaseUrl());
    }

}
