<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Logger;

use Yespo\Cdp\Exception\ApiException;

/**
 * Formats an exception into a one-line log message.
 */
class ThrowableFormatter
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

    /**
     * @param \Throwable $e
     * @return string
     */
    public static function describeForRemote(\Throwable $e): string
    {
        if ($e instanceof ApiException) {
            return $e->getMessage();
        }

        $class = substr(strrchr('\\' . $e::class, '\\') ?: $e::class, 1);
        if ($e instanceof \Zend_Db_Exception || $e instanceof \PDOException) {
            $pdo = self::findPdoException($e);
            return $pdo !== null ? sprintf('%s (SQLSTATE %s)', $class, (string) $pdo->getCode()) : $class;
        }

        $message = $e->getMessage();
        if (defined('BP')) {
            $message = str_replace(rtrim((string) BP, '/') . '/', '', $message);
        }

        return sprintf('%s: %s', $class, $message);
    }

    /**
     * @param \Throwable $e
     * @return \PDOException|null
     */
    private static function findPdoException(\Throwable $e): ?\PDOException
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException) {
                return $current;
            }
        }

        return null;
    }
}
