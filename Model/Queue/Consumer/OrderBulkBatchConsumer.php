<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Order\DownloadablePurchasedLinksResolver;
use Yespo\Cdp\Model\Order\OrderProductDataResolver;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class OrderBulkBatchConsumer
 * @package Yespo\Cdp\Model\Queue\Consumer
 */
class OrderBulkBatchConsumer
{
    private const TOPIC = 'yespo.order.bulk_batch';

    /**
     * OrderBulkBatchConsumer constructor.
     * @param SerializerInterface $serializer
     * @param OrderCollectionFactory $orderCollectionFactory
     * @param StoreManagerInterface $storeManager
     * @param OrderMapper $orderMapper
     * @param OrderProductDataResolver $productDataResolver
     * @param DownloadablePurchasedLinksResolver $downloadableLinksResolver
     * @param ApiClient $apiClient
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param Publisher $publisher
     * @param RetryQueue $retryQueue
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly OrderMapper $orderMapper,
        private readonly OrderProductDataResolver $productDataResolver,
        private readonly DownloadablePurchasedLinksResolver $downloadableLinksResolver,
        private readonly ApiClient $apiClient,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly Publisher $publisher,
        private readonly RetryQueue $retryQueue,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function processBatch(string $message): void
    {
        if (!$this->config->isDataSyncEnabledRaw()) {
            $this->logger->info('Yespo CDP: skipping order bulk batch -- data sync is disabled.');
            return;
        }

        /** @var array<string, mixed> $payload */
        $payload = (array) $this->serializer->unserialize($message);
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
        if ($runId !== null && $runId !== $this->config->getDataSyncRunId()) {
            $this->logger->info(sprintf(
                'Yespo CDP: skipping stale order bulk batch #%d (run %d, current run %d).',
                $batch,
                $runId,
                $this->config->getDataSyncRunId()
            ));
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            return;
        }

        if (!$this->config->isContactsImportComplete()) {
            $this->logger->info(sprintf(
                'Yespo CDP: skipping order bulk batch #%d -- contact import is not complete yet.',
                $batch
            ));
            return;
        }

        try {
            $this->processBatchInternal($batch, $runId, $retryId);
        } catch (\Throwable $e) {
            $described = ThrowableFormatter::describe($e);
            $this->logger->error(sprintf('Yespo CDP: order bulk batch #%d failed: %s', $batch, $described));
            $this->dataSyncState->save([
                'orders_row_state' => Config::DATA_SYNC_STATE_ERROR,
                'data_sync_state'  => Config::DATA_SYNC_STATE_ERROR,
                'orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
            ]);
            $this->monitoringLogger->logError(
                EventCode::SEND_ORDERS_BULK_FAILED,
                $described,
                $this->monitoringLogger->buildData(['batch' => $batch])
            );
        }
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @return void
     */
    private function processBatchInternal(int $batch, ?int $runId, ?int $retryId): void
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        if ($websiteId === null) {
            $this->logger->warning(sprintf(
                'Yespo CDP: skipping order bulk batch #%d -- no connected website configured.',
                $batch
            ));
            return;
        }

        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('store_id', ['in' => $this->getWebsiteStoreIds($websiteId)]);

