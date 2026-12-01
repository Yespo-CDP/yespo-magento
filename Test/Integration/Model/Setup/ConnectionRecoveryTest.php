<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Setup;

use Yespo\Cdp\Model\Setup\ConnectionRecoveryService;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;

/**
 * Recovery after a connection-failure pause: the integration comes back and the changes of the pause are queued.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ConnectionRecoveryTest extends AbstractYespoIntegrationTestCase
{
    private const SINCE = '2026-06-01 12:00:00';
    private const CHANGED = '2026-06-01 12:30:00';
    private const BEFORE = '2026-05-01 12:00:00';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setConfig('yespo_cdp/integration/api_key', 'test-key');
        $this->setStoredConfig('yespo_cdp/integration/enabled', '0');
        $this->setStoredConfig('yespo_cdp/integration/disabled_reason', 'connection_failure');
        $this->setStoredConfig('yespo_cdp/integration/connected_website_id', '1');
        $this->setStoredConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setStoredConfig('yespo_cdp_options/advanced/connection_failure_since', self::SINCE);
        $this->connection()->delete($this->table('yespo_cdp_pending_resync'));
        $this->connection()->delete($this->table('yespo_cdp_pending_order_resync'));
        $this->connection()->delete($this->table('queue_message'), ['topic_name LIKE ?' => 'yespo.%']);
    }

    /**
     * @param int $websiteId
     * @return list<int>
     */
    private function customersOf(int $websiteId): array
    {
        return array_map('intval', $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('customer_entity'), ['entity_id'])
                ->where('website_id = ?', $websiteId)->order('entity_id ASC')->limit(2)
        ));
    }

    /**
     * @param int $websiteId
     * @return list<int>
     */
    private function ordersOf(int $websiteId): array
    {
        return array_map('intval', $this->connection()->fetchCol(
            $this->connection()->select()->from(['o' => $this->table('sales_order')], ['entity_id'])
                ->join(['s' => $this->table('store')], 's.store_id = o.store_id', [])
                ->where('s.website_id = ?', $websiteId)->order('o.entity_id ASC')->limit(2)
        ));
    }

    /**
     * @param string $table
     * @param string $column
     * @return list<int>
     */
    private function pending(string $table, string $column): array
    {
        return array_map('intval', $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table($table), [$column])
        ));
    }

    /**
     * @return void
     */
    public function testTheIntegrationComesBackAndTheChangesOfThePauseAreQueued(): void
    {
        [$changedCustomer, $oldCustomer] = $this->customersOf(1) + [null, null];
        [$changedOrder, $oldOrder] = $this->ordersOf(1) + [null, null];
        if ($oldCustomer === null || $oldOrder === null) {
            $this->markTestSkipped('the test database needs two customers and two orders of website 1');
        }
        $this->connection()->update($this->table('customer_entity'), ['updated_at' => self::CHANGED], ['entity_id = ?' => $changedCustomer]);
        $this->connection()->update($this->table('customer_entity'), ['updated_at' => self::BEFORE], ['entity_id = ?' => $oldCustomer]);
        $this->connection()->update($this->table('customer_address_entity'), ['updated_at' => self::BEFORE], ['parent_id = ?' => $oldCustomer]);
        $this->connection()->update($this->table('sales_order'), ['updated_at' => self::CHANGED], ['entity_id = ?' => $changedOrder]);
        $this->connection()->update($this->table('sales_order'), ['updated_at' => self::BEFORE], ['entity_id = ?' => $oldOrder]);
        $this->curl->respond(200, ['orgId' => 1, 'organisationName' => 'Test']);

        $this->objectManager->get(ConnectionRecoveryService::class)->recover();

        $this->assertSame('1', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
        $this->assertSame('', $this->rawConfig('yespo_cdp_options/advanced/connection_failure_since'));
        $this->assertContains($changedCustomer, $this->pending('yespo_cdp_pending_resync', 'customer_id'));
        $this->assertNotContains($oldCustomer, $this->pending('yespo_cdp_pending_resync', 'customer_id'));
        $this->assertContains($changedOrder, $this->pending('yespo_cdp_pending_order_resync', 'order_id'));
        $this->assertNotContains($oldOrder, $this->pending('yespo_cdp_pending_order_resync', 'order_id'));
        $this->assertCount(1, $this->queuedPayloads('yespo.pending.resync'), 'one message drains the recorded changes');
    }

    /**
     * @return void
     */
    public function testACustomerWhoseOnlyChangeWasAnAddressIsQueued(): void
    {
        $customerId = (int) $this->connection()->fetchOne(
            $this->connection()->select()->from(['a' => $this->table('customer_address_entity')], ['parent_id'])
                ->join(['c' => $this->table('customer_entity')], 'c.entity_id = a.parent_id', [])
                ->where('c.website_id = ?', 1)->order('a.parent_id ASC')->limit(1)
        );
        if ($customerId === 0) {
            $this->markTestSkipped('the test database needs a customer of website 1 with an address');
        }
        $this->connection()->update($this->table('customer_entity'), ['updated_at' => self::BEFORE], ['entity_id = ?' => $customerId]);
        $this->connection()->update($this->table('customer_address_entity'), ['updated_at' => self::CHANGED], ['parent_id = ?' => $customerId]);
        $this->curl->respond(200, ['orgId' => 1, 'organisationName' => 'Test']);

        $this->objectManager->get(ConnectionRecoveryService::class)->recover();

        $this->assertContains($customerId, $this->pending('yespo_cdp_pending_resync', 'customer_id'));
    }

    /**
     * @return void
     */
    public function testNothingOfAnotherWebsiteIsQueued(): void
    {
        $storeId = (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('store'), ['store_id'])->where('website_id = ?', 2)->limit(1)
        );
        if ($storeId === 0) {
            $this->markTestSkipped('the test database has no website 2');
        }
        $this->connection()->insert($this->table('customer_entity'), [
            'website_id' => 2, 'store_id' => $storeId, 'group_id' => 1, 'email' => 'other-website@example.invalid',
            'created_at' => self::CHANGED, 'updated_at' => self::CHANGED,
        ]);
        $other = [(int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('customer_entity'), [new \Zend_Db_Expr('MAX(entity_id)')])
        )];
        $this->curl->respond(200, ['orgId' => 1]);

        $this->objectManager->get(ConnectionRecoveryService::class)->recover();

        $this->assertNotContains($other[0], $this->pending('yespo_cdp_pending_resync', 'customer_id'));
    }

    /**
     * @return void
     */
    public function testTheIntegrationStaysPausedWhileYespoDoesNotAnswer(): void
    {
        $this->connection()->update($this->table('customer_entity'), ['updated_at' => self::CHANGED], ['entity_id = ?' => ($this->customersOf(1)[0] ?? 0)]);
        $this->curl->failWith('Connection refused');

        $this->objectManager->get(ConnectionRecoveryService::class)->recover();

        $this->assertNotSame('1', $this->rawConfig('yespo_cdp/integration/enabled'));
        $this->assertSame('connection_failure', $this->rawConfig('yespo_cdp/integration/disabled_reason'));
        $this->assertSame([], $this->pending('yespo_cdp_pending_resync', 'customer_id'));
        $this->assertSame([], $this->queuedPayloads('yespo.pending.resync'));
    }
}
