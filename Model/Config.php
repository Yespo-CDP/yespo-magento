<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Reads the Yespo CDP module configuration.
 */
class Config
{
    public const DISABLED_REASON_INVALID_KEY       = 'invalid_key';
    public const DISABLED_REASON_CONNECTION_FAILURE = 'connection_failure';

    private const XML_PATH_ENABLED                   = 'yespo_cdp/integration/enabled';
    private const XML_PATH_CONNECTED_WEBSITE_ID      = 'yespo_cdp/integration/connected_website_id';
    private const XML_PATH_CONNECTION_ID             = 'yespo_cdp/integration/connection_id';
    private const XML_PATH_DISCONNECT_FAILED         = 'yespo_cdp/integration/disconnect_failed';
    private const XML_PATH_API_KEY                   = 'yespo_cdp/integration/api_key';
    private const XML_PATH_ORG_ID                    = 'yespo_cdp/integration/org_id';
    private const XML_PATH_ORGANISATION_NAME         = 'yespo_cdp/integration/organisation_name';
    private const XML_PATH_DISABLED_REASON           = 'yespo_cdp/integration/disabled_reason';
    private const XML_PATH_BASE_URL                  = 'yespo_cdp_options/integration/base_url';
    private const XML_PATH_TRACKER_URL               = 'yespo_cdp_options/integration/tracker_url';
    private const XML_PATH_LOG_URL                   = 'yespo_cdp_options/integration/log_url';
    private const XML_PATH_DOMAIN_REGISTERED         = 'yespo_cdp/integration/domain_registered';
    private const XML_PATH_SITE_ID                   = 'yespo_cdp/integration/site_id';
    private const XML_PATH_SITE_SCRIPT               = 'yespo_cdp/integration/site_script';
    private const XML_PATH_WEBPUSH_DOMAIN_REGISTERED = 'yespo_cdp/integration/webpush_domain_registered';
    private const XML_PATH_WEBPUSH_DOMAIN_CREATED    = 'yespo_cdp/integration/webpush_domain_created';
    private const XML_PATH_WEBPUSH_PAGE_SCRIPT       = 'yespo_cdp/integration/webpush_page_script';
    private const XML_PATH_WEBPUSH_SW_CONTENT        = 'yespo_cdp/integration/webpush_sw_content';
    private const XML_PATH_DEBUG_ENABLED             = 'yespo_cdp_options/advanced/debug_enabled';
    private const XML_PATH_AUTO_CLEAN_CONFIG_CACHE   = 'yespo_cdp_options/advanced/auto_clean_config_cache';
    private const XML_PATH_HTTP_TIMEOUT              = 'yespo_cdp_options/advanced/http_timeout';
    private const XML_PATH_HTTP_TIMEOUT_WEB_PUSH     = 'yespo_cdp_options/advanced/http_timeout_web_push';
    private const XML_PATH_HTTP_TIMEOUT_BULK         = 'yespo_cdp_options/advanced/http_timeout_bulk';
    private const XML_PATH_HTTP_CONNECT_TIMEOUT      = 'yespo_cdp_options/advanced/http_connect_timeout';
    private const XML_PATH_RATE_LIMIT_DEFAULT        = 'yespo_cdp_options/advanced/rate_limit_default';
    private const XML_PATH_RATE_LIMIT_EVENT_V3       = 'yespo_cdp_options/advanced/rate_limit_event_v3';
    private const XML_PATH_RATE_LIMIT_TRACKER        = 'yespo_cdp_options/advanced/rate_limit_tracker';
    private const XML_PATH_CONNECTION_FAILURE_THRESHOLD = 'yespo_cdp_options/advanced/connection_failure_threshold';
    private const XML_PATH_CONNECTION_FAILURE_COUNT     = 'yespo_cdp_options/advanced/connection_failure_count';
    private const XML_PATH_CONNECTION_FAILURE_SINCE     = 'yespo_cdp_options/advanced/connection_failure_since';
    private const XML_PATH_DOMAIN_STATUS_MISS_THRESHOLD = 'yespo_cdp_options/advanced/domain_status_miss_threshold';
    private const XML_PATH_DOMAIN_REGISTERED_MISS_COUNT = 'yespo_cdp_options/advanced/domain_registered_miss_count';
    private const XML_PATH_WEBPUSH_DOMAIN_REGISTERED_MISS_COUNT = 'yespo_cdp_options/advanced/webpush_domain_registered_miss_count';
    private const XML_PATH_QUEUE_BACKLOG_THRESHOLD       = 'yespo_cdp_options/advanced/queue_backlog_threshold';
    private const XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE  = 'yespo_cdp_options/advanced/queue_backlog_detected_queue';
    private const XML_PATH_STUCK_MESSAGE_THRESHOLD_MINUTES
        = 'yespo_cdp_options/advanced/stuck_message_threshold_minutes';
    private const XML_PATH_AMQP_NO_CONSUMER_THRESHOLD_MINUTES
        = 'yespo_cdp_options/advanced/amqp_no_consumer_threshold_minutes';
    private const XML_PATH_TRACKED_ORDER_RETENTION_DAYS
        = 'yespo_cdp_options/advanced/tracked_order_retention_days';
    private const XML_PATH_PENDING_RESYNC_BATCH_SIZE
        = 'yespo_cdp_options/advanced/pending_resync_batch_size';
    private const XML_PATH_AMQP_NO_CONSUMER_SINCE_QUEUE
        = 'yespo_cdp_options/advanced/amqp_no_consumer_since_queue';
    private const XML_PATH_AMQP_NO_CONSUMER_SINCE
        = 'yespo_cdp_options/advanced/amqp_no_consumer_since';
    private const XML_PATH_AMQP_NO_CONSUMER_DETECTED_QUEUE
        = 'yespo_cdp_options/advanced/amqp_no_consumer_detected_queue';
    private const XML_PATH_AMQP_BACKLOG_DETECTED_QUEUE
        = 'yespo_cdp_options/advanced/amqp_backlog_detected_queue';
    private const XML_PATH_OPTIONS_CACHE_LIFETIME    = 'yespo_cdp_options/contacts_advanced/options_cache_lifetime';

