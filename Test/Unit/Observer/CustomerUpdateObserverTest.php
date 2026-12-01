<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\ContactNameValidator;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\CustomerUpdateObserver;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerUpdateObserverTest extends TestCase
{
    private bool $currentStoreAllowed = true;
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private CustomerDataBuilder&MockObject $customerDataBuilder;
    private IdentityResolver&MockObject $identityResolver;
    private CookieManagerInterface&MockObject $cookieManager;
    private CustomerUpdateObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        (new \ReflectionProperty(CustomerUpdateObserver::class, 'queued'))->setValue(null, []);

        $this->config               = $this->createMock(Config::class);
        $this->config->method('wasDataSyncEverStarted')->willReturn(true);
        $this->publisher             = $this->createMock(Publisher::class);
        $this->logger                = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')
            ->willReturnCallback(fn (): bool => $this->currentStoreAllowed);
        $this->pendingResyncTracker  = $this->createMock(PendingResyncTracker::class);
        $this->customerDataBuilder   = $this->createMock(CustomerDataBuilder::class);
        $this->identityResolver      = $this->createMock(IdentityResolver::class);
        $this->cookieManager         = $this->createMock(CookieManagerInterface::class);

        $this->observer = $this->makeCustomerUpdateObserver(true);
    }

    /**
     * @param bool $isStorefront
     * @param bool $isApi
     * @param bool $isSessionApi
     * @return CustomerUpdateObserver
     */
    private function makeCustomerUpdateObserver(
        bool $isStorefront,
        bool $isApi = false,
        bool $isSessionApi = false
    ): CustomerUpdateObserver {
        $storefrontGuard = $this->createMock(StorefrontGuard::class);
        $storefrontGuard->method('isOwnStorefrontSession')->willReturn($isStorefront);
        $storefrontGuard->method('isOwnApiRequest')->willReturn($isApi);
        $storefrontGuard->method('isOwnSessionApiRequest')->willReturn($isSessionApi);

        return new CustomerUpdateObserver(
            $this->config,
            $this->publisher,
            $this->logger,
            $this->websiteScopeValidator,
            new RealtimeSyncDispatcher(
                $this->config,
                $this->publisher,
                $this->pendingResyncTracker,
                $this->createMock(PendingDeleteTracker::class),
                $this->createMock(PendingOrderResyncTracker::class)
            ),
            $this->customerDataBuilder,
            $this->identityResolver,
            new ScCookieReader($this->cookieManager),
            $storefrontGuard,
            new ContactNameValidator()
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
        $customer->setOrigData('firstname', 'Original');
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

    /**
     * @return void
     */
    public function testExecuteRecordsPendingResyncWhileIntegrationIsPaused(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('isPaused')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->once())->method('record')->with(108, false);

        $this->observer->execute($this->makeObserver($this->makeCustomer(108)));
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
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(false);
        $this->currentStoreAllowed = false;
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
        $this->config->method('isOrdersImportComplete')->willReturn(false);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->once())->method('record')->with(107, false);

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
        $this->config->method('isOrdersImportComplete')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->never())->method('record');

        $this->observer->execute($this->makeObserver($this->makeCustomer(110)));
    }

    public function testExecutePublishesToSyncTopicOnHappyPath(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->with(1)->willReturn(true);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 104, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($this->makeCustomer(104)));
    }

    public function testExecutePublishesOnlyOnceForRepeatedSavesOfSameCustomerInSameRequest(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 105, 'storeId' => 1]);

        $observer = $this->makeObserver($this->makeCustomer(105));
        $this->observer->execute($observer);
        $this->observer->execute($observer);
    }

    /**
     * @return void
     */
    public function testExecutePublishesAgainWhenTheSameCustomerChangesAgainInTheSameProcess(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $this->publisher->expects($this->exactly(2))->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 105, 'storeId' => 1]);

        $customer = $this->makeCustomer(105);
        $this->observer->execute($this->makeObserver($customer));

        $customer->setOrigData('firstname', 'Changed');
        $customer->setData('firstname', 'Changed again');
        $this->observer->execute($this->makeObserver($customer));

        $this->observer->execute($this->makeObserver($customer));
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
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(109);
        $customer->setData('loyalty_tier', 'Gold');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 109, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecutePublishesWhenTheDefaultBillingAddressChangesFromAdmin(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('default_billing', '38');
        $customer->setData('default_billing', '39');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return void
     */
    public function testExecuteRecordsTheClearRequestWhenTheDefaultAddressIsRemovedWhilePaused(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(false);
        $this->config->method('isOrdersImportComplete')->willReturn(false);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5273);
        $customer->setOrigData('default_billing', '38');
        $customer->setData('default_billing', null);

        $this->publisher->expects($this->never())->method('publish');
        $this->pendingResyncTracker->expects($this->once())->method('record')->with(5273, true);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecuteAsksToClearTheAddressWhenTheDefaultBillingAddressIsRemoved(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('default_billing', '38');
        $customer->setData('default_billing', null);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return void
     */
    public function testExecuteAsksToClearWhenNeitherDefaultAddressIsLeft(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('default_billing', '38');
        $customer->setData('default_billing', null);
        $customer->setOrigData('default_shipping', '40');
        $customer->setData('default_shipping', null);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecuteAsksToClearWhenTheDefaultMovesToTheShippingAddress(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('default_billing', '38');
        $customer->setData('default_billing', null);
        $customer->setData('default_shipping', '40');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return void
     */
    public function testExecuteSendsANewCustomerWithoutAddressAsARegularUpdate(): void
    {
        $this->enableDefaultContactSync();

        $customer = $this->makeUnchangedCustomer(120);
        $customer->setData('email', 'new@example.com');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 120, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotAskToClearWhenACustomerWithoutAddressesChangesTheName(): void
    {
        $this->enableDefaultContactSync();

        $customer = $this->makeCustomer(5272);
        $customer->setOrigData('default_billing', null);
        $customer->setData('default_billing', null);
        $customer->setOrigData('default_shipping', null);
        $customer->setData('default_shipping', null);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return void
     */
    private function enableDefaultContactSync(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
    }

    public function testExecuteDoesNotAskToClearWhileTheCustomerHasTheDefaultAddress(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeCustomer(5272);
        $customer->setOrigData('default_billing', '38');
        $customer->setData('default_billing', '38');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecuteAsksToClearWhenAPhoneAttributeIsEmptied(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('mobile_phone');
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('mobile_phone', '+380501234567');
        $customer->setData('mobile_phone', '');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecuteAsksToClearWhenANameBecomesInvalid(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('lastname', 'Shevchenko');
        $customer->setData('lastname', 'Shevchenko (old)');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecuteDoesNotAskToClearWhenAValueOnlyChanges(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('lastname', 'Shevchenko');
        $customer->setData('lastname', 'Franko');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($customer));
    }

    public function testExecuteIgnoresADefaultAddressChangeWhenNoAddressDataIsSynced(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);

        $customer = $this->makeUnchangedCustomer(5272);
        $customer->setOrigData('default_billing', '38');
        $customer->setData('default_billing', '39');

        $this->publisher->expects($this->never())->method('publish');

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

    /**
     * @return void
     */
    public function testExecutePublishesCustomerDataTrackingEventOnHappyPath(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
        $customer = $this->makeCustomer(111);
        $identity = ['externalCustomerId' => '111', 'user_phone' => '380501111111'];
        $this->identityResolver->expects($this->once())->method('resolveForCustomer')
            ->with($customer)->willReturn($identity);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with($this->anything(), $identity)
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $published = [];
        $this->publisher->method('publish')->willReturnCallback(
            function (string $topic) use (&$published): void {
                $published[] = $topic;
            }
        );

        $this->observer->execute($this->makeObserver($customer));

        $this->assertContains('yespo.event.publish', $published);
        $this->assertContains('yespo.contact.sync', $published);
    }

    /**
     * @return void
     */
    public function testExecuteStillTracksCustomerDataWhenSyncOnUpdateDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
        $this->customerDataBuilder->method('build')->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->publisher->expects($this->once())->method('publish')->with('yespo.event.publish', $this->anything());

        $this->observer->execute($this->makeObserver($this->makeCustomer(112)));
    }

    /**
     * @return void
     */
    public function testExecuteStillSyncsWhenTrackingBuilderThrows(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
        $this->customerDataBuilder->method('build')->willThrowException(new \RuntimeException('boom'));

        $this->publisher->expects($this->once())->method('publish')->with('yespo.contact.sync', $this->anything());

        $this->observer->execute($this->makeObserver($this->makeCustomer(113)));
    }

    /**
     * @return void
     */
    public function testExecuteSkipsCustomerDataForNewlyRegisteredCustomerButStillSyncs(): void
    {
        $this->enableTrackingAndSync();
        $newCustomer = $this->makeUnchangedCustomer(120);
        $newCustomer->setData('email', 'new@example.com');
        $this->customerDataBuilder->expects($this->never())->method('build');

        $published = [];
        $this->publisher->method('publish')->willReturnCallback(
            function (string $topic) use (&$published): void {
                $published[] = $topic;
            }
        );

        $this->observer->execute($this->makeObserver($newCustomer));

        $this->assertSame(['yespo.contact.sync'], $published);
    }

    /**
     * @return void
     */
    public function testExecuteSkipsCustomerDataOutsideStorefront(): void
    {
        $this->enableTrackingAndSync();
        $this->customerDataBuilder->expects($this->never())->method('build');

        $published = [];
        $this->publisher->method('publish')->willReturnCallback(
            function (string $topic) use (&$published): void {
                $published[] = $topic;
            }
        );

        $this->makeCustomerUpdateObserver(false)->execute($this->makeObserver($this->makeCustomer(121)));

        $this->assertSame(['yespo.contact.sync'], $published);
    }

    /**
     * @return void
     */
    private function enableTrackingAndSync(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
    }

    /**
     * @return void
     */
    public function testExecuteTracksCustomerDataForTheCustomersOwnApiTokenWithoutTheCookie(): void
    {
        $this->enableTrackingAndSync();
        $this->cookieManager->method('getCookie')->willReturn('SC-OF-WHOEVER-HOLDS-THE-TOKEN');
        $this->identityResolver->method('resolveForCustomer')->willReturn(['externalCustomerId' => '122']);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with(1, ['externalCustomerId' => '122'], null)
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->makeCustomerUpdateObserver(false, true)->execute($this->makeObserver($this->makeCustomer(122)));
    }

    /**
     * @return void
     */
    public function testExecuteSendsTheCookieOfTheCustomersOwnSessionBehindAnApiCall(): void
    {
        $this->enableTrackingAndSync();
        $this->cookieManager->method('getCookie')->willReturn('SC-OF-THE-CHECKOUT-BROWSER');
        $this->identityResolver->method('resolveForCustomer')->willReturn(['externalCustomerId' => '123']);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with(1, ['externalCustomerId' => '123'], 'SC-OF-THE-CHECKOUT-BROWSER')
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->makeCustomerUpdateObserver(false, true, true)->execute($this->makeObserver($this->makeCustomer(123)));
    }

    /**
     * @return void
     */
    public function testTrackingFollowsTheStorefrontAndTheSyncFollowsTheCustomersWebsite(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
        $this->currentStoreAllowed = false;
        $this->identityResolver->expects($this->never())->method('resolveForCustomer');

        $published = [];
        $this->publisher->method('publish')->willReturnCallback(
            function (string $topic) use (&$published): void {
                $published[] = $topic;
            }
        );

        $this->observer->execute($this->makeObserver($this->makeCustomer(112)));

        $this->assertSame(['yespo.contact.sync'], $published);
    }
}
