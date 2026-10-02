<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Cron;

use Yespo\Cdp\Model\Queue\StuckMessageRecovery;

/**
 * Class CheckStuckMessages
 * @package Yespo\Cdp\Cron
 */
class CheckStuckMessages
{
    /**
     * CheckStuckMessages constructor.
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