    private const XML_PATH_WEB_TRACKING_ENABLED             = 'yespo_cdp_web/events/enabled';
    private const XML_PATH_WEB_TRACKING_CUSTOMER_DATA       = 'yespo_cdp_web/events/customer_data_enabled';
    private const XML_PATH_WEB_TRACKING_CUSTOMER_DATA_LEAD_MS = 'yespo_cdp_web/events/customer_data_lead_ms';
    private const XML_PATH_WEB_TRACKING_STATUS_CART         = 'yespo_cdp_web/events/status_cart_enabled';
    private const XML_PATH_WEB_TRACKING_PURCHASED_ITEMS     = 'yespo_cdp_web/events/purchased_items_enabled';
    private const XML_PATH_WEB_TRACKING_CATEGORY_PAGE       = 'yespo_cdp_web/events/category_page_enabled';
    private const XML_PATH_WEB_TRACKING_SEARCH_REQUEST      = 'yespo_cdp_web/events/search_request_enabled';
    private const XML_PATH_WEB_TRACKING_ADD_TO_WISHLIST     = 'yespo_cdp_web/events/add_to_wishlist_enabled';

    private const XML_PATH_CONTACTS_SYNC_PHONE_ENABLED = 'yespo_cdp_contacts/sync/sync_phone_enabled';
    private const XML_PATH_CONTACTS_PHONE_ATTRIBUTE    = 'yespo_cdp_contacts/sync/phone_attribute_code';
    private const XML_PATH_CONTACTS_SYNC_ADDRESS_ENABLED = 'yespo_cdp_contacts/sync/sync_address_enabled';
    private const XML_PATH_CONTACTS_SYNC_ON_UPDATE     = 'yespo_cdp_contacts/sync/sync_on_update';
    private const XML_PATH_CONTACTS_DELETE_MODE        = 'yespo_cdp_contacts/sync/contact_delete_mode';
    private const XML_PATH_CONTACTS_EVENT_KEY_NEW      = 'yespo_cdp_contacts/sync/event_key_for_new_contacts';
    private const XML_PATH_CONTACTS_FIELDS_MAPPING     = 'yespo_cdp_contacts/sync/contact_fields_mapping';
    private const XML_PATH_CONTACTS_GROUP_NAMES        = 'yespo_cdp_contacts/sync/subscription_group_names';
    private const XML_PATH_CONTACTS_BULK_BATCH_SIZE    = 'yespo_cdp_options/contacts_advanced/bulk_batch_size';
    private const XML_PATH_CONTACTS_RETRY_MAX_ATTEMPTS = 'yespo_cdp_options/contacts_advanced/contact_retry_max_attempts';
    private const XML_PATH_SYNC_RETRY_MAX_ATTEMPTS      = 'yespo_cdp_options/sync_advanced/retry_max_attempts';
    private const XML_PATH_SYNC_BULK_RETRY_SCHEDULE     = 'yespo_cdp_options/sync_advanced/bulk_retry_schedule';
    private const XML_PATH_SYNC_REALTIME_RETRY_SCHEDULE = 'yespo_cdp_options/sync_advanced/realtime_retry_schedule';
    private const XML_PATH_CONTACTS_BULK_SESSION_TTL_HOURS
        = 'yespo_cdp_options/contacts_advanced/bulk_session_ttl_hours';
    private const XML_PATH_CONTACTS_DELETE_ERASE_RATE_LIMIT
        = 'yespo_cdp_options/contacts_advanced/contact_delete_erase_rate_limit';
    private const XML_PATH_DATA_SYNC_ENABLED           = 'yespo_cdp_contacts/sync/data_sync_enabled';
    private const XML_PATH_DATA_SYNC_EVER_STARTED      = 'yespo_cdp_contacts/sync/data_sync_ever_started';
    private const XML_PATH_DATA_SYNC_STATE             = 'yespo_cdp_contacts/sync/data_sync_state';
    private const XML_PATH_CONTACTS_ROW_STATE          = 'yespo_cdp_contacts/sync/contacts_row_state';
    private const XML_PATH_CONTACTS_TOTAL              = 'yespo_cdp_contacts/sync/contacts_total';
    private const XML_PATH_CONTACTS_SYNCHRONIZED       = 'yespo_cdp_contacts/sync/contacts_synchronized';
    private const XML_PATH_CONTACTS_SUCCESS            = 'yespo_cdp_contacts/sync/contacts_success';
    private const XML_PATH_CONTACTS_FAILED             = 'yespo_cdp_contacts/sync/contacts_failed';
    private const XML_PATH_CONTACTS_NEXT_BATCH         = 'yespo_cdp_contacts/sync/contacts_next_batch';
    private const XML_PATH_CONTACTS_LAST_ID            = 'yespo_cdp_contacts/sync/contacts_last_id';
    private const XML_PATH_CONTACTS_IMPORT_COMPLETE    = 'yespo_cdp_contacts/sync/contacts_import_complete';
    private const XML_PATH_CONTACTS_ERROR_TYPE         = 'yespo_cdp_contacts/sync/contacts_error_type';
    private const XML_PATH_CONTACTS_ALL_BATCHES_DISPATCHED = 'yespo_cdp_contacts/sync/contacts_all_batches_dispatched';
    private const XML_PATH_DATA_SYNC_RUN_ID            = 'yespo_cdp_contacts/sync/data_sync_run_id';
    private const XML_PATH_LAST_BULK_SESSION_ID        = 'yespo_cdp_contacts/sync/last_bulk_session_id';
    private const XML_PATH_LAST_BULK_STATUS            = 'yespo_cdp_contacts/sync/last_bulk_status';

