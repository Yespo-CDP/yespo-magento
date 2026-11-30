<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Fixture;

use Yespo\Cdp\Model\Api\CurlClientInterface;
use Yespo\Cdp\Model\Api\HttpResponse;

/**
 * Scripted HTTP transport for integration tests.
 */
class FakeCurlClient implements CurlClientInterface
{
    /**
     * @var list<HttpResponse>
     */
    private array $responses = [];

    /**
     * @var list<array{method: string, uri: string, body: string}>
     */
    public array $requests = [];

    /**
     * @var (callable(string, string, string): HttpResponse)|null
     */
    private $responder = null;

    /**
     * @param int $status
     * @param array<mixed>|string $body
     * @return $this
     */
    public function respond(int $status, array|string $body = ''): self
    {
        $this->responses[] = new HttpResponse($status, is_array($body) ? (string) json_encode($body) : $body);
        return $this;
    }

    /**
     * @param callable(string, string, string): HttpResponse $responder
     * @return $this
     */
    public function respondWith(callable $responder): self
    {
        $this->responder = $responder;
        return $this;
    }

    /**
     * @param string $method
     * @param string $pathFragment
     * @return list<array{method: string, uri: string, body: string}>
     */
    public function requestsTo(string $method, string $pathFragment): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $request): bool => $request['method'] === $method
                && str_contains($request['uri'], $pathFragment)
        ));
    }

    /**
     * @param string $error
     * @return $this
     */
    public function failWith(string $error): self
    {
        $this->responses[] = new HttpResponse(0, '', $error);
        return $this;
    }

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
    ): HttpResponse {
        $this->requests[] = ['method' => $method, 'uri' => $uri, 'body' => $body];
        $scripted = array_shift($this->responses);
        if ($scripted !== null) {
            return $scripted;
        }
        return $this->responder !== null ? ($this->responder)($method, $uri, $body) : new HttpResponse(200);
    }
}
