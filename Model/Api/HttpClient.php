<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Api;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * HTTP client for the Yespo API.
 */
class HttpClient
{
    private const MODULE_UA = 'Yespo-Cdp/1.3.0 (Magento2)';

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

    private const LOG_BODY_MAX_LEN = 1000;

    private const CONNECTION_FAILURE_COUNT_PATH = 'yespo_cdp_options/advanced/connection_failure_count';
    private const CONNECTION_FAILURE_SINCE_PATH = 'yespo_cdp_options/advanced/connection_failure_since';
    private const WEB_PUSH_PATH = '/site/webpush/';
    private const DATA_TRANSFER_PATHS = ['/api/v1/contact', '/api/v1/orders', '/api/v1/importstatus'];

    private const RETRYABLE_STATUSES = [429, 500, 502, 503, 504];

    private int $lastStatusCode = 0;

    private string $lastResponseBody = '';

    private string $lastRequestId = '';

    /**
     * @param CurlClientInterface $curl
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param Logger $logger
     * @param RateLimiter $rateLimiter
     */
    public function __construct(
        private readonly CurlClientInterface $curl,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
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
    public function get(string $path, array $params = [], bool $rawResponse = false)
    {
        $this->lastRequestId = $this->newRequestId();
        $url                 = $this->buildUrl($path);
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        $this->throttle($path);
        $this->logRequest('GET', $url);
        $response = $this->curl->request('GET', $url, $this->buildHeaders(true, $rawResponse, null, false), $this->buildOptions($path));

        return $this->processResponse($response, $rawResponse, $path);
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
        $this->lastRequestId = $this->newRequestId();
        $url                 = $this->buildUrl($path);
        $jsonBody            = $this->encodeBody($body);

        $this->throttle($path);
        $this->logRequest('POST', $url);
        $response = $this->curl->request(
            'POST',
            $url,
            $this->buildHeaders($auth, false, $userAgent),
            $this->buildOptions($path),
            $jsonBody
        );

        return (array) $this->processResponse($response, false, $path, $auth);
    }

    /**
     * @param string $path
     * @param array<string, mixed> $params
     * @param bool $rawResponse
     * @return string|array<mixed>
     * @throws ApiException
     */
    public function delete(string $path, array $params = [], bool $rawResponse = false)
    {
        $this->lastRequestId = $this->newRequestId();
        $url                 = $this->buildUrl($path);
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        $this->throttle($path);
        $this->logRequest('DELETE', $url);
        $response = $this->curl->request('DELETE', $url, $this->buildHeaders(true, $rawResponse, null, false), $this->buildOptions($path));

        return $this->processResponse($response, $rawResponse, $path);
    }

    /**
     * @param string $url
     * @param array<string, mixed> $body
     * @return void
     * @throws ApiException
     */
    public function postLog(string $url, array $body): void
    {
        $response = $this->curl->request('POST', $url, $this->buildHeaders(false), $this->buildOptions($url), $this->encodeBody($body));

        if ($response->isTransportError()) {
            throw new ApiException(sprintf('Yespo log delivery failed: %s', $response->error), true, 0);
        }

        $status = $response->status;
        if ($status < 200 || $status >= 300) {
            throw new ApiException(
                sprintf('Yespo log delivery failed: HTTP %d%s', $status, $this->bodyForLog($response->body)),
                $status === 429 || $status >= 500,
                $status
            );
        }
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
     * @return string
     */
    public function getLastRequestId(): string
    {
        return $this->lastRequestId;
    }

    /**
     * @return string
     */
    private function newRequestId(): string
    {
        try {
            return bin2hex(random_bytes(4));
        } catch (\Throwable) {
            return substr(hash('sha256', uniqid('', true)), 0, 8);
        }
    }

    /**
     * The response body can hold an email address, so it is logged only with debug on.
     *
     * @param string $body
     * @param string $prefix
     * @return string
     */
    private function bodyForLog(string $body, string $prefix = ' - '): string
    {
        return $this->config->isDebugEnabled() ? $prefix . $this->truncateBody($body) : '';
    }

    /**
     * @param string $body
     * @return string
     */
    private function truncateBody(string $body): string
    {
        if ($body === '') {
            return '<empty>';
        }

        $normalized = trim((string) preg_replace('/\s+/', ' ', $body));
        if ($normalized === '') {
            return '<empty>';
        }
        if (strlen($normalized) <= self::LOG_BODY_MAX_LEN) {
            return $normalized;
        }

        return substr($normalized, 0, self::LOG_BODY_MAX_LEN) . '… (truncated)';
    }

    /**
     * @param string $method
     * @param string $url
     * @return void
     */
    private function logRequest(string $method, string $url): void
    {
        if (!$this->config->isDebugEnabled()) {
            return;
        }

        $this->logger->info(sprintf('Yespo API request [%s]: %s %s', $this->lastRequestId, $method, $url));
    }

    /**
     * @param HttpResponse $response
     * @param string $path
     * @return void
     */
    private function logTiming(HttpResponse $response, string $path): void
    {
        if ($response->isTransportError()) {
            return;
        }

        if ($this->config->isDebugEnabled()) {
            $this->logger->info(sprintf(
                'Yespo API response [%s]: HTTP %d %s in %d ms',
                $this->lastRequestId,
                $response->status,
                $path,
                $response->durationMs
            ));
        }

        $timeout   = $this->timeoutFor($path);
        $timeoutMs = $timeout * 1000;
        if ($timeoutMs > 0 && $response->durationMs * 2 > $timeoutMs) {
            $this->logger->warning(sprintf(
                'Yespo API slow response [%s]: %s took %d ms (timeout %d s)',
                $this->lastRequestId,
                $path,
                $response->durationMs,
                $timeout
            ));
        }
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
            'Accept'           => $rawResponse ? '*/*' : 'application/json',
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
     * @param string $path
     * @return array{timeout: int, connect_timeout: int}
     */
    private function buildOptions(string $path): array
    {
        return [
            'timeout'         => $this->timeoutFor($path),
            'connect_timeout' => $this->config->getHttpConnectTimeout(),
        ];
    }

    /**
     * @param string $path
     * @return int
     */
    private function timeoutFor(string $path): int
    {
        if (str_contains($path, self::WEB_PUSH_PATH)) {
            $webPush = $this->config->getHttpTimeoutWebPush();
            if ($webPush > 0) {
                return $webPush;
            }
        }

        return $this->config->getHttpTimeout();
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
            throw new ApiException(
                sprintf('Failed to encode request body [%s]: %s', $this->lastRequestId, $e->getMessage()),
                false
            );
        }
    }

    /**
     * @param HttpResponse $response
     * @param bool $rawResponse
     * @param string $path
     * @param bool $affectsIntegrationState
     * @return string|array<mixed>
     * @throws ApiException
     */
    private function processResponse(
        HttpResponse $response,
        bool $rawResponse,
        string $path,
        bool $affectsIntegrationState = true
    ): string|array
    {
        $error  = $response->error;
        $status = $response->isTransportError() ? 0 : $response->status;
        $body   = $response->body;

        $this->lastStatusCode   = $status;
        $this->lastResponseBody = $body;

        $this->logTiming($response, $path);

        $countsTowardsPause = $affectsIntegrationState && $this->isDataTransfer($path);
        $this->handleError($status, $body, $path, $error, $response->retryAfter, $countsTowardsPause);

        if ($rawResponse) {
            return $body;
        }

        if (empty($body)) {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $message = sprintf(
                'Yespo API returned invalid JSON for %s (status %d) [%s]: %s%s',
                $path,
                $status,
                $this->lastRequestId,
                $e->getMessage(),
                $this->bodyForLog($body, ' - body: ')
            );
            if ($status >= 200 && $status < 300) {
                $this->logger->debug($message);
            } else {
                $this->logger->error($message);
            }

            throw new ApiException($message, true, $status);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param int $status
     * @param string $body
     * @param string $path
     * @param string $transportError
     * @param int $retryAfter
     * @param bool $countsTowardsPause
     * @return void
     * @throws ApiException
     */
    private function handleError(
        int $status,
        string $body,
        string $path,
        string $transportError = '',
        int $retryAfter = 0,
        bool $countsTowardsPause = true
    ): void
    {
        if ($status >= 200 && $status < 300) {
            if ($countsTowardsPause) {
                $this->resetConnectionFailureCount();
            }
            return;
        }

        $exceptionMessage = sprintf(
            'Yespo API error [%s]: HTTP %d %s%s',
            $this->lastRequestId,
            $status,
            $path,
            $this->bodyForLog($body)
        );

        if ($status === 0) {
            $this->throwTransportError($exceptionMessage, $path, $transportError, $countsTowardsPause);
        }

        if ($status === 401) {
            $this->throwUnauthorized($exceptionMessage);
        }

        if (in_array($status, self::RETRYABLE_STATUSES, true)) {
            $this->logger->warning(
                $retryAfter > 0
                    ? $exceptionMessage . sprintf(' (Retry-After: %ds)', $retryAfter)
                    : $exceptionMessage
            );
            throw new ApiException($exceptionMessage, true, $status, null, $retryAfter);
        }

        $this->logger->error($exceptionMessage);
        throw new ApiException($exceptionMessage, false, $status);
    }

    /**
     * @param string $exceptionMessage
     * @param string $path
     * @param string $transportError
     * @param bool $countsTowardsPause
     * @return never
     * @throws ApiException
     */
    private function throwTransportError(
        string $exceptionMessage,
        string $path,
        string $transportError,
        bool $countsTowardsPause
    ): never {
        if ($transportError !== '') {
            $exceptionMessage = sprintf(
                'Yespo API connection error [%s]: %s - %s',
                $this->lastRequestId,
                $path,
                $transportError
            );
        }
        $this->logger->warning($exceptionMessage);
        if ($countsTowardsPause) {
            $this->registerConnectionFailure();
        }
        throw new ApiException($exceptionMessage, true, 0);
    }

    /**
     * @param string $exceptionMessage
     * @return never
     * @throws ApiException
     */
    private function throwUnauthorized(string $exceptionMessage): never
    {
        if ($this->config->getDisabledReasonRaw() !== Config::DISABLED_REASON_INVALID_KEY) {
            $this->logger->error($exceptionMessage);
            $this->disableIntegration(Config::DISABLED_REASON_INVALID_KEY);
        }
        throw new ApiException($exceptionMessage, false, 401);
    }

    /**
     * @param string $path
     * @return bool
     */
    private function isDataTransfer(string $path): bool
    {
        foreach (self::DATA_TRANSFER_PATHS as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return void
     */
    private function resetConnectionFailureCount(): void
    {
        if ($this->config->getConnectionFailureCountRaw() === 0) {
            return;
        }

        $this->configWriter->save(
            self::CONNECTION_FAILURE_COUNT_PATH,
            '0',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->configWriter->delete(self::CONNECTION_FAILURE_SINCE_PATH, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0);
    }

    /**
     * @return void
     */
    private function registerConnectionFailure(): void
    {
        if (!$this->config->isEnabledRaw()) {
            return;
        }

        $count = $this->config->getConnectionFailureCountRaw() + 1;

        if ($count === 1 || $this->config->getConnectionFailureSinceRaw() === '') {
            $this->configWriter->save(
                self::CONNECTION_FAILURE_SINCE_PATH,
                gmdate('Y-m-d H:i:s'),
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            );
        }

        if ($count >= $this->config->getConnectionFailureThreshold()) {
            $this->configWriter->save(
                self::CONNECTION_FAILURE_COUNT_PATH,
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
            self::CONNECTION_FAILURE_COUNT_PATH,
            (string) $count,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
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
    }
}
