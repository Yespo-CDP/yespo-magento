<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Magento\Customer\Model\Customer;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Store view whose settings apply to a customer.
 */
class CustomerStoreResolver
{
    /**
     * @param StoreManagerInterface $storeManager
     * @param Config $config
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config
    ) {
    }

    /**
     * @param Customer $customer
     * @return int
     */
    public function resolve(Customer $customer): int
    {
        $storeId   = (int) $customer->getStoreId();
        $websiteId = (int) $customer->getWebsiteId();

        try {
            if ($storeId > 0) {
                $storeWebsiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
                if ($websiteId <= 0 || $storeWebsiteId === $websiteId) {
                    return $storeId;
                }
            }

            if ($websiteId <= 0) {
                $websiteId = (int) $this->config->getConnectedWebsiteIdRaw();
            }
            if ($websiteId <= 0) {
                return $storeId;
            }

            /** @var \Magento\Store\Model\Website $website */
            $website = $this->storeManager->getWebsite($websiteId);
            $defaultStoreId = (int) $website->getDefaultStore()->getId();

            return $defaultStoreId > 0 ? $defaultStoreId : $storeId;
        } catch (\Throwable) {
            return $storeId;
        }
    }
}
