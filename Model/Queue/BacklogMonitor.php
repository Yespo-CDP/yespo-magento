<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\MessageQueue\CountableQueueInterface;
use Magento\Framework\MessageQueue\QueueRepository;

/**
 * Class BacklogMonitor
 * @package Yespo\Cdp\Model\Queue
 */
class BacklogMonitor
{
    private const CONNECTION_NAME = 'db';

    private const XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE = 'yespo_cdp_options/advanced/queue_backlog_detected_queue';

    /**
     * @var string[]
     */
    private const QUEUES = [
        'yespo.contact.sync',
        'yespo.contact.delete',
        'yespo.contact.bulk_batch',
        'yespo.order.sync',
        'yespo.order.bulk_batch',
    ];

    /**
     * BacklogMonitor constructor.
     * @param QueueRepository $queueRepository
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     */
    public function __construct(
        private readonly QueueRepository $queueRepository,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger
    ) {
    }

    /**
     * @return void
     */
    public function check(): void
    {
        $threshold = $this->config->getQueueBacklogThreshold();

        foreach (self::QUEUES as $queueName) {
            $count = $this->countQueue($queueName);
            if ($count === null) {
                continue;
            }

            if ($count > $threshold) {
                $this->markDetected($queueName, $count, $threshold);
                return;
            }
        }

        $this->clearIfNeeded();
    }

    /**
     * @param string $queueName
     * @return int|null
     */
    private function countQueue(string $queueName): ?int
    {
        try {
            $queue = $this->queueRepository->get(self::CONNECTION_NAME, $queueName);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Yespo CDP: could not resolve queue "%s" for backlog check: %s',
                $queueName,
                $e->getMessage()
            ));
            return null;
        }

        if (!$queue instanceof CountableQueueInterface) {
            return null;
        }

        return $queue->count();
    }

    /**
     * @param string $queueName
     * @param int $depth
     * @param int $threshold
     * @return void
     */
    private function markDetected(string $queueName, int $depth, int $threshold): void
    {
        if ($this->config->getQueueBacklogDetectedQueue() === $queueName) {
            return;
        }

        $this->configWriter->save(
            self::XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE,
            $queueName,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');

        $message = sprintf(
            'Yespo CDP: queue "%s" has %d ready message(s) (threshold %d) - consumer may be stalled '
            . 'or falling behind.',
            $queueName,
            $depth,
            $threshold
        );
        $this->logger->error($message);
        $this->monitoringLogger->logError(
            EventCode::QUEUE_BACKLOG_DETECTED,
            $message,
            $this->monitoringLogger->buildData(['queue' => $queueName, 'depth' => $depth, 'threshold' => $threshold])
        );
    }

    /**
     * @return void
     */
    private function clearIfNeeded(): void
    {
        $previous = $this->config->getQueueBacklogDetectedQueue();
        if ($previous === '') {
            return;
        }

        $this->configWriter->save(
            self::XML_PATH_QUEUE_BACKLOG_DETECTED_QUEUE,
            '',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->cacheTypeList->cleanType('config');

        $this->logger->info(sprintf('Yespo CDP: queue backlog on "%s" cleared.', $previous));
        $this->monitoringLogger->logInfo(
            EventCode::QUEUE_BACKLOG_RESOLVED,
            $this->monitoringLogger->buildData(['queue' => $previous])
        );
    }
}
