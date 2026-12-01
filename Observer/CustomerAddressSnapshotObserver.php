<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressSnapshotRegistry;
use Magento\Customer\Model\Address;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Keeps the stored address values before a save.
 */
class CustomerAddressSnapshotObserver implements ObserverInterface
{
    /**
     * Address columns sent to Yespo
     *
     * @var string[]
     */
    public const FIELDS = ['street', 'city', 'region', 'postcode', 'country_id', 'telephone'];

    /**
     * @param ResourceConnection $resourceConnection
     * @param Config $config
     * @param AddressSnapshotRegistry $snapshots
     * @param Logger $logger
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Config $config,
        private readonly AddressSnapshotRegistry $snapshots,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            if (!$this->config->isEnabled() && !$this->config->isPaused()) {
                return;
            }

            $address = $observer->getData('customer_address');
            if (!$address instanceof Address || (int) $address->getId() <= 0) {
                return;
            }

            $connection = $this->resourceConnection->getConnection();
            $stored     = $connection->fetchRow(
                $connection->select()
                    ->from($this->resourceConnection->getTableName('customer_address_entity'), self::FIELDS)
                    ->where('entity_id = ?', (int) $address->getId())
            );
            if (is_array($stored)) {
                $this->snapshots->remember((int) $address->getId(), $stored);
            }
        } catch (\Throwable $e) {
            $this->logger->error('CustomerAddressSnapshotObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
