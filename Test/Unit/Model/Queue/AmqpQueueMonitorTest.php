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
use Yespo\Cdp\Model\Queue\AmqpQueueMonitor;
use Magento\Framework\Amqp\Config as AmqpConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConfigItemInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConnectionInterface;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfigInterface;
use PhpAmqpLib\Channel\AMQPChannel;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AmqpQueueMonitorTest extends TestCase
{
    private const XML_PATH_NO_CONSUMER_SINCE_QUEUE = 'yespo_cdp_options/advanced/amqp_no_consumer_since_queue';
    private const XML_PATH_NO_CONSUMER_SINCE = 'yespo_cdp_options/advanced/amqp_no_consumer_since';
    private const XML_PATH_NO_CONSUMER_DETECTED = 'yespo_cdp_options/advanced/amqp_no_consumer_detected_queue';
    private const XML_PATH_BACKLOG_DETECTED = 'yespo_cdp_options/advanced/amqp_backlog_detected_queue';

    private AmqpConfig&MockObject $amqpConfig;
    private AMQPChannel&MockObject $channel;
    private PublisherConfigInterface&MockObject $publisherConfig;
    private Config&MockObject $config;
    private WriterInterface&MockObject $configWriter;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private AmqpQueueMonitor $monitor;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->amqpConfig      = $this->createMock(AmqpConfig::class);
        $this->channel         = $this->createMock(AMQPChannel::class);
        $this->publisherConfig = $this->createMock(PublisherConfigInterface::class);
        $this->config           = $this->createMock(Config::class);
        $this->configWriter     = $this->createMock(WriterInterface::class);
        $this->monitoringLogger = $this->createMock(MonitoringLogger::class);
        $this->logger           = $this->createMock(Logger::class);

        $this->amqpConfig->method('getChannel')->willReturn($this->channel);
        $this->config->method('getAmqpNoConsumerThresholdMinutes')->willReturn(5);
        $this->config->method('getQueueBacklogThreshold')->willReturn(500);
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->monitor = new AmqpQueueMonitor(
            $this->amqpConfig,
            $this->publisherConfig,
            $this->config,
            $this->configWriter,
            $this->monitoringLogger,
            $this->logger
        );
    }

    /**
     * @param string[] $amqpTopics
     * @return void
     */
    private function mockConnections(array $amqpTopics): void
    {
        $this->publisherConfig->method('getPublisher')->willReturnCallback(
            function (string $topic) use ($amqpTopics): PublisherConfigItemInterface&MockObject {
                $connection = $this->createMock(PublisherConnectionInterface::class);
                $connection->method('getName')->willReturn(in_array($topic, $amqpTopics, true) ? 'amqp' : 'db');
                $item = $this->createMock(PublisherConfigItemInterface::class);
                $item->method('getConnection')->willReturn($connection);
                return $item;
            }
        );
    }

    /**
     * @param array<string, array{int, int}> $queueStats
     * @return void
     */
    private function mockQueueDeclare(array $queueStats): void
    {
        $this->channel->method('queue_declare')->willReturnCallback(
            function (string $name) use ($queueStats): array {
                [$messages, $consumers] = $queueStats[$name];
                return [$name, $messages, $consumers];
            }
        );
    }

    /**
     * @return void
     */
    public function testCheckSkipsQueuesNotOnAmqp(): void
    {
        $this->mockConnections([]);
        $this->channel->expects($this->never())->method('queue_declare');
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');

        $this->configWriter->expects($this->never())->method('save');

        $this->monitor->check();
    }

    /**
     * Amqp\Config::_resetState() exists from Magento 2.4.6; older versions have nothing to reset.
     *
     * @return void
     */
    private function expectStateReset(): void
    {
        if (method_exists(AmqpConfig::class, '_resetState')) {
            $this->amqpConfig->expects($this->once())->method('_resetState');
        }
    }

    /**
     * @return void
     */
    public function testCheckSkipsQueueWhenDeclareThrows(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->channel->method('queue_declare')->willThrowException(new \RuntimeException('channel closed'));
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('yespo.contact.sync'));
        $this->expectStateReset();
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');

        $this->configWriter->expects($this->never())->method('save');

        $this->monitor->check();
    }

    /**
     * @return void
     */
    public function testCheckContinuesCheckingOtherQueuesAfterOneFailsToDeclare(): void
    {
        $this->mockConnections(['yespo.contact.sync', 'yespo.order.sync']);
        $this->channel->method('queue_declare')->willReturnCallback(
            function (string $name): array {
                if ($name === 'yespo.contact.sync') {
                    throw new \RuntimeException('not found');
                }
                return [$name, 600, 1];
            }
        );
        $this->expectStateReset();
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::AMQP_BACKLOG_DETECTED,
            $this->stringContains('yespo.order.sync'),
            $this->anything()
        );

        $this->monitor->check();
    }

    /**
     * @return void
     */
    public function testCheckStartsNoConsumerCandidateOnFirstObservation(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->mockQueueDeclare(['yespo.contact.sync' => [5, 0]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $savedPaths = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );

        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->monitor->check();

        $this->assertSame('yespo.contact.sync', $savedPaths[self::XML_PATH_NO_CONSUMER_SINCE_QUEUE]);
        $this->assertGreaterThan(0, (int) $savedPaths[self::XML_PATH_NO_CONSUMER_SINCE]);
    }

    /**
     * @return void
     */
    public function testCheckIgnoresIdleQueueWithZeroConsumersAndZeroMessages(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->mockQueueDeclare(['yespo.contact.sync' => [0, 0]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $this->configWriter->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->monitor->check();
    }

    /**
     * @return void
     */
    public function testCheckClearsNoConsumerCandidateOnceQueueDrainsToIdleBeforeThreshold(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->mockQueueDeclare(['yespo.contact.sync' => [0, 0]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('yespo.contact.sync');
        $this->config->method('getAmqpNoConsumerSinceRaw')->willReturn(time() - 60);
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $savedPaths = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->monitor->check();

        $this->assertSame('', $savedPaths[self::XML_PATH_NO_CONSUMER_SINCE_QUEUE]);
    }

    /**
     * @return void
     */
    public function testCheckDoesNotDetectBeforeThresholdElapsed(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->mockQueueDeclare(['yespo.contact.sync' => [5, 0]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('yespo.contact.sync');
        $this->config->method('getAmqpNoConsumerSinceRaw')->willReturn(time() - 60);
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $this->configWriter->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->monitor->check();
    }

    /**
     * @return void
     */
    public function testCheckMarksNoConsumerDetectedAfterThresholdElapsed(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->mockQueueDeclare(['yespo.contact.sync' => [5, 0]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('yespo.contact.sync');
        $this->config->method('getAmqpNoConsumerSinceRaw')->willReturn(time() - 3600);
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $savedPaths = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );
        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::AMQP_NO_CONSUMER_DETECTED,
            $this->stringContains('yespo.contact.sync'),
            $this->anything()
        );

        $this->monitor->check();

        $this->assertSame('yespo.contact.sync', $savedPaths[self::XML_PATH_NO_CONSUMER_DETECTED]);
        $this->assertSame('', $savedPaths[self::XML_PATH_NO_CONSUMER_SINCE_QUEUE]);
    }

    /**
     * @return void
     */
    public function testCheckDoesNotRewriteAlreadyDetectedNoConsumerQueue(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->mockQueueDeclare(['yespo.contact.sync' => [5, 0]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('yespo.contact.sync');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');

        $this->configWriter->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->monitor->check();
    }

    /**
     * @return void
     */
    public function testCheckClearsNoConsumerDetectionOnceConsumerReturns(): void
    {
        $this->mockConnections(['yespo.contact.sync']);
        $this->mockQueueDeclare(['yespo.contact.sync' => [0, 1]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('yespo.contact.sync');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $savedPaths = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, string $value) use (&$savedPaths): void {
                $savedPaths[$path] = $value;
            }
        );
        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(
            EventCode::AMQP_NO_CONSUMER_RESOLVED,
            $this->anything()
        );

        $this->monitor->check();

        $this->assertSame('', $savedPaths[self::XML_PATH_NO_CONSUMER_DETECTED]);
    }

    /**
     * @return void
     */
    public function testCheckMarksBacklogDetectedWhenOverThreshold(): void
    {
        $this->mockConnections(['yespo.order.sync']);
        $this->mockQueueDeclare(['yespo.order.sync' => [600, 1]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('');

        $this->configWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_BACKLOG_DETECTED,
            'yespo.order.sync',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::AMQP_BACKLOG_DETECTED,
            $this->stringContains('yespo.order.sync'),
            $this->anything()
        );

        $this->monitor->check();
    }

    /**
     * @return void
     */
    public function testCheckClearsBacklogOnceUnderThreshold(): void
    {
        $this->mockConnections(['yespo.order.sync']);
        $this->mockQueueDeclare(['yespo.order.sync' => [0, 1]]);
        $this->config->method('getAmqpNoConsumerDetectedQueueRaw')->willReturn('');
        $this->config->method('getAmqpNoConsumerSinceQueueRaw')->willReturn('');
        $this->config->method('getAmqpBacklogDetectedQueueRaw')->willReturn('yespo.order.sync');

        $this->configWriter->expects($this->once())->method('save')->with(
            self::XML_PATH_BACKLOG_DETECTED,
            '',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(
            EventCode::AMQP_BACKLOG_RESOLVED,
            $this->anything()
        );

        $this->monitor->check();
    }
}
