<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Api;

use Yespo\Cdp\Model\Api\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * Class RateLimiterTest
 * @package Yespo\Cdp\Test\Unit\Model\Api
 */
class RateLimiterTest extends TestCase
{
    public function testFirstCallInABucketDoesNotSleep(): void
    {
        $limiter = new RateLimiter();

        $start = microtime(true);
        $limiter->wait('default', 200);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(0.05, $elapsed);
    }

    public function testSecondCallWithinTheWindowIsDelayed(): void
    {
        $limiter = new RateLimiter();

        $limiter->wait('slow', 10);
        $start = microtime(true);
        $limiter->wait('slow', 10);
        $elapsed = microtime(true) - $start;

        $this->assertGreaterThanOrEqual(0.09, $elapsed);
    }

    public function testDifferentBucketsDoNotBlockEachOther(): void
    {
        $limiter = new RateLimiter();

        $limiter->wait('bucket-a', 1);
        $start = microtime(true);
        $limiter->wait('bucket-b', 1);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(0.05, $elapsed);
    }

    public function testZeroOrNegativeMaxPerSecondIsANoOp(): void
    {
        $limiter = new RateLimiter();

        $limiter->wait('unbounded', 0);
        $start = microtime(true);
        $limiter->wait('unbounded', 0);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(0.05, $elapsed);
    }
}
