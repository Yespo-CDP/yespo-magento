<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Logging;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MonitoringLoggerTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private Logger&MockObject $logger;
    private StoreManagerInterface&MockObject $storeManager;
    private MonitoringLogger $monitoringLogger;

    protected function setUp(): void
    {
        $this->apiClient   = $this->createMock(ApiClientInterface::class);
        $this->config       = $this->createMock(Config::class);
        $this->logger       = $this->createMock(Logger::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);

        $store = $this->getMockBuilder(Store::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getBaseUrl'])
            ->getMock();
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeManager->method('getStore')->willReturn($store);

        $this->monitoringLogger = new MonitoringLogger(
            $this->apiClient,
            $this->config,
            $this->logger,
            $this->storeManager,
            new JsonSerializer()
        );
    }

    public function testLogInfoSendsInfoLevel(): void
    {
        $this->config->method('getOrgId')->willReturn('12345');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');

        $this->apiClient->expects($this->once())->method('postLog')->with(
            'https://events.yespo.io/logs/v1/plugin',
            $this->callback(fn(array $p) =>
                $p['log_level'] === 'INFO'
                && $p['message'] === 'ADD_API_KEY_SUCCESS'
                && $p['typeCMS'] === 'Magento'
                && $p['errorMessage'] === ''
                && $p['orgId'] === 12345)
        );

        $this->monitoringLogger->logInfo('ADD_API_KEY_SUCCESS');
    }

    public function testLogDeliveryNeverGoesThroughTheMainApiPath(): void
    {
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');

        $this->apiClient->expects($this->never())->method('sendTrackingEvent');
        $this->apiClient->expects($this->once())->method('postLog');

        $this->monitoringLogger->logError('SEND_ORDER_FAILED', 'boom');
    }

    public function testLogErrorSendsErrorLevelWithMessage(): void
    {
        $this->config->method('getOrgId')->willReturn('99');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');

        $this->apiClient->expects($this->once())->method('postLog')->with(
            $this->anything(),
            $this->callback(fn(array $p) =>
                $p['log_level'] === 'ERROR'
                && $p['message'] === 'ADD_DOMAIN_FAILED'
                && $p['errorMessage'] === 'Invalid domain')
        );

        $this->monitoringLogger->logError('ADD_DOMAIN_FAILED', 'Invalid domain');
    }

    public function testLogInfoWithDataPassesDataField(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');

        $this->apiClient->expects($this->once())->method('postLog')->with(
            $this->anything(),
            $this->callback(fn(array $p) => $p['data'] === '{"domain":"example.com"}')
        );

        $this->monitoringLogger->logInfo('ADD_DOMAIN_SUCCESS', '{"domain":"example.com"}');
    }

    public function testBuildDataIncludesDomain(): void
    {
        $data = json_decode($this->monitoringLogger->buildData(), true);
        $this->assertIsArray($data);
        $this->assertSame('example.com', $data['domain'] ?? null);
    }

    public function testBuildDataMergesContext(): void
    {
        $data = json_decode($this->monitoringLogger->buildData(['batchRange' => '1-100', 'statusCode' => 500]), true);
        $this->assertIsArray($data);
        $this->assertSame('example.com', $data['domain'] ?? null);
        $this->assertSame('1-100', $data['batchRange'] ?? null);
        $this->assertSame(500, $data['statusCode'] ?? null);
    }

    /**
     * @return void
     */
    public function testBuildDataUsesTheConnectedWebsiteDomainNotTheCurrentStore(): void
    {
        $connectedStore = $this->getMockBuilder(Store::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getBaseUrl'])
            ->getMock();
        $connectedStore->method('getBaseUrl')->willReturn('https://second.example.com/');
        $website = $this->getMockBuilder(Website::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDefaultStore'])
            ->getMock();
        $website->method('getDefaultStore')->willReturn($connectedStore);

        $config = $this->createMock(Config::class);
        $config->method('getConnectedWebsiteId')->willReturn(2);
        $this->storeManager->method('getWebsite')->with(2)->willReturn($website);

        $logger = new MonitoringLogger($this->apiClient, $config, $this->logger, $this->storeManager, new JsonSerializer());
        $data   = json_decode($logger->buildData(), true);
        $this->assertIsArray($data);
        $this->assertSame('second.example.com', $data['domain'] ?? null);
    }

    public function testBuildDataDomainFallsBackToEmptyOnException(): void
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willThrowException(new \RuntimeException('no store'));

        $logger = new MonitoringLogger($this->apiClient, $this->config, $this->logger, $storeManager, new JsonSerializer());
        $data   = json_decode($logger->buildData(), true);
        $this->assertIsArray($data);
        $this->assertSame('', $data['domain'] ?? null);
    }

    public function testSendExceptionIsSwallowedAndLogged(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');
        $this->apiClient->method('postLog')->willThrowException(new ApiException('network error', true));

        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('MonitoringLogger failed'));

        $this->monitoringLogger->logInfo('ANY_EVENT');
    }

    public function testLogInfoDoesNotMirrorToLocalLoggerWhenDebugDisabled(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');
        $this->config->method('isDebugEnabled')->willReturn(false);

        $this->logger->expects($this->never())->method('info');
        $this->logger->expects($this->never())->method('error');

        $this->monitoringLogger->logInfo('ADD_API_KEY_SUCCESS');
    }

    public function testLogInfoMirrorsToLocalLoggerAtInfoLevelWhenDebugEnabled(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');
        $this->config->method('isDebugEnabled')->willReturn(true);

        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('ADD_API_KEY_SUCCESS'));
        $this->logger->expects($this->never())->method('error');

        $this->monitoringLogger->logInfo('ADD_API_KEY_SUCCESS');
    }

    public function testLogErrorMirrorsToLocalLoggerRegardlessOfDebugFlag(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');
        $this->config->method('isDebugEnabled')->willReturn(false);

        $this->logger->expects($this->once())->method('error')
            ->with($this->logicalAnd(
                $this->stringContains('ADD_DOMAIN_FAILED'),
                $this->stringContains('Invalid domain')
            ));

        $this->monitoringLogger->logError('ADD_DOMAIN_FAILED', 'Invalid domain');
    }

    public function testLocalLogOmitsDataWhenDebugDisabled(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');
        $this->config->method('isDebugEnabled')->willReturn(false);

        $this->logger->expects($this->once())->method('error')
            ->with($this->logicalNot($this->stringContains('example.com')));

        $this->monitoringLogger->logError('ADD_DOMAIN_FAILED', 'boom', '{"domain":"example.com"}');
    }

    public function testLocalLogIncludesDataWhenDebugEnabled(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');
        $this->config->method('isDebugEnabled')->willReturn(true);

        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('example.com'));

        $this->monitoringLogger->logInfo('ADD_DOMAIN_SUCCESS', '{"domain":"example.com"}');
    }

    public function testOrgIdCastToInt(): void
    {
        $this->config->method('getOrgId')->willReturn('23948');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io');

        $this->apiClient->expects($this->once())->method('postLog')->with(
            $this->anything(),
            $this->callback(fn(array $p) => $p['orgId'] === 23948)
        );

        $this->monitoringLogger->logInfo('TEST');
    }

    /**
     * @return void
     */
    public function testDataIsSentAsAnEscapedStringifiedJsonValue(): void
    {
        $this->config->method('getOrgId')->willReturn('1');
        $this->config->method('getLogUrl')->willReturn('https://events.yespo.io/logs/v1/plugin');

        $data     = $this->monitoringLogger->buildData(['batch' => 7]);
        $captured = null;
        $this->apiClient->expects($this->once())->method('postLog')->willReturnCallback(
            function (string $url, array $payload) use (&$captured): void {
                $captured = $payload;
            }
        );

        $this->monitoringLogger->logError('SEND_ORDERS_BULK_FAILED', 'Server error', $data);

        $this->assertIsArray($captured);
        $this->assertIsString($captured['data']);
        $this->assertSame($data, $captured['data']);

        $wire = (string) json_encode($captured);
        $this->assertStringContainsString('"data":"{\\"domain\\":', $wire);
        $this->assertStringNotContainsString('"data":{', $wire);
    }
}
