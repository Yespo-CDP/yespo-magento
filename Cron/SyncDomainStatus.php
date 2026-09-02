<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Setup\DomainStatusSyncService;

/**
 * Class SyncDomainStatus
 * @package Yespo\Cdp\Cron
 */
class SyncDomainStatus
{
    /**
     * SyncDomainStatus constructor.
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
