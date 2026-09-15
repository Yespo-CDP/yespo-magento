<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\CustomerDeleteObserver;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerDeleteObserverTest extends TestCase
{
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private PendingDeleteTracker&MockObject $pendingDeleteTracker;
    private CustomerDeleteObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config               = $this->createMock(Config::class);
        $this->publisher             = $this->createMock(Publisher::class);
        $this->logger                = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->pendingDeleteTracker  = $this->createMock(PendingDeleteTracker::class);

        $this->observer = new CustomerDeleteObserver(
            $this->config,
            $this->publisher,
            $this->logger,
            $this->websiteScopeValidator,
            $this->pendingDeleteTracker
        );
    }

    /**
     * @param int $id
     * @param int $websiteId
     * @param int $storeId
     * @return Customer&MockObject
     */
    private function makeCustomer(int $id, int $websiteId = 1, int $storeId = 1): Customer&MockObject
    {
        $customer = $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $customer->setId($id);
        $customer->setData('website_id', $websiteId);
        $customer->setData('store_id', $storeId);
        return $customer;
    }

    /**
     * @param Customer|null $customer
     * @return Observer&MockObject
     */
    private function makeObserver(?Customer $customer): Observer&MockObject
    {
        $observer = $this->createMock(Observer::class);
        $observer->method('getData')->with('customer')->willReturn($customer);
        return $observer;
    }

    public function testExecuteDoesNotPublishWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    public function testExecuteDoesNotPublishWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    public function testExecuteDoesNotPublishWhenCustomerDataMissing(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver(null));
    }

    public function testExecuteDoesNotPublishWhenDataSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    /**
     * @return void
     */
    public function testExecuteRecordsPendingDeleteWithEraseTrueInGdprModeWhenDataSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_GDPR);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingDeleteTracker->expects($this->once())->method('record')->with(11, true, 1);

        $this->observer->execute($this->makeObserver($this->makeCustomer(11)));
    }

    /**
     * @return void
     */
    public function testExecuteRecordsPendingDeleteWithEraseFalseInManualModeWhenDataSyncDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingDeleteTracker->expects($this->once())->method('record')->with(12, false, 1);

        $this->observer->execute($this->makeObserver($this->makeCustomer(12)));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotTrackPendingDeleteWhenDataSyncDisabledButImportAlreadyComplete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isContactsImportComplete')->willReturn(true);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_GDPR);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingDeleteTracker->expects($this->never())->method('record');

        $this->observer->execute($this->makeObserver($this->makeCustomer(13)));
    }

    public function testExecutePublishesWithEraseFalseInManualMode(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_MANUAL);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->with(1)->willReturn(true);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.delete', ['customer_id' => 5, 'erase' => false, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($this->makeCustomer(5, 1)));
    }

    public function testExecutePublishesWithEraseTrueInGdprMode(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('getContactDeleteMode')->willReturn(Config::CONTACT_DELETE_MODE_GDPR);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->with(1)->willReturn(true);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.delete', ['customer_id' => 5, 'erase' => true, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($this->makeCustomer(5, 1)));
    }

    public function testExecuteCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('CustomerDeleteObserver'));

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
        $this->assertTrue(true);
    }
}
