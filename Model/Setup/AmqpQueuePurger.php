<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Logger\Logger;
use Magento\Framework\Amqp\Config as AmqpConfig;
use Magento\Framework\App\DeploymentConfig;

/**
 * Empties the plugin queues on RabbitMQ.
 */
class AmqpQueuePurger
{
    private const CONNECTION = 'amqp';

    /**
     * @param AmqpConfig $amqpConfig
     * @param DeploymentConfig $deploymentConfig
     * @param Logger $logger
     */
    public function __construct(
        private readonly AmqpConfig $amqpConfig,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param string[] $queueNames
     * @return int
     * @throws \Magento\Framework\Exception\FileSystemException
     * @throws \Magento\Framework\Exception\RuntimeException
     */
    public function purge(array $queueNames): int
    {
        if ($this->deploymentConfig->get('queue/' . self::CONNECTION) === null) {
            return 0;
        }

        $removed = 0;
        foreach ($queueNames as $queueName) {
            try {
                $removed += (int) $this->amqpConfig->getChannel()->queue_purge($queueName);
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf('Yespo Cdp: could not empty the queue %s: %s', $queueName, $e->getMessage()));
                // a failed call closes the channel, reopening needs 2.4.7+
                if (!method_exists($this->amqpConfig, '_resetState')) {
                    break;
                }
                $this->amqpConfig->_resetState();
            }
        }
        return $removed;
    }
}
