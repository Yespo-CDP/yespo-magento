<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\CustomerData;

use Yespo\Cdp\CustomerData\TrackingIdentity;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\Session as CustomerSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TrackingIdentityTest extends TestCase
{
    private StorefrontGuard&MockObject $storefrontGuard;

    private CustomerSession&MockObject $customerSession;
    private IdentityResolver&MockObject $identityResolver;
    private Config&MockObject $config;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private Logger&MockObject $logger;
    private TrackingIdentity $section;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->storefrontGuard = $this->createMock(StorefrontGuard::class);
        $this->customerSession       = $this->createMock(CustomerSession::class);
        $this->identityResolver      = $this->createMock(IdentityResolver::class);
        $this->config                = $this->createMock(Config::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->logger                = $this->createMock(Logger::class);

        $this->section = new TrackingIdentity(
            $this->customerSession,
            $this->identityResolver,
            $this->config,
            $this->websiteScopeValidator,
            $this->logger,
            $this->storefrontGuard
        );
    }

    /**
     * @return void
     */
    public function testReturnsEmptyForGuest(): void
    {
        $this->customerSession->method('isLoggedIn')->willReturn(false);
        $this->identityResolver->expects($this->never())->method('resolveForCustomer');

        $this->assertSame([], $this->section->getSectionData());
    }

    /**
     * @return void
     */
    public function testReturnsEmptyWhenWebTrackingDisabled(): void
    {
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(false);
        $this->identityResolver->expects($this->never())->method('resolveForCustomer');

        $this->assertSame([], $this->section->getSectionData());
    }

    /**
     * @return void
     */
    public function testReturnsEmptyWhenStoreNotAllowed(): void
    {
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(false);
        $this->identityResolver->expects($this->never())->method('resolveForCustomer');

        $this->assertSame([], $this->section->getSectionData());
    }

    /**
     * @return void
     */
    public function testReturnsGeneralInfoLocatorWithoutUserName(): void
    {
        $this->enableForLoggedInCustomer();
        $customer = $this->createMock(Customer::class);
        $this->customerSession->method('getCustomer')->willReturn($customer);
        $this->identityResolver->method('resolveForCustomer')->with($customer)->willReturn([
            'externalCustomerId' => '7',
            'user_email'         => 'john@example.com',
            'user_name'          => 'John Doe',
            'user_phone'         => '380501111111',
        ]);

        $this->assertSame(
            ['externalCustomerId' => '7', 'user_email' => 'john@example.com', 'user_phone' => '380501111111'],
            $this->section->getSectionData()
        );
    }

    /**
     * @return void
     */
    public function testReturnsEmptyAndLogsWhenResolutionFails(): void
    {
        $this->enableForLoggedInCustomer();
        $this->customerSession->method('getCustomer')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('TrackingIdentity'));

        $this->assertSame([], $this->section->getSectionData());
    }

    /**
     * @return void
     */
    private function enableForLoggedInCustomer(): void
    {
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
    }
}
