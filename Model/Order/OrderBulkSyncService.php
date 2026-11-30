<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Magento\Framework\Exception\NoSuchEntityException;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Sleeper;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Sends orders to Yespo through the orders bulk endpoint (used by the CLI).
 */
class OrderBulkSyncService
{
    private const MAX_POST_ATTEMPTS          = 5;
    private const POST_RETRY_BACKOFF_SECONDS = 3;
    private const MAX_RETRY_AFTER_WAIT_SECONDS = 60;

    /**
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param OrderMapper $orderMapper
     * @param OrderProductDataResolver $productDataResolver
     * @param DownloadablePurchasedLinksResolver $downloadableLinksResolver
     * @param OrderCollectionFactory $orderCollectionFactory
     * @param StoreManagerInterface $storeManager
     * @param MonitoringLogger $monitoringLogger
     * @param FailedOrdersExtractor $failedOrdersExtractor
     * @param OrderPagePreloader $orderPagePreloader
     * @param Sleeper $sleeper
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly OrderMapper $orderMapper,
        private readonly OrderProductDataResolver $productDataResolver,
        private readonly DownloadablePurchasedLinksResolver $downloadableLinksResolver,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly FailedOrdersExtractor $failedOrdersExtractor,
        private readonly OrderPagePreloader $orderPagePreloader,
        private readonly Sleeper $sleeper
    ) {
    }

    /**
     * @param int|null $batchSizeOverride
     * @param string|null $fromDate
     * @return array{status: 'not-connected'|'import-running'|'paused'|'sync-disabled'|'empty'|'unmapped'|'started'|'failed',
     *     total: int, rejected?: int,
     *     stoppedAtPage?: int|null, error: ApiException|null}
     * @throws NoSuchEntityException
     */
    public function run(?int $batchSizeOverride = null, ?string $fromDate = null): array
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        if ($websiteId === null) {
            return ['status' => 'not-connected', 'total' => 0, 'error' => null];
        }
        $unavailable = $this->unavailableStatus();
        if ($unavailable !== null) {
            return ['status' => $unavailable, 'total' => 0, 'error' => null];
        }

        $storeIds = $this->resolveStoreIds($websiteId);
        if ($storeIds === []) {
            return ['status' => 'not-connected', 'total' => 0, 'error' => null];
        }

        $collection = $this->buildCollection($storeIds, $batchSizeOverride, $fromDate);

        $totalCount = (int) $collection->getSize();
        if ($totalCount === 0) {
            return ['status' => 'empty', 'total' => 0, 'error' => null];
        }

        $syncedCount   = 0;
        $rejectedCount = 0;
        $lastError     = null;
        $stoppedAtPage = null;

        for ($page = 1; $page <= $collection->getLastPageNumber(); $page++) {
            $orders = $this->mapPage($collection, $page);
            if ($orders === []) {
                continue;
            }

            $outcome = $this->sendPage($orders, $page);
            $syncedCount   += $outcome['accepted'];
            $rejectedCount += $outcome['rejected'];
            $lastError      = $outcome['error'] ?? $lastError;
            if ($outcome['stopped']) {
                $stoppedAtPage = $page;
                break;
            }
        }

        if ($syncedCount === 0 && $rejectedCount === 0 && $lastError === null) {
            return ['status' => 'unmapped', 'total' => 0, 'error' => null];
        }

        if ($syncedCount === 0) {
            return [
                'status' => 'failed',
                'total'  => 0,
                'error'  => $lastError ?? new ApiException('The order sync could not be started.', true),
            ];
        }

