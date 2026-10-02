<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\BacklogMonitor;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\MessageQueue\CountableQueueInterface;
use Magento\Framework\MessageQueue\QueueInterface;
use Magento\Framework\MessageQueue\QueueRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BacklogMonitorTest extends TestCase
{
    private const XML_PATH_DETECTED = 'yespo_cdp_options/advanced/queue_backlog_detected_queue';

    private QueueRepository&MockObject $queueRepository;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private TypeListInterface&MockObject $cacheTypeList;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private BacklogMonitor $backlogMonitor;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->queueRepository  = $this->createMock(QueueRepository::class);
        $this->config           = $this->createMock(Config::class);
        $this->configWriter     = $this->createMock(WriterInterface::class);
        $this->cacheTypeList    = $this->createMock(TypeListInterface::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->logger           = $this->createMock(Logger::class);

        $this->config->method('getQueueBacklogThreshold')->willReturn(500);

        $this->backlogMonitor = new BacklogMonitor(
            $this->queueRepository,
            $this->config,
            $this->configWriter,
            $this->cacheTypeList,
            $this->monitoringLogger,
            $this->logger
        );
    }

    /**
     * @param array<string, int> $counts
     * @return void
     */
    private function mockQueueCounts(array $counts): void
    {
        $this->queueRepository->method('get')->willReturnCallback(
            function (string $connection, string $queueName) use ($counts): CountableQueueInterface {
                $queue = $this->createMock(CountableQueueInterface::class);
                $queue->method('count')->willReturn($counts[$queueName] ?? 0);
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
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('');

        $this->configWriter->expects($this->never())->method('save');
        $this->cacheTypeList->expects($this->never())->method('cleanType');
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
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('');

        $this->configWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_DETECTED,
            'yespo.order.sync',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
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
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('yespo.order.sync');

        $this->configWriter->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testCheckClearsPreviouslyDetectedBacklogOnceUnderThreshold(): void
    {
        $this->mockQueueCounts([]);
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('yespo.order.sync');

        $this->configWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_DETECTED,
            '',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(
            EventCode::QUEUE_BACKLOG_RESOLVED,
            $this->anything()
        );

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testCheckSkipsQueuesThatAreNotCountable(): void
    {
        $this->queueRepository->method('get')->willReturn($this->createMock(QueueInterface::class));
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('');

        $this->configWriter->expects($this->never())->method('save');

        $this->backlogMonitor->check();
    }

    /**
     * @return void
     */
    public function testCheckContinuesWhenQueueRepositoryThrows(): void
    {
        $this->queueRepository->method('get')->willThrowException(new \LogicException('unknown queue'));
        $this->config->method('getQueueBacklogDetectedQueue')->willReturn('');
        $this->logger->expects($this->exactly(5))->method('warning');

        $this->configWriter->expects($this->never())->method('save');

        $this->backlogMonitor->check();
    }
}
