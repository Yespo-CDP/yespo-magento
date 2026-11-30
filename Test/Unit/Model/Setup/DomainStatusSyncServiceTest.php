<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Contact\DataSyncResumer;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\PendingReplayTrigger;
use Yespo\Cdp\Model\Setup\DomainStatusSyncService;
use Yespo\Cdp\Model\WebsiteResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DomainStatusSyncServiceTest extends TestCase
{
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private StateWriter&MockObject $stateWriter;
    private MonitoringLogger&MockObject $monitoringLogger;
    private WebsiteResolver&MockObject $websiteResolver;
    private Logger&MockObject $logger;
    private DomainStatusSyncService $service;

    protected function setUp(): void
    {
        $this->apiClient        = $this->createMock(ApiClientInterface::class);
        $this->config           = $this->createMock(Config::class);
        $this->stateWriter     = $this->createMock(StateWriter::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->websiteResolver  = $this->createMock(WebsiteResolver::class);
        $this->logger           = $this->createMock(Logger::class);

        $this->config->method('getConnectedWebsiteId')->willReturn(5);
        $this->websiteResolver->method('getDomain')->with(5)->willReturn('example.com');
        $this->config->method('isEnabledRaw')->willReturn(true);
        $this->apiClient->method('getAccountInfo')->willReturn(['orgId' => '1']);

        $this->service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $this->createMock(DataSyncResumer::class)
        );
    }

    public function testSkipsWhenNotConnected(): void
    {
        $this->config->method('getApiKey')->willReturn('');
        $this->apiClient->expects($this->never())->method('getDomains');

        $this->service->sync();
    }

    public function testSkipsEntirelyWhenDisabledForReasonOtherThanInvalidKey(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isEnabledRaw')->willReturn(false);
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_CONNECTION_FAILURE);

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $this->createMock(DataSyncResumer::class)
        );

        $this->apiClient->expects($this->never())->method('getAccountInfo');
        $this->apiClient->expects($this->never())->method('getDomains');
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $service->sync();
    }

    public function testDoesNotReEnableAnIntegrationThatWasNotAutoDisabled(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('api-key');
        $config->method('isEnabledRaw')->willReturn(false);
        $config->method('getDisabledReasonRaw')->willReturn('');

        $apiClient = $this->createMock(ApiClientInterface::class);
        $apiClient->expects($this->never())->method('getAccountInfo');
        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('delete');

        $service = new DomainStatusSyncService(
            $apiClient,
            $config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $this->createMock(DataSyncResumer::class)
        );

        $service->sync();
    }

    public function testKeepsProbingSilentlyWhenDisabledByInvalidKeyAndStillFailing(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('api-key');
        $config->method('isEnabledRaw')->willReturn(false);
        $config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_INVALID_KEY);
        $config->method('getConnectedWebsiteId')->willReturn(5);

        $apiClient = $this->createMock(ApiClientInterface::class);
        $apiClient->expects($this->once())->method('getAccountInfo')
            ->willThrowException(new \RuntimeException('Yespo API error: HTTP 401'));
        $apiClient->expects($this->never())->method('getDomains');
        $apiClient->expects($this->never())->method('getWebPushDomains');

        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->logger->expects($this->never())->method('info');
        $this->logger->expects($this->never())->method('error');
        $this->stateWriter->expects($this->never())->method('save');

        $service = new DomainStatusSyncService(
            $apiClient,
            $config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $this->createMock(DataSyncResumer::class)
        );

        $service->sync();
    }

    public function testAutoReconnectsWhenDisabledByInvalidKeyAndAccountInfoSucceeds(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('api-key');
        $config->method('isEnabledRaw')->willReturn(false);
        $config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_INVALID_KEY);
        $config->method('getConnectedWebsiteId')->willReturn(5);
        $config->method('getDomainStatusMissThreshold')->willReturn(3);

        $apiClient = $this->createMock(ApiClientInterface::class);
        $apiClient->method('getAccountInfo')->willReturn(['orgId' => '1']);
        $apiClient->method('getDomains')->willReturn([]);
        $apiClient->method('getWebPushDomains')->willReturn([]);

        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );
        $deleted = [];
        $this->stateWriter->method('delete')->willReturnCallback(
            function (string $path) use (&$deleted): void {
                $deleted[] = $path;
            }
        );

        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('re-enabled'));
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::SYNC_DOMAIN_STATUS_SUCCESS, $this->anything());
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->stateWriter->expects($this->atLeastOnce())->method('cleanConfigCache');
        $replayTrigger = $this->createMock(PendingReplayTrigger::class);
        $replayTrigger->expects($this->once())->method('trigger');

        $service = new DomainStatusSyncService(
            $apiClient,
            $config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $replayTrigger,
            $this->createMock(DataSyncResumer::class)
        );

        $service->sync();

        $this->assertSame('1', $saved['yespo_cdp/integration/enabled'] ?? null);
        $this->assertContains('yespo_cdp/integration/disabled_reason', $deleted);
    }

    /**
     * @param \Throwable|null $resumeError
     * @return array{0: DomainStatusSyncService, 1: DataSyncResumer&MockObject}
     */
    private function recoveringService(?\Throwable $resumeError = null): array
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('api-key');
        $config->method('isEnabledRaw')->willReturn(false);
        $config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_INVALID_KEY);
        $config->method('getConnectedWebsiteId')->willReturn(5);
        $config->method('getDomainStatusMissThreshold')->willReturn(3);

        $apiClient = $this->createMock(ApiClientInterface::class);
        $apiClient->method('getAccountInfo')->willReturn(['orgId' => '1']);
        $apiClient->method('getDomains')->willReturn([]);
        $apiClient->method('getWebPushDomains')->willReturn([]);

        $resumer = $this->createMock(DataSyncResumer::class);
        if ($resumeError !== null) {
            $resumer->method('resumeAfterInvalidKey')->willThrowException($resumeError);
        } else {
            $resumer->method('resumeAfterInvalidKey')->willReturn('contacts');
        }

        $service = new DomainStatusSyncService(
            $apiClient,
            $config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $resumer
        );

        return [$service, $resumer];
    }

    public function testResumesTheImportStoppedByTheInvalidKeyAfterAutoReconnect(): void
    {
        [$service, $resumer] = $this->recoveringService();
        $resumer->expects($this->once())->method('resumeAfterInvalidKey');
        $infos = [];
        $this->logger->method('info')->willReturnCallback(
            function (string $message) use (&$infos): void {
                $infos[] = $message;
            }
        );

        $service->sync();

        $this->assertCount(1, array_filter($infos, static fn (string $m): bool => str_contains($m, 'contacts import resumed')));
    }

    public function testAutoReconnectSurvivesAFailedImportResume(): void
    {
        [$service] = $this->recoveringService(new \RuntimeException('queue down'));
        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('could not resume the import'));

        $service->sync();

        $this->assertSame('1', $saved['yespo_cdp/integration/enabled'] ?? null);
    }

    public function testDoesNotResumeTheImportWhenTheIntegrationWasNotDisabled(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $resumer = $this->createMock(DataSyncResumer::class);
        $resumer->expects($this->never())->method('resumeAfterInvalidKey');

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $resumer
        );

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
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $this->createMock(DataSyncResumer::class)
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
        $this->config->method('isDomainRegisteredRaw')->willReturn(false);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'example.com', 'siteId' => 'S1']]);
        $this->apiClient->method('getWebPushDomains')->willReturn([]);

        $this->stateWriter->expects($this->once())->method('save')
            ->with('yespo_cdp/integration/domain_registered', '1');
        $this->stateWriter->expects($this->never())->method('delete');
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::SYNC_DOMAIN_STATUS_SUCCESS, $this->anything());

        $this->service->sync();
    }

    public function testMarksDomainUnregisteredWhenAbsentRemotely(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(false);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(false);
        $this->apiClient->method('getDomains')->willReturn([]);
        $this->apiClient->method('getWebPushDomains')->willReturn([]);

        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('delete');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->service->sync();
    }

    public function testDoesNotLogWhenNothingChanged(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'example.com']]);
        $this->apiClient->method('getWebPushDomains')->willReturn([['domain' => 'example.com']]);

        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('cleanConfigCache');

        $this->service->sync();
    }

    public function testLogsFailureWithoutThrowing(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->apiClient->method('getDomains')->willThrowException(new \RuntimeException('api down'));
        $this->monitoringLogger->expects($this->once())->method('logError');

        $this->service->sync();
    }

    /**
     * @return void
     */
    public function testApiFailureOnTheDomainListChangesNoFlags(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $this->apiClient->method('getDomains')->willThrowException(new ApiException('HTTP 503', true, 503));
        $this->apiClient->expects($this->never())->method('getWebPushDomains');

        $this->stateWriter->expects($this->never())->method('save');
        $this->stateWriter->expects($this->never())->method('delete');
        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SYNC_DOMAIN_STATUS_FAILED, $this->stringContains('HTTP 503'), $this->anything());

        $this->service->sync();
    }

    /**
     * @return void
     */
    public function testApiFailureOnTheWebPushListKeepsTheWebPushFlagAndMissCounter(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(false);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getWebPushDomainRegisteredMissCountRaw')->willReturn(1);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'example.com']]);
        $this->apiClient->method('getWebPushDomains')->willThrowException(new ApiException('connection refused', true, 0));

        $saved = [];
        $this->stateWriter->method('save')->willReturnCallback(function (string $path, string $value) use (&$saved): void {
            $saved[$path] = $value;
        });
        $this->stateWriter->expects($this->never())->method('delete');
        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SYNC_DOMAIN_STATUS_FAILED, $this->stringContains('connection refused'), $this->anything());

        $this->service->sync();

        $this->assertSame(['yespo_cdp/integration/domain_registered' => '1'], $saved);
    }

    public function testLogsAndSkipsWhenNotConnectedToAnyWebsite(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('api-key');
        $config->method('isEnabledRaw')->willReturn(true);
        $config->method('getConnectedWebsiteId')->willReturn(null);

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $this->createMock(DataSyncResumer::class)
        );

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::RESOLVE_DOMAIN_FAILED);
        $this->apiClient->expects($this->never())->method('getDomains');

        $service->sync();
    }

    public function testDoesNotFlipDomainRegisteredOffOnFirstMissBelowThreshold(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $this->config->method('getDomainRegisteredMissCountRaw')->willReturn(0);
        $this->apiClient->method('getDomains')->willReturn([]);
        $this->apiClient->method('getWebPushDomains')->willReturn([['domain' => 'example.com']]);

        $saved = [];
        $deleted = [];
        $this->stateWriter->method('save')->willReturnCallback(function ($path, $value) use (&$saved) {
            $saved[$path] = $value;
        });
        $this->stateWriter->method('delete')->willReturnCallback(function ($path) use (&$deleted) {
            $deleted[] = $path;
        });
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->service->sync();

        $this->assertSame('1', $saved['yespo_cdp_options/advanced/domain_registered_miss_count'] ?? null);
        $this->assertNotContains('yespo_cdp/integration/domain_registered', $deleted);
    }

    public function testFlipsDomainRegisteredOffOnceMissThresholdReached(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $this->config->method('getDomainRegisteredMissCountRaw')->willReturn(2);
        $this->apiClient->method('getDomains')->willReturn([]);
        $this->apiClient->method('getWebPushDomains')->willReturn([['domain' => 'example.com']]);

        $deleted = [];
        $this->stateWriter->method('delete')->willReturnCallback(function ($path) use (&$deleted) {
            $deleted[] = $path;
        });
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::SYNC_DOMAIN_STATUS_SUCCESS, $this->anything());

        $this->service->sync();

        $this->assertContains('yespo_cdp/integration/domain_registered', $deleted);
        $this->assertContains('yespo_cdp_options/advanced/domain_registered_miss_count', $deleted);
    }

    /**
     * @return void
     */
    public function testClearsTheWebPushCreationOnceThePushDomainIsConfirmedMissing(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainCreatedRaw')->willReturn(true);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $this->config->method('getWebPushDomainRegisteredMissCountRaw')->willReturn(2);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'example.com']]);
        $this->apiClient->method('getWebPushDomains')->willReturn([]);

        $deleted = [];
        $this->stateWriter->method('delete')->willReturnCallback(function ($path) use (&$deleted) {
            $deleted[] = $path;
        });

        $this->service->sync();

        $this->assertContains('yespo_cdp/integration/webpush_domain_registered', $deleted);
        $this->assertContains('yespo_cdp/integration/webpush_domain_created', $deleted);
    }

    /**
     * @return void
     */
    public function testKeepsTheWebPushCreationWhenOnlyTheSiteDomainIsMissing(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainCreatedRaw')->willReturn(true);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $this->config->method('getDomainRegisteredMissCountRaw')->willReturn(2);
        $this->apiClient->method('getDomains')->willReturn([]);
        $this->apiClient->method('getWebPushDomains')->willReturn([['domain' => 'example.com']]);

        $deleted = [];
        $this->stateWriter->method('delete')->willReturnCallback(function ($path) use (&$deleted) {
            $deleted[] = $path;
        });

        $this->service->sync();

        $this->assertContains('yespo_cdp/integration/domain_registered', $deleted);
        $this->assertNotContains('yespo_cdp/integration/webpush_domain_created', $deleted);
    }

    /**
     * @return void
     */
    public function testMatchesTheDomainRegardlessOfCase(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(1);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'Example.COM']]);
        $this->apiClient->method('getWebPushDomains')->willReturn([['domain' => 'EXAMPLE.com']]);

        $this->stateWriter->expects($this->never())->method('delete');
        $this->stateWriter->expects($this->never())->method('save');

        $this->service->sync();
    }

    public function testResetsMissCountWhenDomainFoundAgainAfterAMissStreak(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $this->config->method('isDomainRegisteredRaw')->willReturn(true);
        $this->config->method('isWebPushDomainRegisteredRaw')->willReturn(true);
        $this->config->method('getDomainStatusMissThreshold')->willReturn(3);
        $this->config->method('getDomainRegisteredMissCountRaw')->willReturn(2);
        $this->apiClient->method('getDomains')->willReturn([['domain' => 'example.com']]);
        $this->apiClient->method('getWebPushDomains')->willReturn([['domain' => 'example.com']]);

        $deleted = [];
        $this->stateWriter->method('delete')->willReturnCallback(function ($path) use (&$deleted) {
            $deleted[] = $path;
        });
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->service->sync();

        $this->assertContains('yespo_cdp_options/advanced/domain_registered_miss_count', $deleted);
    }

    public function testLogsAndSkipsWhenResolvedDomainIsEmpty(): void
    {
        $this->config->method('getApiKey')->willReturn('api-key');
        $websiteResolver = $this->createMock(WebsiteResolver::class);
        $websiteResolver->method('getDomain')->willReturn('');

        $service = new DomainStatusSyncService(
            $this->apiClient,
            $this->config,
            $this->stateWriter,
            $this->monitoringLogger,
            $websiteResolver,
            $this->logger,
            $this->createMock(PendingReplayTrigger::class),
            $this->createMock(DataSyncResumer::class)
        );

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::RESOLVE_DOMAIN_FAILED);
        $this->apiClient->expects($this->never())->method('getDomains');

        $service->sync();
    }
}
