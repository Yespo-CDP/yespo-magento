<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Exception;

/**
 * Class ApiException
 * @package Yespo\Cdp\Exception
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
