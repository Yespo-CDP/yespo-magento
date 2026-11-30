<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Order\DownloadablePurchasedLinksResolver;
use Yespo\Cdp\Model\Order\FailedOrdersExtractor;
use Yespo\Cdp\Model\Order\OrderPagePreloader;
use Yespo\Cdp\Model\Order\OrderProductDataResolver;
use Yespo\Cdp\Model\Queue\BulkPageCursor;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Sends one batch of the orders import.
 */
class OrderBulkBatchConsumer
{
    private const TOPIC = 'yespo.order.bulk_batch';

    /**
     * @param SerializerInterface $serializer
     * @param OrderCollectionFactory $orderCollectionFactory
     * @param StoreManagerInterface $storeManager
     * @param OrderMapper $orderMapper
     * @param OrderProductDataResolver $productDataResolver
     * @param DownloadablePurchasedLinksResolver $downloadableLinksResolver
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param Publisher $publisher
     * @param RetryQueue $retryQueue
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     * @param FailedOrdersExtractor $failedOrdersExtractor
     * @param OrderPagePreloader $orderPagePreloader
     * @param BulkPageCursor $pageCursor
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly OrderMapper $orderMapper,
        private readonly OrderProductDataResolver $productDataResolver,
        private readonly DownloadablePurchasedLinksResolver $downloadableLinksResolver,
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly Publisher $publisher,
        private readonly RetryQueue $retryQueue,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger,
        private readonly FailedOrdersExtractor $failedOrdersExtractor,
        private readonly OrderPagePreloader $orderPagePreloader,
        private readonly BulkPageCursor $pageCursor
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function processBatch(string $message): void
    {
        $payload = $this->decode($message);
        if (!$this->config->isDataSyncEnabledRaw()) {
            if (isset($payload['_retry_id'])) {
                $this->retryQueue->delete((int) $payload['_retry_id']);
            }
            $this->logger->info('Yespo CDP: skipping order bulk batch -- data sync is disabled.');
            return;
        }

        $batch   = (int) ($payload['batch'] ?? 0);
        if ($batch <= 0) {
            $this->logger->warning(sprintf(
                'Yespo CDP: skipping order bulk batch message with invalid batch number: %s',
                $this->serializer->serialize($payload)
            ));
            return;
        }

        $runId   = isset($payload['run_id']) ? (int) $payload['run_id'] : null;
        $retryId = isset($payload['_retry_id']) ? (int) $payload['_retry_id'] : null;
        if ($this->isStaleRun($batch, $runId, $retryId)
            || $this->isAlreadyDispatched($batch, $retryId)
            || $this->isWaitingForContacts($batch)
        ) {
            return;
        }

        if ($this->config->isPausedRaw()) {
            $this->deferWhilePaused($batch, $runId, $retryId);
            return;
        }

        try {
            $this->processBatchInternal($batch, $runId, $retryId);
        } catch (\Throwable $e) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $described = ThrowableFormatter::describe($e);
            $this->logger->error(sprintf('Yespo CDP: order bulk batch #%d failed: %s', $batch, $described));
            $this->dataSyncState->save([
                'orders_row_state' => Config::DATA_SYNC_STATE_ERROR,
                'data_sync_state'  => Config::DATA_SYNC_STATE_ERROR,
                'orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
            ]);
            $this->monitoringLogger->logError(
                EventCode::SEND_ORDERS_BULK_FAILED,
                ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData(['batch' => $batch])
            );
        }
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @return bool
     */
    private function isStaleRun(int $batch, ?int $runId, ?int $retryId): bool
    {
        if ($runId === null || $runId === $this->config->getDataSyncRunId()) {
            return false;
        }

        $this->logger->info(sprintf(
            'Yespo CDP: skipping stale order bulk batch #%d (run %d, current run %d).',
            $batch,
            $runId,
            $this->config->getDataSyncRunId()
        ));
        if ($retryId !== null) {
            $this->retryQueue->delete($retryId);
        }

        return true;
    }

