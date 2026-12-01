<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config;

use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * Writes module state to core_config_data without the config writer (no queue poison pill).
 */
class StateWriter
{
    private const TABLE = 'core_config_data';

    /**
     * @param ResourceConnection $resourceConnection
     * @param ReinitableConfigInterface $appConfig
     * @param Config $config
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ReinitableConfigInterface $appConfig,
        private readonly Config $config
    ) {
    }

    /**
     * @param string $path
     * @param string $value
     * @return void
     */
    public function save(string $path, string $value): void
    {
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'scope'    => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                'scope_id' => 0,
                'path'     => $path,
                'value'    => $value,
            ],
            ['value']
        );
    }

    /**
     * @param string $path
     * @return void
     */
    public function delete(string $path): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'scope = ?'    => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                'scope_id = ?' => 0,
                'path = ?'     => $path,
            ]
        );
    }

    /**
     * @return bool
     */
    public function cleanConfigCache(): bool
    {
        if (!$this->config->isAutoCleanConfigCacheEnabledRaw()) {
            return false;
        }

        $this->appConfig->reinit();
        return true;
    }
}