        return [
            'status'        => 'started',
            'total'         => $syncedCount,
            'rejected'      => $rejectedCount,
            'stoppedAtPage' => $stoppedAtPage,
            'error'         => $stoppedAtPage !== null || $rejectedCount > 0 ? $lastError : null,
        ];
    }

    /**
     * @param int[] $storeIds
     * @param int|null $batchSizeOverride
     * @param string|null $fromDate
     * @return \Magento\Sales\Model\ResourceModel\Order\Collection
     */
    private function buildCollection(array $storeIds, ?int $batchSizeOverride, ?string $fromDate)
    {
        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
        $collection->setOrder('entity_id', 'ASC');
        if ($fromDate !== null && $fromDate !== '') {
            $collection->addFieldToFilter('created_at', ['gteq' => $fromDate]);
        }
        $collection->setPageSize(
            $batchSizeOverride !== null ? min($batchSizeOverride, 1000) : $this->config->getOrdersBulkBatchSize()
        );

        return $collection;
    }

    /**
     * @param \Magento\Sales\Model\ResourceModel\Order\Collection $collection
     * @param int $page
     * @return list<array<string, mixed>>
     * @throws NoSuchEntityException
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function mapPage($collection, int $page): array
    {
        $collection->clear();
        $collection->setCurPage($page);

        /** @var list<Order> $pageOrders */
        $pageOrders = [];
        $skipped    = [];
        foreach ($collection as $order) {
            if ($this->orderMapper->isSyncable($order)) {
                $pageOrders[] = $order;
            } else {
                $skipped[] = $order;
            }
        }
        $this->orderMapper->logSkipped($skipped);
        if ($pageOrders === []) {
            return [];
        }

        $this->orderPagePreloader->preload($pageOrders);
        $this->primeProductData($pageOrders);

        return array_map(fn (Order $order): array => $this->orderMapper->map($order), $pageOrders);
    }

    /**
     * @param int $websiteId
     * @return int[]
     */
    private function resolveStoreIds(int $websiteId): array
    {
        try {
            $website = $this->storeManager->getWebsite($websiteId);
            /** @var \Magento\Store\Model\Website $website */
            return array_map('intval', $website->getStoreIds());
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param list<array<string, mixed>> $orders
     * @param int $page
     * @return array{accepted: int, rejected: int, error: ApiException|null, stopped: bool}
     */
    private function sendPage(array $orders, int $page): array
    {
        try {
            $response     = $this->postPageWithRetry($orders);
            $failedOrders = $this->failedOrdersExtractor->extract($response);
            $accepted     = count($orders) - count($failedOrders);
            $error        = null;

            if ($failedOrders !== []) {
                $error = new ApiException(sprintf(
                    'Yespo rejected %d order(s): %s',
                    count($failedOrders),
                    $this->failedOrdersExtractor->describe($failedOrders)
                ), false);
                $this->monitoringLogger->logError(
                    EventCode::SEND_ORDERS_BULK_FAILED,
                    $error->getMessage(),
                    $this->monitoringLogger->buildData(['page' => $page, 'rejected' => count($failedOrders)])
                );
            }
            if ($accepted > 0) {
                $this->monitoringLogger->logInfo(
                    EventCode::SEND_ORDERS_BULK_SUCCESS,
                    $this->monitoringLogger->buildData(['page' => $page, 'count' => $accepted])
                );
            }

            return ['accepted' => $accepted, 'rejected' => count($failedOrders), 'error' => $error, 'stopped' => false];
        } catch (ApiException $e) {
            $this->monitoringLogger->logError(
                EventCode::SEND_ORDERS_BULK_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['page' => $page, 'count' => count($orders)])
            );

            return ['accepted' => 0, 'rejected' => 0, 'error' => $e, 'stopped' => true];
        }
    }

    /**
     * @param list<array<string, mixed>> $orders
     * @return array<string, mixed>
     * @throws ApiException
     */
    private function postPageWithRetry(array $orders): array
    {
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->apiClient->ordersBulkUpdate(['orders' => $orders]);
            } catch (ApiException $e) {
                if (!$e->isRetryable() || $attempt >= self::MAX_POST_ATTEMPTS) {
                    throw $e;
                }
                $this->sleeper->sleep(max(
                    self::POST_RETRY_BACKOFF_SECONDS,
                    min($e->getRetryAfter(), self::MAX_RETRY_AFTER_WAIT_SECONDS)
                ));
            }
        }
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
     * @return 'import-running'|'paused'|'sync-disabled'|null
     */
    private function unavailableStatus(): ?string
    {
        if ($this->config->getDataSyncStateRaw() === Config::DATA_SYNC_STATE_LOADING) {
            return 'import-running';
        }
        if ($this->config->isPausedRaw()) {
            return 'paused';
        }
        return $this->config->isDataSyncEnabledRaw() ? null : 'sync-disabled';
    }
}
