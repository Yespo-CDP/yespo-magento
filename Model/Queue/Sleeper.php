<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

/**
 * Class Sleeper
 * @package Yespo\Cdp\Model\Queue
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
