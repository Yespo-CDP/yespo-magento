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
 * Class CustomerUpdateObserver
 * @package Yespo\Cdp\Observer
 */
class CustomerUpdateObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.contact.sync';

    /** @var array<int, true> */
    private static array $processing = [];

    /**
     * CustomerUpdateObserver constructor.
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
            if (!$this->config->isEnabled() || !$this->config->isSyncOnUpdateEnabled()) {
                return;
            }

            $customerData = $observer->getData('customer');
            if (!$customerData instanceof Customer) {
                return;
            }
            $customerId = (int) $customerData->getId();
            if ($customerId <= 0 || isset(self::$processing[$customerId])) {
                return;
            }

            if (!$this->hasRelevantChange($customerData)) {
                return;
            }

            if (!$this->websiteScopeValidator->isWebsiteAllowed((int) $customerData->getWebsiteId())) {
                return;
            }

            self::$processing[$customerId] = true;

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
            $this->logger->error('CustomerUpdateObserver: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param Customer $customer
     * @return bool
     */
    private function hasRelevantChange(Customer $customer): bool
    {
        $storeId = (int) $customer->getStoreId();
        $watched = ['firstname', 'lastname', 'email'];

        $phoneAttributeCode = $this->config->getPhoneAttributeCode($storeId);
        if ($this->config->isSyncPhoneEnabled($storeId) && $phoneAttributeCode !== '') {
            $watched[] = $phoneAttributeCode;
        }

        $watched = array_merge($watched, array_keys($this->config->getContactFieldsMapping($storeId)));

        foreach (array_unique($watched) as $field) {
            if ($customer->dataHasChangedFor($field)) {
                return true;
            }
        }

        return false;
    }
}
