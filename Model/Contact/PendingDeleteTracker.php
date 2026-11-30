<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Magento\Framework\App\ResourceConnection;

/**
 * Stores customer deletions that could not be sent to Yespo yet.
 */
class PendingDeleteTracker
{
    private const TABLE = 'yespo_cdp_pending_delete';

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $customerId
     * @param bool $erase
     * @param int $storeId
     * @return void
     */
    public function record(int $customerId, bool $erase, int $storeId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            ['customer_id' => $customerId, 'erase' => $erase, 'store_id' => $storeId],
            ['customer_id']
        );
    }

    /**
     * @return list<array{customer_id: int, erase: bool, store_id: int}>
     */
    public function getAll(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()->from(
            $this->resourceConnection->getTableName(self::TABLE),
            ['customer_id', 'erase', 'store_id']
        );

        return $this->toRows($connection->fetchAll($select));
    }

    /**
     * @param int $limit
     * @return list<array{customer_id: int, erase: bool, store_id: int}>
     */
    public function getBatch(int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE), ['customer_id', 'erase', 'store_id'])
            ->order('customer_id ASC')
            ->limit($limit);

        return $this->toRows($connection->fetchAll($select));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{customer_id: int, erase: bool, store_id: int}>
     */
    private function toRows(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'customer_id' => (int) $row['customer_id'],
                'erase'       => (bool) $row['erase'],
                'store_id'    => (int) $row['store_id'],
            ];
        }
        return $result;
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
