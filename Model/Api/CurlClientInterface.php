<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

/**
 * Thin abstraction over the HTTP transport used by Model/Api/HttpClient, so the client can be
 * unit-tested without making real network calls.
 */
interface CurlClientInterface
{
    /**
     * @param string $method GET|POST|PUT|DELETE
     * @param string $uri
     * @param array<string, string> $headers
     * @param array<int, mixed> $options
     * @param string $body
     * @return void
     */
    public function request(string $method, string $uri, array $headers = [], array $options = [], string $body = ''): void;

    /**
     * @return string
     */
    public function getBody(): string;

    /**
     * @return int
     */
    public function getStatus(): int;
}
