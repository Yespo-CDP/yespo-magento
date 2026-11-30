<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\ConnectWebPush;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\ServiceWorker\ReachabilityChecker;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectWebPushTest extends TestCase
{
    private const SCRIPT = ['script' => '<script>eS("init")</script>', 'serviceWorker' => 'importScripts("sw.js");'];

    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private WebsiteResolver&MockObject $websiteResolver;
    private ServiceWorkerWriter&MockObject $serviceWorkerWriter;
    private MonitoringLogger&MockObject $monitoringLogger;
    private ManagerInterface&MockObject $messageManager;
    private Session&MockObject $session;
    private ReachabilityChecker&MockObject $reachabilityChecker;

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
     * Monitoring events in the order they were logged: [level, event code, error message]
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private array $events = [];

    /**
     * Config paths written, in order: path => value
     *
     * @var array<string, string>
     */
    private array $saved = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->apiClient           = $this->createMock(ApiClientInterface::class);
        $this->config              = $this->createMock(Config::class);
        $this->configWriter        = $this->createMock(WriterInterface::class);
        $this->websiteResolver     = $this->createMock(WebsiteResolver::class);
        $this->serviceWorkerWriter = $this->createMock(ServiceWorkerWriter::class);
        $this->monitoringLogger    = $this->createMock(MonitoringLogger::class);
        $this->messageManager      = $this->createMock(ManagerInterface::class);
        $this->session             = $this->createMock(Session::class);
        $this->reachabilityChecker = $this->createMock(ReachabilityChecker::class);

        $this->serviceWorkerWriter->method('fileName')->willReturn('push-yespo-sw.js');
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
     * @param bool $domainCreated
     * @param string $domain
     * @return ConnectWebPush
     */
    private function makeController(bool $domainCreated = false, string $domain = 'shop.example.com'): ConnectWebPush
    {
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isWebPushDomainCreatedRaw')->willReturn($domainCreated);
        $this->config->method('getConnectionIdRaw')->willReturnCallback(
            fn (): string => count($this->connectionIds) > 1 ? array_shift($this->connectionIds) : $this->connectionIds[0]
        );
        $this->config->method('isDisconnectFailedRaw')->willReturnCallback(fn (): bool => $this->disconnectFailed);
        $this->websiteResolver->method('getDomain')->willReturn($domain);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->session);
        $context->method('getMessageManager')->willReturn($this->messageManager);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function (array $data) use ($json): Json {
            $this->response = $data;
            return $json;
        });
        $resultJsonFactory = $this->createMock(JsonFactory::class);
        $resultJsonFactory->method('create')->willReturn($json);

        return new ConnectWebPush(
            $context,
            $resultJsonFactory,
            $this->apiClient,
            $this->config,
            $this->configWriter,
            $this->websiteResolver,
            $this->serviceWorkerWriter,
            $this->monitoringLogger,
            $this->reachabilityChecker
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
    public function testRegistersTheWebPushDomainAndFlagsItWhenNotYetCreated(): void
    {
        $this->apiClient->expects($this->once())->method('enableWebPushDomain')->willReturn(['errors' => []]);
        $this->apiClient->method('getWebPushScript')->willThrowException(new ApiException('boom', true, 500));
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertSame('1', $this->saved['yespo_cdp/integration/webpush_domain_created'] ?? null);
    }

    /**
     * @return void
     */
    public function testRegistersTheServiceWorkerUnderTheStorefrontPath(): void
    {
        $this->websiteResolver->method('getBasePath')->willReturn('/shop/');
        $this->apiClient->expects($this->once())->method('enableWebPushDomain')->with([
            'domain'             => 'shop.example.com',
            'serviceWorkerName'  => 'push-yespo-sw.js',
            'serviceWorkerPath'  => '/shop/',
            'serviceWorkerScope' => '/shop/',
        ])->willReturn(['errors' => []]);
        $this->apiClient->method('getWebPushScript')->willThrowException(new ApiException('boom', true, 500));

        $this->makeController()->execute();
    }

    /**
     * @return void
     */
    public function testSkipsTheWebPushDomainPostWhenAlreadyCreated(): void
    {
        $this->apiClient->expects($this->never())->method('enableWebPushDomain');
        $this->apiClient->expects($this->once())->method('getWebPushScript')
            ->willThrowException(new ApiException('boom', true, 500));

        $this->makeController(true)->execute();
    }

    /**
     * @return void
     */
    public function testFullSetupStoresTheScriptsLogsEveryStepAndReportsSuccess(): void
    {
        $this->apiClient->method('enableWebPushDomain')->willReturn([]);
        $this->apiClient->method('getWebPushScript')->with('shop.example.com')->willReturn(self::SCRIPT);
        $this->serviceWorkerWriter->expects($this->once())->method('write')->with(1, self::SCRIPT['serviceWorker']);
        $this->recordSaves();
        $this->messageManager->expects($this->once())->method('addWarningMessage');

        $this->makeController()->execute();

        $this->assertTrue($this->response['success']);
        $this->assertSame(self::SCRIPT['script'], $this->saved['yespo_cdp/integration/webpush_page_script'] ?? null);
        $this->assertSame(self::SCRIPT['serviceWorker'], $this->saved['yespo_cdp/integration/webpush_sw_content'] ?? null);
        $this->assertSame('1', $this->saved['yespo_cdp/integration/webpush_domain_registered'] ?? null);
        $this->assertSame([
            'info:' . EventCode::ADD_WEB_PUSH_DOMAIN_SUCCESS,
            'info:' . EventCode::GET_WEB_PUSH_DOMAIN_SUCCESS,
            'info:' . EventCode::ADD_SERVICE_WORKER_SUCCESS,
            'info:' . EventCode::INSERT_WEB_PUSH_SCRIPT_SUCCESS,
        ], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testUnresolvableDomainFailsBeforeAnyApiCall(): void
    {
        $this->apiClient->expects($this->never())->method('enableWebPushDomain');
        $this->apiClient->expects($this->never())->method('getWebPushScript');

        $this->makeController(false, '')->execute();

        $this->assertFalse($this->response['success']);
        $this->assertSame(['error:' . EventCode::RESOLVE_DOMAIN_FAILED], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testErrorsInTheRegistrationResponseFailWithoutFlaggingTheDomainCreated(): void
    {
        $this->apiClient->method('enableWebPushDomain')->willReturn(['errors' => [['message' => 'Domain is invalid']]]);
        $this->apiClient->expects($this->never())->method('getWebPushScript');
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertFalse($this->response['retryable']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/webpush_domain_created', $this->saved);
        $this->assertSame([['error', EventCode::ADD_WEB_PUSH_DOMAIN_FAILED, 'Domain is invalid']], $this->events);
    }

    /**
     * @return void
     */
    public function testInvalidKeyDuringRegistrationTellsTheAdminToReconnect(): void
    {
        $this->apiClient->method('enableWebPushDomain')
            ->willThrowException(new ApiException('HTTP 401', false, 401));

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertTrue($this->response['invalidKey']);
        $this->assertFalse($this->response['retryable']);
        $this->assertStringContainsString('Invalid API key', $this->response['error']);
        $this->assertSame(['error:' . EventCode::ADD_WEB_PUSH_DOMAIN_FAILED], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testTemporaryRegistrationFailureIsReportedAsRetryable(): void
    {
        $this->apiClient->method('enableWebPushDomain')
            ->willThrowException(new ApiException('HTTP 503', true, 503));

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertTrue($this->response['retryable']);
        $this->assertArrayNotHasKey('invalidKey', $this->response);
        $this->assertSame(['error:' . EventCode::ADD_WEB_PUSH_DOMAIN_FAILED], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testScriptDownloadFailureKeepsTheDomainAndLogsTheStep(): void
    {
        $this->apiClient->method('getWebPushScript')->willThrowException(new ApiException('HTTP 502', true, 502));
        $this->serviceWorkerWriter->expects($this->never())->method('write');
        $this->recordSaves();

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertTrue($this->response['retryable']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/webpush_domain_registered', $this->saved);
        $this->assertSame(['error:' . EventCode::GET_WEB_PUSH_DOMAIN_FAILED], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testIncompleteScriptResponseIsNotInstalled(): void
    {
        $this->apiClient->method('getWebPushScript')->willReturn(['script' => self::SCRIPT['script']]);
        $this->serviceWorkerWriter->expects($this->never())->method('write');
        $this->recordSaves();

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertSame([], $this->saved);
        $this->assertSame(
            ['info:' . EventCode::GET_WEB_PUSH_DOMAIN_SUCCESS, 'error:' . EventCode::GET_WEB_PUSH_DOMAIN_FAILED],
            $this->eventCodes()
        );
    }

    /**
     * @return void
     */
    public function testUnwritableFileAndUnreachableUrlFailWithoutInstallingThePageScript(): void
    {
        $this->apiClient->method('getWebPushScript')->willReturn(self::SCRIPT);
        $this->serviceWorkerWriter->method('write')->willThrowException(new \RuntimeException('pub/ is read-only'));
        $this->reachabilityChecker->method('check')
            ->with(1, 'push-yespo-sw.js', self::SCRIPT['serviceWorker'])
            ->willReturn('https://shop.example.com/push-yespo-sw.js answered HTTP 404');
        $this->recordSaves();
        $this->configWriter->expects($this->once())->method('delete')
            ->with('yespo_cdp/integration/webpush_sw_content');

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertFalse($this->response['retryable']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/webpush_page_script', $this->saved);
        $this->assertArrayNotHasKey('yespo_cdp/integration/webpush_domain_registered', $this->saved);
        $this->assertSame('error', $this->lastEvent()[0]);
        $this->assertSame(EventCode::ADD_SERVICE_WORKER_FAILED, $this->lastEvent()[1]);
        $this->assertStringContainsString('pub/ is read-only', $this->lastEvent()[2]);
        $this->assertStringContainsString('HTTP 404', $this->lastEvent()[2]);
    }

    /**
     * @return void
     */
    public function testUnwritableFileIsInstalledWhenTheRouterServesTheStoredContent(): void
    {
        $this->apiClient->method('getWebPushScript')->willReturn(self::SCRIPT);
        $this->serviceWorkerWriter->method('write')->willThrowException(new \RuntimeException('pub/ is read-only'));
        $this->reachabilityChecker->method('check')->willReturn('');
        $this->recordSaves();

        $this->makeController(true)->execute();

        $this->assertTrue($this->response['success']);
        $this->assertSame(self::SCRIPT['script'], $this->saved['yespo_cdp/integration/webpush_page_script'] ?? null);
        $this->assertSame('1', $this->saved['yespo_cdp/integration/webpush_domain_registered'] ?? null);
        $this->assertSame([
            'info:' . EventCode::GET_WEB_PUSH_DOMAIN_SUCCESS,
            'info:' . EventCode::ADD_SERVICE_WORKER_SUCCESS,
            'info:' . EventCode::INSERT_WEB_PUSH_SCRIPT_SUCCESS,
        ], $this->eventCodes());
    }

    /**
     * @return void
     */
    public function testServiceWorkerContentIsStoredBeforeTheFileAndThePageScriptAfterIt(): void
    {
        $this->apiClient->method('getWebPushScript')->willReturn(self::SCRIPT);
        $order = [];
        $this->configWriter->method('save')->willReturnCallback(function (string $path) use (&$order): void {
            $order[] = $path;
        });
        $this->serviceWorkerWriter->method('write')->willReturnCallback(function () use (&$order): void {
            $order[] = 'file';
        });

        $this->makeController(true)->execute();

        $this->assertSame([
            'yespo_cdp/integration/webpush_sw_content',
            'file',
            'yespo_cdp/integration/webpush_page_script',
            'yespo_cdp/integration/webpush_domain_registered',
        ], $order);
    }

    /**
     * @return void
     */
    public function testDisconnectDuringTheInstallRemovesTheFileAndSavesNothingMore(): void
    {
        $this->apiClient->method('getWebPushScript')->willReturn(self::SCRIPT);
        $this->serviceWorkerWriter->method('write')->willReturnCallback(function (): void {
            $this->disconnectFailed = true;
        });
        $this->recordSaves();
        $this->serviceWorkerWriter->expects($this->once())->method('delete')->with(1);
        $this->messageManager->expects($this->never())->method('addWarningMessage');

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertFalse($this->response['retryable']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/webpush_page_script', $this->saved);
        $this->assertArrayNotHasKey('yespo_cdp/integration/webpush_domain_registered', $this->saved);
        $this->assertSame(EventCode::INSERT_WEB_PUSH_SCRIPT_FAILED, $this->lastEvent()[1]);
    }

    /**
     * @return void
     */
    public function testNewConnectOfTheSameWebsiteKeepsTheFileItNowOwns(): void
    {
        $this->connectionIds = ['conn-1', 'conn-1', 'conn-2'];
        $this->apiClient->method('getWebPushScript')->willReturn(self::SCRIPT);
        $this->recordSaves();
        $this->serviceWorkerWriter->expects($this->never())->method('delete');

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertArrayNotHasKey('yespo_cdp/integration/webpush_page_script', $this->saved);
    }

    /**
     * @return void
     */
    public function testDisconnectBeforeFlaggingTheDomainSavesNothing(): void
    {
        $this->connectionIds = ['conn-1', 'conn-2'];
        $this->apiClient->method('enableWebPushDomain')->willReturn([]);
        $this->apiClient->expects($this->never())->method('getWebPushScript');
        $this->recordSaves();

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertSame([], $this->saved);
    }

    /**
     * @return void
     */
    public function testAnUnfinishedDisconnectRefusesTheSetup(): void
    {
        $this->disconnectFailed = true;
        $this->apiClient->expects($this->never())->method('enableWebPushDomain');
        $this->apiClient->expects($this->never())->method('getWebPushScript');

        $this->makeController()->execute();

        $this->assertFalse($this->response['success']);
        $this->assertFalse($this->response['retryable']);
        $this->assertStringContainsString('Disconnect did not fully complete', $this->response['error']);
    }

    /**
     * @return void
     */
    public function testRegistrationErrorsAsASingleObjectKeepTheirMessage(): void
    {
        $this->apiClient->method('enableWebPushDomain')->willReturn([
            'errors' => ['domain' => 'shop.example.com', 'message' => 'Domain is already registered'],
        ]);

        $this->makeController()->execute();

        $this->assertSame(
            [['error', EventCode::ADD_WEB_PUSH_DOMAIN_FAILED, 'Domain is already registered']],
            $this->events
        );
    }

    /**
     * @return void
     */
    public function testConfigSaveFailureIsReportedAsAScriptInstallFailure(): void
    {
        $this->apiClient->method('getWebPushScript')->willReturn(self::SCRIPT);
        $this->configWriter->method('save')->willThrowException(new \RuntimeException('DB is gone'));
        $this->messageManager->expects($this->never())->method('addWarningMessage');

        $this->makeController(true)->execute();

        $this->assertFalse($this->response['success']);
        $this->assertSame(EventCode::INSERT_WEB_PUSH_SCRIPT_FAILED, $this->lastEvent()[1]);
    }
}
