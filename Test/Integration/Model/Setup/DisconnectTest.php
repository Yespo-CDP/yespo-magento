<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\Disconnect;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\ServiceWorker\Writer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;

/**
 * Disconnect removes everything of the integration and nothing else.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoAppArea adminhtml
 */
class DisconnectTest extends AbstractYespoIntegrationTestCase
{
    private const WEBSITE_ID = 2;

    private const TOPICS = [
        'yespo.contact.sync', 'yespo.contact.delete', 'yespo.contact.bulk_batch', 'yespo.order.sync',
        'yespo.order.bulk_batch', 'yespo.event.publish', 'yespo.pending.resync',
    ];

    private const TABLES = [
        'yespo_cdp_contact_retry', 'yespo_cdp_contact_bulk_session', 'yespo_cdp_pending_resync',
        'yespo_cdp_pending_delete', 'yespo_cdp_pending_order_resync', 'yespo_cdp_tracked_order', 'yespo_cdp_cart_guid',
    ];

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $writer = $this->objectManager->get(Writer::class);
        if ($writer->exists(self::WEBSITE_ID)) {
            $writer->delete(self::WEBSITE_ID);
        }
        parent::tearDown();
    }

    /**
     * @return void
     */
    private function seedAnIntegrationInUse(): void
    {
        foreach (['yespo_cdp/integration/enabled', 'yespo_cdp_options/advanced/debug_enabled',
            'yespo_cdp_contacts/sync/data_sync_enabled', 'yespo_cdp_orders/order/cron_sync_enabled'] as $path) {
            $this->setRawConfig($path, '1');
        }
        $this->setRawConfig('yespo_cdp/integration/connected_website_id', (string) self::WEBSITE_ID);
        $this->setConfig('yespo_cdp/integration/connected_website_id', (string) self::WEBSITE_ID);

        $publisher = $this->objectManager->get(Publisher::class);
        foreach (self::TOPICS as $topic) {
            $publisher->publish($topic, ['batch' => 1]);
        }
        $this->connection()->insert($this->table('queue_message'), ['topic_name' => 'other.module.topic', 'body' => '{}']);

        $connection = $this->connection();
        $connection->insert($this->table('yespo_cdp_contact_retry'), [
            'topic' => 'yespo.contact.sync', 'payload' => 'x', 'next_attempt_at' => '2026-01-01 00:00:00',
        ]);
        $connection->insert($this->table('yespo_cdp_contact_bulk_session'), [
            'async_session_id' => 's-1', 'batch_number' => 1, 'batch_count' => 2,
        ]);
        $connection->insert($this->table('yespo_cdp_pending_resync'), ['customer_id' => 1]);
        $connection->insert($this->table('yespo_cdp_pending_delete'), ['customer_id' => 1, 'erase' => 1, 'store_id' => 1]);
        $connection->insert($this->table('yespo_cdp_pending_order_resync'), ['order_id' => 1]);
        $connection->insert($this->table('yespo_cdp_tracked_order'), ['order_id' => 1, 'tracked_order_id' => 'x']);
        $connection->insert($this->table('quote'), ['store_id' => 1]);
        $connection->insert($this->table('yespo_cdp_cart_guid'), [
            'quote_id' => (int) $connection->fetchOne($connection->select()->from($this->table('quote'), [new \Zend_Db_Expr('MAX(entity_id)')])),
            'guid' => '11111111-1111-4111-8111-111111111111',
        ]);
        foreach (['yespo_cdp_retry_contact_sync', 'catalog_product_alert'] as $jobCode) {
            $connection->insert($this->table('cron_schedule'), ['job_code' => $jobCode, 'status' => 'pending']);
        }

        $this->objectManager->get(Writer::class)->write(self::WEBSITE_ID, '// service worker');
        $filesystem = $this->objectManager->get(Filesystem::class);
        $filesystem->getDirectoryWrite(DirectoryList::LOG)->writeFile('yespo_cdp.log', 'log');
    }

    /**
     * @param string $table
     * @param string $where
     * @param string|list<string> $value
     * @return int
     */
    private function countRows(string $table, string $where = '1 = 1', string|array $value = ''): int
    {
        $select = $this->connection()->select()->from($this->table($table), ['COUNT(*)']);
        $value === '' ? $select->where($where) : $select->where($where, $value);
        return (int) $this->connection()->fetchOne($select);
    }

    /**
     * @return void
     */
    public function testDisconnectRemovesEverythingOfTheIntegrationAndNothingElse(): void
    {
        if ($this->objectManager->get(Writer::class)->exists(self::WEBSITE_ID)) {
            $this->markTestSkipped('pub/ already has a service worker for website ' . self::WEBSITE_ID);
        }
        $this->seedAnIntegrationInUse();
        $otherConfig = $this->countRows('core_config_data', 'path NOT LIKE ?', 'yespo\_cdp%');

        $response = $this->executeAdminAction(Disconnect::class);

        $this->assertSame(['success' => true], $response);
        $this->assertSame(0, $this->countRows('core_config_data', 'path LIKE ?', 'yespo\_cdp%'), 'settings');
        $this->assertSame($otherConfig, $this->countRows('core_config_data', 'path NOT LIKE ?', 'yespo\_cdp%'), 'other settings kept');
        $this->assertSame(0, $this->countRows('queue_message', 'topic_name IN (?)', self::TOPICS), 'queued messages');
        $this->assertSame(1, $this->countRows('queue_message', 'topic_name = ?', 'other.module.topic'), 'other queues kept');
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->countRows($table), $table);
        }
        $this->assertSame(0, $this->countRows('cron_schedule', 'job_code LIKE ?', 'yespo\_cdp\_%'), 'cron jobs');
        $this->assertSame(1, $this->countRows('cron_schedule', 'job_code = ?', 'catalog_product_alert'), 'other cron jobs kept');

        $filesystem = $this->objectManager->get(Filesystem::class);
        $this->assertFalse($this->objectManager->get(Writer::class)->exists(self::WEBSITE_ID), 'service worker');
        $this->assertFalse($filesystem->getDirectoryRead(DirectoryList::LOG)->isExist('yespo_cdp.log'), 'log');

        $this->assertSame([], array_values(array_filter(
            $this->curl->requests,
            static fn (array $request): bool => str_contains($request['uri'], '/api/')
        )), 'Disconnect never calls the Yespo API');
    }
}
