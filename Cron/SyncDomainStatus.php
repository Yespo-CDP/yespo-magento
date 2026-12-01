<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Setup\DomainStatusSyncService;

/**
 * Cron job: syncs the site and Web Push domain status with Yespo.
 */
class SyncDomainStatus
{
    /**
     * @param DomainStatusSyncService $domainStatusSyncService
     */
    public function __construct(
        private readonly DomainStatusSyncService $domainStatusSyncService
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->domainStatusSyncService->sync();
    }
}
