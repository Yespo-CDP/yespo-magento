<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * Class HttpClient
 * @package Yespo\Cdp\Model\Api
 */
class HttpClient
{
    private const MODULE_UA = 'Yespo-Cdp/1.0 (Magento2)';

    /**
     * @var array<int, string>
     */
    private const REASON_PHRASES = [
        200 => 'OK',
        201 => 'Created',
        204 => 'No Content',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        409 => 'Conflict',
        415 => 'Unsupported Media Type',
        422 => 'Unprocessable Entity',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
    ];

    private int $lastStatusCode = 0;

    private string $lastResponseBody = '';

    /**
     * HttpClient constructor.
     * @param CurlClientInterface $curl
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param Logger $logger
     * @param RateLimiter $rateLimiter
     */
    public function __construct(
        private readonly CurlClientInterface $curl,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly Logger $logger,
        private readonly RateLimiter $rateLimiter
    ) {
    }

    /**
     * @param string $path
     * @param array<string, mixed> $params
     * @param bool $rawResponse
     * @return string|array<mixed>
     * @throws ApiException
     */
    public function get(string $path, array $params = [], bool $rawResponse = false): string|array
    {
        $url = $this->buildUrl($path);
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        $this->throttle($path);
        $this->curl->request('GET', $url, $this->buildHeaders(true, $rawResponse, null, false), $this->buildOptions());

        return $this->processResponse($rawResponse, $path);
    }

    /**
     * @param string $path
     * @param array<string, mixed> $body
     * @param bool $auth
     * @param string|null $userAgent
     * @return array<mixed>
     * @throws ApiException
     */
    public function post(
        string $path,
        array $body = [],
        bool $auth = true,
        ?string $userAgent = null
    ): array {
        $url      = $this->buildUrl($path);
        $jsonBody = $this->encodeBody($body);

        $this->throttle($path);
        $this->curl->request(
            'POST',
            $url,
            $this->buildHeaders($auth, false, $userAgent),
            $this->buildOptions(),
            $jsonBody
        );

        return (array) $this->processResponse(false, $path);
    }

    /**
     * @param string $path
     * @param array<string, mixed> $body
     * @return array<mixed>
     * @throws ApiException
     */
    public function put(string $path, array $body = []): array
    {
        $url      = $this->buildUrl($path);
        $jsonBody = $this->encodeBody($body);

        $this->throttle($path);
        $this->curl->request('PUT', $url, $this->buildHeaders(), $this->buildOptions(), $jsonBody);

        return (array) $this->processResponse(false, $path);
    }

    /**
     * @param string $path
     * @param array<string, mixed> $params
     * @return array<mixed>
     * @throws ApiException
     */
    public function delete(string $path, array $params = []): array
    {
        $url = $this->buildUrl($path);
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        $this->throttle($path);
        $this->curl->request('DELETE', $url, $this->buildHeaders(true, false, null, false), $this->buildOptions());

        return (array) $this->processResponse(false, $path);
    }

    /**
     * @return string
     */
    public function getLastResponseBody(): string
    {
        return $this->lastResponseBody;
    }

    /**
     * @return string
     */
    public function getLastStatusText(): string
    {
        $reason = self::REASON_PHRASES[$this->lastStatusCode] ?? null;
        return $reason !== null ? sprintf('%d %s', $this->lastStatusCode, $reason) : (string) $this->lastStatusCode;
    }

    /**
     * @param string $path
     * @return void
     */
    private function throttle(string $path): void
    {
        $bucket = $this->resolveRateLimitBucket($path);
        $this->rateLimiter->wait($bucket['name'], $bucket['maxPerSecond']);
    }

    /**
     * @param string $path
     * @return array{name: string, maxPerSecond: int}
     */
    private function resolveRateLimitBucket(string $path): array
    {
        if (str_starts_with($path, 'http')) {
            return ['name' => 'tracker', 'maxPerSecond' => $this->config->getRateLimitTracker()];
        }

        if (str_starts_with($path, '/api/v3/event')) {
            return ['name' => 'event_v3', 'maxPerSecond' => $this->config->getRateLimitEventV3()];
        }

        return ['name' => 'default', 'maxPerSecond' => $this->config->getRateLimitDefault()];
    }

    /**
     * @param string $path
     * @return string
     */
    private function buildUrl(string $path): string
    {
        if (str_starts_with($path, 'http')) {
            return $path;
        }
        return $this->config->getBaseUrl() . $path;
    }

