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
use Yespo\Cdp\Observer\CustomerUpdateObserver;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerUpdateObserverTest extends TestCase
{
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private CustomerUpdateObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config               = $this->createMock(Config::class);
        $this->publisher             = $this->createMock(Publisher::class);
        $this->logger                = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->pendingResyncTracker  = $this->createMock(PendingResyncTracker::class);

        $this->observer = new CustomerUpdateObserver(
            $this->config,
            $this->publisher,
            $this->logger,
            $this->websiteScopeValidator,
            $this->pendingResyncTracker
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
        $customer->setData('firstname', 'Changed');
        return $customer;
    }

    /**
     * @param int $id
     * @param int $websiteId
     * @param int $storeId
     * @return Customer&MockObject
     */
    private function makeUnchangedCustomer(int $id, int $websiteId = 1, int $storeId = 1): Customer&MockObject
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
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(101)));
    }

    public function testExecuteDoesNotPublishWhenSyncOnUpdateDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(102)));
    }

    public function testExecuteDoesNotPublishWhenCustomerDataMissing(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver(null));
    }

    public function testExecuteDoesNotPublishWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(103)));
    }

    /**
     * @return void
     */
    public function testExecuteRecordsPendingResyncWhenDataSyncPausedMidImport(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isContactsImportComplete')->willReturn(false);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->once())->method('record')->with(107);

        $this->observer->execute($this->makeObserver($this->makeCustomer(107)));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotRecordPendingResyncWhenDataSyncDisabledAfterImportComplete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isContactsImportComplete')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->never())->method('record');

        $this->observer->execute($this->makeObserver($this->makeCustomer(110)));
    }

    public function testExecutePublishesToSyncTopicOnHappyPath(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->with(1)->willReturn(true);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 104, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($this->makeCustomer(104)));
    }

    public function testExecutePublishesOnlyOnceForRepeatedSavesOfSameCustomerInSameRequest(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 105, 'storeId' => 1]);

        $observer = $this->makeObserver($this->makeCustomer(105));
        $this->observer->execute($observer);
        $this->observer->execute($observer);
    }

    public function testExecuteDoesNotPublishWhenNoWatchedFieldChanged(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeUnchangedCustomer(108)));
    }

    public function testExecutePublishesWhenOnlyAMappedCustomFieldChanged(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('getContactFieldsMapping')->willReturn(['loyalty_tier' => 292350]);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(109);
        $customer->setData('loyalty_tier', 'Gold');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 109, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecuteCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('CustomerUpdateObserver'));

        $this->observer->execute($this->makeObserver($this->makeCustomer(106)));
        $this->assertTrue(true);
    }
}
