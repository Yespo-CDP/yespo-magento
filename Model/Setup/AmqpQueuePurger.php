<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Setup;

use Yespo\Cdp\Logger\Logger;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\QueueRepository;

/**
 * Empties the plugin queues on RabbitMQ.
 */
class AmqpQueuePurger
{
    private const CONNECTION   = 'amqp';
    private const MAX_PER_QUEUE = 100000;

    /**
     * @param QueueRepository $queueRepository
     * @param DeploymentConfig $deploymentConfig
     * @param Logger $logger
     */
    public function __construct(
        private readonly QueueRepository $queueRepository,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param string[] $queueNames
     * @return int
     */
    public function purge(array $queueNames): int
    {
        if ($this->deploymentConfig->get('queue/' . self::CONNECTION) === null) {
            return 0;
        }

        $removed = 0;
        foreach ($queueNames as $queueName) {
            try {
                $queue = $this->queueRepository->get(self::CONNECTION, $queueName);
                for ($i = 0; $i < self::MAX_PER_QUEUE && ($envelope = $queue->dequeue()) !== null; $i++) {
                    $queue->acknowledge($envelope);
                    $removed++;
                }
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf('Yespo Cdp: could not empty the queue %s: %s', $queueName, $e->getMessage()));
            }
        }
        return $removed;
    }
}