        $batchSize = $this->config->getOrdersBulkBatchSize();
        $offset    = ($batch - 1) * $batchSize;
        if ($offset >= (int) $collection->getSize()) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->finishImport($batch);
            return;
        }

        $collection->setPageSize($batchSize);
        $collection->setCurPage($batch);

        /** @var list<Order> $pageOrders */
        $pageOrders = [];
        foreach ($collection as $order) {
            $pageOrders[] = $order;
        }
        if ($pageOrders === []) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->finishImport($batch);
            return;
        }

        $this->primeProductData($pageOrders);

        $orders = [];
        foreach ($pageOrders as $order) {
            $orders[] = $this->orderMapper->map($order);
        }

        $result = $this->postBatch(['orders' => $orders], $batch, count($orders), $runId, $retryId);
        if ($result === null) {
            return;
        }

        $failedCount  = $result['failedCount'];
        $successCount = count($orders) - $failedCount;

        $this->dataSyncState->saveProgress([
            'orders_next_batch'   => (string) ($batch + 1),
            'orders_synchronized' => (string) ($this->config->getOrdersSynchronized() + count($orders)),
            'orders_success'      => (string) ($this->config->getOrdersSuccess() + $successCount),
            'orders_failed'       => (string) ($this->config->getOrdersFailed() + $failedCount),
        ]);
        $this->logger->info(sprintf(
            'Yespo CDP: dispatched order bulk batch #%d (%d orders, %d rejected).',
            $batch,
            count($orders),
            $failedCount
        ));
        $this->monitoringLogger->logInfo(
            EventCode::SEND_ORDERS_BULK_SUCCESS,
            $this->monitoringLogger->buildData(['batch' => $batch, 'count' => count($orders)])
        );

        if ($this->config->isDataSyncEnabledRaw()
            && ($runId === null || $runId === $this->config->getDataSyncRunId())
        ) {
            $next = ['batch' => $batch + 1];
            if ($runId !== null) {
                $next['run_id'] = $runId;
            }
            $this->publisher->publish(self::TOPIC, $next);
        }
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
            $this->monitoringLogger->buildData(['total' => $this->config->getOrdersTotal()])
        );
    }

    /**
     * @param array $pageOrders
     * @return void
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function primeProductData(array $pageOrders): void
    {
        if ($pageOrders === []) {
            return;
        }

        $productIds = [];
        $orderIds   = [];
        foreach ($pageOrders as $order) {
            $orderIds[] = (int) $order->getId();
            foreach ($order->getAllVisibleItems() as $visible) {
                $productIds[] = (int) $visible->getProductId();
                foreach ($visible->getChildrenItems() as $child) {
                    $productIds[] = (int) $child->getProductId();
                }
            }
        }

        $storeId = (int) $pageOrders[0]->getStoreId();
        $this->productDataResolver->prime($productIds, $storeId);
        $this->downloadableLinksResolver->prime($orderIds, $storeId);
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
     * @param array $payload
     * @param int $batch
     * @param int $count
     * @param int|null $runId
     * @param int|null $retryId
     * @return array|null
     */
    private function postBatch(array $payload, int $batch, int $count, ?int $runId, ?int $retryId): ?array
    {
        try {
            $response     = $this->apiClient->ordersBulkUpdate($payload);
            $failedOrders = $this->normalizeFailedOrders($response['failedOrders'] ?? null);

            if ($failedOrders !== []) {
                $this->logger->warning(sprintf(
                    'Yespo CDP: order bulk batch #%d had %d order(s) rejected: %s',
                    $batch,
                    count($failedOrders),
                    substr((string) $this->serializer->serialize($failedOrders), 0, 1000)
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
            $this->retryQueue->createFirstFailure(self::TOPIC, $payload, RetryQueue::PROFILE_BULK);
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
            RetryQueue::PROFILE_BULK
        );
        if ($exhausted) {
            $this->handleBatchFailure($e, $batch, $count);
            return;
        }
        $this->logger->info(sprintf(
            'Yespo CDP: order bulk batch #%d deferred for retry: %s',
            $batch,
            $e->getMessage()
        ));
    }

    /**
     * @param mixed $failedOrders
     * @return list<array<string, mixed>>
     */
    private function normalizeFailedOrders(mixed $failedOrders): array
    {
        if (!is_array($failedOrders) || $failedOrders === []) {
            return [];
        }
        if (isset($failedOrders['error']) || isset($failedOrders['order'])) {
            return [$failedOrders];
        }
        return array_values($failedOrders);
    }

    /**
     * @param ApiException $e
     * @param int $batch
     * @param int $count
     * @return void
     */
    private function handleBatchFailure(ApiException $e, int $batch, int $count): void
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

        $this->monitoringLogger->logError(
            EventCode::SEND_ORDERS_BULK_FAILED,
            $e->getMessage(),
            $this->monitoringLogger->buildData(['batch' => $batch, 'count' => $count])
        );
    }
}
