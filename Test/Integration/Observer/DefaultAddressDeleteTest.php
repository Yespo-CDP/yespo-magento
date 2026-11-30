<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Observer;

use Yespo\Cdp\Model\Queue\Consumer\ContactConsumer;
use Yespo\Cdp\Model\Queue\Consumer\PendingResyncConsumer;
use Yespo\Cdp\Observer\CustomerUpdateObserver;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\CustomerRegistry;

/**
 * Deleting the default address clears it in Yespo.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class DefaultAddressDeleteTest extends AbstractYespoIntegrationTestCase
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
            'yespo_cdp_contacts/sync/data_sync_ever_started' => '1',
            'yespo_cdp_contacts/sync/contact_fields_mapping' => '',
        ] as $path => $value) {
            $this->setConfig($path, $value);
        }
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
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
                ->setPostcode('01001')->setStreet(['Street ' . $label])->setTelephone('+380500000001')
                ->setIsDefaultBilling($isDefault)->setIsDefaultShipping($isDefault);
            $addresses[] = $address;
        }

        /** @var CustomerInterface $customer */
        $customer = $this->objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId(1)->setStoreId(1)->setGroupId(1)->setFirstname('Yespo')->setLastname('Test')
            ->setEmail('yespo.integration.' . uniqid() . '@example.com')->setAddresses($addresses);

        $saved = $this->objectManager->get(CustomerRepositoryInterface::class)->save($customer);
        $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => 'yespo.contact.sync']);

        return $saved;
    }

    /**
     * @param CustomerInterface $customer
     * @param string $city
     * @return int
     */
    private function addressIdIn(CustomerInterface $customer, string $city): int
    {
        foreach ((array) $customer->getAddresses() as $address) {
            if ($address->getCity() === $city) {
                return (int) $address->getId();
            }
        }
        $this->fail('No address in ' . $city);
    }

    /**
     * @param int $customerId
     * @return list<array<string, mixed>>
     */
    private function queuedSyncsFor(int $customerId): array
    {
        return array_values(array_filter(
            $this->queuedPayloads('yespo.contact.sync'),
            static fn (array $payload): bool => (int) ($payload['customer_id'] ?? 0) === $customerId
        ));
    }

    /**
     * @return void
     */
    public function testDeletingTheDefaultAddressClearsTheAddressInYespo(): void
    {
        $customer   = $this->createCustomerWithTwoAddresses();
        $customerId = (int) $customer->getId();

        $this->objectManager->get(AddressRepositoryInterface::class)
            ->deleteById($this->addressIdIn($customer, 'Kyiv A'));

        $queued = $this->queuedSyncsFor($customerId);
        $this->assertSame([['customer_id' => $customerId, 'storeId' => 1, 'reset_absent' => true]], $queued);

        $this->curl->respond(200, ['asyncSessionId' => 'session-1']);
        $this->objectManager->get(ContactConsumer::class)->processSyncMessage((string) json_encode($queued[0]));

        $this->assertCount(1, $this->curl->requests);
        $request = $this->curl->requests[0];
        $this->assertStringEndsWith('/api/v1/contacts', (string) parse_url($request['uri'], PHP_URL_PATH));
        $payload = json_decode($request['body'], true);
        $this->assertSame('externalCustomerId', $payload['dedupeOn']);
        $this->assertContains('address', $payload['contactFields']);
        $this->assertContains('town', $payload['contactFields']);
        $this->assertSame((string) $customerId, $payload['contacts'][0]['externalCustomerId']);
        $this->assertArrayNotHasKey('address', $payload['contacts'][0], 'B is not the default: no address to send');
    }

    /**
     * @return void
     */
    public function testDeletingAnotherAddressQueuesNothing(): void
    {
        $customer = $this->createCustomerWithTwoAddresses();

        $this->objectManager->get(AddressRepositoryInterface::class)
            ->deleteById($this->addressIdIn($customer, 'Kyiv B'));

        $this->assertSame([], $this->queuedSyncsFor((int) $customer->getId()));
    }

    /**
     * @return void
     */
    public function testAnAddressDeletedDuringAPausedImportIsClearedByTheReplay(): void
    {
        $customer   = $this->createCustomerWithTwoAddresses();
        $customerId = (int) $customer->getId();
        foreach (['data_sync_enabled' => '0', 'orders_import_complete' => '0'] as $suffix => $value) {
            $this->setConfig('yespo_cdp_contacts/sync/' . $suffix, $value);
            $this->setRawConfig('yespo_cdp_contacts/sync/' . $suffix, $value);
        }
        $this->connection()->delete($this->table('yespo_cdp_pending_resync'));

        $this->objectManager->get(AddressRepositoryInterface::class)
            ->deleteById($this->addressIdIn($customer, 'Kyiv A'));
        $this->objectManager->get(CustomerRegistry::class)->remove($customerId);
        $repository = $this->objectManager->get(CustomerRepositoryInterface::class);
        $repository->save($repository->getById($customerId)->setLastname('Renamed'));

        $this->assertSame([], $this->queuedSyncsFor($customerId), 'nothing is sent while paused');
        $this->assertSame('1', (string) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('yespo_cdp_pending_resync'), ['reset_absent'])
                ->where('customer_id = ?', $customerId)
        ), 'the later change keeps the request to clear');

        $this->setConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->objectManager->get(PendingResyncConsumer::class)->process('[]');

        $queued = $this->queuedSyncsFor($customerId);
        $this->assertSame([['customer_id' => $customerId, 'reset_absent' => true]], $queued);

        $this->curl->respond(200, ['asyncSessionId' => 'session-1']);
        $this->objectManager->get(ContactConsumer::class)->processSyncMessage((string) json_encode($queued[0]));

        $imports = $this->curl->requestsTo('POST', '/api/v1/contacts');
        $this->assertCount(1, $imports, 'sent through the import, which clears the absent fields');
        $payload = json_decode($imports[0]['body'], true);
        $this->assertContains('address', $payload['contactFields']);
        $this->assertSame('Renamed', $payload['contacts'][0]['lastName']);
        $this->assertArrayNotHasKey('address', $payload['contacts'][0]);
    }
}
