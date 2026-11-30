<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\RetryContactSyncService;

/**
 * Cron job: retries failed contact and order sync messages that are due.
 */
class RetryContactSync
{
    /**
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
