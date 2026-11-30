<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Setup\ConnectionRecoveryService;

/**
 * Cron job: re-enables the integration after a connection-failure pause.
 */
class RecoverConnection
{
    /**
     * @param ConnectionRecoveryService $connectionRecoveryService
     */
    public function __construct(
        private readonly ConnectionRecoveryService $connectionRecoveryService
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->connectionRecoveryService->recover();
    }
}
