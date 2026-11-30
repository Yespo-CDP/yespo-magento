<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Observer;

use Yespo\Cdp\Model\Queue\Consumer\ContactBulkBatchConsumer;
use Yespo\Cdp\Observer\CustomerUpdateObserver;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\Registry;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Only the connected website is synced.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class WebsiteScopeTest extends AbstractYespoIntegrationTestCase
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
            'yespo_cdp_contacts/sync/data_sync_enabled'    => '1',
            'yespo_cdp_contacts/sync/contact_delete_mode'  => '2',
            'yespo_cdp_options/contacts_advanced/bulk_batch_size' => '2000',
            'yespo_cdp_contacts/sync/contact_fields_mapping' => '',
        ] as $path => $value) {
            $this->setConfig($path, $value);
        }
        $this->setRawConfig('yespo_cdp/integration/connected_website_id', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_run_id', '1');
        (new \ReflectionProperty(CustomerUpdateObserver::class, 'queued'))->setValue(null, []);
        $this->connection()->delete($this->table('queue_message'), ['topic_name LIKE ?' => 'yespo.%']);
    }

    /**
     * @param int $websiteId
     * @param int $storeId
     * @return int
     */
    private function createCustomer(int $websiteId, int $storeId): int
    {
        /** @var CustomerInterface $customer */
        $customer = $this->objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId($websiteId)->setStoreId($storeId)->setGroupId(1)->setFirstname('Yespo')
            ->setLastname('Scope')->setEmail('yespo.scope.' . uniqid() . '@example.com');
        return (int) $this->objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }

    /**
     * @param string $topic
     * @param string $key
     * @param int $id
     * @return bool
     */
    private function isQueued(string $topic, string $key, int $id): bool
    {
        foreach ($this->queuedPayloads($topic) as $payload) {
            if ((int) ($payload[$key] ?? 0) === $id) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param int $storeId
     * @return int
     */
    private function orderOfStore(int $storeId): int
    {
        $orderId = (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('sales_order'), ['entity_id'])
                ->where('store_id = ?', $storeId)->limit(1)
        );
        if ($orderId === 0) {
            $this->markTestSkipped('No order of store ' . $storeId . ' in the test DB');
        }
        return $orderId;
    }

    /**
     * @return void
     */
    public function testACustomerOfTheOtherWebsiteIsNotSynced(): void
    {
        $other     = $this->createCustomer(2, 4);
        $connected = $this->createCustomer(1, 1);

        $this->assertFalse($this->isQueued('yespo.contact.sync', 'customer_id', $other));
        $this->assertTrue($this->isQueued('yespo.contact.sync', 'customer_id', $connected));
    }

    /**
     * @return void
     */
    public function testDeletingACustomerOfTheOtherWebsiteSendsNothing(): void
    {
        $other     = $this->createCustomer(2, 4);
        $connected = $this->createCustomer(1, 1);
        $registry  = $this->objectManager->get(Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);

        $repository = $this->objectManager->get(CustomerRepositoryInterface::class);
        $repository->deleteById($other);
        $repository->deleteById($connected);

        $this->assertFalse($this->isQueued('yespo.contact.delete', 'customer_id', $other));
        $this->assertTrue($this->isQueued('yespo.contact.delete', 'customer_id', $connected));
    }

    /**
     * @return void
     */
    public function testAnOrderOfTheOtherWebsiteIsNotSynced(): void
    {
        $repository = $this->objectManager->get(OrderRepositoryInterface::class);
        foreach ([4, 1] as $storeId) {
            $order = $repository->get($this->orderOfStore($storeId));
            $order->setCustomerNote('Yespo scope test ' . uniqid());
            $repository->save($order);
        }

        $this->assertFalse($this->isQueued('yespo.order.sync', 'order_id', $this->orderOfStore(4)));
        $this->assertTrue($this->isQueued('yespo.order.sync', 'order_id', $this->orderOfStore(1)));
    }

    /**
     * @return void
     */
    public function testTheContactImportLeavesOutTheOtherWebsite(): void
    {
        $other = $this->createCustomer(2, 4);
        $this->connection()->delete($this->table('queue_message'), ['topic_name LIKE ?' => 'yespo.%']);
        $this->curl->respond(200, ['asyncSessionId' => 'session-1']);

        $this->objectManager->get(ContactBulkBatchConsumer::class)
            ->processBatch((string) json_encode(['batch' => 1, 'run_id' => 1]));

        $imports = $this->curl->requestsTo('POST', '/api/v1/contacts');
        $this->assertCount(1, $imports);
        $sent = array_map(
            static fn (array $contact): string => (string) $contact['externalCustomerId'],
            (array) json_decode($imports[0]['body'], true)['contacts']
        );
        $this->assertNotContains((string) $other, $sent);
        $this->assertNotEmpty($sent, 'the customers of website 1 are sent');
    }

    /**
     * @return void
     */
    public function testWithSharedAccountsACustomerOfTheOtherWebsiteIsSynced(): void
    {
        $this->setConfig('customer/account_share/scope', '0');

        $other = $this->createCustomer(2, 4);

        $this->assertTrue($this->isQueued('yespo.contact.sync', 'customer_id', $other));
    }

    /**
     * @return void
     */
    public function testWithSharedAccountsAnOrderOfTheOtherWebsiteIsStillNotSynced(): void
    {
        $this->setConfig('customer/account_share/scope', '0');
        $repository = $this->objectManager->get(OrderRepositoryInterface::class);
        $order      = $repository->get($this->orderOfStore(4));
        $order->setCustomerNote('Yespo shared scope test ' . uniqid());
        $repository->save($order);

        $this->assertFalse($this->isQueued('yespo.order.sync', 'order_id', $this->orderOfStore(4)));
    }

    /**
     * @return void
     */
    public function testWithSharedAccountsTheContactImportTakesTheOtherWebsite(): void
    {
        $this->setConfig('customer/account_share/scope', '0');
        $other = $this->createCustomer(2, 4);
        $this->connection()->delete($this->table('queue_message'), ['topic_name LIKE ?' => 'yespo.%']);
        $this->setRawConfig('yespo_cdp_contacts/sync/contacts_next_batch', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/contacts_last_id', (string) ($other - 1));
        $this->curl->respond(200, ['asyncSessionId' => 'session-1']);

        $this->objectManager->get(ContactBulkBatchConsumer::class)
            ->processBatch((string) json_encode(['batch' => 1, 'run_id' => 1]));

        $imports = $this->curl->requestsTo('POST', '/api/v1/contacts');
        $this->assertCount(1, $imports);
        $sent = array_map(
            static fn (array $contact): string => (string) $contact['externalCustomerId'],
            (array) json_decode($imports[0]['body'], true)['contacts']
        );
        $this->assertSame([(string) $other], $sent);
    }
}
