<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Limits how many GDPR erase requests are sent to Yespo per hour.
 */
class DeleteEraseRateLimiter
{
    private const XML_PATH_WINDOW_STARTED_AT = 'yespo_cdp_contacts/delete_throttle/erase_window_started_at';
    private const XML_PATH_WINDOW_COUNT      = 'yespo_cdp_contacts/delete_throttle/erase_window_count';
    private const WINDOW_SECONDS             = 3600;
    private const LOCK_NAME                  = 'yespo_cdp_erase_slot';
    private const LOCK_TIMEOUT               = 5;

    /**
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param DateTime $dateTime
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime,
        private readonly LockManagerInterface $lockManager
    ) {
    }

    /**
     * False also when the lock is busy (the delete is deferred).
     *
     * @return bool
     */
    public function tryReserveSlot(): bool
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            return false;
        }

        try {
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
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * @return int
     */
    public function secondsUntilNextSlot(): int
    {
        $now             = (int) $this->dateTime->gmtTimestamp();
        $windowStartedAt = (int) $this->config->getStoredValue(self::XML_PATH_WINDOW_STARTED_AT);
        $count           = (int) $this->config->getStoredValue(self::XML_PATH_WINDOW_COUNT);

        if ($windowStartedAt <= 0
            || $now - $windowStartedAt >= self::WINDOW_SECONDS
            || $count < $this->config->getContactDeleteEraseRateLimit()
        ) {
            return 0;
        }

        return $windowStartedAt + self::WINDOW_SECONDS - $now;
    }

    /**
     * @return void
     */
    public function releaseSlot(): void
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            return;
        }

        try {
            $now             = (int) $this->dateTime->gmtTimestamp();
            $windowStartedAt = (int) $this->config->getStoredValue(self::XML_PATH_WINDOW_STARTED_AT);
            $count           = (int) $this->config->getStoredValue(self::XML_PATH_WINDOW_COUNT);

            if ($windowStartedAt > 0 && $now - $windowStartedAt < self::WINDOW_SECONDS && $count > 0) {
                $this->save($windowStartedAt, $count - 1);
            }
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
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

        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName('core_config_data'),
            $rows,
            ['value']
        );
    }
}
