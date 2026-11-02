<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressSnapshotRegistry;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Address;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Re-syncs the contact after its default address is deleted.
 */
class CustomerAddressDeleteObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.contact.sync';

    /**
     * @param Config $config
     * @param Publisher $publisher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param PendingResyncTracker $pendingResyncTracker
     * @param AddressSnapshotRegistry $snapshots
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly PendingResyncTracker $pendingResyncTracker,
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
            if ($customer === null || !$this->config->isEnabled()) {
                return;
            }

            if (!$this->websiteScopeValidator->isWebsiteAllowed($customer['website_id'])) {
                return;
            }

            if (!$this->config->isDataSyncEnabled()) {
                if (!$this->config->isOrdersImportComplete()) {
                    $this->pendingResyncTracker->record($customer['customer_id'], true);
                }
                return;
            }

            $this->publisher->publish(self::TOPIC, [
                'customer_id'  => $customer['customer_id'],
                'storeId'      => $customer['store_id'],
                'reset_absent' => true,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerAddressDeleteObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
