<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * Removes the saved System Options values so the module defaults apply again.
 */
class SystemOptionsResetter
{
    /**
     * Paths of the System Options values that the reset removes.
     */
    public const PATHS = [
        'yespo_cdp_options/advanced/debug_enabled',
        'yespo_cdp_options/advanced/auto_clean_config_cache',
        'yespo_cdp_options/advanced/http_timeout_web_push',
        'yespo_cdp_options/advanced/http_timeout_bulk',
        'yespo_cdp_options/advanced/rate_limit_default',
        'yespo_cdp_options/advanced/rate_limit_event_v3',
        'yespo_cdp_options/advanced/rate_limit_tracker',
        'yespo_cdp_options/advanced/queue_backlog_threshold',
        'yespo_cdp_options/advanced/stuck_message_threshold_minutes',
        'yespo_cdp_options/advanced/amqp_no_consumer_threshold_minutes',
        'yespo_cdp_options/advanced/pending_resync_batch_size',
        'yespo_cdp_options/advanced/tracked_order_retention_days',
        'yespo_cdp_options/contacts_advanced/contact_delete_erase_rate_limit',
        'yespo_cdp_options/contacts_advanced/bulk_batch_size',
        'yespo_cdp_options/orders_advanced/bulk_batch_size',
        'yespo_cdp_options/sync_advanced/retry_max_attempts',
        'yespo_cdp_options/sync_advanced/bulk_retry_schedule',
        'yespo_cdp_options/sync_advanced/realtime_retry_schedule',
        'yespo_cdp_options/cron/recover_connection_schedule',
        'yespo_cdp_options/cron/sync_domain_status_schedule',
        'yespo_cdp_options/cron/clean_tracked_orders_schedule',
        'yespo_cdp_options/contacts_cron/retry_contact_sync_schedule',
        'yespo_cdp_options/contacts_cron/check_bulk_sessions_schedule',
        'yespo_cdp_options/contacts_cron/replay_pending_schedule',
        'yespo_cdp_options/queue_cron/check_queue_backlog_schedule',
        'yespo_cdp_options/queue_cron/check_stuck_messages_schedule',
        'yespo_cdp_options/queue_cron/check_amqp_queues_schedule',
    ];

    /**
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     */
    public function __construct(
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList
    ) {
    }

    /**
     * @return int
     */
    public function reset(): int
    {
        foreach (self::PATHS as $path) {
            $this->configWriter->delete($path, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        }
        $this->cacheTypeList->cleanType('config');

        return count(self::PATHS);
    }
}
