<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Logger;

use Yespo\Cdp\Exception\ApiException;

/**
 * Class ThrowableFormatter
 * @package Yespo\Cdp\Logger
 */
final class ThrowableFormatter
{
    /**
     * @param \Throwable $e
     * @return string
     */
    public static function describe(\Throwable $e): string
    {
        if ($e instanceof ApiException) {
            return $e->getMessage();
        }

        return sprintf(
            '%s: %s @ %s:%d',
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );
    }
}
