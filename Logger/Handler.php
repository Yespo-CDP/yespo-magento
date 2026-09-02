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
 * Class Handler
 * @package Yespo\Cdp\Logger
 */
class Handler extends BaseHandler
{
    private const XML_PATH_DEBUG_ENABLED = 'yespo_cdp_options/advanced/debug_enabled';

    /** @var int */
    protected $loggerType = Logger::DEBUG;

    /** @var string */
    protected $fileName = '/var/log/yespo_cdp.log';

    /**
     * Handler constructor.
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
     * @param LogRecord $record
     * @return bool
     */
    public function isHandling(LogRecord $record): bool
    {
        if (!parent::isHandling($record)) {
            return false;
        }

        if ($record->level->value === Logger::DEBUG) {
            return (bool) $this->scopeConfig->getValue(self::XML_PATH_DEBUG_ENABLED);
        }

        return true;
    }
}
