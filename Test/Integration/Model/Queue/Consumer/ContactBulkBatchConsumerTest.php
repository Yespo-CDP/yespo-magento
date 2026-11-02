<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Queue\Consumer;

use Yespo\Cdp\Model\Queue\Consumer\ContactBulkBatchConsumer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\Attribute;
use Magento\Customer\Model\CustomerFactory;
use Magento\Eav\Model\Config as EavConfig;

/**
 * The contact import on real customers.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ContactBulkBatchConsumerTest extends AbstractYespoIntegrationTestCase
{
    private const PHONE_ATTRIBUTE = 'yespo_mobile_phone';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPhoneAttribute();
        foreach ([
            'yespo_cdp/integration/enabled'                   => '1',
            'yespo_cdp/integration/connected_website_id'      => '1',
            'yespo_cdp_contacts/sync/sync_on_update'          => '0',
            'yespo_cdp_contacts/sync/sync_phone_enabled'      => '1',
            'yespo_cdp_contacts/sync/phone_attribute_code'    => self::PHONE_ATTRIBUTE,
            'yespo_cdp_contacts/sync/default_calling_code'    => '380',
            'yespo_cdp_options/contacts_advanced/bulk_batch_size' => '2000',
            'yespo_cdp_contacts/sync/contact_fields_mapping'  => '',
        ] as $path => $value) {
            $this->setConfig($path, $value);
        }
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->setRawConfig('yespo_cdp/integration/connected_website_id', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_run_id', '1');
    }

    /**
     * @return void
     */
    private function createPhoneAttribute(): void
    {
        /** @var Attribute $attribute */
        $attribute = $this->objectManager->create(Attribute::class);
        $attribute->setAttributeCode(self::PHONE_ATTRIBUTE)->setEntityTypeId(1)->setIsUserDefined(true)
            ->setAttributeSetId(1)->setFrontendInput('text')->setBackendType('varchar');
        $attribute->addData(['attribute_group_id' => 1, 'frontend_label' => 'Mobile phone', 'sort_order' => 1300]);
        $attribute->save();
        $this->objectManager->get(EavConfig::class)->clear();
    }

    /**
     * @return int
     */
    private function createCustomer(): int
    {
        /** @var AddressInterface $address */
        $address = $this->objectManager->get(AddressInterfaceFactory::class)->create();
        $address->setFirstname('Yespo')->setLastname('Bulk')->setCountryId('UA')->setCity('Lviv')->setPostcode('79000')
            ->setStreet(['Rynok 1'])->setTelephone('0442222222')->setIsDefaultBilling(true)->setIsDefaultShipping(true);

        /** @var CustomerInterface $customer */
        $customer = $this->objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId(1)->setStoreId(1)->setGroupId(1)->setFirstname('Yespo')->setLastname('Bulk')
            ->setEmail('yespo.bulk.' . uniqid() . '@example.com')->setAddresses([$address]);
        $customerId = (int) $this->objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();

        $model = $this->objectManager->create(CustomerFactory::class)->create()->load($customerId);
        $model->setData(self::PHONE_ATTRIBUTE, '0501111111');
        $model->getResource()->saveAttribute($model, self::PHONE_ATTRIBUTE);

        return $customerId;
    }

    /**
     * @param int $customerId
     * @return int
     */
    private function batchOf(int $customerId): int
    {
        $position = (int) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->table('customer_entity'), ['COUNT(*)'])
                ->where('website_id = ?', 1)
                ->where('entity_id <= ?', $customerId)
        );

        return (int) ceil($position / 2000);
    }

    /**
     * @param int $customerId
     * @return array<string, mixed>
     */
    private function sentContact(int $customerId): array
    {
        foreach ($this->curl->requests as $request) {
            if (!str_ends_with(parse_url($request['uri'], PHP_URL_PATH) ?: '', '/api/v1/contacts')) {
                continue;
            }
            $payload = json_decode($request['body'], true);
            foreach ((array) ($payload['contacts'] ?? []) as $contact) {
                if (($contact['externalCustomerId'] ?? '') === (string) $customerId) {
                    return $contact;
                }
            }
        }
        $this->fail('Contact ' . $customerId . ' was not sent to /api/v1/contacts');
    }

    /**
     * @return void
     */
    public function testThePhoneComesFromTheConfiguredCustomerAttributeNotTheAddress(): void
    {
        $customerId = $this->createCustomer();
        $this->curl->respond(200, ['asyncSessionId' => 'session-1']);

        $this->objectManager->get(ContactBulkBatchConsumer::class)
            ->processBatch((string) json_encode(['batch' => $this->batchOf($customerId), 'run_id' => 1]));

        $contact = $this->sentContact($customerId);
        $this->assertSame('+380501111111', $contact['phone'] ?? null);
        $this->assertContains(['type' => 'sms', 'value' => '+380501111111'], $contact['channels']);
        $this->assertSame('Lviv', $contact['address']['town'] ?? null);
    }

    /**
     * @return void
     */
    public function testTheImportListsOnlyTheFieldsTheModuleManages(): void
    {
        $this->createCustomer();
        $this->curl->respond(200, ['asyncSessionId' => 'session-1']);

        $this->objectManager->get(ContactBulkBatchConsumer::class)->processBatch('{"batch":1,"run_id":1}');

        $imports = array_values(array_filter(
            $this->curl->requests,
            static fn (array $request): bool => str_ends_with(parse_url($request['uri'], PHP_URL_PATH) ?: '', '/api/v1/contacts')
        ));
        $this->assertCount(1, $imports);
        $payload = json_decode($imports[0]['body'], true);
        $this->assertSame(
            ['externalCustomerId', 'firstName', 'lastName', 'email', 'languageCode', 'timeZone',
             'sms', 'address', 'town', 'region', 'postcode', 'countryCode'],
            $payload['contactFields'] ?? null
        );
    }
}
