<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Exception;

/**
 * Yespo API request failure.
 */
class ApiException extends \RuntimeException
{
    /**
     * @param string $message
     * @param bool $retryable
     * @param int $code
     * @param \Throwable|null $previous
     * @param int $retryAfter
     */
    public function __construct(
        string $message = '',
        private readonly bool $retryable = false,
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly int $retryAfter = 0
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return int
     */
    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    /**
     * @return bool
     */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
