<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Exception;

use Yespo\Cdp\Exception\ApiException;
use PHPUnit\Framework\TestCase;

/**
 * Class ApiExceptionTest
 * @package Yespo\Cdp\Test\Unit\Exception
 */
class ApiExceptionTest extends TestCase
{
    public function testIsRetryableTrueWhenFlagSet(): void
    {
        $e = new ApiException('error', true, 429);
        $this->assertTrue($e->isRetryable());
    }

    public function testIsRetryableFalseByDefault(): void
    {
        $e = new ApiException('error');
        $this->assertFalse($e->isRetryable());
    }

    public function testIsRetryableFalseWhenExplicitlyFalse(): void
    {
        $e = new ApiException('error', false, 401);
        $this->assertFalse($e->isRetryable());
    }

    public function testGetMessageReturnsProvidedMessage(): void
    {
        $e = new ApiException('Something went wrong', false, 500);
        $this->assertSame('Something went wrong', $e->getMessage());
    }

    public function testGetCodeReturnsProvidedCode(): void
    {
        $e = new ApiException('error', false, 503);
        $this->assertSame(503, $e->getCode());
    }

    public function testDefaultCodeIsZero(): void
    {
        $e = new ApiException('error');
        $this->assertSame(0, $e->getCode());
    }

    public function testExtendsRuntimeException(): void
    {
        $e = new ApiException('error');
        $this->assertInstanceOf(\RuntimeException::class, $e);
    }

    public function testPreviousExceptionIsAccessible(): void
    {
        $prev = new \RuntimeException('original');
        $e    = new ApiException('wrapped', false, 0, $prev);
        $this->assertSame($prev, $e->getPrevious());
    }

    public function testRetryableWithZeroStatusCode(): void
    {
        $e = new ApiException('curl error', true, 0);
        $this->assertTrue($e->isRetryable());
        $this->assertSame(0, $e->getCode());
    }
}
