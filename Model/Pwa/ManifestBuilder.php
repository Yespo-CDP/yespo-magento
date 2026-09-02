<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Pwa;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class ManifestBuilder
 * @package Yespo\Cdp\Model\Pwa
 */
class ManifestBuilder
{
    private const XML_PATH_STORE_NAME = 'general/store_information/name';
    private const MEDIA_PATH = 'yespo_cdp/pwa/';

    /**
     * ManifestBuilder constructor.
     * @param Config $config
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws NoSuchEntityException
     */
    public function build(): array
    {
        /** @var Store $store */
        $store     = $this->storeManager->getStore();
        $storeId   = (int) $store->getId();
        $appName   = trim($this->config->getPwaAppName($storeId)) ?: $this->resolveStoreName($storeId);
        $shortName = trim($this->config->getPwaShortName($storeId)) ?: mb_substr($appName, 0, 12);

        $manifest = [
            'name'             => $appName,
            'short_name'       => $shortName,
            'start_url'        => $store->getBaseUrl(),
            'scope'            => $store->getBaseUrl(),
            'display'          => 'standalone',
            'background_color' => $this->config->getPwaBackgroundColor($storeId) ?: '#ffffff',
            'theme_color'      => $this->config->getPwaThemeColor($storeId) ?: '#ffffff',
        ];

        $iconUrl = $this->resolveIconUrl($store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), $storeId);
        if ($iconUrl !== null) {
            $manifest['icons'] = [
                ['src' => $iconUrl, 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => $iconUrl, 'sizes' => '512x512', 'type' => 'image/png'],
            ];
        }

        return $manifest;
    }

    /**
     * @param int $storeId
     * @return string
     */
    private function resolveStoreName(int $storeId): string
    {
        $name = (string) $this->scopeConfig->getValue(self::XML_PATH_STORE_NAME, 'store', $storeId);
        if ($name !== '') {
            return $name;
        }

        try {
            return (string) $this->storeManager->getStore($storeId)->getName();
        } catch (NoSuchEntityException) {
            return 'Online Store';
        }
    }

    /**
     * @param string $mediaBaseUrl
     * @param int $storeId
     * @return string|null
     */
    private function resolveIconUrl(string $mediaBaseUrl, int $storeId): ?string
    {
        $icon = $this->config->getPwaIcon($storeId);
        if ($icon === '') {
            return null;
        }

        return rtrim($mediaBaseUrl, '/') . '/' . self::MEDIA_PATH . ltrim($icon, '/');
    }
}
