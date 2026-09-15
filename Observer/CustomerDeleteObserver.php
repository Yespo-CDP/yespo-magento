<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Class CustomerDeleteObserver
 * @package Yespo\Cdp\Observer
 */
class CustomerDeleteObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.contact.delete';

    /**
     * CustomerDeleteObserver constructor.
     * @param Config $config
     * @param Publisher $publisher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param PendingDeleteTracker $pendingDeleteTracker
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly PendingDeleteTracker $pendingDeleteTracker
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            if (!$this->config->isEnabled()) {
                return;
            }

            $deleteMode = $this->config->getContactDeleteMode();

            $customerData = $observer->getData('customer');
            $customerId   = $customerData instanceof Customer ? (int) $customerData->getId() : 0;
            if ($customerId <= 0) {
                return;
            }

            $websiteId = $customerData instanceof Customer ? (int) $customerData->getWebsiteId() : 0;
            if (!$this->websiteScopeValidator->isWebsiteAllowed($websiteId)) {
                return;
            }

            $erase = $deleteMode !== Config::CONTACT_DELETE_MODE_MANUAL;

            $storeId = $customerData instanceof Customer ? (int) $customerData->getStoreId() : 0;

            if (!$this->config->isDataSyncEnabled()) {
                if (!$this->config->isContactsImportComplete()) {
                    $this->pendingDeleteTracker->record($customerId, $erase, $storeId);
                }
                return;
            }

            $this->publisher->publish(self::TOPIC, [
                'customer_id' => $customerId,
                'erase'       => $erase,
                'storeId'     => $storeId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerDeleteObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
