<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Logger;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Filesystem\DriverInterface;
use Magento\Framework\Logger\Handler\Base as BaseHandler;
use Monolog\Logger;
use Monolog\LogRecord;

/**
 * Log handler for yespo_cdp.log.
 */
class Handler extends BaseHandler
{
    private const XML_PATH_DEBUG_ENABLED = 'yespo_cdp_options/advanced/debug_enabled';

    /** @var int */
    protected $loggerType = Logger::DEBUG;

    /** @var string */
    protected $fileName = '/var/log/yespo_cdp.log';

    /**
     * @param DriverInterface $filesystem
     * @param ScopeConfigInterface $scopeConfig
     * @param string|null $filePath
     * @param string|null $fileName
     */
    public function __construct(
        DriverInterface $filesystem,
        private readonly ScopeConfigInterface $scopeConfig,
        ?string $filePath = null,
        ?string $fileName = null
    ) {
        parent::__construct($filesystem, $filePath, $fileName);
    }

    /**
     * Untyped parameter: Monolog 1/2 pass an array, Monolog 3 passes LogRecord.
     *
     * @param array<string, mixed>|LogRecord $record
     * @return bool
     */
    public function isHandling($record): bool
    {
        // @phpstan-ignore-next-line
        if (!parent::isHandling($record)) {
            return false;
        }

        // @phpstan-ignore-next-line
        $level = is_array($record) ? $record['level'] : $record->level->value;
        if ($level === Logger::DEBUG) {
            return (bool) $this->scopeConfig->getValue(self::XML_PATH_DEBUG_ENABLED);
        }

        return true;
    }
}