    /**
     * @param int $batch
     * @return bool
     */
    private function isWaitingForContacts(int $batch): bool
    {
        if ($this->config->isContactsImportCompleteRaw()) {
            return false;
        }

        $this->logger->info(sprintf(
            'Yespo CDP: skipping order bulk batch #%d -- contact import is not complete yet.',
            $batch
        ));

        return true;
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @return void
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    private function processBatchInternal(int $batch, ?int $runId, ?int $retryId): void
    {
        $websiteId = $this->config->getConnectedWebsiteIdRaw();
        if ($websiteId === null) {
            $this->logger->warning(sprintf(
                'Yespo CDP: skipping order bulk batch #%d -- no connected website configured.',
                $batch
            ));
            return;
        }

        $pageOrders = $this->loadPage($batch, $websiteId, $retryId);
        if ($pageOrders === null) {
            return;
        }

        $this->orderPagePreloader->preload($pageOrders);
        $this->primeProductData($pageOrders);

        $orders  = [];
        $skipped = [];
        foreach ($pageOrders as $order) {
            if ($this->orderMapper->isSyncable($order)) {
                $orders[] = $this->orderMapper->map($order);
            } else {
                $skipped[] = $order;
            }
        }

        $result = ['failedCount' => 0];
        if ($orders !== []) {
            $result = $this->postBatch(['orders' => $orders], $batch, count($orders), $runId, $retryId);
            if ($result === null) {
                return;
            }
        }

        if ($this->isRunGone($batch, $runId)) {
            return;
        }

        $this->orderMapper->logSkipped($skipped);
        $lastId = (int) $pageOrders[array_key_last($pageOrders)]->getId();
        $this->recordDispatched($batch, count($orders), $result['failedCount'], $lastId);
        $this->queueNextBatch($batch, $runId);
    }

    /**
     * @param int $batch
     * @param int $websiteId
     * @param int|null $retryId
     * @return list<Order>|null
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    private function loadPage(int $batch, int $websiteId, ?int $retryId): ?array
    {
        $storeIds   = $this->getWebsiteStoreIds($websiteId);
        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);

        $batchSize = $this->config->getOrdersRunBatchSize();
        $collection->addFieldToFilter(
            'entity_id',
            ['gt' => $this->pageCursor->ordersAfterId($batch, $storeIds, $batchSize)]
        );
        $collection->setOrder('entity_id', 'ASC');
        $collection->setPageSize($batchSize);
        $collection->setCurPage(1);

        /** @var list<Order> $pageOrders */
        $pageOrders = [];
        foreach ($collection as $order) {
            $pageOrders[] = $order;
        }
        if ($pageOrders === []) {
            $this->endImport($batch, $retryId);
            return null;
        }

        return $pageOrders;
    }

    /**
     * @param int $batch
     * @param int|null $retryId
     * @return void
     */
    private function endImport(int $batch, ?int $retryId): void
    {
        if ($retryId !== null) {
            $this->retryQueue->delete($retryId);
        }
        $this->finishImport($batch);
    }

