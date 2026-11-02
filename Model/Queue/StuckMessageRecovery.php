<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfigInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\MysqlMq\Model\QueueManagement;

/**
 * Releases queue messages locked by a dead consumer.
 */
class StuckMessageRecovery
{
    private const BATCH_LIMIT = 50;

    /**
     * @var array<string, string>
     */
    private const BULK_QUEUE_ROW = [
        'yespo.contact.bulk_batch' => 'contacts',
        'yespo.order.bulk_batch'   => 'orders',
    ];

    /**
     * @param ResourceConnection $resourceConnection
     * @param QueueManagement $queueManagement
     * @param ConsumerConfigInterface $consumerConfig
     * @param SerializerInterface $serializer
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly QueueManagement $queueManagement,
        private readonly ConsumerConfigInterface $consumerConfig,
        private readonly SerializerInterface $serializer,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger
    ) {
    }

    /**
     * @return void
     */
    public function check(): void
    {
        foreach ($this->findStuckMessages() as $message) {
            if ($message['numberOfTrials'] < 1) {
                $this->retry($message);
                continue;
            }
            $this->fail($message);
        }
    }

    /**
     * @return list<array{relationId: int, messageId: int, numberOfTrials: int, queueName: string, body: string}>
     */
    private function findStuckMessages(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from(
                ['qms' => $this->resourceConnection->getTableName('queue_message_status')],
                [
                    'relationId'     => 'qms.id',
                    'messageId'      => 'qms.message_id',
                    'numberOfTrials' => 'qms.number_of_trials',
                ]
            )
            ->joinInner(
                ['q' => $this->resourceConnection->getTableName('queue')],
                'q.id = qms.queue_id',
                ['queueName' => 'q.name']
            )
            ->joinInner(
                ['qm' => $this->resourceConnection->getTableName('queue_message')],
                'qm.id = qms.message_id',
                ['body' => 'qm.body']
            )
            ->where('qms.status = ?', QueueManagement::MESSAGE_STATUS_IN_PROGRESS)
            ->where('q.name IN (?)', Topics::ALL)
            ->where('qms.updated_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)', $this->config->getStuckMessageThresholdMinutes())
            ->order('qms.id ASC')
            ->limit(self::BATCH_LIMIT);

        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $result[] = [
                'relationId'     => (int) $row['relationId'],
                'messageId'      => (int) $row['messageId'],
                'numberOfTrials' => (int) $row['numberOfTrials'],
                'queueName'      => (string) $row['queueName'],
                'body'           => (string) $row['body'],
            ];
        }
        return $result;
    }

    /**
     * @param array{relationId: int, messageId: int, numberOfTrials: int, queueName: string, body: string} $message
     * @return void
     */
    private function retry(array $message): void
    {
        $this->releaseLock($message['queueName'], $message['messageId']);
        $this->queueManagement->pushToQueueForRetry($message['relationId']);

        $text = sprintf(
            'Yespo CDP: message #%d on queue "%s" was stuck IN_PROGRESS past %d minute(s) with no '
            . 'activity and no error -- pushed back for one retry.',
            $message['relationId'],
            $message['queueName'],
            $this->config->getStuckMessageThresholdMinutes()
        );
        $this->logger->warning($text);
        $this->monitoringLogger->logError(
            EventCode::QUEUE_MESSAGE_STUCK_RETRIED,
            $text,
            $this->monitoringLogger->buildData(['queue' => $message['queueName'], 'relationId' => $message['relationId']])
        );
    }

    /**
     * @param string $queueName
     * @param int $messageId
     * @return void
     */
    private function releaseLock(string $queueName, int $messageId): void
    {
        $codes = [];
        foreach ($this->consumerConfig->getConsumers() as $consumer) {
            if ($consumer->getQueue() === $queueName) {
                // Must equal the lock code MessageController builds (md5); a lookup key, not security.
                $codes[] = hash('md5', $consumer->getName() . '-' . $messageId);
            }
        }
        if ($codes === []) {
            return;
        }

        try {
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName('queue_lock'),
                ['message_code IN (?)' => $codes]
            );
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Yespo CDP: could not release the queue lock of stuck message #%d on "%s": %s',
                $messageId,
                $queueName,
                $e->getMessage()
            ));
        }
    }

    /**
     * @param array{relationId: int, messageId: int, numberOfTrials: int, queueName: string, body: string} $message
     * @return void
     */
    private function fail(array $message): void
    {
        $this->queueManagement->changeStatus([$message['relationId']], QueueManagement::MESSAGE_STATUS_ERROR);

        $text = sprintf(
            'Yespo CDP: message #%d on queue "%s" was stuck IN_PROGRESS again after one retry -- '
            . 'giving up, marked as ERROR.',
            $message['relationId'],
            $message['queueName']
        );
        $this->logger->error($text);
        $this->monitoringLogger->logError(
            EventCode::QUEUE_MESSAGE_STUCK_FAILED,
            $text,
            $this->monitoringLogger->buildData(['queue' => $message['queueName'], 'relationId' => $message['relationId']])
        );

        $row = self::BULK_QUEUE_ROW[$message['queueName']] ?? null;
        if ($row !== null) {
            $this->markRowFailed($row, $message);
        }
    }

    /**
     * @param string $row
     * @param array{relationId: int, messageId: int, numberOfTrials: int, queueName: string, body: string} $message
     * @return void
     */
    private function markRowFailed(string $row, array $message): void
    {
        if (!$this->config->isDataSyncEnabledRaw()) {
            return;
        }

        $payload = $this->decodeBody($message['body']);
        $runId   = isset($payload['run_id']) ? (int) $payload['run_id'] : null;
        if ($runId !== null && $runId !== $this->config->getDataSyncRunId()) {
            return;
        }

        $eventCode = $row === 'contacts' ? EventCode::SEND_CONTACTS_BULK_FAILED : EventCode::SEND_ORDERS_BULK_FAILED;
        $this->dataSyncState->save([
            $row . '_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'    => Config::DATA_SYNC_STATE_ERROR,
            $row . '_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);
        $this->monitoringLogger->logError(
            $eventCode,
            sprintf('Yespo CDP: %s bulk sync batch abandoned -- stuck queue message, no retry recovered it.', $row),
            $this->monitoringLogger->buildData(['batch' => $payload['batch'] ?? null])
        );
    }

    /**
     * @param string $body
     * @return array<string, mixed>
     */
    private function decodeBody(string $body): array
    {
        try {
            $decoded = $this->serializer->unserialize($body);
            if (is_string($decoded)) {
                $decoded = $this->serializer->unserialize($decoded);
            }
        } catch (\InvalidArgumentException) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }
}
