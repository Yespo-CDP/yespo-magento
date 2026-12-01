<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Observer;

use Yespo\Cdp\Observer\CustomerUpdateObserver;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;

/**
 * Customer and address saves queue a contact sync only on a real change.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CustomerChangeSyncTest extends AbstractYespoIntegrationTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'yespo_cdp/integration/enabled'                => '1',
            'yespo_cdp/integration/connected_website_id'   => '1',
            'yespo_cdp_contacts/sync/sync_on_update'       => '1',
            'yespo_cdp_contacts/sync/sync_address_enabled' => '1',
            'yespo_cdp_contacts/sync/sync_phone_enabled'   => '0',
            'yespo_cdp_contacts/sync/data_sync_enabled'    => '1',
        ] as $path => $value) {
            $this->setConfig($path, $value);
        }
        (new \ReflectionProperty(CustomerUpdateObserver::class, 'queued'))->setValue(null, []);
    }

    /**
     * @return CustomerInterface
     */
    private function createCustomerWithTwoAddresses(): CustomerInterface
    {
        $addressFactory = $this->objectManager->get(AddressInterfaceFactory::class);
        $addresses      = [];
        foreach (['A' => true, 'B' => false] as $label => $isDefault) {
            /** @var AddressInterface $address */
            $address = $addressFactory->create();
            $address->setFirstname('Yespo')->setLastname('Test')->setCountryId('UA')->setCity('Kyiv ' . $label)
                ->setPostcode('01001')->setStreet(['Street ' . $label])->setTelephone('+38050000000' . ($isDefault ? '1' : '2'))
                ->setIsDefaultBilling($isDefault)->setIsDefaultShipping($isDefault);
            $addresses[] = $address;
        }

        /** @var CustomerInterface $customer */
        $customer = $this->objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId(1)->setStoreId(1)->setGroupId(1)->setFirstname('Yespo')->setLastname('Test')
            ->setEmail('yespo.integration.' . uniqid() . '@example.com')->setAddresses($addresses);

        $saved = $this->objectManager->get(CustomerRepositoryInterface::class)->save($customer);
        $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => 'yespo.contact.sync']);
        (new \ReflectionProperty(CustomerUpdateObserver::class, 'queued'))->setValue(null, []);

        return $saved;
    }

    /**
     * @param CustomerInterface $customer
     * @param string $city
     * @return AddressInterface
     */
    private function addressIn(CustomerInterface $customer, string $city): AddressInterface
    {
        foreach ((array) $customer->getAddresses() as $address) {
            if ($address->getCity() === $city) {
                return $address;
            }
        }
        $this->fail('No address in ' . $city);
    }

    /**
     * @param int $customerId
     * @return int
     */
    private function queuedSyncsFor(int $customerId): int
    {
        return count(array_filter(
            $this->queuedPayloads('yespo.contact.sync'),
            static fn (array $payload): bool => (int) ($payload['customer_id'] ?? 0) === $customerId
        ));
    }

    /**
     * @return void
     */
    public function testMakingAnotherSavedAddressTheDefaultQueuesAContactSync(): void
    {
        $customer   = $this->createCustomerWithTwoAddresses();
        $customerId = (int) $customer->getId();
        $addresses  = $this->objectManager->get(AddressRepositoryInterface::class);

        $addressB = $addresses->getById((int) $this->addressIn($customer, 'Kyiv B')->getId());
        $addressB->setIsDefaultBilling(true);
        $addresses->save($addressB);

        $this->assertSame(1, $this->queuedSyncsFor($customerId));
        $reloaded = $this->objectManager->get(CustomerRepositoryInterface::class)->getById($customerId);
        $this->assertSame((int) $addressB->getId(), (int) $reloaded->getDefaultBilling(), 'Magento switched the default');
    }

    /**
     * @return void
     */
    public function testReSavingTheCurrentDefaultUnchangedQueuesNothing(): void
    {
        $customer   = $this->createCustomerWithTwoAddresses();
        $addresses  = $this->objectManager->get(AddressRepositoryInterface::class);

        $addressA = $addresses->getById((int) $this->addressIn($customer, 'Kyiv A')->getId());
        $addressA->setIsDefaultBilling(true);
        $addresses->save($addressA);

        $this->assertSame(0, $this->queuedSyncsFor((int) $customer->getId()));
    }

    /**
     * @return void
     */
    public function testEachRealChangeOfTheSameCustomerIsQueuedInOneProcess(): void
    {
        $customers  = $this->objectManager->get(CustomerRepositoryInterface::class);
        $customerId = (int) $this->createCustomerWithTwoAddresses()->getId();

        $customer = $customers->getById($customerId);
        $customers->save($customer->setFirstname('Olena'));
        $customer = $customers->getById($customerId);
        $customers->save($customer->setFirstname('Oksana'));
        $customer = $customers->getById($customerId);
        $customers->save($customer);

        $this->assertSame(2, $this->queuedSyncsFor($customerId));
    }

    /**
     * @return void
     */
    public function testARealEditOfTheDefaultAddressQueuesAContactSync(): void
    {
        $customer  = $this->createCustomerWithTwoAddresses();
        $addresses = $this->objectManager->get(AddressRepositoryInterface::class);

        $addressA = $addresses->getById((int) $this->addressIn($customer, 'Kyiv A')->getId());
        $addressA->setStreet(['Khreshchatyk 1', 'apt. 5']);
        $addresses->save($addressA);

        $this->assertSame(1, $this->queuedSyncsFor((int) $customer->getId()));
    }

    /**
     * @return void
     */
    public function testSavingAnAddressUnchangedQueuesNothing(): void
    {
        $customer  = $this->createCustomerWithTwoAddresses();
        $addresses = $this->objectManager->get(AddressRepositoryInterface::class);

        $addresses->save($addresses->getById((int) $this->addressIn($customer, 'Kyiv B')->getId()));

        $this->assertSame(0, $this->queuedSyncsFor((int) $customer->getId()));
    }
}
