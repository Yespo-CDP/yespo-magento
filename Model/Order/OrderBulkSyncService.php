<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Magento\Framework\Exception\NoSuchEntityException;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class OrderBulkSyncService
 * @package Yespo\Cdp\Model\Order
 */
class OrderBulkSyncService
{
    /**
     * OrderBulkSyncService constructor.
     * @param ApiClient $apiClient
     * @param Config $config
     * @param OrderMapper $orderMapper
     * @param OrderProductDataResolver $productDataResolver
     * @param DownloadablePurchasedLinksResolver $downloadableLinksResolver
     * @param OrderCollectionFactory $orderCollectionFactory
     * @param StoreManagerInterface $storeManager
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly Config $config,
        private readonly OrderMapper $orderMapper,
        private readonly OrderProductDataResolver $productDataResolver,
        private readonly DownloadablePurchasedLinksResolver $downloadableLinksResolver,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly MonitoringLogger $monitoringLogger
    ) {
    }

    /**
     * @param int|null $batchSizeOverride
     * @param string|null $fromDate
     * @return array
     * @throws NoSuchEntityException
     */
    public function run(?int $batchSizeOverride = null, ?string $fromDate = null): array
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        if ($websiteId === null) {
            return ['status' => 'not-connected', 'total' => 0, 'error' => null];
        }

        try {
            $website = $this->storeManager->getWebsite($websiteId);
            /** @var \Magento\Store\Model\Website $website */
            $storeIds = array_map('intval', $website->getStoreIds());
        } catch (\Throwable) {
            $storeIds = [];
        }
        if ($storeIds === []) {
            return ['status' => 'not-connected', 'total' => 0, 'error' => null];
        }

        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
        if ($fromDate !== null && $fromDate !== '') {
            $collection->addFieldToFilter('created_at', ['gteq' => $fromDate]);
        }

        $pageSize = $batchSizeOverride !== null ? min($batchSizeOverride, 1000) : $this->config->getOrdersBulkBatchSize();
        $collection->setPageSize($pageSize);

        $totalCount = (int) $collection->getSize();
        if ($totalCount === 0) {
            return ['status' => 'empty', 'total' => 0, 'error' => null];
        }

        $syncedCount = 0;
        $lastError   = null;

        for ($page = 1; $page <= $collection->getLastPageNumber(); $page++) {
            $collection->clear();
            $collection->setCurPage($page);

            /** @var list<\Magento\Sales\Model\Order> $pageOrders */
            $pageOrders = [];
            foreach ($collection as $order) {
                $pageOrders[] = $order;
            }
            if ($pageOrders === []) {
                continue;
            }

            $this->primeProductData($pageOrders);

            $orders = [];
            foreach ($pageOrders as $order) {
                $orders[] = $this->orderMapper->map($order);
            }

            try {
                $this->apiClient->ordersBulkUpdate(['orders' => $orders]);
                $syncedCount += count($orders);
                $this->monitoringLogger->logInfo(
                    EventCode::SEND_ORDERS_BULK_SUCCESS,
                    $this->monitoringLogger->buildData(['page' => $page, 'count' => count($orders)])
                );
            } catch (ApiException $e) {
                $lastError = $e;
                $this->monitoringLogger->logError(
                    EventCode::SEND_ORDERS_BULK_FAILED,
                    $e->getMessage(),
                    $this->monitoringLogger->buildData(['page' => $page, 'count' => count($orders)])
                );
                if (!$e->isRetryable()) {
                    break;
                }
            }
        }

        if ($syncedCount === 0) {
            return [
                'status' => 'failed',
                'total'  => 0,
                'error'  => $lastError ?? new ApiException('The order sync could not be started.', true),
            ];
        }

        return ['status' => 'started', 'total' => $syncedCount, 'error' => null];
    }

    /**
     * @param array $pageOrders
     * @return void
     * @throws NoSuchEntityException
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
}
