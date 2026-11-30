<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

use GuzzleHttp\ClientFactory;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;

/**
 * Guzzle transport for the Yespo requests.
 */
class CurlClient implements CurlClientInterface
{
    private const BODY_METHODS = ['POST', 'PUT'];

    private ?ClientInterface $client = null;

    /**
     * @param ClientFactory $clientFactory
     */
    public function __construct(
        private readonly ClientFactory $clientFactory
    ) {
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
        $requestOptions = [
            RequestOptions::HEADERS         => $headers,
            RequestOptions::HTTP_ERRORS     => false,
            RequestOptions::VERIFY          => true,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::TIMEOUT         => (int) ($options['timeout'] ?? 0),
            RequestOptions::CONNECT_TIMEOUT => (int) ($options['connect_timeout'] ?? 0),
        ];
        if (in_array($method, self::BODY_METHODS, true)) {
            $requestOptions[RequestOptions::BODY] = $body;
        }

        $transferTime = null;
        $requestOptions[RequestOptions::ON_STATS] = static function (TransferStats $stats) use (&$transferTime): void {
            $transferTime = $stats->getTransferTime();
        };
        $startedAt = microtime(true);

        try {
            $response = $this->client()->request($method, $uri, $requestOptions);
        } catch (GuzzleException | \Exception $e) {
            return new HttpResponse(
                0,
                '',
                $e->getMessage() !== '' ? $e->getMessage() : 'Unknown transport error',
                0,
                $this->durationMs($transferTime, $startedAt)
            );
        }

        return new HttpResponse(
            $response->getStatusCode(),
            (string) $response->getBody(),
            '',
            $this->parseRetryAfter($response->getHeaderLine('Retry-After')),
            $this->durationMs($transferTime, $startedAt)
        );
    }

    /**
     * @param float|null $transferTime
     * @param float $startedAt
     * @return int
     */
    private function durationMs(?float $transferTime, float $startedAt): int
    {
        $seconds = $transferTime !== null && $transferTime > 0 ? $transferTime : microtime(true) - $startedAt;
        return (int) round($seconds * 1000);
    }

    /**
     * @param string $value
     * @return int
     */
    private function parseRetryAfter(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);
        return $timestamp !== false ? max(0, $timestamp - time()) : 0;
    }

    /**
     * @return ClientInterface
     */
    private function client(): ClientInterface
    {
        if ($this->client === null) {
            $this->client = $this->clientFactory->create();
        }
        return $this->client;
    }
}
