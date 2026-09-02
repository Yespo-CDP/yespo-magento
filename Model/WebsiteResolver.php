<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

use Magento\Store\Model\StoreManagerInterface;

/**
 * Class WebsiteResolver
 * @package Yespo\Cdp\Model
 */
class WebsiteResolver
{
    /**
     * WebsiteResolver constructor.
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param int $websiteId
     * @return string
     */
    public function getWebsiteName(int $websiteId): string
    {
        try {
            return (string) $this->storeManager->getWebsite($websiteId)->getName();
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param int $websiteId
     * @return string
     */
    public function getDomain(int $websiteId): string
    {
        try {
            /** @var \Magento\Store\Model\Website $website */
            $website = $this->storeManager->getWebsite($websiteId);
            $store   = $website->getDefaultStore();

            return (string) parse_url((string) $store->getBaseUrl(), PHP_URL_HOST);
        } catch (\Throwable) {
            return '';
        }
    }
}
