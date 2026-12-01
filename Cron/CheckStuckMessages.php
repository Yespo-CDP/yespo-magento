<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\StuckMessageRecovery;

/**
 * Cron job: recovers queue messages left locked by a crashed consumer.
 */
class CheckStuckMessages
{
    /**
     * @param StuckMessageRecovery $stuckMessageRecovery
     */
    public function __construct(
        private readonly StuckMessageRecovery $stuckMessageRecovery
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->stuckMessageRecovery->check();
    }
}
