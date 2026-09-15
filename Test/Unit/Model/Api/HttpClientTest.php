<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Api;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Api\CurlClientInterface;
use Yespo\Cdp\Model\Api\HttpClient;
use Yespo\Cdp\Model\Api\RateLimiter;
use Yespo\Cdp\Model\Config;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class HttpClientTest extends TestCase
{
    private CurlClientInterface&MockObject $curl;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private TypeListInterface&MockObject $cacheTypeList;
    private Logger&MockObject $logger;
    private HttpClient $httpClient;

    protected function setUp(): void
    {
        $this->curl          = $this->createMock(CurlClientInterface::class);
        $this->config        = $this->createMock(Config::class);
        $this->configWriter  = $this->createMock(WriterInterface::class);
        $this->cacheTypeList = $this->createMock(TypeListInterface::class);
        $this->logger        = $this->createMock(Logger::class);

        $this->config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $this->config->method('getApiKey')->willReturn('test-key');
        $this->config->method('getHttpTimeout')->willReturn(30);
        $this->config->method('getHttpConnectTimeout')->willReturn(10);
        $this->config->method('getRateLimitDefault')->willReturn(200);
        $this->config->method('getRateLimitEventV3')->willReturn(350);
        $this->config->method('getRateLimitTracker')->willReturn(50);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getConnectionFailureThreshold')->willReturn(5);
        $this->config->method('getConnectionFailureCount')->willReturn(0);

        $this->httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            new RateLimiter()
        );
    }

    public function testGetReturnsDecodedArray(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{"id":1}');

        $result = $this->httpClient->get('/test');
        $this->assertSame(['id' => 1], $result);
    }

    public function testGetWithParamsBuildsQueryString(): void
    {
        $this->curl->expects($this->once())->method('request')->with(
            'GET',
            $this->stringContains('?foo=bar'),
            $this->anything(),
            $this->anything()
        );
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('[]');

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
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $this->httpClient->post('/test', ['key' => 'value']);
    }

    public function testSuccessful200ReturnsBody(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{"result":"ok"}');

        $result = $this->httpClient->get('/test');
        $this->assertSame(['result' => 'ok'], $result);
    }

    public function test401DisablesIntegrationAndThrowsNonRetryable(): void
    {
        $this->curl->method('getStatus')->willReturn(401);
        $this->curl->method('getBody')->willReturn('Unauthorized');

        $saveCalls = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saveCalls): void {
                $saveCalls[$path] = $value;
            }
        );
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');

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

    public function test401IsSilentWhenIntegrationAlreadyDisabledByInvalidKey(): void
    {
        $this->curl->method('getStatus')->willReturn(401);
        $this->curl->method('getBody')->willReturn('Unauthorized');
        $this->config->method('getDisabledReason')->willReturn(Config::DISABLED_REASON_INVALID_KEY);

        $this->logger->expects($this->never())->method('error');
        $this->configWriter->expects($this->never())->method('save');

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
        $this->curl->method('getStatus')->willReturn(0);
        $this->curl->method('getBody')->willReturn('');

        $this->configWriter->expects($this->once())->method('save')->with(
            'yespo_cdp_options/advanced/connection_failure_count',
            '1',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            throw $e;
        }
    }

    public function testConsecutiveStatus0FailuresReachingThresholdDisableIntegration(): void
    {
        $this->curl->method('getStatus')->willReturn(0);
        $this->curl->method('getBody')->willReturn('');
        $this->config = $this->createMock(Config::class);
        $this->config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $this->config->method('getApiKey')->willReturn('test-key');
        $this->config->method('getHttpTimeout')->willReturn(30);
        $this->config->method('getHttpConnectTimeout')->willReturn(10);
        $this->config->method('getRateLimitDefault')->willReturn(200);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getConnectionFailureThreshold')->willReturn(5);
        $this->config->method('getConnectionFailureCount')->willReturn(4);

        $httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            new RateLimiter()
        );

        $saveCalls = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saveCalls): void {
                $saveCalls[$path] = $value;
            }
        );

        $this->expectException(ApiException::class);
        try {
            $httpClient->get('/test');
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
        $this->curl->method('getStatus')->willReturn(0);
        $this->curl->method('getBody')->willReturn('');

        $config = $this->createMock(Config::class);
        $config->method('getBaseUrl')->willReturn('https://api.esputnik.com');
        $config->method('getApiKey')->willReturn('test-key');
        $config->method('getHttpTimeout')->willReturn(30);
        $config->method('getHttpConnectTimeout')->willReturn(10);
        $config->method('getRateLimitDefault')->willReturn(200);
        $config->method('isEnabled')->willReturn(false);

        $httpClient = new HttpClient(
            $this->curl,
            $config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            new RateLimiter()
        );

        $this->configWriter->expects($this->never())->method('save');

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
        $config->method('getConnectionFailureCount')->willReturn(2);

        $httpClient = new HttpClient(
            $this->curl,
            $config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            new RateLimiter()
        );

        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $this->configWriter->expects($this->once())->method('save')->with(
            'yespo_cdp_options/advanced/connection_failure_count',
            '0',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        $httpClient->get('/test');
    }

    public function testSuccessDoesNotWriteWhenCounterAlreadyZero(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $this->configWriter->expects($this->never())->method('save');

        $this->httpClient->get('/test');
    }

    public function test429IsRetryable(): void
    {
        $this->curl->method('getStatus')->willReturn(429);
        $this->curl->method('getBody')->willReturn('Too Many Requests');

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
        $this->curl->method('getStatus')->willReturn(500);
        $this->curl->method('getBody')->willReturn('Internal Server Error');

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
        $this->curl->method('getStatus')->willReturn(502);
        $this->curl->method('getBody')->willReturn('Bad Gateway');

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
        $this->curl->method('getStatus')->willReturn(503);
        $this->curl->method('getBody')->willReturn('Service Unavailable');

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
        $this->curl->method('getStatus')->willReturn(504);
        $this->curl->method('getBody')->willReturn('Gateway Timeout');

        $this->expectException(ApiException::class);
        try {
            $this->httpClient->get('/test');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRetryable());
            throw $e;
        }
    }

    public function test400IsNonRetryable(): void
    {
        $this->curl->method('getStatus')->willReturn(400);
        $this->curl->method('getBody')->willReturn('Bad Request');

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
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $this->httpClient->get('/test');

        $this->assertSame('200 OK', $this->httpClient->getLastStatusText());
    }

    public function testGetLastStatusTextFallsBackToBareCodeForUnknownStatus(): void
    {
        $this->curl->method('getStatus')->willReturn(418);
        $this->curl->method('getBody')->willReturn('{}');

        try {
            $this->httpClient->get('/test');
        } catch (ApiException) {
        }

        $this->assertSame('418', $this->httpClient->getLastStatusText());
    }

    public function testGetLastResponseBodyReflectsMostRecentCall(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{"orgId":123}');

        $this->httpClient->get('/test');

        $this->assertSame('{"orgId":123}', $this->httpClient->getLastResponseBody());
    }

    public function testGetLastResponseBodyIsSetEvenWhenRequestFails(): void
    {
        $this->curl->method('getStatus')->willReturn(400);
        $this->curl->method('getBody')->willReturn('{"result":"Invalid domain name"}');

        try {
            $this->httpClient->get('/test');
        } catch (ApiException) {
        }

        $this->assertSame('400 Bad Request', $this->httpClient->getLastStatusText());
        $this->assertSame('{"result":"Invalid domain name"}', $this->httpClient->getLastResponseBody());
    }

    public function testEmptyBodyReturnsEmptyArray(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('');

        $result = $this->httpClient->get('/test');
        $this->assertSame([], $result);
    }

    public function testInvalidJsonResponseThrowsRetryableApiException(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('not-json{{{');

        $this->logger->expects($this->once())->method('error')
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
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('raw script content');

        $result = $this->httpClient->get('/script', [], true);
        $this->assertSame('raw script content', $result);
    }

    public function testDeleteRawResponseReturnsPlainOkWithoutJsonError(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('OK');
        $this->logger->expects($this->never())->method('error');

        $result = $this->httpClient->delete('/api/v1/contact', ['externalCustomerId' => '5'], true);
        $this->assertSame('OK', $result);
    }

    public function testDeleteWithoutRawStillParsesJson(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{"result":"ok"}');

        $result = $this->httpClient->delete('/api/v1/contact', ['externalCustomerId' => '5']);
        $this->assertSame(['result' => 'ok'], $result);
    }

    public function testLoggedApiErrorIncludesResponseBodyRegardlessOfDebug(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(false);
        $this->curl->method('getStatus')->willReturn(400);
        $this->curl->method('getBody')->willReturn('duplicate email: jane@example.com');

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
        $this->curl->method('getStatus')->willReturn(400);
        $this->curl->method('getBody')->willReturn('bad request');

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

    public function testResponseBodyIsTruncatedInTheErrorLine(): void
    {
        $this->config->method('isDebugEnabled')->willReturn(false);
        $this->curl->method('getStatus')->willReturn(400);
        $this->curl->method('getBody')->willReturn(str_repeat('x', 5000));

        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('… (truncated)'));

        try {
            $this->httpClient->get('/test');
        } catch (ApiException) {
        }
    }

    public function testRequestBodyLoggedOnlyUnderDebug(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{"id":1}');

        $this->config->method('isDebugEnabled')->willReturn(true);
        $this->logger->expects($this->once())->method('info')
            ->with($this->logicalAnd(
                $this->stringContains('Yespo API request ['),
                $this->stringContains('"email":"jane@example.com"')
            ));

        $this->httpClient->post('/api/v1/contact', ['email' => 'jane@example.com']);
    }

    public function testRequestBodyNotLoggedWhenDebugDisabled(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{"id":1}');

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
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            $rateLimiter
        );

        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $httpClient->get('/api/v1/contacts');
    }

    public function testEventV3PathThrottlesUnderItsOwnDedicatedLimit(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('wait')->with('event_v3', 350);

        $httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            $rateLimiter
        );

        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $httpClient->post('/api/v3/event', ['eventTypeKey' => 'test']);
    }

    public function testTrackerFullUrlPathThrottlesUnderTheTrackerBucket(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('wait')->with('tracker', 50);

        $httpClient = new HttpClient(
            $this->curl,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            $rateLimiter
        );

        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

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
            $this->configWriter,
            $this->cacheTypeList,
            $this->logger,
            $rateLimiter
        );

        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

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
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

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
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('OK');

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
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $this->httpClient->get('/test');
    }
}
