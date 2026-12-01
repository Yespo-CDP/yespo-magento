<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Magento\Framework\App\ResourceConnection;

/**
 * Keeps the latest cart GUID and state hash of each quote.
 */
class CartGuidRegistry
{
    private const TABLE = 'yespo_cdp_cart_guid';

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int $quoteId
     * @param string $guid
     * @return void
     */
    public function save(int $quoteId, string $guid): void
    {
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            ['quote_id' => $quoteId, 'guid' => $guid],
            ['guid']
        );
    }

    /**
     * @param int $quoteId
     * @return string
     */
    public function get(int $quoteId): string
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE), 'guid')
            ->where('quote_id = ?', $quoteId);

        return (string) $connection->fetchOne($select);
    }

    /**
     * @param int $quoteId
     * @return string
     */
    public function getStateHash(int $quoteId): string
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE), 'state_hash')
            ->where('quote_id = ?', $quoteId);

        return (string) $connection->fetchOne($select);
    }

    /**
     * @param int $quoteId
     * @param string $hash
     * @return void
     */
    public function saveStateHash(int $quoteId, string $hash): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::TABLE),
            ['state_hash' => $hash],
            ['quote_id = ?' => $quoteId]
        );
    }
}
