<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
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
use Yespo\Cdp\Observer\CustomerAddressUpdateObserver;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerAddressUpdateObserverTest extends TestCase
{
    private const DEFAULT_ADDRESS_OFFSET = 1000;

    private bool $currentStoreAllowed = true;
    private Config&MockObject $config;
    private Publisher&MockObject $publisher;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private CustomerFactory&MockObject $customerFactory;
    private PendingResyncTracker&MockObject $pendingResyncTracker;
    private IdentityResolver&MockObject $identityResolver;
    private CustomerDataBuilder&MockObject $customerDataBuilder;
    private CustomerAddressUpdateObserver $observer;
    private \Yespo\Cdp\Model\Contact\AddressSnapshotRegistry $snapshots;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config                = $this->createMock(Config::class);
        $this->config->method('wasDataSyncEverStarted')->willReturn(true);
        $this->publisher              = $this->createMock(Publisher::class);
        $this->logger                 = $this->createMock(Logger::class);
        $this->websiteScopeValidator  = $this->createMock(WebsiteScopeValidator::class);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')
            ->willReturnCallback(fn (): bool => $this->currentStoreAllowed);
        $this->customerFactory        = $this->createMock(CustomerFactory::class);
        $this->pendingResyncTracker   = $this->createMock(PendingResyncTracker::class);
        $this->identityResolver       = $this->createMock(IdentityResolver::class);
        $this->customerDataBuilder    = $this->createMock(CustomerDataBuilder::class);
        $this->snapshots              = new \Yespo\Cdp\Model\Contact\AddressSnapshotRegistry();

        $this->observer = $this->makeAddressObserver(true);
    }

    /**
     * @param bool $isStorefront
     * @param bool $isApi
     * @param string|null $scCookie
     * @param bool $isSessionApi
     * @return CustomerAddressUpdateObserver
     */
    private function makeAddressObserver(
        bool $isStorefront,
        bool $isApi = false,
        ?string $scCookie = null,
        bool $isSessionApi = false
    ): CustomerAddressUpdateObserver {
        $storefrontGuard = $this->createMock(StorefrontGuard::class);
        $storefrontGuard->method('isOwnStorefrontSession')->willReturn($isStorefront);
        $storefrontGuard->method('isOwnApiRequest')->willReturn($isApi);
        $storefrontGuard->method('isOwnSessionApiRequest')->willReturn($isSessionApi);
        $cookieManager = $this->createMock(CookieManagerInterface::class);
        $cookieManager->method('getCookie')->willReturn($scCookie);

        return new CustomerAddressUpdateObserver(
            $this->config,
            $this->publisher,
            $this->logger,
            $this->websiteScopeValidator,
            $this->customerFactory,
            $this->createMock(CustomerResource::class),
            new RealtimeSyncDispatcher(
                $this->config,
                $this->publisher,
                $this->pendingResyncTracker,
                $this->createMock(PendingDeleteTracker::class),
                $this->createMock(PendingOrderResyncTracker::class)
            ),
            $this->identityResolver,
            $this->customerDataBuilder,
            new ScCookieReader($cookieManager),
            $storefrontGuard,
            $this->snapshots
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
        $address->setId(self::DEFAULT_ADDRESS_OFFSET + $customerId);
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
        $customer->setId($id);
        $customer->setData('website_id', $websiteId);
        $customer->setData('store_id', $storeId);
        $customer->setData('default_billing', (string) (self::DEFAULT_ADDRESS_OFFSET + $id));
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
        $this->config->method('isOrdersImportComplete')->willReturn(false);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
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
        $this->config->method('isOrdersImportComplete')->willReturn(true);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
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
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
        $this->customerFactory->method('create')->willReturn($this->makeCustomer(206));

        $address = $this->makeUnchangedAddress(206);
        $address->setData('city', 'Kyiv');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 206, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteAsksToClearWhenAFieldOfTheDefaultAddressIsEmptied(): void
    {
        $this->configureDefaultSwitch();
        $this->customerFactory->method('create')->willReturn($this->makeCustomer(208));

        $address = $this->makeUnchangedAddress(208);
        $address->setOrigData('region', 'Kyivska');
        $address->setData('region', '');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 208, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteSkipsAChangeOfAnAddressThatIsNotTheDefaultOne(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(207);
        $customer->setData('default_billing', '1');
        $this->customerFactory->method('create')->willReturn($customer);

        $address = $this->makeUnchangedAddress(207);
        $address->setData('city', 'Kyiv');

        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($address));
    }

    /**
     * @param bool $syncAddress
     * @return void
     */
    private function configureDefaultSwitch(bool $syncAddress = true): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn($syncAddress);
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
    }

    /**
     * @param int $customerId
     * @param int $addressId
     * @param string $flag
     * @param mixed $value
     * @return Address&MockObject
     */
    private function makeAddressWithDefaultFlag(int $customerId, int $addressId, string $flag, mixed $value): Address&MockObject
    {
        $address = $this->makeUnchangedAddress($customerId);
        $address->setId($addressId);
        $address->setData($flag, $value);
        return $address;
    }

    /**
     * @return void
     */
    public function testExecuteComparesWithTheStoredValuesWhenASnapshotIsPresent(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(206);
        $customer->setData('default_billing', '12');
        $this->customerFactory->method('create')->willReturn($customer);
        $stored = ['street' => "Khreshchatyk 1\napt. 5", 'city' => 'Kyiv', 'region' => null, 'postcode' => '01001',
            'country_id' => 'UA', 'telephone' => '+380501234567'];
        $saved = ['street' => "Khreshchatyk 1\napt. 5", 'city' => 'Kyiv', 'postcode' => '01001', 'country_id' => 'UA'];

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 206, 'storeId' => 1]);

        $unchanged = $this->makeUnchangedAddress(206);
        $unchanged->setId(12);
        $unchanged->addData($saved);
        $this->snapshots->remember(12, $stored);
        $this->observer->execute($this->makeObserver($unchanged));

        $edited = $this->makeUnchangedAddress(206);
        $edited->setId(12);
        $edited->addData(['street' => 'Khreshchatyk 2'] + $saved);
        $this->snapshots->remember(12, $stored);
        $this->observer->execute($this->makeObserver($edited));
    }

    public function testExecutePublishesWhenAnotherSavedAddressBecomesTheDefault(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(5272);
        $customer->setData('default_billing', 38);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver(
            $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_billing', '1')
        ));
    }

    /**
     * @return void
     */
    public function testExecutePublishesWhenAnUnchangedAddressBecomesTheFirstDefault(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(5272);
        $customer->setData('default_billing', null);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver(
            $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_billing', true)
        ));
    }

    /**
     * @return void
     */
    public function testExecuteResetsAbsentFieldsWhenTheFirstBillingDefaultReplacesTheShippingAddress(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(5272);
        $customer->setData('default_billing', null);
        $customer->setData('default_shipping', 38);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver(
            $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_billing', true)
        ));
    }

    /**
     * @return void
     */
    public function testExecuteSendsTheFirstDefaultAddressAsARegularUpdate(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(5272);
        $customer->setData('default_billing', null);
        $this->customerFactory->method('create')->willReturn($customer);

        $address = $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_billing', '1');
        $address->setData('city', 'Kyiv');

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1]);

        $this->observer->execute($this->makeObserver($address));
    }

    public function testExecuteDoesNotPublishWhenTheCurrentDefaultIsSavedUnchanged(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(5272);
        $customer->setData('default_billing', 39);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver(
            $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_billing', true)
        ));
    }

    public function testExecutePublishesWhenTheDefaultFlagIsRemovedFromTheDefaultAddress(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(5272);
        $customer->setData('default_billing', 39);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeObserver(
            $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_billing', false)
        ));
    }

    public function testExecutePublishesWhenAnotherSavedAddressBecomesTheDefaultShipping(): void
    {
        $this->configureDefaultSwitch();
        $customer = $this->makeCustomer(5272);
        $customer->setData('default_shipping', 38);
        $this->customerFactory->method('create')->willReturn($customer);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.sync', ['customer_id' => 5272, 'storeId' => 1, 'reset_absent' => true]);

        $this->observer->execute($this->makeObserver(
            $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_shipping', '1')
        ));
    }

    public function testExecuteIgnoresADefaultSwitchWhenNoAddressDataIsSynced(): void
    {
        $this->configureDefaultSwitch(false);
        $this->customerFactory->expects($this->never())->method('create');
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver(
            $this->makeAddressWithDefaultFlag(5272, 39, 'is_default_billing', '1')
        ));
    }

    public function testExecutePublishesWhenTelephoneChangedAndPhoneComesFromAddress(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isDataSyncEnabled')->willReturn(true);
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(true);
        $this->config->method('isSyncAddressEnabled')->willReturn(false);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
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
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(false);
        $this->currentStoreAllowed = false;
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

    /**
     * @return void
     */
    public function testExecuteTracksCustomerDataWhenDefaultBillingPhoneChangedEvenWithSyncOnUpdateOff(): void
    {
        $this->enablePhoneTracking();
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $customer = $this->makeCustomer(301);
        $customer->setData('email', 'john@example.com');
        $customer->setData('default_billing', 55);
        $this->customerFactory->method('create')->willReturn($customer);

        $address = $this->makeUnchangedAddress(301);
        $address->setId(55);
        $address->setData('telephone', '0501234567');

        $this->identityResolver->expects($this->once())->method('resolve')
            ->with(301, 'john@example.com', '', '', '0501234567', 1)
            ->willReturn(['externalCustomerId' => '301', 'user_phone' => '+380501234567']);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with(1, ['externalCustomerId' => '301', 'user_phone' => '+380501234567'], null)
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.event.publish', ['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->observer->execute($this->makeObserver($address));
    }

    /**
     * @return void
     */
    public function testExecuteTracksPhoneChangeOfTheCustomersOwnApiTokenWithoutTheCookie(): void
    {
        $this->enablePhoneTracking();
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $customer = $this->makeCustomer(304);
        $customer->setData('default_billing', 57);
        $this->customerFactory->method('create')->willReturn($customer);

        $address = $this->makeUnchangedAddress(304);
        $address->setId(57);
        $address->setData('telephone', '0501234567');

        $this->identityResolver->method('resolve')->willReturn(['externalCustomerId' => '304']);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with(1, ['externalCustomerId' => '304'], null)
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->makeAddressObserver(false, true, 'SC-OF-WHOEVER-HOLDS-THE-TOKEN')->execute($this->makeObserver($address));
    }

    /**
     * @return void
     */
    public function testExecuteSendsTheCookieOfTheCustomersOwnSessionBehindAnApiCall(): void
    {
        $this->enablePhoneTracking();
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $customer = $this->makeCustomer(305);
        $customer->setData('default_billing', 58);
        $this->customerFactory->method('create')->willReturn($customer);

        $address = $this->makeUnchangedAddress(305);
        $address->setId(58);
        $address->setData('telephone', '0501234567');

        $this->identityResolver->method('resolve')->willReturn(['externalCustomerId' => '305']);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with(1, ['externalCustomerId' => '305'], 'SC-OF-THE-CHECKOUT-BROWSER')
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);

        $this->makeAddressObserver(false, true, 'SC-OF-THE-CHECKOUT-BROWSER', true)
            ->execute($this->makeObserver($address));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotTrackPhoneOfNonDefaultAddress(): void
    {
        $this->enablePhoneTracking();
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $customer = $this->makeCustomer(302);
        $customer->setData('default_billing', 55);
        $this->customerFactory->method('create')->willReturn($customer);

        $address = $this->makeUnchangedAddress(302);
        $address->setId(56);
        $address->setData('telephone', '0501234567');

        $this->customerDataBuilder->expects($this->never())->method('build');
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($address));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotTrackPhoneChangeOutsideStorefront(): void
    {
        $this->enablePhoneTracking();
        $this->config->method('isSyncOnUpdateEnabled')->willReturn(false);
        $this->customerFactory->expects($this->never())->method('create');

        $address = $this->makeUnchangedAddress(303);
        $address->setData('is_default_billing', '1');
        $address->setData('telephone', '0501234567');

        $this->publisher->expects($this->never())->method('publish');

        $this->makeAddressObserver(false)->execute($this->makeObserver($address));
    }

    /**
     * @return void
     */
    private function enablePhoneTracking(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $this->websiteScopeValidator->method('isCustomerWebsiteAllowed')->willReturn(true);
    }
}
