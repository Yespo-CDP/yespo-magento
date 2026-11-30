<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Yespo\Cdp\Logger\Logger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Loads the purchased download links of orders.
 */
class DownloadablePurchasedLinksResolver
{
    private const STATUS_AVAILABLE = 'available';

    private const CACHE_CAP = 5000;

    /**
     * @var array<int, list<array{title: string, url: string}>>
     */
    private array $linksByOrderItem = [];

    /**
     * @var array<int, true>
     */
    private array $primedOrders = [];

    /**
     * @param ResourceConnection $resourceConnection
     * @param StoreManagerInterface $storeManager
     * @param Logger $logger
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreManagerInterface $storeManager,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param array<int|string> $orderIds
     * @param int $storeId
     * @return void
     * @throws NoSuchEntityException
     */
    public function prime(array $orderIds, int $storeId): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $orderIds),
            static fn (int $id): bool => $id > 0
        )));
        $ids = array_values(array_diff($ids, array_keys($this->primedOrders)));
        if ($ids === []) {
            return;
        }

        if (count($this->primedOrders) > self::CACHE_CAP) {
            $this->linksByOrderItem = [];
            $this->primedOrders     = [];
        }
        foreach ($ids as $id) {
            $this->primedOrders[$id] = true;
        }

        try {
            $store = $this->storeManager->getStore($storeId);
        } catch (NoSuchEntityException) {
            return;
        }
        /** @var \Magento\Store\Model\Store $store */

        try {
            $connection = $this->resourceConnection->getConnection();
            $select     = $connection->select()
                ->from(
                    ['p' => $this->resourceConnection->getTableName('downloadable_link_purchased')],
                    []
                )
                ->join(
                    ['i' => $this->resourceConnection->getTableName('downloadable_link_purchased_item')],
                    'i.purchased_id = p.purchased_id',
                    ['order_item_id', 'link_hash', 'link_title', 'status']
                )
                ->where('p.order_id IN (?)', $ids);

            /** @var list<array{order_item_id: string, link_hash: string, link_title: string, status: string}> $rows */
            $rows = $connection->fetchAll($select);
        } catch (\Throwable $e) {
            $this->logger->error('DownloadablePurchasedLinksResolver: prime failed: ' . $e->getMessage());
            return;
        }

        foreach ($rows as $row) {
            if ((string) $row['status'] !== self::STATUS_AVAILABLE) {
                continue;
            }
            $hash = trim((string) $row['link_hash']);
            if ($hash === '') {
                continue;
            }
            $orderItemId = (int) $row['order_item_id'];
            $this->linksByOrderItem[$orderItemId][] = [
                'title' => trim((string) $row['link_title']),
                'url'   => $store->getUrl(
                    'downloadable/download/link',
                    ['id' => $hash, '_secure' => true, '_nosid' => true]
                ),
            ];
        }
    }

    /**
     * @return void
     */
    public function reset(): void
    {
        $this->linksByOrderItem = [];
        $this->primedOrders     = [];
    }

    /**
     * @param int $orderItemId
     * @return list<array{title: string, url: string}>
     */
    public function forOrderItem(int $orderItemId): array
    {
        return $this->linksByOrderItem[$orderItemId] ?? [];
    }
}
