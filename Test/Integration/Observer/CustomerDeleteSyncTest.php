<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Observer;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\Consumer\ContactConsumer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\Registry;

/**
 * Deleting a customer removes the contact from Yespo.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CustomerDeleteSyncTest extends AbstractYespoIntegrationTestCase
{
    private const TOPIC = 'yespo.contact.delete';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setStoredConfig('yespo_cdp/integration/enabled', '1');
        $this->setStoredConfig('yespo_cdp/integration/connected_website_id', '1');
        $this->setStoredConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setStoredConfig('yespo_cdp_contacts/sync/sync_on_update', '0');
        $this->setStoredConfig('yespo_cdp_options/contacts_advanced/contact_delete_erase_rate_limit', '13');
        $this->setStoredConfig('yespo_cdp_contacts/delete_throttle/erase_window_started_at', '0');
        $this->setStoredConfig('yespo_cdp_contacts/delete_throttle/erase_window_count', '0');

        $registry = $this->objectManager->get(Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => self::TOPIC]);
    }

    /**
     * @return int
     */
    private function createAndDeleteCustomer(): int
    {
        /** @var CustomerInterface $customer */
        $customer = $this->objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId(1)->setStoreId(1)->setGroupId(1)->setFirstname('Yespo')->setLastname('Delete')
            ->setEmail('yespo.delete.' . uniqid() . '@example.com');
        $repository = $this->objectManager->get(CustomerRepositoryInterface::class);
        $customerId = (int) $repository->save($customer)->getId();
        $repository->deleteById($customerId);

        return $customerId;
    }

    /**
     * @param int $customerId
     * @return array<string, mixed>
     */
    private function queuedDeleteFor(int $customerId): array
    {
        foreach ($this->queuedPayloads(self::TOPIC) as $payload) {
            if ((int) ($payload['customer_id'] ?? 0) === $customerId) {
                return $payload;
            }
        }
        $this->fail('No ' . self::TOPIC . ' message for customer ' . $customerId);
    }

    /**
     * @return array<string, string>
     */
    private function sentQuery(): array
    {
        $this->assertCount(1, $this->curl->requests);
        $this->assertSame('DELETE', $this->curl->requests[0]['method']);
        parse_str((string) parse_url($this->curl->requests[0]['uri'], PHP_URL_QUERY), $query);
        $strings = [];
        foreach ($query as $key => $value) {
            $strings[(string) $key] = is_string($value) ? $value : '';
        }
        return $strings;
    }

    /**
     * @return void
     */
    public function testGdprModeErasesTheContact(): void
    {
        $this->setStoredConfig('yespo_cdp_contacts/sync/contact_delete_mode', Config::CONTACT_DELETE_MODE_GDPR);

        $customerId = $this->createAndDeleteCustomer();
        $payload    = $this->queuedDeleteFor($customerId);
        $this->assertTrue($payload['erase']);

        $this->objectManager->get(ContactConsumer::class)->processDeleteMessage((string) json_encode($payload));

        $this->assertSame(['externalCustomerId' => (string) $customerId, 'erase' => 'true'], $this->sentQuery());
    }

    /**
     * @return void
     */
    public function testManualModeDeletesWithoutErasing(): void
    {
        $this->setStoredConfig('yespo_cdp_contacts/sync/contact_delete_mode', Config::CONTACT_DELETE_MODE_MANUAL);

        $customerId = $this->createAndDeleteCustomer();
        $payload    = $this->queuedDeleteFor($customerId);
        $this->assertFalse($payload['erase']);

        $this->objectManager->get(ContactConsumer::class)->processDeleteMessage((string) json_encode($payload));

        $this->assertSame(['externalCustomerId' => (string) $customerId], $this->sentQuery());
    }

    /**
     * @return void
     */
    public function testTheHourlyEraseLimitHoldsWithinOneConsumerProcess(): void
    {
        $this->setStoredConfig('yespo_cdp_contacts/sync/contact_delete_mode', Config::CONTACT_DELETE_MODE_GDPR);
        $this->setStoredConfig('yespo_cdp_options/contacts_advanced/contact_delete_erase_rate_limit', '2');
        $this->connection()->delete($this->table('yespo_cdp_contact_retry'));

        $customerIds = [$this->createAndDeleteCustomer(), $this->createAndDeleteCustomer(), $this->createAndDeleteCustomer()];
        $consumer    = $this->objectManager->get(ContactConsumer::class);
        foreach ($customerIds as $customerId) {
            $consumer->processDeleteMessage((string) json_encode($this->queuedDeleteFor($customerId)));
        }

        $this->assertCount(2, $this->curl->requests);
        $deferred = $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('yespo_cdp_contact_retry'), ['topic'])
        );
        $this->assertSame([self::TOPIC], $deferred);
    }

    /**
     * @return void
     */
    public function testADeleteDuringAPausedImportIsRecordedForLater(): void
    {
        $this->setStoredConfig('yespo_cdp_contacts/sync/contact_delete_mode', Config::CONTACT_DELETE_MODE_GDPR);
        $this->setStoredConfig('yespo_cdp_contacts/sync/data_sync_enabled', '0');

        $customerId = $this->createAndDeleteCustomer();

        $this->assertSame([], $this->queuedPayloads(self::TOPIC));
        $row = $this->connection()->fetchRow(
            $this->connection()->select()->from($this->table('yespo_cdp_pending_delete'))
                ->where('customer_id = ?', $customerId)
        );
        $this->assertIsArray($row);
        $this->assertSame(1, (int) $row['erase']);
        $this->assertSame(1, (int) $row['store_id']);
    }
}
