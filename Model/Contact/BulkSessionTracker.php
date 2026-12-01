<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Magento\Framework\App\ResourceConnection;

/**
 * Stores pending contact bulk import sessions.
 */
class BulkSessionTracker
{
    private const TABLE = 'yespo_cdp_contact_bulk_session';

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $batch
     * @param string $asyncSessionId
     * @param int $count
     * @return void
     */
    public function create(int $batch, string $asyncSessionId, int $count): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->resourceConnection->getTableName(self::TABLE), [
            'async_session_id' => $asyncSessionId,
            'batch_number'     => $batch,
            'batch_count'      => $count,
        ]);
    }

    /**
     * @param int $limit
     * @return list<array{sessionRowId: int, asyncSessionId: string, batch: int, count: int}>
     */
    public function getPending(int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE))
            ->order('session_row_id ASC')
            ->limit($limit);

        $rows   = $connection->fetchAll($select);
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'sessionRowId'   => (int) $row['session_row_id'],
                'asyncSessionId' => (string) $row['async_session_id'],
                'batch'          => (int) $row['batch_number'],
                'count'          => (int) $row['batch_count'],
            ];
        }
        return $result;
    }

    /**
     * @param int $olderThanSeconds
     * @return list<array{sessionRowId: int, asyncSessionId: string, batch: int, count: int}>
     */
    public function getStale(int $olderThanSeconds): array
    {
        if ($olderThanSeconds <= 0) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE))
            ->where('created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)', $olderThanSeconds)
            ->order('session_row_id ASC');

        $rows   = $connection->fetchAll($select);
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'sessionRowId'   => (int) $row['session_row_id'],
                'asyncSessionId' => (string) $row['async_session_id'],
                'batch'          => (int) $row['batch_number'],
                'count'          => (int) $row['batch_count'],
            ];
        }
        return $result;
    }

    /**
     * @param int $sessionRowId
     * @return void
     */
    public function delete(int $sessionRowId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->delete(
            $this->resourceConnection->getTableName(self::TABLE),
            ['session_row_id = ?' => $sessionRowId]
        );
    }

    /**
     * @return void
     */
    public function clear(): void
    {
        $this->resourceConnection->getConnection()->delete($this->resourceConnection->getTableName(self::TABLE));
    }

    /**
     * @return int
     */
    public function countPending(): int
    {
        $connection = $this->resourceConnection->getConnection();
        return (int) $connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName(self::TABLE), ['COUNT(*)'])
        );
    }
}
