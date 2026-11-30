<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

/**
 * HTTP transport for the Yespo requests.
 */
interface CurlClientInterface
{
    /**
     * @param string $method
     * @param string $uri
     * @param array<string, string> $headers
     * @param array{timeout?: int, connect_timeout?: int} $options
     * @param string $body
     * @return HttpResponse
     */
    public function request(
        string $method,
        string $uri,
        array $headers = [],
        array $options = [],
        string $body = ''
    ): HttpResponse;
}