    private const XML_PATH_ORDER_STATUS_MAPPING        = 'yespo_cdp_orders/sync/order_status_mapping';
    private const XML_PATH_ORDERS_BULK_BATCH_SIZE       = 'yespo_cdp_options/orders_advanced/bulk_batch_size';

    private const XML_PATH_CONTACTS_RUN_BATCH_SIZE     = 'yespo_cdp_contacts/sync/contacts_run_batch_size';
    private const XML_PATH_ORDERS_RUN_BATCH_SIZE       = 'yespo_cdp_contacts/sync/orders_run_batch_size';

    private const XML_PATH_ORDERS_ROW_STATE            = 'yespo_cdp_contacts/sync/orders_row_state';
    private const XML_PATH_ORDERS_TOTAL                = 'yespo_cdp_contacts/sync/orders_total';
    private const XML_PATH_ORDERS_SYNCHRONIZED         = 'yespo_cdp_contacts/sync/orders_synchronized';
    private const XML_PATH_ORDERS_SUCCESS              = 'yespo_cdp_contacts/sync/orders_success';
    private const XML_PATH_ORDERS_FAILED               = 'yespo_cdp_contacts/sync/orders_failed';
    private const XML_PATH_ORDERS_NEXT_BATCH           = 'yespo_cdp_contacts/sync/orders_next_batch';
    private const XML_PATH_ORDERS_LAST_ID              = 'yespo_cdp_contacts/sync/orders_last_id';
    private const XML_PATH_ORDERS_IMPORT_COMPLETE      = 'yespo_cdp_contacts/sync/orders_import_complete';
    private const XML_PATH_ORDERS_ERROR_TYPE           = 'yespo_cdp_contacts/sync/orders_error_type';
    private const XML_PATH_CUSTOMER_ACCOUNT_SHARE      = 'customer/account_share/scope';

