<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

use Magento\Store\Model\StoreManagerInterface;

/**
 * Class WebsiteScopeValidator
 * @package Yespo\Cdp\Model
 */
class WebsiteScopeValidator
{
    /**
     * WebsiteScopeValidator constructor.
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager
    ) {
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
