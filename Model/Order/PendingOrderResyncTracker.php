<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Magento\Framework\App\ResourceConnection;

/**
 * Stores orders to resend after the import.
 */
class PendingOrderResyncTracker
{
    private const TABLE = 'yespo_cdp_pending_order_resync';

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $orderId
     * @return void
     */
    public function record(int $orderId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            ['order_id' => $orderId],
            ['order_id']
        );
    }

    /**
     * @return int[]
     */
    public function getAll(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()->from($this->resourceConnection->getTableName(self::TABLE), ['order_id']);
        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * @param int $limit
     * @return int[]
     */
    public function getBatch(int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE), ['order_id'])
            ->order('order_id ASC')
            ->limit($limit);
        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * @param int[] $orderIds
     * @return void
     */
    public function delete(array $orderIds): void
    {
        if ($orderIds === []) {
            return;
        }
        $connection = $this->resourceConnection->getConnection();
        $connection->delete(
            $this->resourceConnection->getTableName(self::TABLE),
            ['order_id IN (?)' => $orderIds]
        );
    }

    /**
     * @return void
     */
    public function clear(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->delete($this->resourceConnection->getTableName(self::TABLE));
    }
}