    private const CUSTOMER_ACCOUNT_SHARE_GLOBAL = '0';

    /**
     * {@see self::getContactDeleteMode()} values.
     */
    public const CONTACT_DELETE_MODE_MANUAL = '1';
    public const CONTACT_DELETE_MODE_GDPR   = '2';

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
     * {@see self::getOrderStatusMapping()}.
     */
    public const ORDER_STATUS_INITIALIZED           = 'INITIALIZED';
    public const ORDER_STATUS_IN_PROGRESS           = 'IN_PROGRESS';
    public const ORDER_STATUS_DELIVERED             = 'DELIVERED';
    public const ORDER_STATUS_CANCELLED             = 'CANCELLED';
    private const ORDER_STATUSES                    = [
        self::ORDER_STATUS_INITIALIZED,
        self::ORDER_STATUS_IN_PROGRESS,
        self::ORDER_STATUS_DELIVERED,
        self::ORDER_STATUS_CANCELLED,
    ];

    private const DEFAULT_ORDER_STATUS_MAPPING = [
        'pending'         => self::ORDER_STATUS_INITIALIZED,
        'pending_payment' => self::ORDER_STATUS_INITIALIZED,
        'holded'          => self::ORDER_STATUS_INITIALIZED,
        'payment_review'  => self::ORDER_STATUS_INITIALIZED,
        'processing'      => self::ORDER_STATUS_IN_PROGRESS,
        'complete'        => self::ORDER_STATUS_DELIVERED,
        'closed'          => self::ORDER_STATUS_DELIVERED,
        'canceled'        => self::ORDER_STATUS_CANCELLED,
        'fraud'           => self::ORDER_STATUS_CANCELLED,
    ];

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
     * @return bool
     */
    public function areCustomersSharedAcrossWebsites(): bool
    {
        if ((string) $this->scopeConfig->getValue(self::XML_PATH_CUSTOMER_ACCOUNT_SHARE)
            !== self::CUSTOMER_ACCOUNT_SHARE_GLOBAL
        ) {
            return false;
        }

        $connection = $this->resourceConnection->getConnection();
        $websites   = (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('store_website'), ['COUNT(*)'])
                ->where('website_id > ?', 0)
        );

