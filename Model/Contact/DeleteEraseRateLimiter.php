<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Limits how many GDPR erase requests are sent to Yespo per hour.
 */
class DeleteEraseRateLimiter
{
    private const XML_PATH_WINDOW_STARTED_AT = 'yespo_cdp_contacts/delete_throttle/erase_window_started_at';
    private const XML_PATH_WINDOW_COUNT      = 'yespo_cdp_contacts/delete_throttle/erase_window_count';
    private const WINDOW_SECONDS             = 3600;

    /**
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @return bool
     */
    public function tryReserveSlot(): bool
    {
        $now             = (int) $this->dateTime->gmtTimestamp();
        $windowStartedAt = (int) $this->config->getStoredValue(self::XML_PATH_WINDOW_STARTED_AT);
        $count           = (int) $this->config->getStoredValue(self::XML_PATH_WINDOW_COUNT);

        if ($windowStartedAt <= 0 || $now - $windowStartedAt >= self::WINDOW_SECONDS) {
            $windowStartedAt = $now;
            $count           = 0;
        }

        if ($count >= $this->config->getContactDeleteEraseRateLimit()) {
            $this->save($windowStartedAt, $count);
            return false;
        }

        $this->save($windowStartedAt, $count + 1);
        return true;
    }

    /**
     * @param int $windowStartedAt
     * @param int $count
     * @return void
     */
    private function save(int $windowStartedAt, int $count): void
    {
        $rows = [];
        foreach ([
            self::XML_PATH_WINDOW_STARTED_AT => $windowStartedAt,
            self::XML_PATH_WINDOW_COUNT      => $count,
        ] as $path => $value) {
            $rows[] = [
                'scope'    => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                'scope_id' => 0,
                'path'     => $path,
                'value'    => (string) $value,
            ];
        }

        // No config writer: it puts a poison pill
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName('core_config_data'),
            $rows,
            ['value']
        );
    }
}
