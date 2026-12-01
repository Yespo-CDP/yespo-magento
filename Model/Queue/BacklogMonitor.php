<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfigInterface;
use Magento\Framework\MessageQueue\QueueRepository;

/**
 * Checks the database queues for a growing backlog.
 */
class BacklogMonitor
{
    private const CONNECTION_NAME = 'db';

    /** Magento MysqlMq message statuses NEW and RETRY_REQUIRED */
    private const READY_STATUSES = [2, 5];

    private const XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE = 'yespo_cdp_options/advanced/queue_backlog_detected_queue';

    /**
     * @param QueueRepository $queueRepository
     * @param Config $config
     * @param StateWriter $stateWriter
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     * @param ResourceConnection $resourceConnection
     * @param PublisherConfigInterface $publisherConfig
     */
    public function __construct(
        private readonly QueueRepository $queueRepository,
        private readonly Config $config,
        private readonly StateWriter $stateWriter,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger,
        private readonly ResourceConnection $resourceConnection,
        private readonly PublisherConfigInterface $publisherConfig
    ) {
    }

    /**
     * @return void
     */
    public function check(): void
    {
        $threshold = $this->config->getQueueBacklogThreshold();

        foreach (Topics::ALL as $queueName) {
            if (!$this->isDbConnection($queueName)) {
                continue;
            }
            $count = $this->countQueue($queueName);
            if ($count === null) {
                continue;
            }

            if ($count > $threshold) {
                $this->markDetected($queueName, $count, $threshold);
                return;
            }
        }

        $this->clearIfNeeded();
    }

    /**
     * @param string $topic
     * @return bool
     */
    private function isDbConnection(string $topic): bool
    {
        try {
            return $this->publisherConfig->getPublisher($topic)->getConnection()->getName() === self::CONNECTION_NAME;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @param string $queueName
     * @return int|null
     */
    private function countQueue(string $queueName): ?int
    {
        try {
            $queue = $this->queueRepository->get(self::CONNECTION_NAME, $queueName);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Yespo CDP: could not resolve queue "%s" for backlog check: %s',
                $queueName,
                $e->getMessage()
            ));
            return null;
        }

        // CountableQueueInterface exists from Magento 2.4.7
        if (method_exists($queue, 'count')) {
            return (int) $queue->count();
        }

        return $this->countFromDatabase($queueName);
    }

    /**
     * @param string $queueName
     * @return int|null
     */
    private function countFromDatabase(string $queueName): ?int
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $select = $connection->select()
                ->from(['status' => $this->resourceConnection->getTableName('queue_message_status')], 'COUNT(*)')
                ->join(['queue' => $this->resourceConnection->getTableName('queue')], 'queue.id = status.queue_id', [])
                ->where('status.status IN (?)', self::READY_STATUSES)
                ->where('queue.name = ?', $queueName);

            return (int) $connection->fetchOne($select);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Yespo CDP: could not count queue "%s" for backlog check: %s',
                $queueName,
                $e->getMessage()
            ));
            return null;
        }
    }

    /**
     * @param string $queueName
     * @param int $depth
     * @param int $threshold
     * @return void
     */
    private function markDetected(string $queueName, int $depth, int $threshold): void
    {
        if ($this->config->getQueueBacklogDetectedQueueRaw() === $queueName) {
            return;
        }

        $this->stateWriter->save(self::XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE, $queueName);

        $message = sprintf(
            'Yespo CDP: queue "%s" has %d ready message(s) (threshold %d) - consumer may be stalled '
            . 'or falling behind.',
            $queueName,
            $depth,
            $threshold
        );
        $this->logger->error($message);
        $this->monitoringLogger->logError(
            EventCode::QUEUE_BACKLOG_DETECTED,
            $message,
            $this->monitoringLogger->buildData(['queue' => $queueName, 'depth' => $depth, 'threshold' => $threshold])
        );
    }

    /**
     * @return void
     */
    private function clearIfNeeded(): void
    {
        $previous = $this->config->getQueueBacklogDetectedQueueRaw();
        if ($previous === '') {
            return;
        }

        $this->stateWriter->save(self::XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE, '');

        $this->logger->info(sprintf('Yespo CDP: queue backlog on "%s" cleared.', $previous));
        $this->monitoringLogger->logInfo(
            EventCode::QUEUE_BACKLOG_RESOLVED,
            $this->monitoringLogger->buildData(['queue' => $previous])
        );
    }
}
