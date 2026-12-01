<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\CustomerLoginObserver;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerLoginObserverTest extends TestCase
{
    private StorefrontGuard&MockObject $storefrontGuard;

    private Config&MockObject $config;
    private CustomerDataBuilder&MockObject $customerDataBuilder;
    private IdentityResolver&MockObject $identityResolver;
    private Publisher&MockObject $publisher;
    private CookieManagerInterface&MockObject $cookieManager;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private CustomerRegistry&MockObject $customerRegistry;
    private CustomerLoginObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->storefrontGuard = $this->createMock(StorefrontGuard::class);
        $this->config               = $this->createMock(Config::class);
        $this->customerDataBuilder  = $this->createMock(CustomerDataBuilder::class);
        $this->identityResolver     = $this->createMock(IdentityResolver::class);
        $this->publisher            = $this->createMock(Publisher::class);
        $this->cookieManager        = $this->createMock(CookieManagerInterface::class);
        $this->logger               = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->customerRegistry     = $this->createMock(CustomerRegistry::class);

        $this->observer = new CustomerLoginObserver(
            $this->config,
            $this->customerDataBuilder,
            $this->identityResolver,
            $this->publisher,
            new ScCookieReader($this->cookieManager),
            $this->logger,
            $this->websiteScopeValidator,
            $this->storefrontGuard,
            $this->customerRegistry
        );
    }

    /**
     * @param mixed $customer
     * @return Observer
     */
    private function makeObserver(mixed $customer): Observer
    {
        $event = $this->getMockBuilder(Event::class)->disableOriginalConstructor()->getMock();
        $event->method('getData')->with('customer')->willReturn($customer);

        $observer = $this->getMockBuilder(Observer::class)->disableOriginalConstructor()->getMock();
        $observer->method('getEvent')->willReturn($event);
        return $observer;
    }

    /**
     * @param int $id
     * @param int $websiteId
     * @return Customer&MockObject
     */
    private function makeCustomer(int $id, int $websiteId = 1): Customer&MockObject
    {
        $customer = $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $customer->setId($id);
        $customer->setData('website_id', $websiteId);
        $customer->setData('store_id', 1);
        $customer->setData('email', 'john@example.com');
        return $customer;
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenCustomerDataTrackingDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    /**
     * @return void
     */
    public function testExecutePublishesToTrackingTopicOnHappyPath(): void
    {
        $this->storefrontGuard->method('isStorefront')->willReturn(true);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
        $customer = $this->makeCustomer(5);
        $identity = ['externalCustomerId' => '5', 'user_email' => 'john@example.com'];
        $this->identityResolver->expects($this->once())->method('resolveForCustomer')
            ->with($customer)->willReturn($identity);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with($this->anything(), $identity)
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.event.publish', ['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return void
     */
    private function enableTracking(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
    }

    /**
     * @param int $id
     * @return CustomerInterface&MockObject
     */
    private function makeCustomerData(int $id): CustomerInterface&MockObject
    {
        $data = $this->createMock(CustomerInterface::class);
        $data->method('getId')->willReturn($id);
        return $data;
    }

    /**
     * @return void
     */
    public function testExecuteSendsCustomerDataForATokenLoginByPassword(): void
    {
        $this->enableTracking();
        $this->storefrontGuard->method('isStorefront')->willReturn(false);
        $this->storefrontGuard->method('isShopperChannel')->willReturn(true);
        $customer = $this->makeCustomer(5);
        $this->customerRegistry->expects($this->once())->method('retrieve')->with('5')->willReturn($customer);
        $this->cookieManager->method('getCookie')->willReturn('SC-1');
        $this->identityResolver->method('resolveForCustomer')->with($customer)
            ->willReturn(['externalCustomerId' => '5']);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with(1, ['externalCustomerId' => '5'], 'SC-1')
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);
        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomerData(5)));
    }

    /**
     * @return void
     */
    public function testExecuteIgnoresATokenIssuedOnAnAdminOrIntegrationRequest(): void
    {
        $this->enableTracking();
        $this->storefrontGuard->method('isStorefront')->willReturn(false);
        $this->storefrontGuard->method('isShopperChannel')->willReturn(false);
        $this->customerRegistry->expects($this->never())->method('retrieve');
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomerData(5)));
    }

    /**
     * @return void
     */
    public function testExecuteIgnoresASessionLoginOutsideTheStorefront(): void
    {
        $this->enableTracking();
        $this->storefrontGuard->method('isStorefront')->willReturn(false);
        $this->storefrontGuard->method('isShopperChannel')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    /**
     * @return void
     */
    public function testExecuteCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('CustomerLoginObserver'));

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
        $this->assertTrue(true);
    }
}
