<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Magento\Framework\App\ResourceConnection;

/**
 * Stores customers to resend after the import.
 */
class PendingResyncTracker
{
    private const TABLE = 'yespo_cdp_pending_resync';

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $customerId
     * @param bool $resetAbsent
     * @return void
     */
    public function record(int $customerId, bool $resetAbsent = false): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            ['customer_id' => $customerId, 'reset_absent' => (int) $resetAbsent],
            ['reset_absent' => new \Zend_Db_Expr('GREATEST(`reset_absent`, VALUES(`reset_absent`))')]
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
     * @param int $limit
     * @return array<int, bool>
     */
    public function getBatch(int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE), ['customer_id', 'reset_absent'])
            ->order('customer_id ASC')
            ->limit($limit);

        $batch = [];
        foreach ($connection->fetchPairs($select) as $customerId => $resetAbsent) {
            $batch[(int) $customerId] = (bool) $resetAbsent;
        }
        return $batch;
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
     * @param array<int, bool> $replayed customer ID => reset_absent as read
     * @return void
     */
    public function deleteReplayed(array $replayed): void
    {
        if ($replayed === []) {
            return;
        }
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName(self::TABLE);

        $withReset    = array_keys(array_filter($replayed));
        $withoutReset = array_keys(array_diff_key($replayed, array_flip($withReset)));
        if ($withReset !== []) {
            $connection->delete($table, ['customer_id IN (?)' => $withReset]);
        }
        if ($withoutReset !== []) {
            $connection->delete($table, ['customer_id IN (?)' => $withoutReset, 'reset_absent = ?' => 0]);
        }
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