    /**
     * @param bool $auth
     * @param bool $rawResponse
     * @param string|null $userAgent
     * @param bool $withBody
     * @return array<string, string>
     */
    private function buildHeaders(
        bool $auth = true,
        bool $rawResponse = false,
        ?string $userAgent = null,
        bool $withBody = true
    ): array {
        $headers = [
            'Accept'           => $rawResponse ? 'text/plain' : 'application/json',
            'Content-Language' => 'uk',
        ];

        if ($withBody) {
            $headers['Content-Type'] = 'application/json';
        }

        if ($auth) {
            $headers['Authorization'] = 'Basic ' . base64_encode('user:' . $this->config->getApiKey());
        }

        $headers['User-Agent'] = $userAgent ?? self::MODULE_UA;

        return $headers;
    }

    /**
     * @return array<int, mixed>
     */
    private function buildOptions(): array
    {
        return [
            CURLOPT_TIMEOUT        => $this->config->getHttpTimeout(),
            CURLOPT_CONNECTTIMEOUT => $this->config->getHttpConnectTimeout(),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return string
     * @throws ApiException
     */
    private function encodeBody(array $body): string
    {
        if (empty($body)) {
            return '';
        }
        try {
            return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $e) {
            throw new ApiException('Failed to encode request body: ' . $e->getMessage(), false);
        }
    }

    /**
     * @param bool $rawResponse
     * @param string $path
     * @return string|array<mixed>
     * @throws ApiException
     */
    private function processResponse(bool $rawResponse, string $path): string|array
    {
        $status = $this->curl->getStatus();
        $body   = $this->curl->getBody();

        $this->lastStatusCode   = $status;
        $this->lastResponseBody = $body;

        $this->handleError($status, $body, $path);

        if ($rawResponse) {
            return $body;
        }

        if (empty($body)) {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error(sprintf('Yespo API: invalid JSON response for %s (status %d)', $path, $status));

            throw new ApiException(
                sprintf('Yespo API returned invalid JSON for %s (status %d): %s', $path, $status, $e->getMessage()),
                true,
                $status
            );
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param int $status
     * @param string $body
     * @param string $path
     * @return void
     * @throws ApiException
     */
    private function handleError(int $status, string $body, string $path): void
    {
        if ($status >= 200 && $status < 300) {
            $this->resetConnectionFailureCount();
            return;
        }

        $exceptionMessage = sprintf('Yespo API error: HTTP %d %s - %s', $status, $path, $body);
        $logMessage       = $this->config->isDebugEnabled()
            ? $exceptionMessage
            : sprintf(
                'Yespo API error: HTTP %d %s (enable Advanced > Enable Debug Logging to see the response body)',
                $status,
                $path
            );

        if ($status === 0) {
            $this->logger->warning($logMessage);
            $this->registerConnectionFailure();
            throw new ApiException($exceptionMessage, true, $status);
        }

        if ($status === 401) {
            $this->logger->error($logMessage);
            $this->disableIntegration(Config::DISABLED_REASON_INVALID_KEY);
            throw new ApiException($exceptionMessage, false, $status);
        }

        if ($status === 429 || $status === 500 || $status === 502 || $status === 503 || $status === 504) {
            $this->logger->warning($logMessage);
            throw new ApiException($exceptionMessage, true, $status);
        }

        $this->logger->error($logMessage);
        throw new ApiException($exceptionMessage, false, $status);
    }

    /**
     * @return void
     */
    private function resetConnectionFailureCount(): void
    {
        if ($this->config->getConnectionFailureCount() === 0) {
            return;
        }

        $this->configWriter->save(
            'yespo_cdp_options/advanced/connection_failure_count',
            '0',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');
    }

    /**
     * @return void
     */
    private function registerConnectionFailure(): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        $count = $this->config->getConnectionFailureCount() + 1;

        if ($count >= $this->config->getConnectionFailureThreshold()) {
            $this->configWriter->save(
                'yespo_cdp_options/advanced/connection_failure_count',
                '0',
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            );
            $this->disableIntegration(Config::DISABLED_REASON_CONNECTION_FAILURE);
            $this->logger->error(
                sprintf('Yespo API: paused data transfer after %d consecutive connection failures.', $count)
            );
            return;
        }

        $this->configWriter->save(
            'yespo_cdp_options/advanced/connection_failure_count',
            (string) $count,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');
    }

    /**
     * @param string $reason
     * @return void
     */
    private function disableIntegration(string $reason): void
    {
        $this->configWriter->save(
            'yespo_cdp/integration/enabled',
            '0',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->configWriter->save(
            'yespo_cdp/integration/disabled_reason',
            $reason,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');
    }
}