    /**
     * @param int $batch
     * @param int $count
     * @param int $failedCount
     * @param int $lastId
     * @return void
     */
    private function recordDispatched(int $batch, int $count, int $failedCount, int $lastId): void
    {
        $successCount = $count - $failedCount;

        $this->dataSyncState->saveProgress([
            'orders_next_batch' => (string) ($batch + 1),
            'orders_last_id'    => (string) $lastId,
        ]);
        $this->dataSyncState->increment([
            'orders_synchronized' => $count,
            'orders_success'      => $successCount,
            'orders_failed'       => $failedCount,
        ]);
        $this->logger->info(sprintf(
            'Yespo CDP: dispatched order bulk batch #%d (%d orders, %d rejected).',
            $batch,
            $count,
            $failedCount
        ));
        $this->monitoringLogger->logInfo(
            EventCode::SEND_ORDERS_BULK_SUCCESS,
            $this->monitoringLogger->buildData(['batch' => $batch, 'count' => $count])
        );
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @return void
     */
    private function queueNextBatch(int $batch, ?int $runId): void
    {
        if (!$this->config->isDataSyncEnabledRaw()
            || ($runId !== null && $runId !== $this->config->getDataSyncRunId())
        ) {
            return;
        }

        $next = ['batch' => $batch + 1];
        if ($runId !== null) {
            $next['run_id'] = $runId;
        }
        $this->publisher->publish(self::TOPIC, $next);
    }

    /**
     * @param int $lastBatch
     * @return void
     */
    private function finishImport(int $lastBatch): void
    {
        $this->dataSyncState->save([
            'orders_all_batches_dispatched' => true,
            'orders_row_state'              => Config::DATA_SYNC_STATE_SUCCESS,
            'orders_import_complete'        => true,
            'data_sync_state'               => Config::DATA_SYNC_STATE_SUCCESS,
        ]);
        $this->logger->info(sprintf('Yespo CDP: order bulk import complete after batch #%d.', $lastBatch));
        $this->monitoringLogger->logInfo(
            EventCode::SEND_ORDERS_BULK_SUCCESS,
            $this->monitoringLogger->buildData(['total' => $this->config->getOrdersTotalRaw()])
        );
    }

    /**
     * @param list<Order> $pageOrders
     * @return void
     * @throws NoSuchEntityException
     */
    private function primeProductData(array $pageOrders): void
    {
        if ($pageOrders === []) {
            return;
        }

        $this->productDataResolver->reset();
        $this->downloadableLinksResolver->reset();

        $productIdsByStore = [];
        $orderIdsByStore   = [];
        foreach ($pageOrders as $order) {
            $storeId = (int) $order->getStoreId();
            $orderIdsByStore[$storeId][] = (int) $order->getId();
            foreach ($order->getAllVisibleItems() as $visible) {
                $productIdsByStore[$storeId][] = (int) $visible->getProductId();
                foreach ($visible->getChildrenItems() as $child) {
                    $productIdsByStore[$storeId][] = (int) $child->getProductId();
                }
            }
        }

        foreach ($orderIdsByStore as $storeId => $orderIds) {
            $this->productDataResolver->prime($productIdsByStore[$storeId] ?? [], $storeId);
            $this->downloadableLinksResolver->prime($orderIds, $storeId);
        }
    }

    /**
     * @param int $websiteId
     * @return int[]
     */
    private function getWebsiteStoreIds(int $websiteId): array
    {
        try {
            $website = $this->storeManager->getWebsite($websiteId);
            /** @var \Magento\Store\Model\Website $website */
            return array_map('intval', $website->getStoreIds());
        } catch (\Throwable) {
            return [0];
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param int $batch
     * @param int $count
     * @param int|null $runId
     * @param int|null $retryId
     * @return array{failedCount: int}|null
     */
    private function postBatch(array $payload, int $batch, int $count, ?int $runId, ?int $retryId): ?array
    {
        try {
            $response     = $this->apiClient->ordersBulkUpdate($payload);
            $failedOrders = $this->failedOrdersExtractor->extract($response);

            if ($failedOrders !== []) {
                $this->logger->warning(sprintf(
                    'Yespo CDP: order bulk batch #%d had %d order(s) rejected: %s',
                    $batch,
                    count($failedOrders),
                    $this->config->isDebugEnabled()
                        ? substr((string) $this->serializer->serialize($failedOrders), 0, 1000)
                        : $this->failedOrdersExtractor->describeErrors($failedOrders)
                ));
            }

            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            return ['failedCount' => count($failedOrders)];
        } catch (ApiException $e) {
            if (!$e->isRetryable()) {
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                $this->handleBatchFailure($e, $batch, $count);
                return null;
            }
            $this->deferRetry($e, $batch, $runId, $retryId, $count);
            return null;
        }
    }

    /**
     * @param ApiException $e
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @param int $count
     * @return void
     */
    private function deferRetry(ApiException $e, int $batch, ?int $runId, ?int $retryId, int $count): void
    {
        if ($retryId === null) {
            $payload = ['batch' => $batch];
            if ($runId !== null) {
                $payload['run_id'] = $runId;
            }
            $this->retryQueue->createFirstFailure(self::TOPIC, $payload, RetryQueue::PROFILE_BULK, $e->getRetryAfter());
            $this->logger->info(sprintf(
                'Yespo CDP: order bulk batch #%d deferred for retry: %s',
                $batch,
                $e->getMessage()
            ));
            return;
        }

        $exhausted = $this->retryQueue->recordAttemptFailure(
            $retryId,
            EventCode::SEND_ORDERS_BULK_FAILED,
            $e->getMessage(),
            ['batch' => $batch, 'count' => $count],
            RetryQueue::PROFILE_BULK,
            $e->getRetryAfter()
        );
        if ($exhausted) {
            $this->handleBatchFailure($e, $batch, $count, false);
            return;
        }
        $this->logger->info(sprintf(
            'Yespo CDP: order bulk batch #%d deferred for retry: %s',
            $batch,
            $e->getMessage()
        ));
    }

    /**
     * @param ApiException $e
     * @param int $batch
     * @param int $count
     * @param bool $sendMonitoringLog
     * @return void
     */
    private function handleBatchFailure(ApiException $e, int $batch, int $count, bool $sendMonitoringLog = true): void
    {
        $this->logger->error(sprintf(
            'Yespo CDP: order bulk batch #%d failed: %s',
            $batch,
            $e->getMessage()
        ));

        $errorType = match ($e->getCode()) {
            401     => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
            400     => Config::CONTACTS_ERROR_TYPE_HTTP_400,
            default => Config::CONTACTS_ERROR_TYPE_BATCH,
        };

        $this->dataSyncState->save([
            'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'orders_error_type' => $errorType,
        ]);

        if ($sendMonitoringLog) {
            $this->monitoringLogger->logError(
                EventCode::SEND_ORDERS_BULK_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['batch' => $batch, 'count' => $count])
            );
        }
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @return void
     */
    private function deferWhilePaused(int $batch, ?int $runId, ?int $retryId): void
    {
        if ($retryId === null) {
            $payload = ['batch' => $batch];
            if ($runId !== null) {
                $payload['run_id'] = $runId;
            }
            $this->retryQueue->createDeferred(self::TOPIC, $payload);
        }
        $this->logger->info(sprintf(
            'Yespo CDP: order bulk batch #%d deferred - data transfer is paused.',
            $batch
        ));
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @return bool
     */
    private function isRunGone(int $batch, ?int $runId): bool
    {
        if ($this->config->isConnectedRaw()
            && ($runId === null || $runId === $this->config->getDataSyncRunId())
        ) {
            return false;
        }

        $this->logger->info(sprintf(
            'Yespo CDP: order bulk batch #%d was sent, but the run it belongs to is over - progress not recorded.',
            $batch
        ));

        return true;
    }

    /**
     * @param int $batch
     * @param int|null $retryId
     * @return bool
     */
    private function isAlreadyDispatched(int $batch, ?int $retryId): bool
    {
        if ($batch >= $this->config->getOrdersNextBatch()) {
            return false;
        }

        $this->logger->info(sprintf(
            'Yespo CDP: skipping order bulk batch #%d -- it was already dispatched (next batch #%d).',
            $batch,
            $this->config->getOrdersNextBatch()
        ));
        if ($retryId !== null) {
            $this->retryQueue->delete($retryId);
        }

        return true;
    }

    /**
     * @param string $message
     * @return array<string, mixed>
     */
    private function decode(string $message): array
    {
        try {
            /** @var array<string, mixed> */
            return (array) $this->serializer->unserialize($message);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Yespo CDP: skipped a queue message that could not be read: ' . $e->getMessage());

            return [];
        }
    }
}
