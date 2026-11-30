<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

/**
 * Wraps sleep() so waits can be skipped in tests.
 */
class Sleeper
{
    /**
     * @param int $seconds
     * @return void
     */
    public function sleep(int $seconds): void
    {
        sleep($seconds);
    }
}
