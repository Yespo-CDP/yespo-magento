<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;

/**
 * Class DisconnectService
 * @package Yespo\Cdp\Model\Setup
 */
class DisconnectService
{
    private const ICON_MEDIA_DIR = 'yespo_cdp/pwa';

    private const LOG_FILENAME = 'yespo_cdp.log';

    private const CRON_JOB_CODE = 'yespo_cdp_sync_domain_status';

    /**
     * DisconnectService constructor.
     * @param ServiceWorkerWriter $serviceWorkerWriter
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param WebsiteResolver $websiteResolver
     * @param TypeListInterface $cacheTypeList
     * @param Filesystem $filesystem
     * @param ResourceConnection $resourceConnection
     * @param Logger $logger
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        private readonly ServiceWorkerWriter $serviceWorkerWriter,
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly WebsiteResolver $websiteResolver,
        private readonly TypeListInterface $cacheTypeList,
        private readonly Filesystem $filesystem,
        private readonly ResourceConnection $resourceConnection,
        private readonly Logger $logger,
        private readonly MonitoringLogger $monitoringLogger
    ) {
    }

    /**
     * @return void
     */
    public function reset(): void
    {
        $websiteId = $this->config->getConnectedWebsiteId();

        $this->deleteWebPushDomainRemotely($websiteId);
        $this->purgeConfig();
        $this->purgeCronSchedule();
        $this->deleteServiceWorker($websiteId);
        $this->deleteIcon();
        $this->deleteLog();
        $this->cacheTypeList->cleanType('config');
        $this->cacheTypeList->cleanType('full_page');
    }

    /**
     * @param int|null $websiteId
     * @return void
     */
    private function deleteWebPushDomainRemotely(?int $websiteId): void
    {
        $domain = $websiteId !== null ? $this->websiteResolver->getDomain($websiteId) : '';

        if ($domain === '') {
            $this->monitoringLogger->logError(
                EventCode::RESOLVE_DOMAIN_FAILED,
                'Resolved domain is empty.',
                $this->monitoringLogger->buildData()
            );
            return;
        }

        try {
            $this->apiClient->deleteWebPushDomain($domain);
            $this->monitoringLogger->logInfo(
                EventCode::DELETE_WEB_PUSH_DOMAIN_SUCCESS,
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
        } catch (\Throwable $e) {
            $this->logger->error('Yespo Cdp: disconnect - failed to unlink Web Push domain remotely: ' . $e->getMessage());
            $this->monitoringLogger->logError(
                EventCode::DELETE_WEB_PUSH_DOMAIN_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['domain' => $domain])
            );
        }
    }

    /**
     * @return void
     */
    private function purgeConfig(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName('core_config_data');

        $where = $connection->quoteInto('path LIKE ?', 'yespo\_cdp/%')
            . ' OR '
            . $connection->quoteInto('path LIKE ?', 'yespo\_cdp\_web/%')
            . ' OR '
            . $connection->quoteInto('path LIKE ?', 'yespo\_cdp\_options/%');

        $connection->delete($table, $where);
    }

    /**
     * @return void
     */
    private function purgeCronSchedule(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName('cron_schedule');

        $connection->delete($table, ['job_code = ?' => self::CRON_JOB_CODE]);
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
