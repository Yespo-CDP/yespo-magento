<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Class Config
 * @package Yespo\Cdp\Model
 */
class Config
{
    public const DISABLED_REASON_INVALID_KEY       = 'invalid_key';
    public const DISABLED_REASON_CONNECTION_FAILURE = 'connection_failure';

    private const XML_PATH_ENABLED                   = 'yespo_cdp/integration/enabled';
    private const XML_PATH_CONNECTED_WEBSITE_ID      = 'yespo_cdp/integration/connected_website_id';
    private const XML_PATH_API_KEY                   = 'yespo_cdp/integration/api_key';
    private const XML_PATH_ORG_ID                    = 'yespo_cdp/integration/org_id';
    private const XML_PATH_ORGANISATION_NAME         = 'yespo_cdp/integration/organisation_name';
    private const XML_PATH_DISABLED_REASON           = 'yespo_cdp/integration/disabled_reason';
    private const XML_PATH_BASE_URL                  = 'yespo_cdp_options/integration/base_url';
    private const XML_PATH_LOG_URL                   = 'yespo_cdp_options/integration/log_url';
    private const XML_PATH_DOMAIN_REGISTERED         = 'yespo_cdp/integration/domain_registered';
    private const XML_PATH_SITE_SCRIPT               = 'yespo_cdp/integration/site_script';
    private const XML_PATH_WEBPUSH_DOMAIN_REGISTERED = 'yespo_cdp/integration/webpush_domain_registered';
    private const XML_PATH_WEBPUSH_PAGE_SCRIPT       = 'yespo_cdp/integration/webpush_page_script';
    private const XML_PATH_WEBPUSH_SW_CONTENT        = 'yespo_cdp/integration/webpush_sw_content';
    private const XML_PATH_DEBUG_ENABLED             = 'yespo_cdp_options/advanced/debug_enabled';
    private const XML_PATH_HTTP_TIMEOUT              = 'yespo_cdp_options/advanced/http_timeout';
    private const XML_PATH_HTTP_CONNECT_TIMEOUT      = 'yespo_cdp_options/advanced/http_connect_timeout';
    private const XML_PATH_RATE_LIMIT_DEFAULT        = 'yespo_cdp_options/advanced/rate_limit_default';
    private const XML_PATH_RATE_LIMIT_EVENT_V3       = 'yespo_cdp_options/advanced/rate_limit_event_v3';
    private const XML_PATH_RATE_LIMIT_TRACKER        = 'yespo_cdp_options/advanced/rate_limit_tracker';
    private const XML_PATH_CONNECTION_FAILURE_THRESHOLD = 'yespo_cdp_options/advanced/connection_failure_threshold';
    private const XML_PATH_CONNECTION_FAILURE_COUNT     = 'yespo_cdp_options/advanced/connection_failure_count';
    private const XML_PATH_OPTIONS_CACHE_LIFETIME    = 'yespo_cdp_options/advanced/options_cache_lifetime';

    // PWA manifest (iOS/iPadOS Web Push)
    private const XML_PATH_PWA_MANIFEST_ENABLED = 'yespo_cdp_web/pwa/enabled';
    private const XML_PATH_PWA_APP_NAME         = 'yespo_cdp_web/pwa/app_name';
    private const XML_PATH_PWA_SHORT_NAME       = 'yespo_cdp_web/pwa/short_name';
    private const XML_PATH_PWA_THEME_COLOR      = 'yespo_cdp_web/pwa/theme_color';
    private const XML_PATH_PWA_BACKGROUND_COLOR = 'yespo_cdp_web/pwa/background_color';
    private const XML_PATH_PWA_ICON             = 'yespo_cdp_web/pwa/icon';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @return int|null
     */
    public function getConnectedWebsiteId(): ?int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_CONNECTED_WEBSITE_ID);
        return $value > 0 ? $value : null;
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getApiKey(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_API_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value ? $this->encryptor->decrypt((string) $value) : '';
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getOrgId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_ORG_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getOrganisationName(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_ORGANISATION_NAME,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getBaseUrl(?int $storeId = null): string
    {
        return rtrim(
            (string) $this->scopeConfig->getValue(
                self::XML_PATH_BASE_URL,
                ScopeInterface::SCOPE_STORE,
                $storeId
            ),
            '/'
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getLogUrl(?int $storeId = null): string
    {
        return rtrim(
            (string) $this->scopeConfig->getValue(
                self::XML_PATH_LOG_URL,
                ScopeInterface::SCOPE_STORE,
                $storeId
            ),
            '/'
        );
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isDomainRegistered(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_DOMAIN_REGISTERED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getSiteScript(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_SITE_SCRIPT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isWebPushDomainRegistered(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_WEBPUSH_DOMAIN_REGISTERED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getWebPushPageScript(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WEBPUSH_PAGE_SCRIPT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getWebPushSwContent(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WEBPUSH_SW_CONTENT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isDebugEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_DEBUG_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getHttpTimeout(?int $storeId = null): int
    {
        return (int) $this->scopeConfig->getValue(
            self::XML_PATH_HTTP_TIMEOUT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getHttpConnectTimeout(?int $storeId = null): int
    {
        return (int) $this->scopeConfig->getValue(
            self::XML_PATH_HTTP_CONNECT_TIMEOUT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getRateLimitDefault(?int $storeId = null): int
    {
        return (int) $this->scopeConfig->getValue(
            self::XML_PATH_RATE_LIMIT_DEFAULT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getRateLimitEventV3(?int $storeId = null): int
    {
        return (int) $this->scopeConfig->getValue(
            self::XML_PATH_RATE_LIMIT_EVENT_V3,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getRateLimitTracker(?int $storeId = null): int
    {
        return (int) $this->scopeConfig->getValue(
            self::XML_PATH_RATE_LIMIT_TRACKER,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @return int
     */
    public function getConnectionFailureThreshold(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_CONNECTION_FAILURE_THRESHOLD);
        return $value > 0 ? $value : 5;
    }

    /**
     * @return int
     */
    public function getConnectionFailureCount(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_CONNECTION_FAILURE_COUNT);
    }

    /**
     * @return string
     */
    public function getDisabledReason(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_DISABLED_REASON);
    }

    /**
     * @return int
     */
    public function getOptionsCacheLifetime(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_OPTIONS_CACHE_LIFETIME);
        return $value > 0 ? $value : 3600;
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isPwaManifestEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_PWA_MANIFEST_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getPwaAppName(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_PWA_APP_NAME,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getPwaShortName(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_PWA_SHORT_NAME,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getPwaThemeColor(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_PWA_THEME_COLOR,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getPwaBackgroundColor(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_PWA_BACKGROUND_COLOR,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getPwaIcon(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_PWA_ICON,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

}
