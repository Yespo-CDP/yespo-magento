<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Setup\AmqpQueuePurger;
use Magento\Framework\Amqp\Config as AmqpConfig;
use Magento\Framework\App\DeploymentConfig;
use PhpAmqpLib\Channel\AMQPChannel;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AmqpQueuePurger.
 */
class AmqpQueuePurgerTest extends TestCase
{
    private AmqpConfig&MockObject $amqpConfig;
    private AMQPChannel&MockObject $channel;
    private DeploymentConfig&MockObject $deploymentConfig;
    private Logger&MockObject $logger;
    private AmqpQueuePurger $purger;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->amqpConfig       = $this->createMock(AmqpConfig::class);
        $this->channel          = $this->createMock(AMQPChannel::class);
        $this->deploymentConfig = $this->createMock(DeploymentConfig::class);
        $this->logger           = $this->createMock(Logger::class);
        $this->amqpConfig->method('getChannel')->willReturn($this->channel);
        $this->purger = new AmqpQueuePurger($this->amqpConfig, $this->deploymentConfig, $this->logger);
    }

    /**
     * @return void
     */
    public function testEveryQueueIsPurgedWithOneCall(): void
    {
        $this->deploymentConfig->method('get')->with('queue/amqp')->willReturn(['host' => 'rabbitmq']);
        $this->channel->expects($this->exactly(2))->method('queue_purge')
            ->willReturnMap([['q.one', false, null, 3], ['q.two', false, null, 5]]);

        $this->assertSame(8, $this->purger->purge(['q.one', 'q.two']));
    }

    /**
     * @return void
     */
    public function testDoesNothingWithoutAnAmqpConnection(): void
    {
        $this->deploymentConfig->method('get')->with('queue/amqp')->willReturn(null);
        $this->amqpConfig->expects($this->never())->method('getChannel');

        $this->assertSame(0, $this->purger->purge(['q.one']));
    }

    /**
     * @return void
     */
    public function testABrokerErrorIsLoggedAndTheChannelIsResetForTheNextQueue(): void
    {
        if (!method_exists(AmqpConfig::class, '_resetState')) {
            $this->markTestSkipped('The AMQP config cannot reset its channel before Magento 2.4.7.');
        }
        $this->deploymentConfig->method('get')->willReturn(['host' => 'rabbitmq']);
        $this->channel->method('queue_purge')->willReturnCallback(
            static function (string $name): int {
                if ($name === 'q.one') {
                    throw new \RuntimeException('NOT_FOUND - no queue');
                }
                return 4;
            }
        );
        $this->amqpConfig->expects($this->once())->method('_resetState');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('q.one'));

        $this->assertSame(4, $this->purger->purge(['q.one', 'q.two']));
    }
}
