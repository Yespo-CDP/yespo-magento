<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Setup\DomainStatusSyncService;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class DomainStatusSyncServiceTest
 * @package Yespo\Cdp\Test\Unit\Model\Setup
 */
class DomainStatusSyncServiceTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private TypeListInterface&MockObject $cacheTypeList;
    private MonitoringLogger&MockObject $monitoringLogger;
    private WebsiteResolver&MockObject $websiteResolver;
    private DomainStatusSyncService $service;

    protected function setUp(): void
    {
        $this->apiClient        = $this->createMock(ApiClientInterface::class);
        $this->config           = $this->createMock(Config::class);
        $this->configWriter     = $this->createMock(WriterInterface::class);
        $this->cacheTypeList    = $this->createMock(TypeListInterface::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->websiteResolver  = $this->createMock(WebsiteResolver::class);

        $this->config->method('getConnectedWebsiteId')->willReturn(5);
        $this->websiteResolver->method('getDomain')->with(5)->willReturn('example.com');
        $this->config->method('isEnabled')->willReturn(true);
        $this->apiClient->method('getAccountInfo')->willReturn(['orgId' => '1']);

        $this->service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $this->websiteResolver
        );
    }

    public function testSkipsWhenNotConnected(): void
    {
        $this->config->method('getApiKey')->willReturn('');
        $this->apiClient->expects($this->never())->method('getDomains');

        $this->service->sync();
    }

    public function testSkipsEntirelyWhenAlreadyDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isEnabled')->willReturn(false);

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $this->websiteResolver
        );

        $this->apiClient->expects($this->never())->method('getAccountInfo');
        $this->apiClient->expects($this->never())->method('getDomains');
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $service->sync();
    }

    public function testLogsFailureOnceWhenAccountInfoFailsAndSkipsDomainReconciliation(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->apiClient = $this->createMock(ApiClientInterface::class);
        $this->apiClient->method('getAccountInfo')->willThrowException(new \RuntimeException('Unauthorized'));

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $this->websiteResolver
        );

        $this->apiClient->expects($this->never())->method('getDomains');
        $this->apiClient->expects($this->never())->method('getWebPushDomains');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SYNC_DOMAIN_STATUS_FAILED, $this->anything(), $this->anything());

        $service->sync();
    }

    public function testMarksDomainRegisteredWhenPresentRemotely(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegistered')->willReturn(false);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'example.com', 'siteId' => 'S1']]);
        $this->apiClient->method('getWebPushDomains')->willReturn([]);

        $this->configWriter->expects($this->once())->method('save')
            ->with('yespo_cdp/integration/domain_registered', '1');
        $this->configWriter->expects($this->once())->method('delete')
            ->with('yespo_cdp/integration/webpush_domain_registered');
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::SYNC_DOMAIN_STATUS_SUCCESS, $this->anything());

        $this->service->sync();
    }

    public function testMarksDomainUnregisteredWhenAbsentRemotely(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegistered')->willReturn(false);
        $this->config->method('isWebPushDomainRegistered')->willReturn(false);
        $this->apiClient->method('getDomains')->willReturn([]);
        $this->apiClient->method('getWebPushDomains')->willReturn([]);

        $this->configWriter->expects($this->never())->method('save');
        $this->configWriter->expects($this->exactly(2))->method('delete');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->service->sync();
    }

    public function testDoesNotLogWhenNothingChanged(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegistered')->willReturn(true);
        $this->config->method('isWebPushDomainRegistered')->willReturn(true);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'example.com']]);
        $this->apiClient->method('getWebPushDomains')->willReturn([['domain' => 'example.com']]);

        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->service->sync();
    }

    public function testLogsFailureWithoutThrowing(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->apiClient->method('getDomains')->willThrowException(new \RuntimeException('api down'));
        $this->monitoringLogger->expects($this->once())->method('logError');

        $this->service->sync();
    }

    public function testLogsAndSkipsWhenNotConnectedToAnyWebsite(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('api-key');
        $config->method('isEnabled')->willReturn(true);
        $config->method('getConnectedWebsiteId')->willReturn(null);

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $this->websiteResolver
        );

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::RESOLVE_DOMAIN_FAILED);
        $this->apiClient->expects($this->never())->method('getDomains');

        $service->sync();
    }

    public function testLogsAndSkipsWhenResolvedDomainIsEmpty(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $websiteResolver = $this->createMock(WebsiteResolver::class);
        $websiteResolver->method('getDomain')->willReturn('');

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $websiteResolver
        );

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::RESOLVE_DOMAIN_FAILED);
        $this->apiClient->expects($this->never())->method('getDomains');

        $service->sync();
    }
}
