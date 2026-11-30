<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\CustomerStoreResolver;
use Magento\Customer\Model\Customer;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerStoreResolverTest extends TestCase
{
    private StoreManagerInterface&MockObject $storeManager;
    private Config&MockObject $config;
    private CustomerStoreResolver $resolver;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->config       = $this->createMock(Config::class);

        $this->storeManager->method('getStore')->willReturnCallback(
            fn (int $id): Store => $this->makeStore($id, $id <= 2 ? 1 : 2)
        );
        $this->storeManager->method('getWebsite')->willReturnCallback(
            fn (int $id): Website => $this->makeWebsite($id === 1 ? 2 : 3)
        );

        $this->resolver = new CustomerStoreResolver($this->storeManager, $this->config);
    }

    /**
     * @return void
     */
    public function testKeepsAStoreOfTheCustomerWebsite(): void
    {
        $this->assertSame(1, $this->resolver->resolve($this->makeCustomer(1, 1)));
    }

    /**
     * @return void
     */
    public function testImportedCustomerWithTheAdminStoreGetsTheDefaultStoreOfTheWebsite(): void
    {
        $this->assertSame(2, $this->resolver->resolve($this->makeCustomer(0, 1)));
    }

    /**
     * @return void
     */
    public function testAStoreOfAnotherWebsiteIsReplacedByTheDefaultStoreOfTheCustomerWebsite(): void
    {
        $this->assertSame(2, $this->resolver->resolve($this->makeCustomer(3, 1)));
    }

    /**
     * @return void
     */
    public function testWithoutAWebsiteTheConnectedWebsiteIsUsed(): void
    {
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(2);

        $this->assertSame(3, $this->resolver->resolve($this->makeCustomer(0, 0)));
    }

    /**
     * @return void
     */
    public function testKeepsTheStoreWhenNothingBetterIsKnown(): void
    {
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);

        $this->assertSame(0, $this->resolver->resolve($this->makeCustomer(0, 0)));
    }

    /**
     * @param int $storeId
     * @param int $websiteId
     * @return Customer
     */
    private function makeCustomer(int $storeId, int $websiteId): Customer
    {
        $customer = $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $customer->setData('store_id', $storeId);
        $customer->setData('website_id', $websiteId);

        return $customer;
    }

    /**
     * @param int $id
     * @param int $websiteId
     * @return Store
     */
    private function makeStore(int $id, int $websiteId): Store
    {
        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->onlyMethods(['getId', 'getWebsiteId'])->getMock();
        $store->method('getId')->willReturn($id);
        $store->method('getWebsiteId')->willReturn($websiteId);

        return $store;
    }

    /**
     * @param int $defaultStoreId
     * @return Website
     */
    private function makeWebsite(int $defaultStoreId): Website
    {
        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->onlyMethods(['getDefaultStore'])->getMock();
        $website->method('getDefaultStore')->willReturn($this->makeStore($defaultStoreId, 0));

        return $website;
    }
}
