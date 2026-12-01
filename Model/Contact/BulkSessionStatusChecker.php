<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Checks the result of contact bulk import sessions.
 */
class BulkSessionStatusChecker
{
    private const BATCH_LIMIT = 50;

    /**
     * @param BulkSessionTracker $bulkSessionTracker
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     * @param Publisher $publisher
     * @param OrderCollectionFactory $orderCollectionFactory
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly BulkSessionTracker $bulkSessionTracker,
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger,
        private readonly Publisher $publisher,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @return void
     */
    public function run(): void
    {
        if ($this->config->isPausedRaw()) {
            return;
        }

        foreach ($this->bulkSessionTracker->getPending(self::BATCH_LIMIT) as $session) {
            $this->checkSession($session);
            if ($this->config->isPausedRaw()) {
                return;
            }
        }

        $this->pruneStaleSessions();
        $this->maybeMarkComplete();
        $this->checkLastCliBulkSync();
    }

    /**
     * @return void
     */
    private function checkLastCliBulkSync(): void
    {
        if ($this->config->getLastBulkStatusRaw() !== Config::BULK_SYNC_STATUS_RUNNING) {
            return;
        }

        $sessionId = $this->config->getLastBulkSessionIdRaw();
        if ($sessionId === '') {
            return;
        }

        try {
            $status = $this->apiClient->getImportSessionStatus($sessionId);
        } catch (ApiException $e) {
            if ($this->isUnknownSession($e)) {
                $this->dataSyncState->save(['last_bulk_status' => Config::BULK_SYNC_STATUS_FAILED]);
                $this->logger->warning(sprintf(
                    'Yespo CDP: yespo:sync:customers session %s abandoned - Yespo has no record of it '
                    . '(HTTP %d).',
                    $sessionId,
                    $e->getCode()
                ));
                return;
            }

            $this->logger->error(sprintf(
                'Yespo CDP: could not check yespo:sync:customers session %s status: %s',
                $sessionId,
                $e->getMessage()
            ));
            return;
        }

        $importStatus = (string) ($status['status'] ?? '');
        if (!in_array($importStatus, ['FINISHED', 'ERROR'], true)) {
            return;
        }

        $resolvedStatus = $importStatus === 'FINISHED'
            ? Config::BULK_SYNC_STATUS_COMPLETED
            : Config::BULK_SYNC_STATUS_FAILED;
        $this->dataSyncState->save(['last_bulk_status' => $resolvedStatus]);
        $this->logger->info(sprintf(
            'Yespo CDP: yespo:sync:customers session %s resolved (%s).',
            $sessionId,
            $importStatus
        ));
    }

    /**
     * @param array{sessionRowId: int, asyncSessionId: string, batch: int, count: int} $session
     * @return void
     */
    private function checkSession(array $session): void
    {
        try {
            $status = $this->apiClient->getImportSessionStatus($session['asyncSessionId']);
        } catch (ApiException $e) {
            if ($this->isUnknownSession($e)) {
                $this->failBatch($session, sprintf(
                    'Yespo CDP: contact bulk batch #%d abandoned - Yespo has no record of import session %s '
                    . '(HTTP %d). Counting its %d contact(s) as failed. This usually means the batch was posted '
                    . 'under a different API key/account - restart the queue consumers after every reconnect. '
                    . 'Re-run Data sync to retry.',
                    $session['batch'],
                    $session['asyncSessionId'],
                    $e->getCode(),
                    $session['count']
                ));
                return;
            }

            $this->logger->error(sprintf(
                'Yespo CDP: could not check bulk import status for batch #%d: %s',
                $session['batch'],
                $e->getMessage()
            ));
            if ($e->getCode() === 401) {
                $this->handleInvalidKey($e, $session['batch']);
            }
            return;
        }

        $importStatus = (string) ($status['status'] ?? '');
        if (!in_array($importStatus, ['FINISHED', 'ERROR'], true)) {
            return;
        }

        $total   = (int) ($status['totalCount'] ?? $session['count']);
        $synced = $this->mappedCount($status['mapping'] ?? null);
        $failed = max(0, $total - $synced);

        $this->dataSyncState->increment([
            'contacts_success' => $synced,
            'contacts_failed'  => $failed,
        ]);
        $this->bulkSessionTracker->delete($session['sessionRowId']);
        $this->logger->info(sprintf(
            'Yespo CDP: contact bulk batch #%d resolved (%s): %d success, %d failed.',
            $session['batch'],
            $importStatus,
            $synced,
            $failed
        ));
    }

