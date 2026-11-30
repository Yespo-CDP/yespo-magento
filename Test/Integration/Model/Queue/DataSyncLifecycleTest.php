<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Queue;

use Yespo\Cdp\Controller\Adminhtml\Setup\DisableDataSync;
use Yespo\Cdp\Controller\Adminhtml\Setup\EnableDataSync;
use Yespo\Cdp\Controller\Adminhtml\Setup\RetryDataSync;
use Yespo\Cdp\Model\Api\HttpResponse;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\BulkSessionStatusChecker;
use Yespo\Cdp\Model\Queue\Consumer\ContactBulkBatchConsumer;
use Yespo\Cdp\Model\Queue\Consumer\OrderBulkBatchConsumer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The whole historical import, from Enable to complete.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoAppArea adminhtml
 */
class DataSyncLifecycleTest extends AbstractYespoIntegrationTestCase
{
    private const CONTACT_TOPIC = 'yespo.contact.bulk_batch';
    private const ORDER_TOPIC   = 'yespo.order.bulk_batch';
    private const SYNC_PATH     = 'yespo_cdp_contacts/sync/';

    /**
     * @var array<string, int> contacts sent per import session
     */
    private $sessions = [];

    /**
     * When set, the contact import request answers with this status
     */
    private ?int $contactImportStatus = null;

