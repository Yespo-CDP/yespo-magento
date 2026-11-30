<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

/**
 * Keeps requests under the per-second limit.
 */
class RateLimiter
{
    /** @var array<string, float> */
    private array $lastRequestAt = [];

    /**
     * @param string $bucket
     * @param int $maxPerSecond
     * @return void
     */
    public function wait(string $bucket, int $maxPerSecond): void
    {
        if ($maxPerSecond <= 0) {
            return;
        }

        $minInterval = 1.0 / $maxPerSecond;
        $now         = microtime(true);
        $last        = $this->lastRequestAt[$bucket] ?? null;

        if ($last !== null) {
            $elapsed = $now - $last;
            if ($elapsed < $minInterval) {
                usleep((int) round(($minInterval - $elapsed) * 1_000_000));
                $now = microtime(true);
            }
        }

        $this->lastRequestAt[$bucket] = $now;
    }
}
