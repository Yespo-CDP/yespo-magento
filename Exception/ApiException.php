<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Exception;

/**
 * Thrown for any non-2xx Yespo API response; carries whether the failure is worth retrying
 * (network/5xx/429) or not (4xx other than 401, which is handled separately).
 */
class ApiException extends \RuntimeException
{
    /**
     * ApiException constructor.
     * @param string $message
     * @param bool $retryable
     * @param int $code
     * @param \Throwable|null $previous
     */
    public function __construct(
        string $message = '',
        private readonly bool $retryable = false,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return bool
     */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
