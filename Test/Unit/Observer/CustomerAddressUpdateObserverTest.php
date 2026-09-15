<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\CustomerAddressUpdateObserver;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerAddressUpdateObserverTest extends TestCase
{
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private CustomerFactory&MockObject $customerFactory;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private CustomerAddressUpdateObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config                = $this->createMock(Config::class);
        $this->publisher              = $this->createMock(Publisher::class);
        $this->logger                 = $this->createMock(Logger::class);
        $this->websiteScopeValidator  = $this->createMock(WebsiteScopeValidator::class);
        $this->customerFactory        = $this->createMock(CustomerFactory::class);
        $this->pendingResyncTracker   = $this->createMock(PendingResyncTracker::class);

        $this->observer = new CustomerAddressUpdateObserver(
            $this->config,
            $this->publisher,
            $this->logger,
            $this->websiteScopeValidator,
            $this->customerFactory,
            $this->pendingResyncTracker
        );
    }

    /**
     * @param int $customerId
     * @return Address&MockObject
     */
    private function makeUnchangedAddress(int $customerId): Address&MockObject
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setData('customer_id', (string) $customerId);
        return $address;
    }

    /**
     * @param int $id
     * @param int $websiteId
     * @param int $storeId
     * @return Customer&MockObject
     */
    private function makeCustomer(int $id, int $websiteId = 1, int $storeId = 1): Customer&MockObject
    {
        $customer = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->getMock();
        $customer->method('load')->willReturnSelf();
        $customer->setId($id);
        $customer->setData('website_id', $websiteId);
        $customer->setData('store_id', $storeId);
        return $customer;
    }

    /**
     * @param Address|null $address
     * @return Observer&MockObject
     */
    private function makeObserver(?Address $address): Observer&MockObject
    {
        $observer = $this->createMock(Observer::class);
        $observer->method('getData')->with('customer_address')->willReturn($address);
        return $observer;
    }

    public function testExecuteDoesNotPublishWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeUnchangedAddress(201)));
    }

    public function testExecuteDoesNotPublishWhenDataSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeUnchangedAddress(202)));
    }

    /**
     * @return void
     */
    public function testExecuteRecordsPendingResyncWhenDataSyncPausedMidImport(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->config->method('isContactsImportComplete')->willReturn(false);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->customerFactory->method('create')->willReturn($this->makeCustomer(212));
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->once())->method('record')->with(212);

        $address = $this->makeUnchangedAddress(212);
        $address->setData('city', 'Kyiv');

        $this->observer->execute($this->makeObserver($address));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotRecordPendingResyncWhenDataSyncDisabledAfterImportComplete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->config->method('isContactsImportComplete')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->customerFactory->method('create')->willReturn($this->makeCustomer(213));
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->never())->method('record');

        $address = $this->makeUnchangedAddress(213);
        $address->setData('city', 'Kyiv');

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteDoesNotPublishWhenSyncOnUpdateDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeUnchangedAddress(203)));
    }

    public function testExecuteDoesNotPublishWhenAddressDataMissing(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver(null));
    }

    public function testExecuteDoesNotPublishWhenNoWatchedFieldChanged(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->customerFactory->expects($this->never())->method('create');

        $this->observer->execute($this->makeObserver($this->makeUnchangedAddress(204)));
    }

    public function testExecuteDoesNotPublishWhenAddressChangedButSyncAddressDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $address = $this->makeUnchangedAddress(205);
        $address->setData('city', 'Kyiv');

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecutePublishesWhenAddressFieldChangedAndSyncAddressEnabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->customerFactory->method('create')->willReturn($this->makeCustomer(206));

        $address = $this->makeUnchangedAddress(206);
        $address->setData('city', 'Kyiv');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 206, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecutePublishesWhenTelephoneChangedAndPhoneComesFromAddress(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->customerFactory->method('create')->willReturn($this->makeCustomer(207));

        $address = $this->makeUnchangedAddress(207);
        $address->setData('telephone', '+380501234567');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 207, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteDoesNotPublishWhenTelephoneChangedButPhoneComesFromCustomerAttribute(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('custom_phone');
        $this->publisher->expects($this->never())->method('publish');

        $address = $this->makeUnchangedAddress(208);
        $address->setData('telephone', '+380501234567');

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteDoesNotPublishWhenCustomerIdMissing(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeUnchangedAddress(0)));
    }

    public function testExecuteDoesNotPublishWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(false);
        $this->customerFactory->method('create')->willReturn($this->makeCustomer(209));
        $this->publisher->expects($this->never())->method('publish');

        $address = $this->makeUnchangedAddress(209);
        $address->setData('city', 'Kyiv');

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteDoesNotPublishWhenLoadedCustomerNotFound(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->customerFactory->method('create')->willReturn(
            $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->onlyMethods([])->getMock()
        );
        $this->publisher->expects($this->never())->method('publish');

        $address = $this->makeUnchangedAddress(210);
        $address->setData('city', 'Kyiv');

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('CustomerAddressUpdateObserver'));

        $this->observer->execute($this->makeObserver($this->makeUnchangedAddress(211)));
        $this->assertTrue(true);
    }
}
