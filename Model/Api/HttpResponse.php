<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

/**
 * Result of one HTTP request.
 */
class HttpResponse
{
    /**
     * @param int $status
     * @param string $body
     * @param string $error
     * @param int $retryAfter
     * @param int $durationMs
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly string $error = '',
        public readonly int $retryAfter = 0,
        public readonly int $durationMs = 0
    ) {
    }

    /**
     * @return bool
     */
    public function isTransportError(): bool
    {
        return $this->error !== '';
    }
}
