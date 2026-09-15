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
use Magento\Customer\Model\Address;
use Magento\Customer\Model\CustomerFactory;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Class CustomerAddressUpdateObserver
 * @package Yespo\Cdp\Observer
 */
class CustomerAddressUpdateObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.contact.sync';

    /** @var string[] */
    private const WATCHED_ADDRESS_FIELDS = ['street', 'city', 'region', 'postcode', 'country_id'];

    /**
     * CustomerAddressUpdateObserver constructor.
     * @param Config $config
     * @param Publisher $publisher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param CustomerFactory $customerFactory
     * @param PendingResyncTracker $pendingResyncTracker
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly CustomerFactory $customerFactory,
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

            $address = $observer->getData('customer_address');
            if (!$address instanceof Address) {
                return;
            }

            $customerId = (int) $address->getCustomerId();
            if ($customerId <= 0) {
                return;
            }

            if (!$this->hasRelevantChange($address)) {
                return;
            }

            $customer = $this->customerFactory->create()->load($customerId);
            if (!$customer->getId()) {
                return;
            }
            if (!$this->websiteScopeValidator->isWebsiteAllowed((int) $customer->getWebsiteId())) {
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
                'storeId'     => (int) $customer->getStoreId(),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerAddressUpdateObserver: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param Address $address
     * @return bool
     */
    private function hasRelevantChange(Address $address): bool
    {
        if ($this->config->isSyncAddressEnabled()) {
            foreach (self::WATCHED_ADDRESS_FIELDS as $field) {
                if ($address->dataHasChangedFor($field)) {
                    return true;
                }
            }
        }

        if ($this->config->isSyncPhoneEnabled()
            && $this->config->getPhoneAttributeCode() === ''
            && $address->dataHasChangedFor('telephone')
        ) {
            return true;
        }

        return false;
    }
}
