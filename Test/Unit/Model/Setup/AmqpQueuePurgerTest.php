<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Setup\AmqpQueuePurger;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\EnvelopeInterface;
use Magento\Framework\MessageQueue\QueueInterface;
use Magento\Framework\MessageQueue\QueueRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AmqpQueuePurgerTest extends TestCase
{
    private QueueRepository&MockObject $queueRepository;
    private DeploymentConfig&MockObject $deploymentConfig;
    private Logger&MockObject $logger;
    private AmqpQueuePurger $purger;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->queueRepository  = $this->createMock(QueueRepository::class);
        $this->deploymentConfig = $this->createMock(DeploymentConfig::class);
        $this->logger           = $this->createMock(Logger::class);
        $this->purger           = new AmqpQueuePurger($this->queueRepository, $this->deploymentConfig, $this->logger);
    }

    /**
     * @param int $messages
     * @return QueueInterface&MockObject
     */
    private function queueHolding(int $messages): QueueInterface&MockObject
    {
        $queue     = $this->createMock(QueueInterface::class);
        $envelopes = array_fill(0, $messages, $this->createMock(EnvelopeInterface::class));
        $envelopes[] = null;
        $queue->method('dequeue')->willReturnOnConsecutiveCalls(...$envelopes);
        return $queue;
    }

    /**
     * @return void
     */
    public function testEveryMessageOfEveryQueueIsAcknowledgedAway(): void
    {
        $this->deploymentConfig->method('get')->with('queue/amqp')->willReturn(['host' => 'rabbitmq']);
        $first  = $this->queueHolding(2);
        $second = $this->queueHolding(1);
        $first->expects($this->exactly(2))->method('acknowledge');
        $second->expects($this->once())->method('acknowledge');
        $this->queueRepository->method('get')->willReturnMap([['amqp', 'q.one', $first], ['amqp', 'q.two', $second]]);

        $this->assertSame(3, $this->purger->purge(['q.one', 'q.two']));
    }

    /**
     * @return void
     */
    public function testDoesNothingWithoutAnAmqpConnection(): void
    {
        $this->deploymentConfig->method('get')->with('queue/amqp')->willReturn(null);
        $this->queueRepository->expects($this->never())->method('get');

        $this->assertSame(0, $this->purger->purge(['q.one']));
    }

    /**
     * @return void
     */
    public function testABrokerErrorIsLoggedAndTheNextQueueIsStillEmptied(): void
    {
        $this->deploymentConfig->method('get')->willReturn(['host' => 'rabbitmq']);
        $second = $this->queueHolding(1);
        $second->expects($this->once())->method('acknowledge');
        $this->queueRepository->method('get')->willReturnCallback(
            function (string $connection, string $name) use ($second): QueueInterface {
                if ($name === 'q.one') {
                    throw new \RuntimeException('connection refused');
                }
                return $second;
            }
        );
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('q.one'));

        $this->assertSame(1, $this->purger->purge(['q.one', 'q.two']));
    }
}
