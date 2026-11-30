<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\PendingReplayTrigger;
use Magento\Framework\App\ResourceConnection;

/**
 * Queues the customers and orders changed while the integration was paused, to be sent again.
 */
class PauseCatchUp
{
    private const MARGIN_SECONDS   = 300;
    private const FALLBACK_SECONDS = 3600;

    /**
     * @param ResourceConnection $resourceConnection
     * @param Config $config
     * @param PendingReplayTrigger $pendingReplayTrigger
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Config $config,
        private readonly PendingReplayTrigger $pendingReplayTrigger
    ) {
    }

    /**
     * @param string $since
     * @return array{customers: int, orders: int}
     * @throws \Zend_Db_Statement_Exception
     */
    public function queue(string $since): array
    {
        $websiteId = $this->config->getConnectedWebsiteIdRaw();
        if ($websiteId === null || !$this->config->isDataSyncEnabledRaw()) {
            return ['customers' => 0, 'orders' => 0];
        }

        $from       = $this->windowStart($since);
        $connection = $this->resourceConnection->getConnection();
        $pending    = $this->resourceConnection->getTableName('yespo_cdp_pending_resync');
        $customer   = $this->resourceConnection->getTableName('customer_entity');

        $shared    = $this->config->areCustomersSharedAcrossWebsites();
        $byWebsite = $shared ? '' : 'website_id = ? AND ';
        $bind      = $shared ? [$from] : [$websiteId, $from];

        $customers = $connection->query(
            sprintf(
                'INSERT IGNORE INTO `%s` (customer_id) SELECT entity_id FROM `%s` WHERE %supdated_at >= ?',
                $pending,
                $customer,
                $byWebsite
            ),
            $bind
        )->rowCount();

        $customers += $connection->query(
            sprintf(
                'INSERT IGNORE INTO `%s` (customer_id) SELECT DISTINCT a.parent_id FROM `%s` a'
                . ' JOIN `%s` c ON c.entity_id = a.parent_id WHERE %sa.updated_at >= ?',
                $pending,
                $this->resourceConnection->getTableName('customer_address_entity'),
                $customer,
                $shared ? '' : 'c.' . $byWebsite
            ),
            $bind
        )->rowCount();

        $orders = $connection->query(
            sprintf(
                'INSERT IGNORE INTO `%s` (order_id) SELECT o.entity_id FROM `%s` o JOIN `%s` s ON s.store_id = o.store_id'
                . ' WHERE s.website_id = ? AND o.updated_at >= ?',
                $this->resourceConnection->getTableName('yespo_cdp_pending_order_resync'),
                $this->resourceConnection->getTableName('sales_order'),
                $this->resourceConnection->getTableName('store')
            ),
            [$websiteId, $from]
        )->rowCount();

        $this->pendingReplayTrigger->trigger();

        return ['customers' => $customers, 'orders' => $orders];
    }

    /**
     * @param string $since
     * @return string
     */
    private function windowStart(string $since): string
    {
        $time = $since !== '' ? strtotime($since . ' UTC') : false;
        $base = $time !== false ? $time : time() - self::FALLBACK_SECONDS;

        return gmdate('Y-m-d H:i:s', $base - self::MARGIN_SECONDS);
    }
}
