<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Queue;

use Yespo\Cdp\Model\Queue\StuckMessageRecovery;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Framework\MessageQueue\EnvelopeFactory;
use Magento\Framework\MessageQueue\MessageController;
use Magento\MysqlMq\Model\QueueManagement;

/**
 * Stuck-message recovery on the real queue tables.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class StuckMessageRecoveryTest extends AbstractYespoIntegrationTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $queueIds = $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('queue'), ['id'])->where('name LIKE ?', 'yespo.%')
        );
        if ($queueIds !== []) {
            $this->connection()->delete($this->table('queue_message_status'), ['queue_id IN (?)' => $queueIds]);
        }
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_run_id', '2');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_state', 'loading');
    }

    /**
     * @param string $queue
     * @param array<string, mixed> $payload
     * @param int $trials
     * @return array{messageId: int, relationId: int}
     */
    private function stuckMessage(string $queue, array $payload, int $trials): array
    {
        $queueId = (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('queue'), ['id'])->where('name = ?', $queue)
        );
        $this->connection()->insert($this->table('queue_message'), [
            'topic_name' => $queue,
            'body'       => (string) json_encode((string) json_encode($payload)),
        ]);
        $messageId = $this->lastInsertId();
        $this->connection()->insert($this->table('queue_message_status'), [
            'queue_id'         => $queueId,
            'message_id'       => $messageId,
            'updated_at'       => new \Zend_Db_Expr('DATE_SUB(NOW(), INTERVAL 5 HOUR)'),
            'status'           => QueueManagement::MESSAGE_STATUS_IN_PROGRESS,
            'number_of_trials' => $trials,
        ]);

        return [
            'messageId'  => $messageId,
            'relationId' => $this->lastInsertId(),
        ];
    }

    /**
     * @return int
     */
    private function lastInsertId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT LAST_INSERT_ID()');
    }

    /**
     * @param int $relationId
     * @return int
     */
    private function statusOf(int $relationId): int
    {
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('queue_message_status'), ['status'])->where('id = ?', $relationId)
        );
    }

    /**
     * @return void
     */
    public function testRecoveredMessageLosesItsLeftoverLockSoTheConsumerRunsItAgain(): void
    {
        $message    = $this->stuckMessage('yespo.contact.sync', ['customer_id' => 5], 0);
        $controller = $this->objectManager->get(MessageController::class);
        $envelope   = $this->objectManager->get(EnvelopeFactory::class)
            ->create(['body' => '', 'properties' => ['message_id' => $message['messageId']]]);
        $controller->lock($envelope, 'yespo.contact.sync');

        $this->objectManager->get(StuckMessageRecovery::class)->check();

        $this->assertSame(QueueManagement::MESSAGE_STATUS_RETRY_REQUIRED, $this->statusOf($message['relationId']));
        $lock = $controller->lock($envelope, 'yespo.contact.sync');
        $this->assertNotEmpty($lock->getId());
    }

    /**
     * @return void
     */
    public function testAStuckBatchOfAnEarlierRunDoesNotFailTheCurrentImport(): void
    {
        $message = $this->stuckMessage('yespo.contact.bulk_batch', ['batch' => 4, 'run_id' => 1], 1);

        $this->objectManager->get(StuckMessageRecovery::class)->check();

        $this->assertSame(QueueManagement::MESSAGE_STATUS_ERROR, $this->statusOf($message['relationId']));
        $this->assertSame('loading', $this->rawConfig('yespo_cdp_contacts/sync/data_sync_state'));
    }

    /**
     * @return void
     */
    public function testAStuckBatchOfTheCurrentRunFailsTheImportRow(): void
    {
        $this->stuckMessage('yespo.contact.bulk_batch', ['batch' => 4, 'run_id' => 2], 1);

        $this->objectManager->get(StuckMessageRecovery::class)->check();

        $this->assertSame('error', $this->rawConfig('yespo_cdp_contacts/sync/data_sync_state'));
        $this->assertSame('error', $this->rawConfig('yespo_cdp_contacts/sync/contacts_row_state'));
    }
}
