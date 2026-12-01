<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Resolves the name and domain of a website.
 */
class WebsiteResolver
{
    /**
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
    public function getSecureBaseUrl(int $websiteId): string
    {
        try {
            /** @var \Magento\Store\Model\Website $website */
            $website = $this->storeManager->getWebsite($websiteId);
            // website without a store view throws here
            return (string) $website->getDefaultStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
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
        return (string) parse_url($this->getSecureBaseUrl($websiteId), PHP_URL_HOST);
    }

    /**
     * @param int $websiteId
     * @return string
     */
    public function getBasePath(int $websiteId): string
    {
        $path = trim((string) parse_url($this->getSecureBaseUrl($websiteId), PHP_URL_PATH), '/');

        return $path === '' ? '/' : '/' . $path . '/';
    }
}
