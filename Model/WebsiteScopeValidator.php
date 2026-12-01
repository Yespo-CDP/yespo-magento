<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

use Magento\Store\Model\StoreManagerInterface;

/**
 * Checks whether a website is the one connected to Yespo.
 */
class WebsiteScopeValidator
{
    /**
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param int $customerWebsiteId
     * @return bool
     */
    public function isCustomerWebsiteAllowed(int $customerWebsiteId): bool
    {
        return $this->config->areCustomersSharedAcrossWebsites() || $this->isWebsiteAllowed($customerWebsiteId);
    }

    /**
     * @param int $websiteId
     * @return bool
     */
    public function isWebsiteAllowed(int $websiteId): bool
    {
        try {
            $websiteCount = count($this->storeManager->getWebsites());
        } catch (\Throwable) {
            return true;
        }
        if ($websiteCount <= 1) {
            return true;
        }

        return $websiteId === $this->config->getConnectedWebsiteId();
    }

    /**
     * @return bool
     */
    public function isCurrentStoreAllowed(): bool
    {
        try {
            return $this->isWebsiteAllowed((int) $this->storeManager->getStore()->getWebsiteId());
        } catch (\Throwable) {
            return true;
        }
    }
}
