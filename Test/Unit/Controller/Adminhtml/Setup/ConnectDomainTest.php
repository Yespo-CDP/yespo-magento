<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\ConnectDomain;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectDomainTest extends TestCase
{
    private const SCRIPT = '<script>(function(){ /* Yespo site script */ })();</script>';

    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private WebsiteResolver&MockObject $websiteResolver;
    private MonitoringLogger&MockObject $monitoringLogger;
    private ManagerInterface&MockObject $messageManager;

    /**
     * @var list<string>
     */
    private array $connectionIds = ['conn-1'];

    private bool $disconnectFailed = false;

    /**
     * @var array<string, mixed>
     */
    private array $response = [];

    /**
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private array $events = [];

    /**
     * @var array<string, string>
     */
    private array $saved = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient        = $this->createMock(ApiClientInterface::class);
        $this->config           = $this->createMock(Config::class);
        $this->configWriter     = $this->createMock(WriterInterface::class);
        $this->websiteResolver  = $this->createMock(WebsiteResolver::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->messageManager   = $this->createMock(ManagerInterface::class);

        $this->monitoringLogger->method('buildData')->willReturn('{}');
        $this->monitoringLogger->method('logInfo')->willReturnCallback(function (string $code): void {
            $this->events[] = ['info', $code, ''];
        });
        $this->monitoringLogger->method('logError')->willReturnCallback(
            function (string $code, string $error): void {
                $this->events[] = ['error', $code, $error];
            }
        );
    }

    /**
     * @param bool $domainRegistered
     * @param string $domain
     * @param string|null $siteId
     * @return ConnectDomain
     */
    private function makeController(
        bool $domainRegistered = false,
        string $domain = 'shop.example.com',
        ?string $siteId = null
    ): ConnectDomain {
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDomainRegisteredRaw')->willReturn($domainRegistered);
        $this->config->method('getSiteIdRaw')->willReturn($siteId ?? ($domainRegistered ? 'site-1' : ''));
        $this->config->method('getConnectionIdRaw')->willReturnCallback(
            fn (): string => count($this->connectionIds) > 1 ? array_shift($this->connectionIds) : $this->connectionIds[0]
        );
        $this->config->method('isDisconnectFailedRaw')->willReturnCallback(fn (): bool => $this->disconnectFailed);
        $this->websiteResolver->method('getDomain')->willReturn($domain);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));
        $context->method('getMessageManager')->willReturn($this->messageManager);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function (array $data) use ($json): Json {
            $this->response = $data;
            return $json;
        });
        $resultJsonFactory = $this->createMock(JsonFactory::class);
        $resultJsonFactory->method('create')->willReturn($json);

        return new ConnectDomain(
            $context,
            $resultJsonFactory,
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->websiteResolver,
            $this->monitoringLogger
        );
    }

    /**
     * @return void
     */
    private function recordSaves(): void
    {
        $this->configWriter->method('save')->willReturnCallback(function (string $path, string $value): void {
            $this->saved[$path] = $value;
        });
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function lastEvent(): array
    {
        $this->assertNotSame([], $this->events);
        return $this->events[array_key_last($this->events)];
    }

    /**
     * @return list<string>
     */
    private function eventCodes(): array
    {
        return array_map(static fn (array $event): string => $event[0] . ':' . $event[1], $this->events);
    }

    /**
     * @return void
     */
    public function testRegistersTheDomainStoresTheSiteIdAndInstallsTheScript(): void
    {
        $this->apiClient->expects($this->once())->method('registerSiteDomain')->with('shop.example.com')
            ->willReturn(['siteId' => 'S1']);
        $this->apiClient->method('getSiteScript')->willReturn(self::SCRIPT);
        $this->recordSaves();
        $this->messageManager->expects($this->once())->method('addWarningMessage');

        $this->makeController()->execute();

        $this->assertSame(['success' => true, 'domain' => 'shop.example.com'], $this->response);
        $this->assertSame('S1', $this->saved['yespo_cdp/integration/site_id'] ?? null);
        $this->assertSame('1', $this->saved['yespo_cdp/integration/domain_registered'] ?? null);
        $this->assertSame(self::SCRIPT, $this->saved['yespo_cdp/integration/site_script'] ?? null);
        $this->assertSame([
            'info:' . EventCode::ADD_DOMAIN_SUCCESS,
            'info:' . EventCode::GET_SCRIPT_SUCCESS,
            'info:' . EventCode::INSERT_SITE_SCRIPT_SUCCESS,
        ], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testRegistrationWithoutSiteIdTakesItFromTheDomainList(): void
    {
        $this->apiClient->method('registerSiteDomain')->willReturn([]);
        $this->apiClient->method('getDomains')->willReturn([
            ['domain' => 'other.example.com', 'siteId' => 'X'],
            ['domain' => 'shop.example.com', 'siteId' => 'ABC123'],
        ]);
        $this->apiClient->method('getSiteScript')->willReturn(self::SCRIPT);
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertSame('ABC123', $this->saved['yespo_cdp/integration/site_id'] ?? null);
        $this->assertSame('1', $this->saved['yespo_cdp/integration/domain_registered'] ?? null);
    }

    /**
     * @return void
     */
    public function testRegistrationWithoutAnySiteIdFailsAndLeavesTheDomainUnregistered(): void
    {
        $this->apiClient->method('registerSiteDomain')->willReturn([]);
        $this->apiClient->method('getDomains')->willReturn([]);
        $this->apiClient->expects($this->never())->method('getSiteScript');
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertTrue($this->response['retryable']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/domain_registered', $this->saved);
        $this->assertSame('error:' . EventCode::ADD_DOMAIN_FAILED, $this->eventCodes()[0]);
    }

    /**
     * @return void
     */
    public function testSkipsTheDomainPostWhenAlreadyRegistered(): void
    {
        $this->apiClient->expects($this->never())->method('registerSiteDomain');
        $this->apiClient->expects($this->once())->method('getSiteScript')
            ->willThrowException(new ApiException('boom', true, 500));

        $this->makeController(true)->execute();
    }

    /**
     * @return void
     */
    public function testRegistersTheDomainAgainWhenItIsFlaggedButHasNoSiteId(): void
    {
        $this->apiClient->expects($this->once())->method('registerSiteDomain')
            ->with('shop.example.com')->willReturn(['siteId' => 'site-9']);
        $this->apiClient->method('getSiteScript')->willThrowException(new ApiException('boom', true, 500));
        $this->recordSaves();

        $this->makeController(true, 'shop.example.com', '')->execute();

        $this->assertSame('site-9', $this->saved['yespo_cdp/integration/site_id'] ?? null);
    }

    /**
     * @return void
     */
    public function testUnresolvableDomainFailsBeforeAnyApiCall(): void
    {
        $this->apiClient->expects($this->never())->method('registerSiteDomain');
        $this->apiClient->expects($this->never())->method('getSiteScript');

        $this->makeController(false, '')->execute();

        $this->assertFalse($this->response['success']);
        $this->assertSame(['error:' . EventCode::RESOLVE_DOMAIN_FAILED], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testInvalidKeyDuringRegistrationTellsTheAdminToReconnect(): void
    {
        $this->apiClient->method('registerSiteDomain')->willThrowException(new ApiException('HTTP 401', false, 401));
        $this->apiClient->expects($this->never())->method('getSiteScript');
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertTrue($this->response['invalidKey']);
        $this->assertFalse($this->response['retryable']);
        $this->assertSame([], $this->saved);
        $this->assertSame(['error:' . EventCode::ADD_DOMAIN_FAILED], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testRejectedRegistrationIsNotRetryable(): void
    {
        $this->apiClient->method('registerSiteDomain')->willThrowException(new ApiException('HTTP 400', false, 400));

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertFalse($this->response['retryable']);
        $this->assertArrayNotHasKey('invalidKey', $this->response);
        $this->assertSame([['error', EventCode::ADD_DOMAIN_FAILED, 'HTTP 400']], $this->events);
    }

    /**
     * @return void
     */
    public function testScriptDownloadFailureKeepsTheRegisteredDomainAndIsRetryable(): void
    {
        $this->apiClient->method('registerSiteDomain')->willReturn(['siteId' => 'S1']);
        $this->apiClient->method('getSiteScript')->willThrowException(new ApiException('HTTP 503', true, 503));
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertTrue($this->response['retryable']);
        $this->assertSame('1', $this->saved['yespo_cdp/integration/domain_registered'] ?? null);
        $this->assertArrayNotHasKey('yespo_cdp/integration/site_script', $this->saved);
        $this->assertSame(
            ['info:' . EventCode::ADD_DOMAIN_SUCCESS, 'error:' . EventCode::GET_SCRIPT_FAILED],
            $this->eventCodes()
        );
    }

    /**
     * @return void
     */
    public function testBlankSiteScriptIsRejectedInsteadOfBeingPersisted(): void
    {
        $this->apiClient->method('getSiteScript')->willReturn("  \n ");
        $this->configWriter->expects($this->never())->method('save');

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertSame([['error', EventCode::GET_SCRIPT_FAILED, 'Site script response is empty.']], $this->events);
    }

    /**
     * @return void
     */
    public function testConfigSaveFailureIsReportedAsAScriptInstallFailure(): void
    {
        $this->apiClient->method('getSiteScript')->willReturn(self::SCRIPT);
        $this->configWriter->method('save')->willThrowException(new \RuntimeException('DB is gone'));
        $this->messageManager->expects($this->never())->method('addWarningMessage');

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertSame(EventCode::INSERT_SITE_SCRIPT_FAILED, $this->lastEvent()[1]);
        $this->assertStringContainsString('DB is gone', $this->lastEvent()[2]);
    }

    /**
     * @return void
     */
    public function testDisconnectDuringTheDomainRegistrationSavesNothing(): void
    {
        $this->connectionIds = ['conn-1', 'conn-2'];
        $this->apiClient->method('registerSiteDomain')->willReturn(['siteId' => 'S1']);
        $this->apiClient->expects($this->never())->method('getSiteScript');
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertFalse($this->response['retryable']);
        $this->assertSame([], $this->saved);
        $this->assertSame(EventCode::INSERT_SITE_SCRIPT_FAILED, $this->lastEvent()[1]);
    }

    /**
     * @return void
     */
    public function testDisconnectWhileTheScriptWasDownloadedSavesNoScript(): void
    {
        $this->apiClient->method('getSiteScript')->willReturnCallback(function (): string {
            $this->disconnectFailed = true;
            return '<script>eS("init")</script>';
        });
        $this->recordSaves();
        $this->messageManager->expects($this->never())->method('addWarningMessage');

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/site_script', $this->saved);
    }

    /**
     * @return void
     */
    public function testAnUnfinishedDisconnectRefusesTheSetup(): void
    {
        $this->disconnectFailed = true;
        $this->apiClient->expects($this->never())->method('registerSiteDomain');
        $this->apiClient->expects($this->never())->method('getSiteScript');

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertFalse($this->response['retryable']);
        $this->assertStringContainsString('Disconnect did not fully complete', $this->response['error']);
    }
}
