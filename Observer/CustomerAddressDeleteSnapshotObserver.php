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
 * Notes whether a deleted address is the default one.
 */
class CustomerAddressDeleteSnapshotObserver implements ObserverInterface
{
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
            if ((!$this->config->isEnabled() && !$this->config->isPaused()) || !$this->config->isSyncOnUpdateEnabled()) {
                return;
            }

            $address = $observer->getData('customer_address');
            if (!$address instanceof Address || (int) $address->getId() <= 0 || (int) $address->getCustomerId() <= 0) {
                return;
            }

            $connection = $this->resourceConnection->getConnection();
            $customer   = $connection->fetchRow(
                $connection->select()
                    ->from(
                        $this->resourceConnection->getTableName('customer_entity'),
                        ['entity_id', 'store_id', 'website_id', 'default_billing', 'default_shipping']
                    )
                    ->where('entity_id = ?', (int) $address->getCustomerId())
            );
            if (!is_array($customer)) {
                return;
            }

            $storeId = (int) $customer['store_id'];
            if (!$this->addressFeedsContact($storeId)) {
                return;
            }

            $addressId = (int) $address->getId();
            if ((int) $customer['default_billing'] !== $addressId && (int) $customer['default_shipping'] !== $addressId) {
                return;
            }

            $this->snapshots->rememberDeletedDefault((int) $address->getId(), [
                'customer_id' => (int) $customer['entity_id'],
                'store_id'    => $storeId,
                'website_id'  => (int) $customer['website_id'],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerAddressDeleteSnapshotObserver: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param int $storeId
     * @return bool
     */
    private function addressFeedsContact(int $storeId): bool
    {
        return $this->config->isSyncAddressEnabled($storeId)
            || ($this->config->isSyncPhoneEnabled($storeId) && $this->config->getPhoneAttributeCode($storeId) === '');
    }
}
