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
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillPutInterface;

/**
 * Class DisconnectService
 * @package Yespo\Cdp\Model\Setup
 */
class DisconnectService
{
    private const ICON_MEDIA_DIR = 'yespo_cdp/pwa';

    private const LOG_FILENAME = 'yespo_cdp.log';

    private const CRON_JOB_CODE_PREFIX = 'yespo_cdp_';

    private const CONTACT_RETRY_TABLE = 'yespo_cdp_contact_retry';
    private const CONTACT_BULK_SESSION_TABLE = 'yespo_cdp_contact_bulk_session';
    private const PENDING_RESYNC_TABLE = 'yespo_cdp_pending_resync';
    private const PENDING_DELETE_TABLE = 'yespo_cdp_pending_delete';
    private const PENDING_ORDER_RESYNC_TABLE = 'yespo_cdp_pending_order_resync';
    private const QUEUE_TOPICS = [
        'yespo.contact.sync',
        'yespo.contact.delete',
        'yespo.contact.bulk_batch',
        'yespo.order.sync',
        'yespo.order.bulk_batch',
    ];

    /**
     * DisconnectService constructor.
     * @param ServiceWorkerWriter $serviceWorkerWriter
     * @param Config $config
     * @param TypeListInterface $cacheTypeList
     * @param Filesystem $filesystem
     * @param ResourceConnection $resourceConnection
     * @param PoisonPillPutInterface $poisonPillPut
     * @param Logger $logger
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        private readonly ServiceWorkerWriter $serviceWorkerWriter,
        private readonly Config $config,
        private readonly TypeListInterface $cacheTypeList,
        private readonly Filesystem $filesystem,
        private readonly ResourceConnection $resourceConnection,
        private readonly PoisonPillPutInterface $poisonPillPut,
        private readonly Logger $logger,
        private readonly MonitoringLogger $monitoringLogger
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
        $this->purgeContactRetryQueue();
        $this->purgeContactBulkSessions();
        $this->purgePendingResync();
        $this->purgePendingDelete();
        $this->purgePendingOrderResync();
        $this->purgeQueueMessages();
        $this->deleteServiceWorker($websiteId);
        $this->deleteIcon();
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

        return $connection->quoteInto('path LIKE ?', 'yespo\_cdp/%')
            . ' OR '
            . $connection->quoteInto('path LIKE ?', 'yespo\_cdp\_web/%')
            . ' OR '
            . $connection->quoteInto('path LIKE ?', 'yespo\_cdp\_options/%')
            . ' OR '
            . $connection->quoteInto('path LIKE ?', 'yespo\_cdp\_contacts/%')
            . ' OR '
            . $connection->quoteInto('path LIKE ?', 'yespo\_cdp\_orders/%');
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
    private function purgeContactRetryQueue(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName(self::CONTACT_RETRY_TABLE);

        if ($connection->isTableExists($table)) {
            $connection->delete($table);
        }
    }

    /**
     * @return void
     */
    private function purgeContactBulkSessions(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName(self::CONTACT_BULK_SESSION_TABLE);

        if ($connection->isTableExists($table)) {
            $connection->delete($table);
        }
    }

    /**
     * @return void
     */
    private function purgePendingResync(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName(self::PENDING_RESYNC_TABLE);

        if ($connection->isTableExists($table)) {
            $connection->delete($table);
        }
    }

    /**
     * @return void
     */
    private function purgePendingDelete(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName(self::PENDING_DELETE_TABLE);

        if ($connection->isTableExists($table)) {
            $connection->delete($table);
        }
    }

    /**
     * @return void
     */
    private function purgePendingOrderResync(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName(self::PENDING_ORDER_RESYNC_TABLE);

        if ($connection->isTableExists($table)) {
            $connection->delete($table);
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
            $connection->select()->from($queueTable, 'id')->where('name IN (?)', self::QUEUE_TOPICS)
        );
        if ($queueIds !== []) {
            $connection->delete($statusTable, ['queue_id IN (?)' => $queueIds]);
        }
        $connection->delete($messageTable, ['topic_name IN (?)' => self::QUEUE_TOPICS]);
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
    private function deleteIcon(): void
    {
        try {
            $mediaDir = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
            if ($mediaDir->isExist(self::ICON_MEDIA_DIR)) {
                $mediaDir->delete(self::ICON_MEDIA_DIR);
            }
        } catch (FileSystemException $e) {
            $this->logger->error('Yespo Cdp: disconnect - failed to remove PWA icon directory: ' . $e->getMessage());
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
