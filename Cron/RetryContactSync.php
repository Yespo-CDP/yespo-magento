<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\RetryContactSyncService;

/**
 * Class RetryContactSync
 * @package Yespo\Cdp\Cron
 */
class RetryContactSync
{
    /**
     * RetryContactSync constructor.
     * @param RetryContactSyncService $retryContactSyncService
     */
    public function __construct(
        private readonly RetryContactSyncService $retryContactSyncService
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->retryContactSyncService->run();
    }
}
