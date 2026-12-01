<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\StateWriter;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\BacklogMonitor;
use Yespo\Cdp\Model\Queue\Topics;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConfigItemInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConnectionInterface;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfigInterface;
use Magento\Framework\MessageQueue\QueueInterface;
use Magento\Framework\MessageQueue\QueueRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BacklogMonitorTest extends TestCase
{
    private const XML_PATH_DETECTED = 'yespo_cdp_options/advanced/queue_backlog_detected_queue';

    private QueueRepository&MockObject $queueRepository;
    private Config&MockObject $config;
    private StateWriter&MockObject $stateWriter;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private ResourceConnection&MockObject $resourceConnection;
    private BacklogMonitor $backlogMonitor;

    /**
     * @var string[]
     */
    private array $amqpTopics = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->queueRepository  = $this->createMock(QueueRepository::class);
        $this->config           = $this->createMock(Config::class);
        $this->stateWriter     = $this->createMock(StateWriter::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->logger           = $this->createMock(Logger::class);
        $this->resourceConnection = $this->createMock(ResourceConnection::class);

        $this->config->method('getQueueBacklogThreshold')->willReturn(500);

        $publisherConfig = $this->createMock(PublisherConfigInterface::class);
        $publisherConfig->method('getPublisher')->willReturnCallback(
            function (string $topic): PublisherConfigItemInterface {
                $connection = $this->createMock(PublisherConnectionInterface::class);
                $connection->method('getName')->willReturn(in_array($topic, $this->amqpTopics, true) ? 'amqp' : 'db');
                $publisher = $this->createMock(PublisherConfigItemInterface::class);
                $publisher->method('getConnection')->willReturn($connection);
                return $publisher;
            }
        );

        $this->backlogMonitor = new BacklogMonitor(
            $this->queueRepository,
            $this->config,
            $this->stateWriter,
            $this->monitoringLogger,
            $this->logger,
            $this->resourceConnection,
            $publisherConfig
        );
    }

    /**
     * @param array<string, int> $counts
     * @return void
     */
    private function mockQueueCounts(array $counts): void
    {
        $countable = 'Magento\\Framework\\MessageQueue\\CountableQueueInterface';
        if (!interface_exists($countable)) {
            $this->markTestSkipped('CountableQueueInterface exists from Magento 2.4.7; the database fallback tests cover older versions.');
        }
        $this->queueRepository->method('get')->willReturnCallback(
            function (string $connection, string $queueName) use ($counts, $countable): QueueInterface {
                // @phpstan-ignore-next-line
                $queue = $this->createMock($countable);
                // @phpstan-ignore-next-line
                $queue->method('count')->willReturn($counts[$queueName] ?? 0);
                // @phpstan-ignore-next-line
                return $queue;
            }
        );
    }

    /**
     * @return void
     */
    public function testCheckDoesNothingWhenAllQueuesUnderThresholdAndNothingWasDetected(): void
    {
        $this->mockQueueCounts([]);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');

        $this->stateWriter->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testCheckMarksNewlyDetectedBacklog(): void
    {
        $this->mockQueueCounts(['yespo.order.sync' => 600]);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');

        $this->stateWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_DETECTED,
            'yespo.order.sync'
        );
        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::QUEUE_BACKLOG_DETECTED,
            $this->stringContains('yespo.order.sync'),
            $this->anything()
        );

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testCheckDoesNotRewriteAlreadyDetectedSameQueue(): void
    {
        $this->mockQueueCounts(['yespo.order.sync' => 600]);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('yespo.order.sync');

        $this->stateWriter->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testCheckClearsPreviouslyDetectedBacklogOnceUnderThreshold(): void
    {
        $this->mockQueueCounts([]);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('yespo.order.sync');

        $this->stateWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_DETECTED,
            ''
        );
        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(
            EventCode::QUEUE_BACKLOG_RESOLVED,
            $this->anything()
        );

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testATopicOnAmqpIsNotCountedFromTheDatabaseQueue(): void
    {
        $this->amqpTopics = ['yespo.order.sync'];
        $this->mockQueueCounts(['yespo.order.sync' => 600]);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');

        $this->stateWriter->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testABacklogNoticeIsClearedOnceEveryTopicMovedToAmqp(): void
    {
        $this->amqpTopics = Topics::ALL;
        $this->queueRepository->expects($this->never())->method('get');
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('yespo.order.sync');

        $this->stateWriter->expects($this->once())->method('save')->with(self::XML_PATH_DETECTED, '');

        $this->backlogMonitor->check();
    }

    /**
     * @param int|\Throwable $result
     * @return void
     */
    private function mockDatabaseCount(int|\Throwable $result): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        if ($result instanceof \Throwable) {
            $connection->method('fetchOne')->willThrowException($result);
        } else {
            $connection->method('fetchOne')->willReturn((string) $result);
        }

        $this->resourceConnection->method('getConnection')->willReturn($connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $this->queueRepository->method('get')->willReturn($this->createMock(QueueInterface::class));
    }

    /**
     * @return void
     */
    public function testNonCountableQueueIsCountedFromTheDatabase(): void
    {
        $this->mockDatabaseCount(600);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');

        $this->stateWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_DETECTED,
            'yespo.contact.sync'
        );

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testNonCountableQueueUnderThresholdIsNotReported(): void
    {
        $this->mockDatabaseCount(3);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');

        $this->stateWriter->expects($this->never())->method('save');

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testDatabaseCountFailureIsLoggedAndSkipped(): void
    {
        $this->mockDatabaseCount(new \RuntimeException('db gone'));
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');
        $this->logger->expects($this->exactly(7))->method('warning');

        $this->stateWriter->expects($this->never())->method('save');

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testCheckContinuesWhenQueueRepositoryThrows(): void
    {
        $this->queueRepository->method('get')->willThrowException(new \LogicException('unknown queue'));
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');
        $this->logger->expects($this->exactly(7))->method('warning');

        $this->stateWriter->expects($this->never())->method('save');

        $this->backlogMonitor->check();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function everyModuleQueueProvider(): array
    {
        $queues = [
            'yespo.contact.sync', 'yespo.contact.delete', 'yespo.contact.bulk_batch', 'yespo.order.sync',
            'yespo.order.bulk_batch', 'yespo.event.publish', 'yespo.pending.resync',
        ];
        return array_combine($queues, array_map(static fn (string $queue): array => [$queue], $queues));
    }

    /**
     * Every queue the module consumes is watched -- the same list as the AMQP monitor's
     *
     * @param string $queueName
     * @return void
     * @dataProvider everyModuleQueueProvider
     */
    #[DataProvider('everyModuleQueueProvider')]
    public function testABacklogOnAnyModuleQueueIsDetected(string $queueName): void
    {
        $this->mockQueueCounts([$queueName => 600]);
        $this->config->method('getQueueBacklogDetectedQueueRaw')->willReturn('');

        $this->stateWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_DETECTED,
            $queueName
        );

        $this->backlogMonitor->check();
    }
}
