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
use Yespo\Cdp\Observer\CustomerRegisterObserver;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerRegisterObserverTest extends TestCase
{
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private CustomerRegisterObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config                 = $this->createMock(Config::class);
        $this->publisher               = $this->createMock(Publisher::class);
        $this->logger                  = $this->createMock(Logger::class);
        $this->websiteScopeValidator   = $this->createMock(WebsiteScopeValidator::class);
        $this->pendingResyncTracker    = $this->createMock(PendingResyncTracker::class);

        $this->observer = new CustomerRegisterObserver(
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
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    public function testExecuteDoesNotPublishWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5, 2)));
    }

    public function testExecuteDoesNotPublishWhenCustomerDataMissingOrUnpersisted(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver(null));
    }

    public function testExecuteRecordsPendingResyncWhenDataSyncDisabledAndImportIncomplete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isOrdersImportComplete')->willReturn(false);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->once())->method('record')->with(5);

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    public function testExecuteDoesNotTrackWhenDataSyncDisabledButImportAlreadyComplete(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isOrdersImportComplete')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->never())->method('record');

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    /**
     * The C9 case: contacts finished but the order import is still running when Data sync is
     * disabled. Re-enabling then resumes (does not re-export contacts), so a contact created
     * during the pause must still be recorded for replay.
     *
     * @return void
     */
    public function testExecuteRecordsPendingWhenContactsCompleteButOrderImportIsNot(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isContactsImportComplete')->willReturn(true);
        $this->config->method('isOrdersImportComplete')->willReturn(false);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $this->pendingResyncTracker->expects($this->once())->method('record')->with(5);

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
    }

    public function testExecutePublishesToSyncTopicOnHappyPath(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->with(1)->willReturn(true);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($this->makeCustomer(5, 1)));
    }

    public function testExecuteCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('CustomerRegisterObserver'));

        $this->observer->execute($this->makeObserver($this->makeCustomer(5)));
        $this->assertTrue(true);
    }
}
