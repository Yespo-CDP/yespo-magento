<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Logger;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Magento\Framework\DB\Adapter\DuplicateException;
use PHPUnit\Framework\TestCase;

class ThrowableFormatterTest extends TestCase
{
    /**
     * @return void
     */
    public function testDescribeKeepsTheFileAndLineForTheLocalLog(): void
    {
        $line = __LINE__ + 1;
        $described = ThrowableFormatter::describe(new \RuntimeException('boom'));

        $this->assertStringContainsString('RuntimeException: boom @ ', $described);
        $this->assertStringContainsString(__FILE__ . ':' . $line, $described);
    }

    /**
     * @return void
     */
    public function testDescribeForRemoteHasNoServerPath(): void
    {
        $described = ThrowableFormatter::describeForRemote(new \RuntimeException('boom'));

        $this->assertSame('RuntimeException: boom', $described);
    }

    /**
     * @return void
     */
    public function testDescribeForRemoteShortensPathsInsideTheInstallation(): void
    {
        if (!defined('BP')) {
            $this->markTestSkipped('BP is not defined in this run.');
        }
        $root = rtrim((string) BP, '/');

        $described = ThrowableFormatter::describeForRemote(
            new \RuntimeException(sprintf('The path "%s/pub/push-yespo-sw-1.js" is not writable.', $root))
        );

        $this->assertSame('RuntimeException: The path "pub/push-yespo-sw-1.js" is not writable.', $described);
    }

    /**
     * @return void
     */
    public function testDescribeForRemoteSendsOnlyTheSqlStateOfADatabaseError(): void
    {
        $pdo = new \PDOException("SQLSTATE[23000]: Integrity constraint violation: Duplicate entry 'a@example.com'");
        (new \ReflectionProperty(\PDOException::class, 'code'))->setValue($pdo, '23000');
        $error = new DuplicateException("Duplicate entry 'a@example.com' for key 'EMAIL'", 0, $pdo);

        $described = ThrowableFormatter::describeForRemote($error);

        $this->assertSame('DuplicateException (SQLSTATE 23000)', $described);
        $this->assertStringNotContainsString('a@example.com', $described);
    }

    /**
     * @return void
     */
    public function testDescribeForRemoteKeepsTheApiMessage(): void
    {
        $described = ThrowableFormatter::describeForRemote(new ApiException('Yespo API error [ab12]: HTTP 503 /api/v1/orders', true, 503));

        $this->assertSame('Yespo API error [ab12]: HTTP 503 /api/v1/orders', $described);
    }
}