        return $websites > 1;
    }

    /**
     * @param string $path
     * @return string
     */
    public function getStoredValue(string $path): string
    {
        return $this->getRawSyncValue($path);
    }

    /**
     * @return string
     */
    public function getAmqpNoConsumerSinceQueueRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_AMQP_NO_CONSUMER_SINCE_QUEUE);
    }

    /**
     * @return int
     */
    public function getAmqpNoConsumerSinceRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_AMQP_NO_CONSUMER_SINCE);
    }

    /**
     * @return int
     */
    public function getDomainRegisteredMissCountRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_DOMAIN_REGISTERED_MISS_COUNT);
    }

    /**
     * @return int
     */
    public function getWebPushDomainRegisteredMissCountRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_WEBPUSH_DOMAIN_REGISTERED_MISS_COUNT);
    }

    /**
     * @return string
     */
    public function getLastBulkSessionIdRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_LAST_BULK_SESSION_ID);
    }

    /**
     * @return string
     */
    public function getLastBulkStatusRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_LAST_BULK_STATUS);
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
     * @return bool
     */
    public function isEnabledRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_ENABLED) === '1';
    }

    /**
     * @return string
     */
    public function getDisabledReasonRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_DISABLED_REASON);
    }

    /**
     * @return int|null
     */
    public function getConnectedWebsiteIdRaw(): ?int
    {
        $value = (int) $this->getRawSyncValue(self::XML_PATH_CONNECTED_WEBSITE_ID);
        return $value > 0 ? $value : null;
    }

    /**
     * @return string
     */
    public function getConnectionIdRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_CONNECTION_ID);
    }

    /**
     * @return bool
     */
    public function isDisconnectFailedRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_DISCONNECT_FAILED) === '1';
    }

    /**
     * @return bool
     */
    public function isConnectedRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_API_KEY) !== '';
    }

    /**
     * @return string
     */
    public function getOrganisationNameRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_ORGANISATION_NAME);
    }

    /**
     * @return string
     */
    public function getSiteIdRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_SITE_ID);
    }

    /**
     * @return bool
     */
    public function isDomainRegisteredRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_DOMAIN_REGISTERED) === '1';
    }

    /**
     * @return bool
     */
    public function isWebPushDomainRegisteredRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_WEBPUSH_DOMAIN_REGISTERED) === '1';
    }

    /**
     * @return bool
     */
    public function isWebPushDomainCreatedRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_WEBPUSH_DOMAIN_CREATED) === '1';
    }

    /**
     * @return string
     */
    public function getSiteScriptRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_SITE_SCRIPT);
    }

    /**
     * @return string
     */
    public function getWebPushPageScriptRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_WEBPUSH_PAGE_SCRIPT);
    }

    /**
     * @return string
     */
    public function getWebPushSwContentRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_WEBPUSH_SW_CONTENT);
    }

    /**
     * @return bool
     */
    public function isDataSyncLockedRaw(): bool
    {
        return $this->isDataSyncEnabledRaw() || $this->wasDataSyncEverStartedRaw();
    }

    /**
     * @return bool
     */
    public function wasDataSyncEverStartedRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_DATA_SYNC_EVER_STARTED) === '1';
    }

    /**
     * @return string
     */
    public function getQueueBacklogDetectedQueueRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE);
    }

    /**
     * @return string
     */
    public function getAmqpNoConsumerDetectedQueueRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_AMQP_NO_CONSUMER_DETECTED_QUEUE);
    }

    /**
     * @return string
     */
    public function getAmqpBacklogDetectedQueueRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_AMQP_BACKLOG_DETECTED_QUEUE);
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
    public function getTrackerUrl(?int $storeId = null): string
    {
        return rtrim(
            (string) $this->scopeConfig->getValue(
                self::XML_PATH_TRACKER_URL,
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
    public function getSiteId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_SITE_ID,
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
     * @return bool
     */
    public function isWebPushDomainCreated(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_WEBPUSH_DOMAIN_CREATED,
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
    public function getHttpTimeoutWebPush(?int $storeId = null): int
    {
        return (int) $this->scopeConfig->getValue(
            self::XML_PATH_HTTP_TIMEOUT_WEB_PUSH,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @return int
     */
    public function getHttpTimeoutBulk(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_HTTP_TIMEOUT_BULK);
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
    public function getConnectionFailureCountRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_CONNECTION_FAILURE_COUNT);
    }

    /**
     * @return string
     */
    public function getConnectionFailureSinceRaw(): string
    {
        return trim($this->getRawSyncValue(self::XML_PATH_CONNECTION_FAILURE_SINCE));
    }

    /**
     * @return string
     */
    public function getConnectionFailureSince(): string
    {
        return trim((string) $this->scopeConfig->getValue(self::XML_PATH_CONNECTION_FAILURE_SINCE));
    }

    /**
     * @return int
     */
    public function getQueueBacklogThreshold(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_QUEUE_BACKLOG_THRESHOLD);
        return $value > 0 ? $value : 500;
    }

    /**
     * @return string
     */
    public function getQueueBacklogDetectedQueue(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE);
    }

    /**
     * @return int
     */
    public function getStuckMessageThresholdMinutes(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_STUCK_MESSAGE_THRESHOLD_MINUTES);
        return $value > 0 ? $value : 15;
    }

    /**
     * @return int
     */
    public function getTrackedOrderRetentionDays(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_TRACKED_ORDER_RETENTION_DAYS);
        return $value > 0 ? $value : 30;
    }

    /**
     * @return int
     */
    public function getAmqpNoConsumerThresholdMinutes(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_AMQP_NO_CONSUMER_THRESHOLD_MINUTES);
        return $value > 0 ? $value : 5;
    }

    /**
     * @return int
     */
    public function getPendingResyncBatchSize(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_PENDING_RESYNC_BATCH_SIZE);
        return $value > 0 ? $value : 500;
    }

    /**
     * @return string
     */
    public function getAmqpNoConsumerSinceQueue(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_AMQP_NO_CONSUMER_SINCE_QUEUE);
    }

    /**
     * @return int
     */
    public function getAmqpNoConsumerSince(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_AMQP_NO_CONSUMER_SINCE);
    }

    /**
     * @return string
     */
    public function getAmqpNoConsumerDetectedQueue(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_AMQP_NO_CONSUMER_DETECTED_QUEUE);
    }

    /**
     * @return string
     */
    public function getAmqpBacklogDetectedQueue(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_AMQP_BACKLOG_DETECTED_QUEUE);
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
     * @return bool
     */
    public function isPaused(): bool
    {
        return !$this->isEnabled() && $this->getDisabledReason() !== '';
    }

    /**
     * @return bool
     */
    public function isPausedRaw(): bool
    {
        return !$this->isEnabledRaw() && $this->getDisabledReasonRaw() !== '';
    }

    /**
     * @return bool
     */
    public function isPausedByConnectionFailureRaw(): bool
    {
        return !$this->isEnabledRaw()
            && $this->getDisabledReasonRaw() === self::DISABLED_REASON_CONNECTION_FAILURE;
    }

    /**
     * @return bool
     */
    public function isAutoCleanConfigCacheEnabledRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_AUTO_CLEAN_CONFIG_CACHE) !== '0';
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
     * @return bool
     */
    public function isWebTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_WEB_TRACKING_ENABLED);
    }

    /**
     * @return bool
     */
    public function isCustomerDataTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_WEB_TRACKING_CUSTOMER_DATA);
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getCustomerDataLeadMs(?int $storeId = null): int
    {
        return max(0, (int) $this->scopeConfig->getValue(
            self::XML_PATH_WEB_TRACKING_CUSTOMER_DATA_LEAD_MS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /**
     * @return bool
     */
    public function isStatusCartTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_WEB_TRACKING_STATUS_CART);
    }

    /**
     * @return bool
     */
    public function isPurchasedItemsTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_WEB_TRACKING_PURCHASED_ITEMS);
    }

    /**
     * @return bool
     */
    public function isCategoryPageTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_WEB_TRACKING_CATEGORY_PAGE);
    }

    /**
     * @return bool
     */
    public function isSearchRequestTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_WEB_TRACKING_SEARCH_REQUEST);
    }

    /**
     * @return bool
     */
    public function isAddToWishlistTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_WEB_TRACKING_ADD_TO_WISHLIST);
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
     * @return string
     */
    public function getContactDeleteMode(): string
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_CONTACTS_DELETE_MODE);
        return $value === self::CONTACT_DELETE_MODE_GDPR ? $value : self::CONTACT_DELETE_MODE_MANUAL;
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
    public function getRetryMaxAttempts(?int $storeId = null): int
    {
        $value = (int) $this->scopeConfig->getValue(
            self::XML_PATH_SYNC_RETRY_MAX_ATTEMPTS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($value <= 0) {
            $value = (int) $this->scopeConfig->getValue(
                self::XML_PATH_CONTACTS_RETRY_MAX_ATTEMPTS,
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
        }
        return $value > 0 ? $value : 5;
    }

    /**
     * @param int|null $storeId
     * @return int[]
     */
    public function getBulkRetrySchedule(?int $storeId = null): array
    {
        return $this->parseRetrySchedule(
            (string) $this->scopeConfig->getValue(
                self::XML_PATH_SYNC_BULK_RETRY_SCHEDULE,
                ScopeInterface::SCOPE_STORE,
                $storeId
            ),
            [1, 5, 10]
        );
    }

    /**
     * @param int|null $storeId
     * @return int[]
     */
    public function getRealtimeRetrySchedule(?int $storeId = null): array
    {
        return $this->parseRetrySchedule(
            (string) $this->scopeConfig->getValue(
                self::XML_PATH_SYNC_REALTIME_RETRY_SCHEDULE,
                ScopeInterface::SCOPE_STORE,
                $storeId
            ),
            [1, 2, 5]
        );
    }

    /**
     * @param string $raw
     * @param int[] $default
     * @return int[]
     */
    private function parseRetrySchedule(string $raw, array $default): array
    {
        $values = [];
        foreach (explode(',', $raw) as $part) {
            $minutes = (int) trim($part);
            if ($minutes >= 1) {
                $values[] = $minutes;
            }
        }
        return $values !== [] ? $values : $default;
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
     * @return bool
     */
    public function wasDataSyncEverStarted(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_DATA_SYNC_EVER_STARTED);
    }

    /**
     * @return bool
     */
    public function isDataSyncEnabledRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_DATA_SYNC_ENABLED) === '1';
    }

    /**
     * @return string
     */
    public function getDataSyncState(): string
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_DATA_SYNC_STATE);
        return $value !== '' ? $value : self::DATA_SYNC_STATE_DEFAULT;
    }

    /**
     * @return string
     */
    public function getDataSyncStateRaw(): string
    {
        $value = $this->getRawSyncValue(self::XML_PATH_DATA_SYNC_STATE);
        return $value !== '' ? $value : self::DATA_SYNC_STATE_DEFAULT;
    }

    /**
     * @return string
     */
    public function getContactsRowState(): string
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_CONTACTS_ROW_STATE);
        return $value !== '' ? $value : self::DATA_SYNC_STATE_DEFAULT;
    }

    /**
     * @return string
     */
    public function getContactsRowStateRaw(): string
    {
        $value = $this->getRawSyncValue(self::XML_PATH_CONTACTS_ROW_STATE);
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
    public function getContactsTotalRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_TOTAL);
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
     * @return int
     */
    public function getContactsLastIdRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_LAST_ID);
    }

    /**
     * @return bool
     */
    public function isContactsImportComplete(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_CONTACTS_IMPORT_COMPLETE);
    }

    /**
     * @return bool
     */
    public function isContactsImportCompleteRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_CONTACTS_IMPORT_COMPLETE) === '1';
    }

    /**
     * @return string
     */
    public function getContactsErrorType(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_CONTACTS_ERROR_TYPE);
    }

    /**
     * @return string
     */
    public function getContactsErrorTypeRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_CONTACTS_ERROR_TYPE);
    }

    /**
     * @return bool
     */
    public function isContactsAllBatchesDispatched(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_CONTACTS_ALL_BATCHES_DISPATCHED) === '1';
    }

    /**
     * @return int
     */
    public function getDataSyncRunId(): int
    {
        return max(1, (int) $this->getRawSyncValue(self::XML_PATH_DATA_SYNC_RUN_ID));
    }

    /**
     * @return string
     */
    public function getLastBulkSessionId(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_LAST_BULK_SESSION_ID);
    }

    /**
     * @return string
     */
    public function getLastBulkStatus(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_LAST_BULK_STATUS);
    }

    /**
     * @return array<string, string>
     */
    public function getOrderStatusMapping(): array
    {
        $mapping = self::DEFAULT_ORDER_STATUS_MAPPING;

        $value = $this->scopeConfig->getValue(self::XML_PATH_ORDER_STATUS_MAPPING);

        if (is_array($value)) {
            $decoded = $value;
        } elseif (is_string($value) && $value !== '') {
            try {
                $decoded = $this->serializer->unserialize($value);
            } catch (\InvalidArgumentException) {
                return $mapping;
            }
        } else {
            return $mapping;
        }
        if (!is_array($decoded)) {
            return $mapping;
        }

        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $magentoStatus = (string) ($row['magento_status'] ?? '');
            $yespoStatus   = (string) ($row['yespo_status'] ?? '');
            if ($magentoStatus === '') {
                continue;
            }
            if (!in_array($yespoStatus, self::ORDER_STATUSES, true)) {
                unset($mapping[$magentoStatus]);
                continue;
            }
            $mapping[$magentoStatus] = $yespoStatus;
        }
        return $mapping;
    }

    /**
     * @return int
     */
    public function getContactsRunBatchSize(): int
    {
        $stored = (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_RUN_BATCH_SIZE);
        return $stored > 0 ? min($stored, 2000) : $this->getContactsBulkBatchSize();
    }

    /**
     * @return bool
     */
    public function isContactsRunBatchSizeStored(): bool
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_CONTACTS_RUN_BATCH_SIZE) > 0;
    }

    /**
     * @return int
     */
    public function getOrdersRunBatchSize(): int
    {
        $stored = (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_RUN_BATCH_SIZE);
        return $stored > 0 ? min($stored, 1000) : $this->getOrdersBulkBatchSize();
    }

    /**
     * @return bool
     */
    public function isOrdersRunBatchSizeStored(): bool
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_RUN_BATCH_SIZE) > 0;
    }

    /**
     * @param int|null $storeId
     * @return int
     */
    public function getOrdersBulkBatchSize(?int $storeId = null): int
    {
        $value = (int) $this->scopeConfig->getValue(
            self::XML_PATH_ORDERS_BULK_BATCH_SIZE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $value > 0 ? min($value, 1000) : 1000;
    }

    /**
     * @return string
     */
    public function getOrdersRowState(): string
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_ORDERS_ROW_STATE);
        return $value !== '' ? $value : self::DATA_SYNC_STATE_DEFAULT;
    }

    /**
     * @return string
     */
    public function getOrdersRowStateRaw(): string
    {
        $value = $this->getRawSyncValue(self::XML_PATH_ORDERS_ROW_STATE);
        return $value !== '' ? $value : self::DATA_SYNC_STATE_DEFAULT;
    }

    /**
     * @return int
     */
    public function getOrdersTotal(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_ORDERS_TOTAL);
    }

    /**
     * @return int
     */
    public function getOrdersTotalRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_TOTAL);
    }

    /**
     * @return int
     */
    public function getOrdersSynchronized(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_SYNCHRONIZED);
    }

    /**
     * @return int
     */
    public function getOrdersSuccess(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_SUCCESS);
    }

    /**
     * @return int
     */
    public function getOrdersFailed(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_FAILED);
    }

    /**
     * @return int
     */
    public function getOrdersNextBatch(): int
    {
        $value = (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_NEXT_BATCH);
        return $value > 0 ? $value : 1;
    }

    /**
     * @return int
     */
    public function getOrdersLastIdRaw(): int
    {
        return (int) $this->getRawSyncValue(self::XML_PATH_ORDERS_LAST_ID);
    }

    /**
     * @return bool
     */
    public function isOrdersImportComplete(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ORDERS_IMPORT_COMPLETE);
    }

    /**
     * @return bool
     */
    public function isOrdersImportCompleteRaw(): bool
    {
        return $this->getRawSyncValue(self::XML_PATH_ORDERS_IMPORT_COMPLETE) === '1';
    }

    /**
     * @return string
     */
    public function getOrdersErrorType(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_ORDERS_ERROR_TYPE);
    }

    /**
     * @return string
     */
    public function getOrdersErrorTypeRaw(): string
    {
        return $this->getRawSyncValue(self::XML_PATH_ORDERS_ERROR_TYPE);
    }
}
