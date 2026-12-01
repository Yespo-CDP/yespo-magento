<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Contact\AddressSnapshotRegistry;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Address;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Re-syncs the contact after its default address is deleted.
 */
class CustomerAddressDeleteObserver implements ObserverInterface
{
    /**
     * @param RealtimeSyncDispatcher $syncDispatcher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param AddressSnapshotRegistry $snapshots
     */
    public function __construct(
        private readonly RealtimeSyncDispatcher $syncDispatcher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly AddressSnapshotRegistry $snapshots
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $address = $observer->getData('customer_address');
            if (!$address instanceof Address || (int) $address->getId() <= 0) {
                return;
            }

            $customer = $this->snapshots->takeDeletedDefault((int) $address->getId());
            if ($customer === null || !$this->syncDispatcher->isTracking()) {
                return;
            }

            if (!$this->websiteScopeValidator->isCustomerWebsiteAllowed($customer['website_id'])) {
                return;
            }

            $this->syncDispatcher->customer($customer['customer_id'], $customer['store_id'], true);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerAddressDeleteObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
