<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Topics;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillPutInterface;

/**
 * Removes the local integration data: config, queues, tables, files and logs.
 */
class DisconnectService
{
    private const LOG_FILENAME = 'yespo_cdp.log';

    private const CRON_JOB_CODE_PREFIX = 'yespo_cdp_';

    private const CONFIG_PATH_PATTERNS = [
        'yespo\_cdp/%',
        'yespo\_cdp\_web/%',
        'yespo\_cdp\_options/%',
        'yespo\_cdp\_contacts/%',
        'yespo\_cdp\_orders/%',
    ];

    /**
     * @var string[]
     */
    private const DATA_TABLES = [
        'yespo_cdp_contact_retry',
        'yespo_cdp_contact_bulk_session',
        'yespo_cdp_pending_resync',
        'yespo_cdp_pending_delete',
        'yespo_cdp_pending_order_resync',
        'yespo_cdp_tracked_order',
        'yespo_cdp_cart_guid',
    ];

    /**
     * @param ServiceWorkerWriter $serviceWorkerWriter
     * @param Config $config
     * @param TypeListInterface $cacheTypeList
     * @param Filesystem $filesystem
     * @param ResourceConnection $resourceConnection
     * @param PoisonPillPutInterface $poisonPillPut
     * @param Logger $logger
     * @param MonitoringLogger $monitoringLogger
     * @param AmqpQueuePurger $amqpQueuePurger
     */
    public function __construct(
        private readonly ServiceWorkerWriter $serviceWorkerWriter,
        private readonly Config $config,
        private readonly TypeListInterface $cacheTypeList,
        private readonly Filesystem $filesystem,
        private readonly ResourceConnection $resourceConnection,
        private readonly PoisonPillPutInterface $poisonPillPut,
        private readonly Logger $logger,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly AmqpQueuePurger $amqpQueuePurger
    ) {
    }

    /**
     * @return string[]
     */
    public function reset(): array
    {
        $websiteId = $this->config->getConnectedWebsiteId();

        $this->purgeConfig();
        $this->purgeCronSchedule();
        $this->purgeDataTables();
        $this->purgeQueueMessages();
        $this->amqpQueuePurger->purge(Topics::ALL);
        $this->deleteServiceWorker($websiteId);
        $this->deleteLog();
        $this->cacheTypeList->cleanType('config');
        $this->cacheTypeList->cleanType('full_page');
        $this->recycleConsumers();

        return $this->verifyClean($websiteId);
    }

    /**
     * @return void
     */
    private function recycleConsumers(): void
    {
        try {
            $this->poisonPillPut->put();
        } catch (\Throwable $e) {
            $this->logger->error('Yespo Cdp: disconnect - failed to bump the queue poison pill: ' . $e->getMessage());
        }
    }

    /**
     * @param int|null $websiteId
     * @return list<string>
     */
    private function verifyClean(?int $websiteId): array
    {
        $remaining = [];

        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName('core_config_data');
        $configLeft = (int) $connection->fetchOne(
            sprintf('SELECT COUNT(*) FROM `%s` WHERE %s', $table, $this->configPathCondition())
        );
        if ($configLeft > 0) {
            $remaining[] = sprintf('%d core_config_data row(s)', $configLeft);
        }

        if ($websiteId !== null) {
            try {
                if ($this->serviceWorkerWriter->exists($websiteId)) {
                    $remaining[] = $this->serviceWorkerWriter->fileName($websiteId);
                }
            } catch (FileSystemException $e) {
                $remaining[] = $this->serviceWorkerWriter->fileName($websiteId) . ' (unverifiable: ' . $e->getMessage() . ')';
            }
        }

        return $remaining;
    }

    /**
     * @return void
     */
    private function purgeConfig(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName('core_config_data');

        $connection->delete($table, $this->configPathCondition());
    }

    /**
     * @return string
     */
    private function configPathCondition(): string
    {
        $connection = $this->resourceConnection->getConnection();

        return implode(' OR ', array_map(
            static fn (string $pattern): string => $connection->quoteInto('path LIKE ?', $pattern),
            self::CONFIG_PATH_PATTERNS
        ));
    }

    /**
     * @return void
     */
    private function purgeCronSchedule(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName('cron_schedule');

        $connection->delete($table, $connection->quoteInto('job_code LIKE ?', self::CRON_JOB_CODE_PREFIX . '%'));
    }

    /**
     * @return void
     */
    private function purgeDataTables(): void
    {
        $connection = $this->resourceConnection->getConnection();
        foreach (self::DATA_TABLES as $name) {
            $table = $this->resourceConnection->getTableName($name);
            if ($connection->isTableExists($table)) {
                $connection->delete($table);
            }
        }
    }

    /**
     * @return void
     */
    private function purgeQueueMessages(): void
    {
        $connection   = $this->resourceConnection->getConnection();
        $queueTable   = $this->resourceConnection->getTableName('queue');
        $statusTable  = $this->resourceConnection->getTableName('queue_message_status');
        $messageTable = $this->resourceConnection->getTableName('queue_message');

        if (!$connection->isTableExists($queueTable)
            || !$connection->isTableExists($statusTable)
            || !$connection->isTableExists($messageTable)
        ) {
            return;
        }

        $queueIds = $connection->fetchCol(
            $connection->select()->from($queueTable, 'id')->where('name IN (?)', Topics::ALL)
        );
        if ($queueIds !== []) {
            $connection->delete($statusTable, ['queue_id IN (?)' => $queueIds]);
        }
        $connection->delete($messageTable, ['topic_name IN (?)' => Topics::ALL]);
    }

    /**
     * @param int|null $websiteId
     * @return void
     */
    private function deleteServiceWorker(?int $websiteId): void
    {
        if ($websiteId === null) {
            return;
        }

        $fileName = $this->serviceWorkerWriter->fileName($websiteId);

        try {
            $this->serviceWorkerWriter->delete($websiteId);
            $this->monitoringLogger->logInfo(
                EventCode::DELETE_SERVICE_WORKER_SUCCESS,
                $this->monitoringLogger->buildData()
            );
        } catch (FileSystemException $e) {
            $this->logger->error('Yespo Cdp: disconnect - failed to remove ' . $fileName . ': ' . $e->getMessage());
            $this->monitoringLogger->logError(
                EventCode::DELETE_SERVICE_WORKER_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData()
            );
        }
    }

    /**
     * @return void
     */
    private function deleteLog(): void
    {
        try {
            $logDir = $this->filesystem->getDirectoryWrite(DirectoryList::LOG);
            if ($logDir->isFile(self::LOG_FILENAME)) {
                $logDir->delete(self::LOG_FILENAME);
            }
        } catch (FileSystemException $e) {
            $this->logger->error('Yespo Cdp: disconnect - failed to remove yespo_cdp.log: ' . $e->getMessage());
        }
    }
}
