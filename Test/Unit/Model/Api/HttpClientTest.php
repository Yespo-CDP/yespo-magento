<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Api;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Api\CurlClientInterface;
use Yespo\Cdp\Model\Api\HttpClient;
use Yespo\Cdp\Model\Api\HttpResponse;
use Yespo\Cdp\Model\Api\RateLimiter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Contact\DataSyncState;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class HttpClientTest extends TestCase
{
    private CurlClientInterface&MockObject $curl;
    private Config&MockObject $config;
    private StateWriter&MockObject $stateWriter;
    private Logger&MockObject $logger;
    private DataSyncState&MockObject $dataSyncState;
    private HttpClient $httpClient;

    /**
     * Returned by the transport for every request unless {@see $queued} has entries
     */
    private HttpResponse $response;

    /**
     * @var list<HttpResponse>
     */
    private array $queued = [];

    protected function setUp(): void
    {
        $this->curl          = $this->createMock(CurlClientInterface::class);
        $this->response      = new HttpResponse(200);
        $this->curl->method('request')->willReturnCallback(
            fn (): HttpResponse => array_shift($this->queued) ?? $this->response
        );
        $this->config        = $this->createMock(Config::class);
        $this->stateWriter  = $this->createMock(StateWriter::class);
        $this->logger        = $this->createMock(Logger::class);
        $this->dataSyncState = $this->createMock(DataSyncState::class);

        $this->config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $this->config->method('getApiKey')->willReturn('test-key');
        $this->config->method('getHttpTimeout')->willReturn(30);
        $this->config->method('getHttpConnectTimeout')->willReturn(10);
        $this->config->method('getRateLimitDefault')->willReturn(200);
        $this->config->method('getRateLimitEventV3')->willReturn(350);
        $this->config->method('getRateLimitTracker')->willReturn(50);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectionFailureThreshold')->willReturn(5);
        $this->config->method('getConnectionFailureCountRaw')->willReturn(0);

        $this->httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->stateWriter,
            $this->logger,
            new RateLimiter(),
            $this->dataSyncState
        );
    }

    /**
     * @param int $status
     * @param string $body
     * @param string $error
     * @return void
     */
    private function respond(int $status, string $body = '', string $error = ''): void
    {
        $this->response = new HttpResponse($status, $body, $error);
    }

    public function testGetReturnsDecodedArray(): void
    {
        $this->respond(200, '{"id":1}');

        $result = $this->httpClient->get('/test');
        $this->assertSame(['id' => 1], $result);
    }

    public function testTransportFailureAfterSuccessOnSameClientIsRetryable(): void
    {
        $this->queued = [
            new HttpResponse(200, '{"id":1}'),
            new HttpResponse(200, '', 'Failed to connect to api.esputnik.com: Connection refused'),
        ];

        $this->assertSame(['id' => 1], $this->httpClient->get('/test'));

        try {
            $this->httpClient->get('/test');
            $this->fail('Expected ApiException for the transport failure.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertSame(0, $e->getCode());
            $this->assertStringContainsString('Connection refused', $e->getMessage());
            $this->assertSame('0', $this->httpClient->getLastStatusText());
        }
    }

    public function testTransportFailureRegistersConnectionFailure(): void
    {
        $this->respond(200, '', 'Operation timed out after 30000 milliseconds');

        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );

        try {
            $this->httpClient->post('/api/v1/contact', ['email' => 'a@b.c']);
            $this->fail('Expected ApiException for the transport failure.');
        } catch (ApiException) {
            $this->assertSame('1', $saved['yespo_cdp_options/advanced/connection_failure_count']);
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                $saved['yespo_cdp_options/advanced/connection_failure_since'],
                'the first failure of a series records when it started'
            );
        }
    }
    public function testPostLog401DoesNotDisableIntegration(): void
    {
        $this->respond(401, '{"error":"unauthorized"}');

        $this->stateWriter->expects($this->never())->method('save');

        try {
            $this->httpClient->postLog('https://events.yespo.io/logs/v1/plugin', ['message' => 'X']);
            $this->fail('Expected ApiException for HTTP 401.');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertFalse($e->isRetryable());
        }
    }

    public function testPostLogTransportErrorDoesNotCountAsConnectionFailure(): void
    {
        $this->respond(0, '', 'Could not resolve host: events.yespo.io');

        $this->stateWriter->expects($this->never())->method('save');

        try {
            $this->httpClient->postLog('https://events.yespo.io/logs/v1/plugin', ['message' => 'X']);
            $this->fail('Expected ApiException for the transport failure.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertStringContainsString('Could not resolve host', $e->getMessage());
        }
    }

    public function testPostLogSuccessDoesNotResetMainApiFailureCounterOrLastResponse(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('isEnabledRaw')->willReturn(true);
        $config->method('getConnectionFailureCountRaw')->willReturn(3);
        $httpClient = new HttpClient($this->curl, $config, $this->stateWriter, $this->logger, new RateLimiter(), $this->dataSyncState);

        $this->respond(200, '{"ok":true}');

        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('delete');

        $httpClient->postLog('https://events.yespo.io/logs/v1/plugin', ['message' => 'X']);

        $this->assertSame('0', $httpClient->getLastStatusText());
        $this->assertSame('', $httpClient->getLastResponseBody());
    }

    public function testPostLogSendsNoAuthorizationHeader(): void
    {
        $this->respond(200);
        $this->curl->expects($this->once())->method('request')->with(
            'POST',
            'https://events.yespo.io/logs/v1/plugin',
            $this->callback(static fn (array $headers): bool => !isset($headers['Authorization'])),
            $this->anything(),
            '{"message":"X"}'
        );

        $this->httpClient->postLog('https://events.yespo.io/logs/v1/plugin', ['message' => 'X']);
    }

    public function testGetWithParamsBuildsQueryString(): void
    {
        $this->curl->expects($this->once())->method('request')->with(
            'GET',
            $this->stringContains('?foo=bar'),
            $this->anything(),
            $this->anything()
        );
        $this->respond(200, '[]');

        $this->httpClient->get('/test', ['foo' => 'bar']);
    }

    public function testPostSendsJsonBody(): void
    {
        $this->curl->expects($this->once())->method('request')->with(
            'POST',
            $this->anything(),
            $this->anything(),
            $this->anything(),
            $this->stringContains('"key":"value"')
        );
        $this->respond(200, '{}');

        $this->httpClient->post('/test', ['key' => 'value']);
    }

    public function testSuccessful200ReturnsBody(): void
    {
        $this->respond(200, '{"result":"ok"}');

        $result = $this->httpClient->get('/test');
        $this->assertSame(['result' => 'ok'], $result);
    }

    public function test401DisablesIntegrationAndThrowsNonRetryable(): void
    {
        $this->respond(401, 'Unauthorized');

        $saveCalls = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saveCalls): void {
                $saveCalls[$path] = $value;
            }
        );
        $this->stateWriter->expects($this->once())->method('cleanConfigCache');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertSame('0', $saveCalls['yespo_cdp/integration/enabled']);
            $this->assertSame(Config::DISABLED_REASON_INVALID_KEY, $saveCalls['yespo_cdp/integration/disabled_reason']);
            $this->assertFalse($e->isRetryable());
            $this->assertSame(401, $e->getCode());
            throw $e;
        }
    }

    /**
     * @return void
     */
    public function test401OutsideTheDataTransferMarksTheRunningImport(): void
    {
        $this->respond(401, 'Unauthorized');
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->dataSyncState->expects($this->once())->method('markActiveRowInvalidKey');

        $this->expectException(ApiException::class);
        $this->httpClient->get('/api/v1/account/info');
    }

    /**
     * @return void
     */
    public function test401LeavesTheImportStateToTheDataTransferCaller(): void
    {
        $this->respond(401, 'Unauthorized');
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->dataSyncState->expects($this->never())->method('markActiveRowInvalidKey');

        $this->expectException(ApiException::class);
        $this->httpClient->post('/api/v1/contacts', []);
    }

    /**
     * @return void
     */
    public function test401WithoutARunningImportLeavesDataSyncAlone(): void
    {
        $this->respond(401, 'Unauthorized');
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncStateRaw')->willReturn(Config::DATA_SYNC_STATE_SUCCESS);
        $this->dataSyncState->expects($this->never())->method('markActiveRowInvalidKey');

        $this->expectException(ApiException::class);
        $this->httpClient->get('/api/v1/account/info');
    }

    /**
     * @return void
     */
    public function test401FromAnUnauthenticatedEndpointKeepsTheIntegrationOn(): void
    {
        $this->respond(401, 'Unauthorized');

        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('cleanConfigCache');

        try {
            $this->httpClient->post('https://tracker.yespo.io/api/v2', ['GeneralInfo' => []], false);
            $this->fail('Expected ApiException for the 401.');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertFalse($e->isRetryable());
        }
    }

    public function test401IsSilentWhenIntegrationAlreadyDisabledByInvalidKey(): void
    {
        $this->respond(401, 'Unauthorized');
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

        $this->logger->expects($this->never())->method('error');
        $this->stateWriter->expects($this->never())->method('save');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertFalse($e->isRetryable());
            $this->assertSame(401, $e->getCode());
            throw $e;
        }
    }

    public function testSingleStatus0FailureIsRetryableAndDoesNotDisable(): void
    {
        $this->respond(0);

        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );

        try {
            $this->httpClient->get('/api/v1/importstatus/s-1');
            $this->fail('Expected ApiException for the transport failure.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
        }

        $this->assertSame('1', $saved['yespo_cdp_options/advanced/connection_failure_count']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/enabled', $saved);
    }

    public function testALaterFailureOfTheSeriesKeepsTheRecordedStart(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $config->method('getApiKey')->willReturn('test-key');
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('getRateLimitDefault')->willReturn(200);
        $config->method('isEnabledRaw')->willReturn(true);
        $config->method('getConnectionFailureThreshold')->willReturn(5);
        $config->method('getConnectionFailureCountRaw')->willReturn(2);
        $config->method('getConnectionFailureSinceRaw')->willReturn('2026-10-05 10:00:00');

        $httpClient = new HttpClient(
            $this->curl,
            $config,
            $this->stateWriter,
            $this->logger,
            new RateLimiter(),
            $this->dataSyncState
        );
        $this->respond(0);

        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );

        try {
            $httpClient->get('/api/v1/importstatus/s-1');
            $this->fail('Expected ApiException for the transport failure.');
        } catch (ApiException) {
            $this->assertSame(['yespo_cdp_options/advanced/connection_failure_count' => '3'], $saved);
        }
    }
    public function testConsecutiveStatus0FailuresReachingThresholdDisableIntegration(): void
    {
        $this->respond(0);
        $this->config = $this->createMock(Config::class);
        $this->config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $this->config->method('getApiKey')->willReturn('test-key');
        $this->config->method('getHttpTimeout')->willReturn(30);
        $this->config->method('getHttpConnectTimeout')->willReturn(10);
        $this->config->method('getRateLimitDefault')->willReturn(200);
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->config->method('getConnectionFailureThreshold')->willReturn(5);
        $this->config->method('getConnectionFailureCountRaw')->willReturn(4);

        $httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->stateWriter,
            $this->logger,
            new RateLimiter(),
            $this->dataSyncState
        );

        $saveCalls = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saveCalls): void {
                $saveCalls[$path] = $value;
            }
        );

        $this->expectException(ApiException::class);
        try {
            $httpClient->get('/api/v1/importstatus/s-1');
        } catch (ApiException $e) {
            $this->assertSame('0', $saveCalls['yespo_cdp/integration/enabled']);
            $this->assertSame(
                Config::DISABLED_REASON_CONNECTION_FAILURE,
                $saveCalls['yespo_cdp/integration/disabled_reason']
            );
            $this->assertSame('0', $saveCalls['yespo_cdp_options/advanced/connection_failure_count']);
            throw $e;
        }
    }

    public function testStatus0DoesNotIncrementCounterWhenAlreadyDisabled(): void
    {
        $this->respond(0);

        $config = $this->createMock(Config::class);
        $config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $config->method('getApiKey')->willReturn('test-key');
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('getRateLimitDefault')->willReturn(200);
        $config->method('isEnabledRaw')->willReturn(false);

        $httpClient = new HttpClient(
            $this->curl,
            $config,
            $this->stateWriter,
            $this->logger,
            new RateLimiter(),
            $this->dataSyncState
        );

        $this->stateWriter->expects($this->never())->method('save');

        $this->expectException(ApiException::class);
        $httpClient->get('/test');
    }

    public function testSuccessResetsConnectionFailureCounterWhenNonZero(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $config->method('getApiKey')->willReturn('test-key');
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('getRateLimitDefault')->willReturn(200);
        $config->method('getConnectionFailureCountRaw')->willReturn(2);

        $httpClient = new HttpClient(
            $this->curl,
            $config,
            $this->stateWriter,
            $this->logger,
            new RateLimiter(),
            $this->dataSyncState
        );

        $this->respond(200, '{}');

        $this->stateWriter->expects($this->once())->method('save')->with(
            'yespo_cdp_options/advanced/connection_failure_count',
            '0'
        );

        $this->stateWriter->expects($this->once())->method('delete')->with(
            'yespo_cdp_options/advanced/connection_failure_since'
        );

        $httpClient->get('/api/v1/importstatus/s-1');
    }

    public function testSuccessDoesNotWriteWhenCounterAlreadyZero(): void
    {
        $this->respond(200, '{}');

        $this->stateWriter->expects($this->never())->method('save');

        $this->httpClient->get('/test');
    }

    public function test429IsRetryable(): void
    {
        $this->respond(429, 'Too Many Requests');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            throw $e;
        }
    }

    public function test500IsRetryable(): void
    {
        $this->respond(500, 'Internal Server Error');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            throw $e;
        }
    }

    public function test502IsRetryable(): void
    {
        $this->respond(502, 'Bad Gateway');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            throw $e;
        }
    }

    public function test503IsRetryable(): void
    {
        $this->respond(503, 'Service Unavailable');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            throw $e;
        }
    }

    public function test504IsRetryable(): void
    {
        $this->respond(504, 'Gateway Timeout');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            throw $e;
        }
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function retryClassificationProvider(): array
    {
        return [
            '501 Not Implemented'          => [501, true],
            '505 HTTP Version'             => [505, true],
            '520 CDN unknown error'        => [520, true],
            '524 CDN timeout'              => [524, true],
            '429 Too Many Requests'        => [429, true],
            '408 is a 4xx, not retried'    => [408, false],
            '403 Forbidden'                => [403, false],
            '422 Unprocessable'            => [422, false],
        ];
    }

    /**
     * @dataProvider retryClassificationProvider
     * @param int $status
     * @param bool $retryable
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('retryClassificationProvider')]
    public function testOnly429AndEvery5xxAreRetryable(int $status, bool $retryable): void
    {
        $this->respond($status, 'error');

        try {
            $this->httpClient->get('/test');
            $this->fail('An ApiException was expected.');
        } catch (ApiException $e) {
            $this->assertSame($retryable, $e->isRetryable());
            $this->assertSame($status, $e->getCode());
        }
    }

    public function test400IsNonRetryable(): void
    {
        $this->respond(400, 'Bad Request');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertFalse($e->isRetryable());
            throw $e;
        }
    }

    public function testGetLastStatusTextFormatsKnownCodeWithReasonPhrase(): void
    {
        $this->respond(200, '{}');

        $this->httpClient->get('/test');

        $this->assertSame('200 OK', $this->httpClient->getLastStatusText());
    }

    public function testGetLastStatusTextFallsBackToBareCodeForUnknownStatus(): void
    {
        $this->respond(418, '{}');

        try {
            $this->httpClient->get('/test');
        } catch (ApiException) {
        }

        $this->assertSame('418', $this->httpClient->getLastStatusText());
    }

    public function testGetLastResponseBodyReflectsMostRecentCall(): void
    {
        $this->respond(200, '{"orgId":123}');

        $this->httpClient->get('/test');

        $this->assertSame('{"orgId":123}', $this->httpClient->getLastResponseBody());
    }

    public function testGetLastResponseBodyIsSetEvenWhenRequestFails(): void
    {
        $this->respond(400, '{"result":"Invalid domain name"}');

        try {
            $this->httpClient->get('/test');
        } catch (ApiException) {
        }

        $this->assertSame('400 Bad Request', $this->httpClient->getLastStatusText());
        $this->assertSame('{"result":"Invalid domain name"}', $this->httpClient->getLastResponseBody());
    }

    public function testEmptyBodyReturnsEmptyArray(): void
    {
        $this->respond(200);

        $result = $this->httpClient->get('/test');
        $this->assertSame([], $result);
    }

    public function testInvalidJsonResponseThrowsRetryableApiException(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(true);
        $this->respond(200, 'not-json{{{');

        $this->logger->expects($this->never())->method('error');
        $this->logger->expects($this->once())->method('debug')
            ->with($this->logicalAnd(
                $this->stringContains('invalid JSON for /test (status 200)'),
                $this->stringContains('body: not-json{{{')
            ));

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertSame(200, $e->getCode());
            $this->assertStringContainsString('body: not-json{{{', $e->getMessage());
            throw $e;
        }
    }

    public function testGetRawResponseReturnsString(): void
    {
        $this->respond(200, 'raw script content');

        $result = $this->httpClient->get('/script', [], true);
        $this->assertSame('raw script content', $result);
    }

    public function testDeleteRawResponseReturnsPlainOkWithoutJsonError(): void
    {
        $this->respond(200, 'OK');
        $this->logger->expects($this->never())->method('error');

        $result = $this->httpClient->delete('/api/v1/contact', ['externalCustomerId' => '5'], true);
        $this->assertSame('OK', $result);
    }

    public function testDeleteWithoutRawStillParsesJson(): void
    {
        $this->respond(200, '{"result":"ok"}');

        $result = $this->httpClient->delete('/api/v1/contact', ['externalCustomerId' => '5']);
        $this->assertSame(['result' => 'ok'], $result);
    }

    public function testLoggedApiErrorIncludesResponseBodyOnlyWithDebugOn(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(true);
        $this->respond(400, 'duplicate email: jane@example.com');

        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('HTTP 400 /test - duplicate email: jane@example.com'));

        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertStringContainsString('jane@example.com', $e->getMessage());
        }
    }

    public function testLoggedApiErrorCarriesRequestId(): void
    {
        $this->respond(400, 'bad request');

        $captured = '';
        $this->logger->method('error')->willReturnCallback(
            function (string $line) use (&$captured): void {
                $captured = $line;
            }
        );

        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $requestId = $this->httpClient->getLastRequestId();
            $this->assertNotSame('', $requestId);
            $this->assertStringContainsString('[' . $requestId . ']', $captured);
            $this->assertStringContainsString('[' . $requestId . ']', $e->getMessage());
        }
    }

    public function testApiErrorWithDebugOffHasNoResponseBody(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(false);
        $this->respond(400, 'duplicate email: jane@example.com');

        $lines = [];
        $this->logger->expects($this->once())->method('error')->willReturnCallback(
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            }
        );

        try {
            $this->httpClient->get('/test');
            $this->fail('Expected ApiException for HTTP 400.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('HTTP 400 /test', $lines[0]);
            $this->assertStringNotContainsString('jane@example.com', $lines[0]);
            $this->assertStringNotContainsString('jane@example.com', $e->getMessage());
        }
    }

    public function testResponseBodyIsTruncatedInTheErrorLine(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(true);
        $this->respond(400, str_repeat('x', 5000));

        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('… (truncated)'));

        try {
            $this->httpClient->get('/test');
        } catch (ApiException) {
        }
    }

    public function testRequestBodyIsNeverLogged(): void
    {
        $this->respond(200, '{"id":1}');

        $this->config->method('isDebugEnabled')->willReturn(true);
        $lines = [];
        $this->logger->expects($this->exactly(2))->method('info')->willReturnCallback(
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            }
        );

        $this->httpClient->post('/api/v1/contact', ['email' => 'jane@example.com']);

        $this->assertStringContainsString('Yespo API request [', $lines[0]);
        $this->assertStringNotContainsString('jane@example.com', $lines[0]);
        $this->assertStringContainsString('Yespo API response [', $lines[1]);
        $this->assertStringContainsString('HTTP 200 /api/v1/contact in', $lines[1]);
    }

    public function testRequestBodyNotLoggedWhenDebugDisabled(): void
    {
        $this->respond(200, '{"id":1}');

        $this->config->method('isDebugEnabled')->willReturn(false);
        $this->logger->expects($this->never())->method('info');

        $this->httpClient->post('/api/v1/contact', ['email' => 'jane@example.com']);
    }

    public function testDefaultPathThrottlesUnderTheSharedPool(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('wait')->with('default', 200);

        $httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->stateWriter,
            $this->logger,
            $rateLimiter,
            $this->dataSyncState
        );

        $this->respond(200, '{}');

        $httpClient->get('/api/v1/contacts');
    }

    public function testEventV3PathThrottlesUnderItsOwnDedicatedLimit(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('wait')->with('event_v3', 350);

        $httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->stateWriter,
            $this->logger,
            $rateLimiter,
            $this->dataSyncState
        );

        $this->respond(200, '{}');

        $httpClient->post('/api/v3/event', ['eventTypeKey' => 'test']);
    }

    public function testSetupRequestsNeverCountTowardsTheConnectionFailurePause(): void
    {
        $this->respond(0, '', 'Operation timed out after 5001 milliseconds');
        $this->stateWriter->expects($this->never())->method('save');

        foreach ([
            ['post', '/api/v1/site/webpush/domain'],
            ['post', '/api/v1/site/domains'],
            ['get', '/api/v1/site/webpush/script'],
            ['get', '/api/v1/account/info'],
        ] as [$method, $path]) {
            try {
                $method === 'post' ? $this->httpClient->post($path, ['domain' => 'x']) : $this->httpClient->get($path);
                $this->fail('Expected ApiException for the transport failure.');
            } catch (ApiException $e) {
                $this->assertTrue($e->isRetryable());
            }
        }
    }

    public function testSuccessOfASetupRequestDoesNotResetTheFailureCount(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $config->method('getApiKey')->willReturn('test-key');
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('getRateLimitDefault')->willReturn(200);
        $config->method('getConnectionFailureCountRaw')->willReturn(3);

        $httpClient = new HttpClient(
            $this->curl,
            $config,
            $this->stateWriter,
            $this->logger,
            new RateLimiter(),
            $this->dataSyncState
        );

        $this->respond(200, '{}');
        $this->stateWriter->expects($this->never())->method('save');

        $httpClient->get('/api/v1/account/info');
    }

    public function testASetupRequest401StillStopsTheIntegration(): void
    {
        $this->respond(401, 'Unauthorized');
        $saveCalls = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saveCalls): void {
                $saveCalls[$path] = $value;
            }
        );

        try {
            $this->httpClient->post('/api/v1/site/webpush/domain', ['domain' => 'x']);
            $this->fail('Expected ApiException for HTTP 401.');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getCode());
        }

        $this->assertSame('0', $saveCalls['yespo_cdp/integration/enabled']);
        $this->assertSame(Config::DISABLED_REASON_INVALID_KEY, $saveCalls['yespo_cdp/integration/disabled_reason']);
    }

    public function testWebPushRequestsUseTheWebPushTimeout(): void
    {
        $this->config->method('getHttpTimeoutWebPush')->willReturn(60);
        $this->respond(200, '{}');
        $this->curl->expects($this->exactly(2))->method('request')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            ['timeout' => 60, 'connect_timeout' => 10]
        );

        $this->httpClient->post('/api/v1/site/webpush/domain', ['domains' => []]);
        $this->httpClient->get('/api/v1/site/webpush/script');
    }

    public function testOtherRequestsKeepTheGeneralTimeout(): void
    {
        $this->config->method('getHttpTimeoutWebPush')->willReturn(60);
        $this->respond(200, '{}');
        $this->curl->expects($this->exactly(2))->method('request')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            ['timeout' => 30, 'connect_timeout' => 10]
        );

        $this->httpClient->get('/api/v1/site/domains');
        $this->httpClient->post('/api/v1/site/domains', ['domain' => 'example.com']);
    }

    public function testWebPushFallsBackToTheGeneralTimeoutWhenNoneIsSet(): void
    {
        $this->respond(200, '{}');
        $this->curl->expects($this->once())->method('request')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            ['timeout' => 30, 'connect_timeout' => 10]
        );

        $this->httpClient->post('/api/v1/site/webpush/domain', ['domains' => []]);
    }

    public function testBulkContactAndOrderRequestsUseTheBulkTimeout(): void
    {
        $this->config->method('getHttpTimeoutBulk')->willReturn(60);
        $this->respond(200, '{"asyncSessionId":"s1"}');
        $this->curl->expects($this->exactly(2))->method('request')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            ['timeout' => 60, 'connect_timeout' => 10]
        );

        $this->httpClient->post('/api/v1/contacts', ['contacts' => []]);
        $this->httpClient->post('/api/v1/orders', ['orders' => []]);
    }

    public function testSingleContactAndImportStatusKeepTheGeneralTimeout(): void
    {
        $this->config->method('getHttpTimeoutBulk')->willReturn(60);
        $this->respond(200, '{}');
        $this->curl->expects($this->exactly(2))->method('request')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            ['timeout' => 30, 'connect_timeout' => 10]
        );

        $this->httpClient->post('/api/v1/contact', ['email' => 'a@example.com']);
        $this->httpClient->get('/api/v1/importstatus/s1');
    }

    public function testBulkFallsBackToTheGeneralTimeoutWhenNoneIsSet(): void
    {
        $this->respond(200, '{}');
        $this->curl->expects($this->once())->method('request')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            ['timeout' => 30, 'connect_timeout' => 10]
        );

        $this->httpClient->post('/api/v1/contacts', ['contacts' => []]);
    }

    public function testTrackerFullUrlPathThrottlesUnderTheTrackerBucket(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('wait')->with('tracker', 50);

        $httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->stateWriter,
            $this->logger,
            $rateLimiter,
            $this->dataSyncState
        );

        $this->respond(200, '{}');

        $httpClient->post('https://tracker.yespo.io/api/v2', ['GeneralInfo' => []]);
    }

    public function testRateLimitsAreReadFromConfigNotHardcoded(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $config->method('getApiKey')->willReturn('test-key');
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('getRateLimitDefault')->willReturn(5);

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('wait')->with('default', 5);

        $httpClient = new HttpClient(
            $this->curl,
            $config,
            $this->stateWriter,
            $this->logger,
            $rateLimiter,
            $this->dataSyncState
        );

        $this->respond(200, '{}');

        $httpClient->get('/api/v1/contacts');
    }

    public function testAuthHeaderIncludesBase64EncodedKey(): void
    {
        $expected = 'Basic ' . base64_encode('user:test-key');

        $this->curl->expects($this->once())->method('request')->with(
            'GET',
            $this->anything(),
            $this->callback(fn(array $h) => ($h['Authorization'] ?? '') === $expected),
            $this->anything()
        );
        $this->respond(200, '{}');

        $this->httpClient->get('/test');
    }

    public function testRawResponseDeleteSendsWildcardAcceptNotTextPlain(): void
    {
        $this->curl->expects($this->once())->method('request')->with(
            'DELETE',
            $this->anything(),
            $this->callback(fn(array $h) => ($h['Accept'] ?? '') === '*/*'),
            $this->anything()
        );
        $this->respond(200, 'OK');

        $this->httpClient->delete('/api/v1/contact', ['externalCustomerId' => '5'], true);
    }

    public function testJsonRequestSendsApplicationJsonAccept(): void
    {
        $this->curl->expects($this->once())->method('request')->with(
            'GET',
            $this->anything(),
            $this->callback(fn(array $h) => ($h['Accept'] ?? '') === 'application/json'),
            $this->anything()
        );
        $this->respond(200, '{}');

        $this->httpClient->get('/test');
    }

    public function testRateLimitCarriesRetryAfterIntoTheExceptionAndTheLog(): void
    {
        $this->response = new HttpResponse(429, 'Too Many Requests', '', 45);
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('Retry-After: 45s'));

        try {
            $this->httpClient->post('/v1/contacts', ['contacts' => []]);
            $this->fail('Expected ApiException for HTTP 429.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertSame(429, $e->getCode());
            $this->assertSame(45, $e->getRetryAfter());
        }
    }

    public function testSlowResponseIsReportedEvenWithoutDebug(): void
    {
        $this->response = new HttpResponse(200, '{}', '', 0, 16000);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('slow response'));

        $this->httpClient->get('/api/v1/account/info');
    }

    public function testResponseWithinHalfTheTimeoutIsNotReportedAsSlow(): void
    {
        $this->response = new HttpResponse(200, '{}', '', 0, 14000);
        $this->logger->expects($this->never())->method('warning');

        $this->httpClient->get('/api/v1/account/info');
    }

    public function testUnauthenticatedConnectionFailureDoesNotCountTowardsThePause(): void
    {
        $this->respond(0, '', 'Could not resolve host: tracker.yespo.io');
        $this->stateWriter->expects($this->never())->method('save');

        try {
            $this->httpClient->post('https://tracker.yespo.io/api/v2', ['event' => 'x'], false);
            $this->fail('Expected ApiException for the transport failure.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testUnauthenticatedSuccessDoesNotResetTheApiFailureCount(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('getConnectionFailureCountRaw')->willReturn(3);
        $httpClient = new HttpClient($this->curl, $config, $this->stateWriter, $this->logger, new RateLimiter(), $this->dataSyncState);
        $this->respond(200, '{}');

        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('delete');

        $httpClient->post('https://tracker.yespo.io/api/v2', ['event' => 'x'], false);
        $this->assertSame('200 OK', $httpClient->getLastStatusText(), 'the tracker still reports its status');
    }

    /**
     * @return void
     */
    public function testGetWithApiKeySendsTheGivenKeyNotTheStoredOne(): void
    {
        $headers = [];
        $curl    = $this->createMock(CurlClientInterface::class);
        $curl->expects($this->once())->method('request')->willReturnCallback(
            static function (string $method, string $url, array $sent) use (&$headers): HttpResponse {
                $headers = $sent;
                return new HttpResponse(200, '{"orgId":7}');
            }
        );
        $httpClient = new HttpClient($curl, $this->config, $this->stateWriter, $this->logger, new RateLimiter(), $this->dataSyncState);

        $this->assertSame(['orgId' => 7], $httpClient->getWithApiKey('/api/v1/account/info', 'typed-key'));
        $this->assertSame('Basic ' . base64_encode('user:typed-key'), $headers['Authorization']);
    }

    /**
     * @return void
     */
    public function testGetWithApiKey401LeavesTheIntegrationStateAlone(): void
    {
        $this->respond(401, 'Unauthorized');
        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('delete');
        $this->stateWriter->expects($this->never())->method('cleanConfigCache');

        try {
            $this->httpClient->getWithApiKey('/api/v1/account/info', 'bad-key');
            $this->fail('Expected ApiException for HTTP 401.');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertFalse($e->isRetryable());
            $this->assertStringNotContainsString('bad-key', $e->getMessage());
        }
    }
}
