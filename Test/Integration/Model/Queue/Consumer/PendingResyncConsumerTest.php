<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Queue\Consumer;

use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Consumer\PendingResyncConsumer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;

/**
 * Moves the changes recorded during a pause onto the queue.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PendingResyncConsumerTest extends AbstractYespoIntegrationTestCase
{
    private const TOPICS = ['yespo.contact.sync', 'yespo.contact.delete', 'yespo.order.sync', 'yespo.pending.resync'];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['yespo_cdp_pending_resync', 'yespo_cdp_pending_delete', 'yespo_cdp_pending_order_resync'] as $table) {
            $this->connection()->delete($this->table($table));
        }
        $this->connection()->delete($this->table('queue_message'), ['topic_name IN (?)' => self::TOPICS]);
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
    }

    /**
     * @return void
     */
    private function recordPendingChanges(): void
    {
        $this->objectManager->get(PendingResyncTracker::class)->record(91);
        $this->objectManager->get(PendingResyncTracker::class)->record(92);
        $this->objectManager->get(PendingDeleteTracker::class)->record(93, true, 1);
        $this->objectManager->get(PendingOrderResyncTracker::class)->record(94);
    }

    /**
     * @param string $table
     * @return int
     */
    private function rows(string $table): int
    {
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table($table), ['COUNT(*)'])
        );
    }

    /**
     * @magentoConfigFixture default/yespo_cdp/integration/enabled 1
     * @return void
     */
    public function testRecordedChangesAreQueuedOnTheirSyncTopicsAndRemoved(): void
    {
        $this->recordPendingChanges();

        $this->objectManager->get(PendingResyncConsumer::class)->process('[]');

        $this->assertSame([['customer_id' => 91], ['customer_id' => 92]], $this->queuedPayloads('yespo.contact.sync'));
        $this->assertSame(
            [['customer_id' => 93, 'erase' => true, 'storeId' => 1]],
            $this->queuedPayloads('yespo.contact.delete')
        );
        $this->assertSame([['order_id' => 94]], $this->queuedPayloads('yespo.order.sync'));
        $this->assertSame([], $this->queuedPayloads('yespo.pending.resync'), 'everything fit in one batch');
        $this->assertSame(0, $this->rows('yespo_cdp_pending_resync'));
        $this->assertSame(0, $this->rows('yespo_cdp_pending_delete'));
        $this->assertSame(0, $this->rows('yespo_cdp_pending_order_resync'));
        $this->assertSame([], $this->curl->requests, 'replaying only queues messages, it calls no API');
    }

    /**
     * @return void
     */
    public function testAResetRecordedDuringTheReplayIsKeptForTheNextOne(): void
    {
        $tracker = $this->objectManager->get(PendingResyncTracker::class);
        $tracker->record(91);
        $tracker->record(92, true);
        $replayed = $tracker->getBatch(10);

        $tracker->record(91, true);
        $tracker->deleteReplayed($replayed);

        $this->assertSame([91 => true], $tracker->getBatch(10));
    }

    /**
     * @magentoConfigFixture default/yespo_cdp/integration/enabled 1
     * @magentoConfigFixture default/yespo_cdp_options/advanced/pending_resync_batch_size 1
     * @return void
     */
    public function testAFullBatchQueuesTheNextOneAndLeavesTheRestForIt(): void
    {
        $this->recordPendingChanges();

        $this->objectManager->get(PendingResyncConsumer::class)->process('[]');

        $this->assertSame([['customer_id' => 91]], $this->queuedPayloads('yespo.contact.sync'));
        $this->assertSame(1, $this->rows('yespo_cdp_pending_resync'), 'customer 92 waits for the next batch');
        $this->assertCount(1, $this->queuedPayloads('yespo.pending.resync'));
    }

    /**
     * @magentoConfigFixture default/yespo_cdp/integration/enabled 1
     * @return void
     */
    public function testNothingIsReplayedWhileDataSyncIsPausedAgain(): void
    {
        $this->recordPendingChanges();
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '0');

        $this->objectManager->get(PendingResyncConsumer::class)->process('[]');

        $this->assertSame([], $this->queuedPayloads('yespo.contact.sync'));
        $this->assertSame(2, $this->rows('yespo_cdp_pending_resync'));
    }
}
