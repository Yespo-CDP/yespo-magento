<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Yespo\Cdp\Model\WebsiteResolver;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class DisconnectServiceTest
 * @package Yespo\Cdp\Test\Unit\Model\Setup
 */
class DisconnectServiceTest extends TestCase
{
    private ServiceWorkerWriter&MockObject $serviceWorkerWriter;
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private WebsiteResolver&MockObject $websiteResolver;
    private TypeListInterface&MockObject $cacheTypeList;
    private Filesystem&MockObject $filesystem;
    private ResourceConnection&MockObject $resourceConnection;
    private Logger&MockObject $logger;
    private MonitoringLogger&MockObject $monitoringLogger;
    private AdapterInterface&MockObject $connection;
    private WriteInterface&MockObject $mediaDir;
    private WriteInterface&MockObject $logDir;
    private DisconnectService $service;

    protected function setUp(): void
    {
        $this->serviceWorkerWriter = $this->createMock(ServiceWorkerWriter::class);
        $this->apiClient           = $this->createMock(ApiClientInterface::class);
        $this->config               = $this->createMock(Config::class);
        $this->websiteResolver      = $this->createMock(WebsiteResolver::class);
        $this->cacheTypeList       = $this->createMock(TypeListInterface::class);
        $this->filesystem          = $this->createMock(Filesystem::class);
        $this->resourceConnection  = $this->createMock(ResourceConnection::class);
        $this->logger              = $this->createMock(Logger::class);
        $this->monitoringLogger    = $this->createMock(MonitoringLogger::class);
        $this->connection          = $this->createMock(AdapterInterface::class);
        $this->mediaDir            = $this->createMock(WriteInterface::class);
        $this->logDir              = $this->createMock(WriteInterface::class);

        $this->config->method('getConnectedWebsiteId')->willReturn(5);
        $this->websiteResolver->method('getDomain')->with(5)->willReturn('example.com');
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $this->connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, $value): string => str_replace('?', "'" . $value . "'", $text)
        );

        $this->filesystem->method('getDirectoryWrite')->willReturnMap([
            [DirectoryList::MEDIA, \Magento\Framework\Filesystem\DriverPool::FILE, $this->mediaDir],
            [DirectoryList::LOG, \Magento\Framework\Filesystem\DriverPool::FILE, $this->logDir],
        ]);

        $this->service = new DisconnectService(
            $this->serviceWorkerWriter,
            $this->apiClient,
            $this->config,
            $this->websiteResolver,
            $this->cacheTypeList,
            $this->filesystem,
            $this->resourceConnection,
            $this->logger,
            $this->monitoringLogger
        );
    }

    public function testResetDeletesConfigAcrossAllScopes(): void
    {
        $calls = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where) use (&$calls): int {
                $calls[] = [$table, $where];
                return 0;
            }
        );

        $this->service->reset();

        $configCall = array_values(array_filter($calls, static fn (array $c) => $c[0] === 'core_config_data'));
        $this->assertCount(1, $configCall);
        $this->assertStringContainsString("path LIKE 'yespo\\_cdp/%'", $configCall[0][1]);
        $this->assertStringContainsString("path LIKE 'yespo\\_cdp\\_web/%'", $configCall[0][1]);
        $this->assertStringContainsString("path LIKE 'yespo\\_cdp\\_options/%'", $configCall[0][1]);
    }

    public function testResetDeletesCronScheduleRows(): void
    {
        $calls = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where) use (&$calls): int {
                $calls[] = [$table, $where];
                return 0;
            }
        );

        $this->service->reset();

        $this->assertContains(
            ['cron_schedule', ['job_code = ?' => 'yespo_cdp_sync_domain_status']],
            $calls
        );
    }

    public function testResetDeletesServiceWorkerFile(): void
    {
        $this->serviceWorkerWriter->expects($this->once())->method('delete')->with(5);

        $loggedEvents = [];
        $this->monitoringLogger->method('logInfo')->willReturnCallback(
            function (string $event) use (&$loggedEvents): void {
                $loggedEvents[] = $event;
            }
        );

        $this->service->reset();

        $this->assertContains(EventCode::DELETE_SERVICE_WORKER_SUCCESS, $loggedEvents);
    }

    public function testResetLogsErrorWhenServiceWorkerDeleteFails(): void
    {
        $this->serviceWorkerWriter->method('fileName')->with(5)->willReturn('push-yespo-sw-5.js');
        $this->serviceWorkerWriter->method('delete')
            ->willThrowException(new FileSystemException(__('disk full')));
        $this->logger->expects($this->atLeastOnce())->method('error')
            ->with($this->stringContains('push-yespo-sw-5.js'));
        $this->monitoringLogger->expects($this->atLeastOnce())->method('logError')
            ->with(EventCode::DELETE_SERVICE_WORKER_FAILED, $this->anything(), $this->anything());

        $this->service->reset();
    }

    public function testResetDeletesPwaIconDirectoryWhenPresent(): void
    {
        $this->mediaDir->method('isExist')->with('yespo_cdp/pwa')->willReturn(true);
        $this->mediaDir->expects($this->once())->method('delete')->with('yespo_cdp/pwa');

        $this->service->reset();
    }

    public function testResetSkipsPwaIconDeleteWhenAbsent(): void
    {
        $this->mediaDir->method('isExist')->willReturn(false);
        $this->mediaDir->expects($this->never())->method('delete');

        $this->service->reset();
    }

    public function testResetDeletesLogFileWhenPresent(): void
    {
        $this->logDir->method('isFile')->with('yespo_cdp.log')->willReturn(true);
        $this->logDir->expects($this->once())->method('delete')->with('yespo_cdp.log');

        $this->service->reset();
    }

    public function testResetSkipsLogDeleteWhenAbsent(): void
    {
        $this->logDir->method('isFile')->willReturn(false);
        $this->logDir->expects($this->never())->method('delete');

        $this->service->reset();
    }

    public function testResetCleansConfigAndFullPageCache(): void
    {
        $calls = [];
        $this->cacheTypeList->method('cleanType')->willReturnCallback(
            function (string $type) use (&$calls): void {
                $calls[] = $type;
            }
        );

        $this->service->reset();

        $this->assertContains('config', $calls);
        $this->assertContains('full_page', $calls);
    }

    public function testResetDeletesWebPushDomainRemotely(): void
    {
        $this->apiClient->expects($this->once())->method('deleteWebPushDomain')->with('example.com');

        $loggedEvents = [];
        $this->monitoringLogger->method('logInfo')->willReturnCallback(
            function (string $event) use (&$loggedEvents): void {
                $loggedEvents[] = $event;
            }
        );

        $this->service->reset();

        $this->assertContains(EventCode::DELETE_WEB_PUSH_DOMAIN_SUCCESS, $loggedEvents);
    }

    public function testResetLogsErrorWhenRemoteDeleteFails(): void
    {
        $this->apiClient->method('deleteWebPushDomain')
            ->willThrowException(new \RuntimeException('API down'));
        $this->monitoringLogger->expects($this->atLeastOnce())->method('logError')
            ->with(EventCode::DELETE_WEB_PUSH_DOMAIN_FAILED, $this->anything(), $this->anything());

        $this->service->reset();

        $this->assertTrue(true);
    }

    public function testResetSkipsRemoteDeleteWhenNotConnected(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getConnectedWebsiteId')->willReturn(null);

        $service = new DisconnectService(
            $this->serviceWorkerWriter,
            $this->apiClient,
            $config,
            $this->websiteResolver,
            $this->cacheTypeList,
            $this->filesystem,
            $this->resourceConnection,
            $this->logger,
            $this->monitoringLogger
        );

        $this->apiClient->expects($this->never())->method('deleteWebPushDomain');
        $this->monitoringLogger->expects($this->atLeastOnce())->method('logError')
            ->with(EventCode::RESOLVE_DOMAIN_FAILED, $this->anything(), $this->anything());
        $service->reset();
    }

    public function testResetSkipsRemoteDeleteWhenResolvedDomainIsEmpty(): void
    {
        $websiteResolver = $this->createMock(WebsiteResolver::class);
        $websiteResolver->method('getDomain')->willReturn('');

        $service = new DisconnectService(
            $this->serviceWorkerWriter,
            $this->apiClient,
            $this->config,
            $websiteResolver,
            $this->cacheTypeList,
            $this->filesystem,
            $this->resourceConnection,
            $this->logger,
            $this->monitoringLogger
        );

        $this->apiClient->expects($this->never())->method('deleteWebPushDomain');
        $this->monitoringLogger->expects($this->atLeastOnce())->method('logError')
            ->with(EventCode::RESOLVE_DOMAIN_FAILED, $this->anything(), $this->anything());
        $service->reset();
    }
}
