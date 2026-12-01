<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

/**
 * Keyset position of a historical-import batch.
 */
class BulkPageCursor
{
    /**
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $batch
     * @param int|null $websiteId null: customers of every website (shared accounts)
     * @param int $batchSize
     * @return int
     */
    public function contactsAfterId(int $batch, ?int $websiteId, int $batchSize): int
    {
        if ($batch === $this->config->getContactsNextBatch() && $this->config->getContactsLastIdRaw() > 0) {
            return $this->config->getContactsLastIdRaw();
        }
        if ($batch <= 1) {
            return 0;
        }

        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName('customer_entity'), ['entity_id']);
        if ($websiteId !== null) {
            $select->where('website_id = ?', $websiteId);
        }
        return $this->idAtOffset(
            $select,
            'entity_id',
            $batch,
            $batchSize
        );
    }

    /**
     * @param int $batch
     * @param int[] $storeIds
     * @param int $batchSize
     * @return int
     */
    public function ordersAfterId(int $batch, array $storeIds, int $batchSize): int
    {
        if ($batch === $this->config->getOrdersNextBatch() && $this->config->getOrdersLastIdRaw() > 0) {
            return $this->config->getOrdersLastIdRaw();
        }
        if ($batch <= 1) {
            return 0;
        }

        $connection = $this->resourceConnection->getConnection();
        return $this->idAtOffset(
            $connection->select()
                ->from($this->resourceConnection->getTableName('sales_order'), ['entity_id'])
                ->where('store_id IN (?)', $storeIds),
            'entity_id',
            $batch,
            $batchSize
        );
    }

    /**
     * @param Select $select
     * @param string $idColumn
     * @param int $batch
     * @param int $batchSize
     * @return int
     */
    private function idAtOffset(Select $select, string $idColumn, int $batch, int $batchSize): int
    {
        $select->order($idColumn . ' ASC')->limit(1, ($batch - 1) * $batchSize - 1);
        $id = (string) $this->resourceConnection->getConnection()->fetchOne($select);

        return $id === '' ? PHP_INT_MAX : (int) $id;
    }
}
