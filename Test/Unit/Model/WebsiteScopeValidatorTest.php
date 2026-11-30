<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WebsiteScopeValidatorTest extends TestCase
{
    private Config&MockObject $config;
    private StoreManagerInterface&MockObject $storeManager;
    private WebsiteScopeValidator $validator;

    protected function setUp(): void
    {
        $this->config       = $this->createMock(Config::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);

        $this->validator = new WebsiteScopeValidator($this->config, $this->storeManager);
    }

    /** @return array<int, WebsiteInterface&MockObject> */
    private function makeWebsites(int $count): array
    {
        $websites = [];
        for ($i = 0; $i < $count; $i++) {
            $websites[] = $this->createMock(WebsiteInterface::class);
        }
        return $websites;
    }

    public function testIsWebsiteAllowedReturnsTrueWhenOnlyOneRealWebsite(): void
    {
        $this->storeManager->method('getWebsites')->willReturn($this->makeWebsites(1));
        $this->config->expects($this->never())->method('getConnectedWebsiteId');

        $this->assertTrue($this->validator->isWebsiteAllowed(999));
    }

    public function testIsWebsiteAllowedTrueOnlyForConnectedWebsite(): void
    {
        $this->storeManager->method('getWebsites')->willReturn($this->makeWebsites(2));
        $this->config->method('getConnectedWebsiteId')->willReturn(1);

        $this->assertTrue($this->validator->isWebsiteAllowed(1));
        $this->assertFalse($this->validator->isWebsiteAllowed(2));
    }

    public function testIsWebsiteAllowedFalseWhenNothingConnectedOnMultiWebsite(): void
    {
        $this->storeManager->method('getWebsites')->willReturn($this->makeWebsites(2));
        $this->config->method('getConnectedWebsiteId')->willReturn(null);

        $this->assertFalse($this->validator->isWebsiteAllowed(1));
    }

    public function testIsWebsiteAllowedFailsOpenWhenStoreManagerThrows(): void
    {
        $this->storeManager->method('getWebsites')->willThrowException(new \RuntimeException('boom'));

        $this->assertTrue($this->validator->isWebsiteAllowed(1));
    }

    public function testIsCurrentStoreAllowedUsesAmbientStore(): void
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(1);
        $this->storeManager->method('getStore')->with()->willReturn($store);
        $this->storeManager->method('getWebsites')->willReturn($this->makeWebsites(2));
        $this->config->method('getConnectedWebsiteId')->willReturn(1);

        $this->assertTrue($this->validator->isCurrentStoreAllowed());
    }

    public function testIsCurrentStoreAllowedFailsOpenWhenStoreManagerThrows(): void
    {
        $this->storeManager->method('getStore')->willThrowException(new \RuntimeException('no active store'));

        $this->assertTrue($this->validator->isCurrentStoreAllowed());
    }

    /**
     * @return void
     */
    public function testACustomerOfAnyWebsiteIsAllowedWhenAccountsAreShared(): void
    {
        $this->storeManager->method('getWebsites')->willReturn($this->makeWebsites(2));
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('areCustomersSharedAcrossWebsites')->willReturn(true);

        $this->assertTrue($this->validator->isCustomerWebsiteAllowed(2));
        $this->assertFalse($this->validator->isWebsiteAllowed(2), 'orders and tracking stay on the connected website');
    }

    /**
     * @return void
     */
    public function testOnlyCustomersOfTheConnectedWebsiteAreAllowedWithPerWebsiteAccounts(): void
    {
        $this->storeManager->method('getWebsites')->willReturn($this->makeWebsites(2));
        $this->config->method('getConnectedWebsiteId')->willReturn(1);
        $this->config->method('areCustomersSharedAcrossWebsites')->willReturn(false);

        $this->assertTrue($this->validator->isCustomerWebsiteAllowed(1));
        $this->assertFalse($this->validator->isCustomerWebsiteAllowed(2));
    }
}
