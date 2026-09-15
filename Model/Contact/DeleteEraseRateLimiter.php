<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Class DeleteEraseRateLimiter
 * @package Yespo\Cdp\Model\Contact
 */
class DeleteEraseRateLimiter
{
    private const XML_PATH_WINDOW_STARTED_AT = 'yespo_cdp_contacts/delete_throttle/erase_window_started_at';
    private const XML_PATH_WINDOW_COUNT      = 'yespo_cdp_contacts/delete_throttle/erase_window_count';
    private const WINDOW_SECONDS             = 3600;

    /**
     * DeleteEraseRateLimiter constructor.
     * @param Config $config
     * @param ScopeConfigInterface $scopeConfig
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param ReinitableConfigInterface $reinitableConfig
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @return bool
     */
    public function tryReserveSlot(): bool
    {
        $now             = (int) $this->dateTime->gmtTimestamp();
        $windowStartedAt = (int) $this->scopeConfig->getValue(self::XML_PATH_WINDOW_STARTED_AT);
        $count           = (int) $this->scopeConfig->getValue(self::XML_PATH_WINDOW_COUNT);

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
        $this->configWriter->save(
            self::XML_PATH_WINDOW_STARTED_AT,
            (string) $windowStartedAt,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->configWriter->save(
            self::XML_PATH_WINDOW_COUNT,
            (string) $count,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');
        $this->reinitableConfig->reinit();
    }
}