    /**
     * @param ApiException $e
     * @return bool
     */
    private function isUnknownSession(ApiException $e): bool
    {
        return in_array($e->getCode(), [400, 404], true);
    }

    /**
     * @param mixed $mapping
     * @return int
     */
    private function mappedCount(mixed $mapping): int
    {
        if (!is_array($mapping) || $mapping === []) {
            return 0;
        }
        return isset($mapping['contactId']) || isset($mapping['dedupeValue']) ? 1 : count($mapping);
    }

    /**
     * @return void
     */
    private function pruneStaleSessions(): void
    {
        $ttlHours = $this->config->getBulkSessionTtlHours();
        foreach ($this->bulkSessionTracker->getStale($ttlHours * 3600) as $session) {
            $this->failBatch($session, sprintf(
                'Yespo CDP: contact bulk batch #%d abandoned - import session %s did not resolve within %dh. '
                . 'Counting its %d contact(s) as failed. Re-run Data sync to retry.',
                $session['batch'],
                $session['asyncSessionId'],
                $ttlHours,
                $session['count']
            ));
        }
    }

    /**
     * @param array{sessionRowId: int, asyncSessionId: string, batch: int, count: int} $session
     * @param string $reason
     * @return void
     */
    private function failBatch(array $session, string $reason): void
    {
        $this->dataSyncState->increment(['contacts_failed' => $session['count']]);
        $this->bulkSessionTracker->delete($session['sessionRowId']);
        $this->logger->warning($reason);
    }

    /**
     * @param ApiException $e
     * @param int $batch
     * @return void
     */
    private function handleInvalidKey(ApiException $e, int $batch): void
    {
        if ($this->config->getContactsErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY) {
            return;
        }

        $this->dataSyncState->save([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);
        $this->monitoringLogger->logError(
            EventCode::SEND_CONTACTS_BULK_FAILED,
            $e->getMessage(),
            $this->monitoringLogger->buildData(['batch' => $batch])
        );
    }

    /**
     * @return void
     */
    private function maybeMarkComplete(): void
    {
        if ($this->config->isContactsImportCompleteRaw()) {
            return;
        }
        if (!$this->config->isContactsAllBatchesDispatched()) {
            return;
        }
        if ($this->bulkSessionTracker->countPending() > 0) {
            return;
        }
        if ($this->config->getContactsRowStateRaw() === Config::DATA_SYNC_STATE_ERROR) {
            return;
        }
        if (!$this->config->isDataSyncEnabledRaw() || $this->config->isPausedRaw()) {
            return;
        }

        $this->dataSyncState->save([
            'contacts_row_state'       => Config::DATA_SYNC_STATE_SUCCESS,
            'contacts_import_complete' => '1',
        ]);
        $this->monitoringLogger->logInfo(
            EventCode::SEND_CONTACTS_BULK_SUCCESS,
            $this->monitoringLogger->buildData(['total' => $this->config->getContactsTotalRaw()])
        );

        $this->startOrderImport();
    }

    /**
     * @return void
     */
    private function startOrderImport(): void
    {
        if ($this->config->isOrdersImportCompleteRaw()) {
            return;
        }

        $websiteId = $this->config->getConnectedWebsiteIdRaw();
        $total     = 0;
        if ($websiteId !== null) {
            try {
                $website = $this->storeManager->getWebsite($websiteId);
                /** @var \Magento\Store\Model\Website $website */
                $storeIds = array_map('intval', $website->getStoreIds());
                if ($storeIds !== []) {
                    $collection = $this->orderCollectionFactory->create();
                    $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
                    $total = (int) $collection->getSize();
                }
            } catch (\Throwable) {
                $total = 0;
            }
        }

        $this->dataSyncState->save([
            'orders_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'orders_total'      => $total,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);
        try {
            $this->publisher->publish('yespo.order.bulk_batch', [
                'batch'  => $this->config->getOrdersNextBatch(),
                'run_id' => $this->config->getDataSyncRunId(),
            ]);
        } catch (\Throwable $e) {
            $this->dataSyncState->save([
                'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
                'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
                'orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
            ]);
            $message = 'Could not queue the first order bulk batch: ' . ThrowableFormatter::describe($e);
            $this->logger->error('Yespo CDP: ' . $message);
            $this->monitoringLogger->logError(
                EventCode::SEND_ORDERS_BULK_FAILED,
                'Could not queue the first order bulk batch: ' . ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData(['total' => $total])
            );
            return;
        }
        $this->monitoringLogger->logInfo(
            EventCode::SEND_ORDERS_BULK_STARTED,
            $this->monitoringLogger->buildData(['total' => $total])
        );
    }
}
