<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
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
}
