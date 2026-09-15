<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\SerializerInterface;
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
    private const XML_PATH_DOMAIN_STATUS_MISS_THRESHOLD = 'yespo_cdp_options/advanced/domain_status_miss_threshold';
    private const XML_PATH_DOMAIN_REGISTERED_MISS_COUNT = 'yespo_cdp_options/advanced/domain_registered_miss_count';
    private const XML_PATH_WEBPUSH_DOMAIN_REGISTERED_MISS_COUNT = 'yespo_cdp_options/advanced/webpush_domain_registered_miss_count';
    private const XML_PATH_OPTIONS_CACHE_LIFETIME    = 'yespo_cdp_options/contacts_advanced/options_cache_lifetime';

    // PWA manifest (iOS/iPadOS Web Push)
    private const XML_PATH_PWA_MANIFEST_ENABLED = 'yespo_cdp_web/pwa/enabled';
    private const XML_PATH_PWA_APP_NAME         = 'yespo_cdp_web/pwa/app_name';
    private const XML_PATH_PWA_SHORT_NAME       = 'yespo_cdp_web/pwa/short_name';
    private const XML_PATH_PWA_THEME_COLOR      = 'yespo_cdp_web/pwa/theme_color';
    private const XML_PATH_PWA_BACKGROUND_COLOR = 'yespo_cdp_web/pwa/background_color';
    private const XML_PATH_PWA_ICON             = 'yespo_cdp_web/pwa/icon';

    // Contact Sync
    private const XML_PATH_CONTACTS_SYNC_PHONE_ENABLED = 'yespo_cdp_contacts/sync/sync_phone_enabled';
    private const XML_PATH_CONTACTS_PHONE_ATTRIBUTE    = 'yespo_cdp_contacts/sync/phone_attribute_code';
    private const XML_PATH_CONTACTS_DEFAULT_CALLING_CODE = 'yespo_cdp_contacts/sync/default_calling_code';
    private const XML_PATH_CONTACTS_SYNC_ADDRESS_ENABLED = 'yespo_cdp_contacts/sync/sync_address_enabled';
    private const XML_PATH_CONTACTS_ADDRESS_TYPE       = 'yespo_cdp_contacts/sync/address_type';
    private const XML_PATH_CONTACTS_SYNC_ON_UPDATE     = 'yespo_cdp_contacts/sync/sync_on_update';
    private const XML_PATH_CONTACTS_DELETE_MODE        = 'yespo_cdp_contacts/sync/contact_delete_mode';
    private const XML_PATH_CONTACTS_EVENT_KEY_NEW      = 'yespo_cdp_contacts/sync/event_key_for_new_contacts';
    private const XML_PATH_CONTACTS_FIELDS_MAPPING     = 'yespo_cdp_contacts/sync/contact_fields_mapping';
    private const XML_PATH_CONTACTS_GROUP_NAMES        = 'yespo_cdp_contacts/sync/subscription_group_names';
    private const XML_PATH_CONTACTS_BULK_BATCH_SIZE    = 'yespo_cdp_options/contacts_advanced/bulk_batch_size';
    private const XML_PATH_CONTACTS_RETRY_MAX_ATTEMPTS = 'yespo_cdp_options/contacts_advanced/contact_retry_max_attempts';
    private const XML_PATH_CONTACTS_RETRY_INTERVAL     = 'yespo_cdp_options/contacts_advanced/contact_retry_interval_minutes';
    private const XML_PATH_CONTACTS_BULK_SESSION_TTL_HOURS
        = 'yespo_cdp_options/contacts_advanced/bulk_session_ttl_hours';
    private const XML_PATH_CONTACTS_DELETE_ERASE_RATE_LIMIT
        = 'yespo_cdp_options/contacts_advanced/contact_delete_erase_rate_limit';
    // Data sync (historical import) state - persisted so it survives a page reload/consumer restart
    private const XML_PATH_DATA_SYNC_ENABLED           = 'yespo_cdp_contacts/sync/data_sync_enabled';
    private const XML_PATH_DATA_SYNC_STATE             = 'yespo_cdp_contacts/sync/data_sync_state';
    private const XML_PATH_CONTACTS_ROW_STATE          = 'yespo_cdp_contacts/sync/contacts_row_state';
    private const XML_PATH_CONTACTS_TOTAL              = 'yespo_cdp_contacts/sync/contacts_total';
    private const XML_PATH_CONTACTS_SYNCHRONIZED       = 'yespo_cdp_contacts/sync/contacts_synchronized';
    private const XML_PATH_CONTACTS_SUCCESS            = 'yespo_cdp_contacts/sync/contacts_success';
    private const XML_PATH_CONTACTS_FAILED             = 'yespo_cdp_contacts/sync/contacts_failed';
    private const XML_PATH_CONTACTS_NEXT_BATCH         = 'yespo_cdp_contacts/sync/contacts_next_batch';
    private const XML_PATH_CONTACTS_IMPORT_COMPLETE    = 'yespo_cdp_contacts/sync/contacts_import_complete';
    private const XML_PATH_CONTACTS_ERROR_TYPE         = 'yespo_cdp_contacts/sync/contacts_error_type';
    private const XML_PATH_CONTACTS_ALL_BATCHES_DISPATCHED = 'yespo_cdp_contacts/sync/contacts_all_batches_dispatched';
    private const XML_PATH_DATA_SYNC_RUN_ID            = 'yespo_cdp_contacts/sync/data_sync_run_id';
    private const XML_PATH_LAST_BULK_SESSION_ID        = 'yespo_cdp_contacts/sync/last_bulk_session_id';
    private const XML_PATH_LAST_BULK_STATUS            = 'yespo_cdp_contacts/sync/last_bulk_status';

    /**
     * {@see self::getContactDeleteMode()} values.
     */
    public const CONTACT_DELETE_MODE_MANUAL = '1';
    public const CONTACT_DELETE_MODE_GDPR   = '2';

    /**
     * {@see self::getAddressType()} values.
     */
    public const ADDRESS_TYPE_BILLING  = 'billing';
    public const ADDRESS_TYPE_SHIPPING = 'shipping';

    /**
     * {@see self::getDataSyncState()}/{@see self::getContactsRowState()} values.
     */
    public const DATA_SYNC_STATE_DEFAULT = 'default';
    public const DATA_SYNC_STATE_LOADING = 'loading';
    public const DATA_SYNC_STATE_SUCCESS = 'success';
    public const DATA_SYNC_STATE_ERROR   = 'error';

    /**
     * {@see self::getContactsErrorType()} values.
     */
    public const CONTACTS_ERROR_TYPE_NONE        = '';
    public const CONTACTS_ERROR_TYPE_BATCH       = 'batch_error';
    public const CONTACTS_ERROR_TYPE_HTTP_400    = 'http_400';
    public const CONTACTS_ERROR_TYPE_INVALID_KEY = 'invalid_key';

    /**
     * {@see self::getLastBulkStatus()} values.
     */
    public const BULK_SYNC_STATUS_RUNNING   = 'running';
    public const BULK_SYNC_STATUS_COMPLETED = 'completed';
    public const BULK_SYNC_STATUS_FAILED    = 'failed';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param ResourceConnection $resourceConnection
     * @param SerializerInterface $serializer
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly ResourceConnection $resourceConnection,
        private readonly SerializerInterface $serializer
    ) {
    }

    /**
     * @param string $path
     * @return string
     */
    private function getRawSyncValue(string $path): string
    {
        $connection = $this->resourceConnection->getConnection();
        return (string) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('core_config_data'), 'value')
                ->where('path = ?', $path)
                ->where('scope = ?', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
                ->where('scope_id = ?', 0)
        );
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
     * @return int
     */
    public function getDomainStatusMissThreshold(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_DOMAIN_STATUS_MISS_THRESHOLD);
        return $value > 0 ? $value : 3;
    }

    /**
     * @return int
     */
    public function getDomainRegisteredMissCount(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_DOMAIN_REGISTERED_MISS_COUNT);
    }

    /**
     * @return int
     */
    public function getWebPushDomainRegisteredMissCount(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_WEBPUSH_DOMAIN_REGISTERED_MISS_COUNT);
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

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isSyncPhoneEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CONTACTS_SYNC_PHONE_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getPhoneAttributeCode(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_PHONE_ATTRIBUTE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getDefaultCallingCode(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_DEFAULT_CALLING_CODE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isSyncAddressEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CONTACTS_SYNC_ADDRESS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string one of {@see self::ADDRESS_TYPE_BILLING} / {@see self::ADDRESS_TYPE_SHIPPING};
     */
    public function getAddressType(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_ADDRESS_TYPE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value !== '' ? $value : self::ADDRESS_TYPE_BILLING;
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isSyncOnUpdateEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CONTACTS_SYNC_ON_UPDATE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return string one of {@see self::CONTACT_DELETE_MODE_MANUAL} / {@see self::CONTACT_DELETE_MODE_GDPR};
     */
    public function getContactDeleteMode(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_DELETE_MODE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value !== '' ? $value : self::CONTACT_DELETE_MODE_GDPR;
    }

    /**
     * @param int|null $storeId
     * @return string
     */
    public function getEventKeyForNewContacts(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_EVENT_KEY_NEW,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param int|null $storeId
     * @return array<string, int>
     */
    public function getContactFieldsMapping(?int $storeId = null): array
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_FIELDS_MAPPING,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if (!is_string($value) || $value === '') {
            return [];
        }

        try {
            $decoded = $this->serializer->unserialize($value);
        } catch (\InvalidArgumentException) {
            return [];
        }
        if (!is_array($decoded)) {
            return [];
        }

        $mapping = [];
        foreach ($decoded as $row) {
            $attribute = (string) ($row['attribute_code'] ?? '');
            $fieldId   = (string) ($row['esputnik_field_id'] ?? '');
            if ($attribute !== '' && $fieldId !== '' && is_numeric($fieldId) && (int) $fieldId > 0) {
                $mapping[$attribute] = (int) $fieldId;
            }
        }
        return $mapping;
    }

    /**
     * {@see self::getContactFieldsMapping()}
     *
     * @param int|null $storeId
     * @return int[]
     */
    public function getCustomFieldIds(?int $storeId = null): array
    {
        return array_values(array_unique($this->getContactFieldsMapping($storeId)));
    }

    /**
     * @param int|null $storeId
     * @return string[]
     */
    public function getSubscriptionGroupNames(?int $storeId = null): array
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_GROUP_NAMES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($value === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getContactsBulkBatchSize(?int $storeId = null): int
    {
        $value = (int) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_BULK_BATCH_SIZE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value > 0 ? min($value, 2000) : 2000;
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getContactRetryMaxAttempts(?int $storeId = null): int
    {
        $value = (int) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_RETRY_MAX_ATTEMPTS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value > 0 ? $value : 5;
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getContactRetryIntervalMinutes(?int $storeId = null): int
    {
        $value = (int) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_RETRY_INTERVAL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value > 0 ? $value : 2;
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getBulkSessionTtlHours(?int $storeId = null): int
    {
        $value = (int) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_BULK_SESSION_TTL_HOURS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value > 0 ? $value : 48;
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getContactDeleteEraseRateLimit(?int $storeId = null): int
    {
        $value = (int) $this->scopeConfig->getValue(
            self::XML_PATH_CONTACTS_DELETE_ERASE_RATE_LIMIT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value > 0 ? $value : 13;
    }

    /**
     * @return bool
     */
    public function isDataSyncEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_DATA_SYNC_ENABLED);
    }

    /**
     * Same as {@see self::isDataSyncEnabled()} but read straight from the DB, so a long-running
     * queue consumer (systemd or cron_consumers_runner on a stock env.php) sees a Disable
     * immediately instead of serving a stale cached scopeConfig value.
     *
     * @return bool
     */
    public function isDataSyncEnabledRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_DATA_SYNC_ENABLED) === '1';
    }

    /**
     * @return string one of {@see self::DATA_SYNC_STATE_DEFAULT}/_LOADING/_SUCCESS/_ERROR
     */
    public function getDataSyncState(): string
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_DATA_SYNC_STATE);
        return $value !== '' ? $value : self::DATA_SYNC_STATE_DEFAULT;
    }

    /**
     * @return string one of {@see self::DATA_SYNC_STATE_DEFAULT}/_LOADING/_SUCCESS/_ERROR
     */
    public function getContactsRowState(): string
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_CONTACTS_ROW_STATE);
        return $value !== '' ? $value : self::DATA_SYNC_STATE_DEFAULT;
    }

    /**
     * @return int
     */
    public function getContactsTotal(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_CONTACTS_TOTAL);
    }

    /**
     * @return int
     */
    public function getContactsSynchronized(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_SYNCHRONIZED);
    }

    /**
     * @return int
     */
    public function getContactsSuccess(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_SUCCESS);
    }

    /**
     * @return int
     */
    public function getContactsFailed(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_FAILED);
    }

    /**
     * @return int
     */
    public function getContactsNextBatch(): int
    {
        $value = (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_NEXT_BATCH);
        return $value > 0 ? $value : 1;
    }

    /**
     * @return bool
     */
    public function isContactsImportComplete(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_CONTACTS_IMPORT_COMPLETE);
    }

    /**
     * @return string one of {@see self::CONTACTS_ERROR_TYPE_NONE}/_BATCH/_HTTP_400/_INVALID_KEY
     */
    public function getContactsErrorType(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_CONTACTS_ERROR_TYPE);
    }

    /**
     * @return bool
     */
    public function isContactsAllBatchesDispatched(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_CONTACTS_ALL_BATCHES_DISPATCHED) === '1';
    }

    /**
     * Current historical-export run id. Bumped on every Enable/Disable/Try again so a batch
     * still queued under a previous id can self-terminate instead of chaining a duplicate import.
     *
     * Read straight from the DB (not scopeConfig) so a long-running queue consumer never serves
     * a stale value.
     *
     * @return int
     */
    public function getDataSyncRunId(): int
    {
        return max(1, (int) $this->getRawSyncValue(self::XML_PATH_DATA_SYNC_RUN_ID));
    }

    /**
     * Yespo asyncSessionId of the last `bin/magento yespo:sync:customers` bulk-import page.
     *
     * @return string
     */
    public function getLastBulkSessionId(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_LAST_BULK_SESSION_ID);
    }

    /**
     * @return string one of {@see self::BULK_SYNC_STATUS_RUNNING}/_COMPLETED/_FAILED, or '' if never run
     */
    public function getLastBulkStatus(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_LAST_BULK_STATUS);
    }
}
