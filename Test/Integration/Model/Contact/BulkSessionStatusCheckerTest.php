<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\BulkSessionStatusChecker;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Framework\App\Config\ReinitableConfigInterface;

/**
 * The cron that resolves the contact import sessions.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class BulkSessionStatusCheckerTest extends AbstractYespoIntegrationTestCase
{
    private const SYNC_PATH = 'yespo_cdp_contacts/sync/';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setStoredConfig('yespo_cdp/integration/enabled', '1');
        $this->setStoredConfig('yespo_cdp/integration/connected_website_id', '1');
        foreach ([
            'data_sync_enabled' => '1', 'data_sync_run_id' => '7', 'data_sync_state' => Config::DATA_SYNC_STATE_LOADING,
            'contacts_row_state' => Config::DATA_SYNC_STATE_LOADING, 'contacts_all_batches_dispatched' => '1',
            'contacts_import_complete' => '0', 'contacts_success' => '0', 'contacts_failed' => '0',
            'orders_import_complete' => '0', 'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
            'last_bulk_status' => '',
        ] as $suffix => $value) {
            $this->setRawConfig(self::SYNC_PATH . $suffix, $value);
        }
        $this->objectManager->get(ReinitableConfigInterface::class)->reinit();
        $this->connection()->delete($this->table('yespo_cdp_contact_bulk_session'));
        $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => 'yespo.order.bulk_batch']);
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
     * @return void
     */
    public function testResolvedSessionsAreCountedAndTheOrderImportStarts(): void
    {
        $tracker = $this->objectManager->get(BulkSessionTracker::class);
        $tracker->create(1, 'session-1', 3);
        $tracker->create(2, 'session-2', 2);
        $this->curl
            ->respond(200, ['status' => 'FINISHED', 'totalCount' => 3, 'mapping' => [['id' => 1], ['id' => 2]]])
            ->respond(200, ['status' => 'FINISHED', 'totalCount' => 2, 'mapping' => [['id' => 3], ['id' => 4]]]);

        $this->objectManager->get(BulkSessionStatusChecker::class)->run();

        $this->assertSame('4', $this->state('contacts_success'));
        $this->assertSame('1', $this->state('contacts_failed'), 'one contact of session 1 was rejected by Yespo');
        $this->assertSame('1', $this->state('contacts_import_complete'));
        $this->assertSame(Config::DATA_SYNC_STATE_SUCCESS, $this->state('contacts_row_state'));
        $this->assertSame(0, $tracker->countPending());
        $this->assertSame([['batch' => 1, 'run_id' => 7]], array_map(
            static fn (array $payload): array => array_intersect_key($payload, ['batch' => 0, 'run_id' => 0]),
            $this->queuedPayloads('yespo.order.bulk_batch')
        ), 'the order import starts from its first batch, in the current run');
    }

    /**
     * @return void
     */
    public function testASessionStillRunningKeepsTheImportOpen(): void
    {
        $tracker = $this->objectManager->get(BulkSessionTracker::class);
        $tracker->create(1, 'session-1', 3);
        $this->curl->respond(200, ['status' => 'IN_PROGRESS']);

        $this->objectManager->get(BulkSessionStatusChecker::class)->run();

        $this->assertSame(1, $tracker->countPending());
        $this->assertSame('0', $this->state('contacts_import_complete'));
        $this->assertSame([], $this->queuedPayloads('yespo.order.bulk_batch'));
    }

    /**
     * @return void
     */
    public function testASessionYespoDoesNotKnowCountsItsContactsAsFailed(): void
    {
        $tracker = $this->objectManager->get(BulkSessionTracker::class);
        $tracker->create(1, 'session-lost', 4);
        $this->curl->respond(404, ['error' => 'not found']);

        $this->objectManager->get(BulkSessionStatusChecker::class)->run();

        $this->assertSame('4', $this->state('contacts_failed'));
        $this->assertSame(0, $tracker->countPending());
        $this->assertSame('1', $this->state('contacts_import_complete'), 'a lost session does not block the import');
    }

    /**
     * @return void
     */
    public function testARevokedKeyStopsTheImportWithTheKeyError(): void
    {
        $tracker = $this->objectManager->get(BulkSessionTracker::class);
        $tracker->create(1, 'session-1', 3);
        $this->curl->respond(401, ['error' => 'unauthorized']);

        $this->objectManager->get(BulkSessionStatusChecker::class)->run();

        $this->assertSame(Config::DATA_SYNC_STATE_ERROR, $this->state('data_sync_state'));
        $this->assertSame(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, $this->state('contacts_error_type'));
        $this->assertSame(1, $tracker->countPending(), 'the session is checked again after a reconnect');
        $this->assertSame([], $this->queuedPayloads('yespo.order.bulk_batch'));
    }
}
