<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Magento\Framework\App\ResourceConnection;

/**
 * Remembers which orders already sent PurchasedItems.
 */
class TrackedOrderRegistry
{
    private const TABLE = 'yespo_cdp_tracked_order';

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $orderId
     * @param string $trackedOrderId
     * @return bool
     * @throws \Zend_Db_Statement_Exception
     */
    public function claim(int $orderId, string $trackedOrderId): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $statement  = $connection->query(
            sprintf('INSERT IGNORE INTO `%s` (order_id, tracked_order_id) VALUES (?, ?)', $this->resourceConnection->getTableName(self::TABLE)),
            [$orderId, $trackedOrderId]
        );
        return $statement->rowCount() > 0;
    }

    /**
     * @param int $orderId
     * @return void
     */
    public function release(int $orderId): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName(self::TABLE),
            ['order_id = ?' => $orderId]
        );
    }

    /**
     * @param int $days
     * @return int
     */
    public function deleteOlderThan(int $days): int
    {
        $connection = $this->resourceConnection->getConnection();
        return $connection->delete(
            $this->resourceConnection->getTableName(self::TABLE),
            $connection->quoteInto('created_at < DATE_SUB(NOW(), INTERVAL ? DAY)', $days, 'INTEGER')
        );
    }
}
