<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\ServiceWorker\Writer as ServiceWorkerWriter;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Yespo\Cdp\Model\Setup\AmqpQueuePurger;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillPutInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DisconnectServiceTest extends TestCase
{
    private ServiceWorkerWriter&MockObject $serviceWorkerWriter;
    private Config&MockObject $config;
    private TypeListInterface&MockObject $cacheTypeList;
    private Filesystem&MockObject $filesystem;
    private ResourceConnection&MockObject $resourceConnection;
    private PoisonPillPutInterface&MockObject $poisonPillPut;
    private Logger&MockObject $logger;
    private MonitoringLogger&MockObject $monitoringLogger;
    private AmqpQueuePurger&MockObject $amqpQueuePurger;
    private StateWriter&MockObject $stateWriter;
    private AdapterInterface&MockObject $connection;
    private WriteInterface&MockObject $logDir;
    private DisconnectService $service;

    protected function setUp(): void
    {
        $this->serviceWorkerWriter = $this->createMock(ServiceWorkerWriter::class);
        $this->config               = $this->createMock(Config::class);
        $this->cacheTypeList       = $this->createMock(TypeListInterface::class);
        $this->filesystem          = $this->createMock(Filesystem::class);
        $this->resourceConnection  = $this->createMock(ResourceConnection::class);
        $this->poisonPillPut       = $this->createMock(PoisonPillPutInterface::class);
        $this->logger              = $this->createMock(Logger::class);
        $this->monitoringLogger    = $this->createMock(MonitoringLogger::class);
        $this->amqpQueuePurger     = $this->createMock(AmqpQueuePurger::class);
        $this->stateWriter         = $this->createMock(StateWriter::class);
        $this->connection          = $this->createMock(AdapterInterface::class);
        $this->logDir              = $this->createMock(WriteInterface::class);

        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(5);
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $this->connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $this->connection->method('fetchOne')->willReturn('0');
        $this->serviceWorkerWriter->method('exists')->willReturn(false);

        $this->filesystem->method('getDirectoryWrite')->willReturnMap([
            [DirectoryList::LOG, \Magento\Framework\Filesystem\DriverPool::FILE, $this->logDir],
        ]);

        $this->service = new DisconnectService(
            $this->serviceWorkerWriter,
            $this->config,
            $this->cacheTypeList,
            $this->filesystem,
            $this->resourceConnection,
            $this->poisonPillPut,
            $this->logger,
            $this->monitoringLogger,
            $this->amqpQueuePurger,
            $this->stateWriter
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
        $this->assertStringContainsString("path LIKE 'yespo\\_cdp\\_contacts/%'", $configCall[0][1]);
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
            ['cron_schedule', "job_code LIKE 'yespo_cdp_%'"],
            $calls
        );
    }

    public function testResetPurgesContactRetryQueueWhenTableExists(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_contact_retry', null, true],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertContains('yespo_cdp_contact_retry', $deletedTables);
    }

    public function testResetSkipsContactRetryQueuePurgeWhenTableAbsent(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_contact_retry', null, false],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertNotContains('yespo_cdp_contact_retry', $deletedTables);
    }

    public function testResetPurgesContactBulkSessionsWhenTableExists(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_contact_bulk_session', null, true],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertContains('yespo_cdp_contact_bulk_session', $deletedTables);
    }

    public function testResetSkipsContactBulkSessionsPurgeWhenTableAbsent(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_contact_bulk_session', null, false],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertNotContains('yespo_cdp_contact_bulk_session', $deletedTables);
    }

    public function testResetPurgesPendingResyncWhenTableExists(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_pending_resync', null, true],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertContains('yespo_cdp_pending_resync', $deletedTables);
    }

    public function testResetSkipsPendingResyncPurgeWhenTableAbsent(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_pending_resync', null, false],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertNotContains('yespo_cdp_pending_resync', $deletedTables);
    }

    public function testResetPurgesTheKeptCartGuidsWhenTableExists(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_cart_guid', null, true],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertContains('yespo_cdp_cart_guid', $deletedTables);
    }

    public function testResetSkipsTheCartGuidPurgeWhenTableAbsent(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_cart_guid', null, false],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertNotContains('yespo_cdp_cart_guid', $deletedTables);
    }

    public function testResetPurgesPendingDeleteWhenTableExists(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_pending_delete', null, true],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertContains('yespo_cdp_pending_delete', $deletedTables);
    }

    public function testResetSkipsPendingDeletePurgeWhenTableAbsent(): void
    {
        $this->connection->method('isTableExists')->willReturnMap([
            ['yespo_cdp_pending_delete', null, false],
        ]);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                if ($where === '') {
                    $deletedTables[] = $table;
                }
                return 0;
            }
        );

        $this->service->reset();

        $this->assertNotContains('yespo_cdp_pending_delete', $deletedTables);
    }

    public function testResetPurgesOwnTopicsFromQueueMessageTablesWhenTheyExist(): void
    {
        $this->connection->method('isTableExists')->willReturn(true);

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchCol')->with($select)->willReturn([1790, 1776, 1788]);

        $deleteCalls = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deleteCalls): int {
                $deleteCalls[] = [$table, $where];
                return 0;
            }
        );

        $this->service->reset();

        $this->assertContains(['queue_message_status', ['queue_id IN (?)' => [1790, 1776, 1788]]], $deleteCalls);
        $this->assertContains(
            [
                'queue_message',
                ['topic_name IN (?)' => [
                    'yespo.contact.sync',
                    'yespo.contact.delete',
                    'yespo.contact.bulk_batch',
                    'yespo.order.sync',
                    'yespo.order.bulk_batch',
                    'yespo.event.publish',
                    'yespo.pending.resync',
                ]],
            ],
            $deleteCalls
        );
    }

    public function testResetSkipsQueueMessagePurgeWhenTableAbsent(): void
    {
        $this->connection->method('isTableExists')->willReturn(false);

        $deletedTables = [];
        $this->connection->method('delete')->willReturnCallback(
            function (string $table, $where = '') use (&$deletedTables): int {
                $deletedTables[] = $table;
                return 0;
            }
        );

        $this->service->reset();

        $this->assertNotContains('queue_message', $deletedTables);
        $this->assertNotContains('queue_message_status', $deletedTables);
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

    public function testDisconnectDoesNotDependOnRemoteApi(): void
    {
        $constructor = (new \ReflectionClass(DisconnectService::class))->getConstructor();

        $types = [];
        foreach ($constructor?->getParameters() ?? [] as $param) {
            $type = $param->getType();
            if ($type instanceof \ReflectionNamedType) {
                $types[] = $type->getName();
            }
        }

        $this->assertNotContains(ApiClientInterface::class, $types);

        $this->service->reset();
    }

    public function testResetReturnsEmptyListWhenNothingIsLeftBehind(): void
    {
        $this->assertSame([], $this->service->reset());
    }

    public function testResetBumpsThePoisonPillToRecycleConsumers(): void
    {
        $this->poisonPillPut->expects($this->once())->method('put')->willReturn('1');

        $this->service->reset();
    }

    public function testResetStillCompletesWhenPoisonPillBumpFails(): void
    {
        $this->poisonPillPut->method('put')->willThrowException(new \RuntimeException('db down'));
        $this->logger->expects($this->atLeastOnce())->method('error')
            ->with($this->stringContains('poison pill'));

        $this->assertSame([], $this->service->reset());
    }

    public function testResetReportsRemainingConfigRows(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $this->connection->method('isTableExists')->willReturn(false);
        $this->connection->method('fetchOne')->willReturn('3');
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);

        $service = new DisconnectService(
            $this->serviceWorkerWriter,
            $this->config,
            $this->cacheTypeList,
            $this->filesystem,
            $this->resourceConnection,
            $this->poisonPillPut,
            $this->logger,
            $this->monitoringLogger,
            $this->amqpQueuePurger,
            $this->stateWriter
        );

        $remaining = $service->reset();

        $this->assertCount(1, $remaining);
        $this->assertStringContainsString('core_config_data', $remaining[0]);
    }

    public function testResetKeepsTheConnectionWhenTheServiceWorkerFileCannotBeDeleted(): void
    {
        $service = $this->serviceWithWriter($this->failingWriter());
        $configDeletes = 0;
        $this->connection->method('delete')->willReturnCallback(
            function (string $table) use (&$configDeletes): int {
                if ($table === 'core_config_data') {
                    $configDeletes++;
                }
                return 0;
            }
        );
        $this->logDir->expects($this->never())->method('delete');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::DELETE_SERVICE_WORKER_FAILED, $this->anything(), $this->anything());

        $this->assertSame(['service worker file pub/push-yespo-sw-5.js'], $service->reset());
        $this->assertSame(0, $configDeletes);
    }

    public function testResetReportsAServiceWorkerFileStillPresentAfterTheDelete(): void
    {
        $writer = $this->createMock(ServiceWorkerWriter::class);
        $writer->method('fileName')->with(5)->willReturn('push-yespo-sw-5.js');
        $writer->method('exists')->with(5)->willReturn(true);
        $this->monitoringLogger->expects($this->never())->method('logInfo')
            ->with(EventCode::DELETE_SERVICE_WORKER_SUCCESS, $this->anything());

        $this->assertSame(['service worker file pub/push-yespo-sw-5.js'], $this->serviceWithWriter($writer)->reset());
    }

    public function testResetForUninstallPurgesTheConnectionEvenWithALeftoverServiceWorkerFile(): void
    {
        $service = $this->serviceWithWriter($this->failingWriter());
        $configDeletes = 0;
        $this->connection->method('delete')->willReturnCallback(
            function (string $table) use (&$configDeletes): int {
                if ($table === 'core_config_data') {
                    $configDeletes++;
                }
                return 0;
            }
        );

        $this->assertSame([], $service->reset(false));
        $this->assertSame(1, $configDeletes);
    }

    /**
     * @return ServiceWorkerWriter&MockObject
     */
    private function failingWriter(): ServiceWorkerWriter&MockObject
    {
        $writer = $this->createMock(ServiceWorkerWriter::class);
        $writer->method('fileName')->with(5)->willReturn('push-yespo-sw-5.js');
        $writer->method('delete')->willThrowException(new FileSystemException(__('read-only')));

        return $writer;
    }

    /**
     * @param ServiceWorkerWriter $writer
     * @return DisconnectService
     */
    private function serviceWithWriter(ServiceWorkerWriter $writer): DisconnectService
    {
        return new DisconnectService(
            $writer,
            $this->config,
            $this->cacheTypeList,
            $this->filesystem,
            $this->resourceConnection,
            $this->poisonPillPut,
            $this->logger,
            $this->monitoringLogger,
            $this->amqpQueuePurger,
            $this->stateWriter
        );
    }

    public function testResetStopsTheIntegrationFirstAndRemovesTheConnectionLast(): void
    {
        $steps = [];
        $this->stateWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$steps): void {
                $steps[] = 'save ' . $path . '=' . $value;
            }
        );
        $this->stateWriter->method('delete')->willReturnCallback(
            function (string $path) use (&$steps): void {
                $steps[] = 'delete ' . $path;
            }
        );
        $this->connection->method('delete')->willReturnCallback(
            function (string $table) use (&$steps): int {
                $steps[] = 'table ' . $table;
                return 0;
            }
        );

        $this->service->reset();

        $this->assertSame('save yespo_cdp/integration/disconnect_failed=1', $steps[0]);
        foreach ([
            'save yespo_cdp/integration/enabled=0',
            'delete yespo_cdp/integration/disabled_reason',
            'save yespo_cdp_contacts/sync/data_sync_enabled=0',
            'delete yespo_cdp/integration/site_script',
            'delete yespo_cdp/integration/webpush_page_script',
            'delete yespo_cdp/integration/webpush_sw_content',
        ] as $step) {
            $this->assertContains($step, $steps);
        }
        $this->assertSame('table core_config_data', $steps[array_key_last($steps)]);
        $this->assertLessThan(
            array_search('table core_config_data', $steps, true),
            array_search('table cron_schedule', $steps, true)
        );
    }

    public function testResetKeepsTheConnectionWhenACleanupStepFails(): void
    {
        $this->connection->method('isTableExists')->willReturn(true);
        $configDeleted = false;
        $this->connection->method('delete')->willReturnCallback(
            function (string $table) use (&$configDeleted): int {
                if ($table === 'core_config_data') {
                    $configDeleted = true;
                }
                if ($table === 'yespo_cdp_contact_retry') {
                    throw new \RuntimeException('access denied');
                }
                return 0;
            }
        );

        try {
            $this->service->reset();
            $this->fail('The failure must reach the controller.');
        } catch (\RuntimeException) {
            $this->assertFalse($configDeleted);
        }
    }

    public function testResetPurgesTheConfigAgainWhenAConsumerWroteStateBack(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $this->connection->method('isTableExists')->willReturn(false);
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('2', '0');
        $configPurges = 0;
        $this->connection->method('delete')->willReturnCallback(
            function (string $table) use (&$configPurges): int {
                $configPurges += $table === 'core_config_data' ? 1 : 0;
                return 0;
            }
        );
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);

        $service = new DisconnectService(
            $this->serviceWorkerWriter,
            $this->config,
            $this->cacheTypeList,
            $this->filesystem,
            $this->resourceConnection,
            $this->poisonPillPut,
            $this->logger,
            $this->monitoringLogger,
            $this->amqpQueuePurger,
            $this->stateWriter
        );

        $this->assertSame([], $service->reset());
        $this->assertSame(2, $configPurges);
    }
}