    /**
     * @var list<string> externalCustomerId of every contact Yespo accepted
     */
    private $acceptedContacts = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'yespo_cdp/integration/enabled'                        => '1',
            'yespo_cdp/integration/connected_website_id'           => '1',
            'yespo_cdp/integration/api_key'                        => 'test-key',
            'yespo_cdp_contacts/sync/sync_on_update'               => '0',
            'yespo_cdp_options/orders_advanced/bulk_batch_size'    => '100',
            'yespo_cdp_contacts/sync/custom_field_ids'             => '',
            'yespo_cdp_contacts/sync/subscription_group_names'     => '',
            'yespo_cdp_contacts/sync/event_key_for_new_contacts'   => '',
            'yespo_cdp_contacts/sync/contact_fields_mapping'       => '',
        ] as $path => $value) {
            $this->setStoredConfig($path, $value);
        }
        $this->setStoredConfig(
            'yespo_cdp_options/contacts_advanced/bulk_batch_size',
            (string) max(1, min(2000, intdiv(count($this->websiteCustomerIds()), 3)))
        );
        $this->connection()->delete(
            $this->table('core_config_data'),
            ['path LIKE ?' => self::SYNC_PATH . '%', 'path NOT IN (?)' => [
                'yespo_cdp_contacts/sync/sync_on_update', 'yespo_cdp_contacts/sync/custom_field_ids',
                'yespo_cdp_contacts/sync/subscription_group_names', 'yespo_cdp_contacts/sync/event_key_for_new_contacts',
                'yespo_cdp_contacts/sync/contact_fields_mapping',
            ]]
        );
        $this->objectManager->get(ReinitableConfigInterface::class)->reinit();
        foreach ([self::CONTACT_TOPIC, self::ORDER_TOPIC, 'yespo.pending.resync'] as $topic) {
            $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => $topic]);
        }
        $this->connection()->delete($this->table('yespo_cdp_contact_bulk_session'));

        $this->curl->respondWith(fn (string $method, string $uri, string $body): HttpResponse => $this->yespo($method, $uri, $body));
    }

    /**
     * @param string $method
     * @param string $uri
     * @param string $body
     * @return HttpResponse
     */
    private function yespo(string $method, string $uri, string $body): HttpResponse
    {
        if ($method === 'POST' && str_ends_with((string) parse_url($uri, PHP_URL_PATH), '/api/v1/contacts')) {
            if ($this->contactImportStatus !== null) {
                return new HttpResponse($this->contactImportStatus, '{"error":"rejected"}');
            }
            $contacts                   = (array) (json_decode($body, true)['contacts'] ?? []);
            $sessionId                  = 'session-' . (count($this->sessions) + 1);
            $this->sessions[$sessionId] = count($contacts);
            foreach ($contacts as $contact) {
                $this->acceptedContacts[] = (string) $contact['externalCustomerId'];
            }
            return new HttpResponse(200, (string) json_encode(['asyncSessionId' => $sessionId]));
        }
        if ($method === 'GET' && preg_match('#/api/v1/importstatus/(.+)$#', $uri, $match)) {
            $count = $this->sessions[$match[1]] ?? 0;
            return new HttpResponse(200, (string) json_encode([
                'status' => 'FINISHED', 'totalCount' => $count, 'mapping' => array_fill(0, $count, ['id' => 1]),
            ]));
        }
        if ($method === 'POST' && str_contains($uri, '/api/v1/orders')) {
            return new HttpResponse(200, '{"failedOrders":[]}');
        }
        return new HttpResponse(200);
    }

    /**
     * @return void
     */
    private function runQueueUntilIdle(): void
    {
        $contacts = $this->objectManager->get(ContactBulkBatchConsumer::class);
        $orders   = $this->objectManager->get(OrderBulkBatchConsumer::class);
        $checker  = $this->objectManager->get(BulkSessionStatusChecker::class);

        for ($guard = 0; $guard < 100; $guard++) {
            $message = $this->takeQueued(self::CONTACT_TOPIC);
            if ($message !== null) {
                $contacts->processBatch($message);
                continue;
            }
            $message = $this->takeQueued(self::ORDER_TOPIC);
            if ($message !== null) {
                $orders->processBatch($message);
                continue;
            }
            $before = count($this->curl->requests);
            $checker->run();
            if (count($this->curl->requests) === $before && $this->takeQueuedNothing()) {
                return;
            }
        }
        $this->fail('The import did not settle');
    }

    /**
     * @return bool
     */
    private function takeQueuedNothing(): bool
    {
        return $this->queuedPayloads(self::CONTACT_TOPIC) === [] && $this->queuedPayloads(self::ORDER_TOPIC) === [];
    }

    /**
     * @param string $suffix
     * @return string
     */
    private function state(string $suffix): string
    {
        return $this->rawConfig(self::SYNC_PATH . $suffix);
    }

    /**
     * @return list<string>
     */
    private function sentOrderIds(): array
    {
        $ids = [];
        foreach ($this->curl->requestsTo('POST', '/api/v1/orders') as $request) {
            foreach ((array) (json_decode($request['body'], true)['orders'] ?? []) as $order) {
                $ids[] = (string) $order['externalOrderId'];
            }
        }
        return $ids;
    }

    /**
     * @return list<string>
     */
    private function websiteCustomerIds(): array
    {
        $ids = $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('customer_entity'), ['entity_id'])->where('website_id = ?', 1)
        );
        return array_map('strval', $ids);
    }

    /**
     * @return list<string>
     */
    private function websiteOrderIds(): array
    {
        $storeIds = $this->objectManager->get(StoreManagerInterface::class)->getWebsite(1)->getStoreIds();
        $ids = $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('sales_order'), ['increment_id'])
                ->where('store_id IN (?)', array_map('intval', $storeIds))
        );
        return array_map('strval', $ids);
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     * @param string $what
     * @return void
     */
    private function assertEachSentOnce(array $expected, array $actual, string $what): void
    {
        $this->assertSame([], array_keys(array_filter(array_count_values($actual), static fn (int $n): bool => $n > 1)), $what . ' sent twice');
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual, 'every ' . $what . ' of the website, nothing else');
    }

    /**
     * @return void
     */
    private function assertImportComplete(): void
    {
        $this->assertSame(Config::DATA_SYNC_STATE_SUCCESS, $this->state('data_sync_state'));
        $this->assertSame('1', $this->state('contacts_import_complete'));
        $this->assertSame('1', $this->state('orders_import_complete'));
        $this->assertSame((string) count($this->websiteCustomerIds()), $this->state('contacts_success'));
        $this->assertSame((string) count($this->websiteOrderIds()), $this->state('orders_synchronized'));
    }

    /**
     * @return void
     */
    public function testEnableImportsEveryCustomerThenEveryOrderOnce(): void
    {
        if (count($this->websiteCustomerIds()) < 3) {
            $this->markTestSkipped('Needs at least 3 customers on website 1 for more than one contact batch');
        }

        $response = $this->executeAdminAction(EnableDataSync::class);
        $this->assertTrue($response['success']);
        $this->assertSame(Config::DATA_SYNC_STATE_LOADING, $this->state('data_sync_state'));

        $this->runQueueUntilIdle();

        $this->assertGreaterThan(1, count($this->curl->requestsTo('POST', '/api/v1/contacts')), 'several contact batches');
        $this->assertEachSentOnce($this->websiteCustomerIds(), $this->acceptedContacts, 'customer');
        $this->assertEachSentOnce($this->websiteOrderIds(), $this->sentOrderIds(), 'order');
        $this->assertImportComplete();
    }

    /**
     * @return void
     */
    public function testPauseAndResumeContinuesWithoutSendingAnythingTwice(): void
    {
        if (count($this->websiteCustomerIds()) < 3) {
            $this->markTestSkipped('Needs at least 3 customers on website 1 for more than one contact batch');
        }

        $this->executeAdminAction(EnableDataSync::class);
        $contacts = $this->objectManager->get(ContactBulkBatchConsumer::class);
        $contacts->processBatch((string) $this->takeQueued(self::CONTACT_TOPIC));

        $this->assertTrue($this->executeAdminAction(DisableDataSync::class)['success']);
        $contacts->processBatch((string) json_encode($this->queuedPayloads(self::CONTACT_TOPIC)[0]));
        $this->assertCount(1, $this->curl->requestsTo('POST', '/api/v1/contacts'), 'nothing sent while paused');

        $this->assertTrue($this->executeAdminAction(EnableDataSync::class)['success']);
        $this->runQueueUntilIdle();

        $this->assertEachSentOnce($this->websiteCustomerIds(), $this->acceptedContacts, 'customer');
        $this->assertEachSentOnce($this->websiteOrderIds(), $this->sentOrderIds(), 'order');
        $this->assertImportComplete();
    }

    /**
     * @return void
     */
    public function testARejectedBatchStopsTheImportAndRetryFinishesIt(): void
    {
        $this->executeAdminAction(EnableDataSync::class);
        $this->contactImportStatus = 400;
        $this->runQueueUntilIdle();

        $this->assertSame(Config::DATA_SYNC_STATE_ERROR, $this->state('data_sync_state'));
        $this->assertSame(Config::DATA_SYNC_STATE_ERROR, $this->state('contacts_row_state'));
        $this->assertSame([], $this->sentOrderIds(), 'orders wait for the contacts');

        $this->contactImportStatus = null;
        $this->assertTrue($this->executeAdminAction(RetryDataSync::class)['success']);
        $this->runQueueUntilIdle();

        $this->assertEachSentOnce($this->websiteCustomerIds(), $this->acceptedContacts, 'customer');
        $this->assertEachSentOnce($this->websiteOrderIds(), $this->sentOrderIds(), 'order');
        $this->assertImportComplete();
    }
}
