<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Fixture;

use Yespo\Cdp\Model\Queue\Sleeper;

/**
 * Sleeper that records the waits instead of sleeping.
 */
class RecordingSleeper extends Sleeper
{
    /**
     * @var list<int>
     */
    public array $waits = [];

    /**
     * @param int $seconds
     * @return void
     */
    public function sleep(int $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
