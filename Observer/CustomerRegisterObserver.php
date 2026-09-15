<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Class CustomerRegisterObserver
 * @package Yespo\Cdp\Observer
 */
class CustomerRegisterObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.contact.sync';

    /**
     * CustomerRegisterObserver constructor.
     * @param Config $config
     * @param Publisher $publisher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param PendingResyncTracker $pendingResyncTracker
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly PendingResyncTracker $pendingResyncTracker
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

            $customerData = $observer->getData('customer');
            if (!($customerData instanceof Customer) || !$customerData->getId()) {
                return;
            }
            $customerId = (int) $customerData->getId();
            if (!$this->websiteScopeValidator->isWebsiteAllowed((int) $customerData->getWebsiteId())) {
                return;
            }

            if (!$this->config->isDataSyncEnabled()) {
                if (!$this->config->isContactsImportComplete()) {
                    $this->pendingResyncTracker->record($customerId);
                }
                return;
            }

            $this->publisher->publish(self::TOPIC, [
                'customer_id' => $customerId,
                'storeId'     => (int) $customerData->getStoreId(),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerRegisterObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
