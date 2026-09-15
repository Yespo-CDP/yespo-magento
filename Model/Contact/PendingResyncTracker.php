<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Magento\Framework\App\ResourceConnection;

/**
 * Class PendingResyncTracker
 * @package Yespo\Cdp\Model\Contact
 */
class PendingResyncTracker
{
    private const TABLE = 'yespo_cdp_pending_resync';

    /**
     * PendingResyncTracker constructor.
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $customerId
     * @return void
     */
    public function record(int $customerId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            ['customer_id' => $customerId],
            ['customer_id']
        );
    }

    /**
     * @return int[]
     */
    public function getAll(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()->from($this->resourceConnection->getTableName(self::TABLE), ['customer_id']);
        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * @param int[] $customerIds
     * @return void
     */
    public function delete(array $customerIds): void
    {
        if ($customerIds === []) {
            return;
        }
        $connection = $this->resourceConnection->getConnection();
        $connection->delete(
            $this->resourceConnection->getTableName(self::TABLE),
            ['customer_id IN (?)' => $customerIds]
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
