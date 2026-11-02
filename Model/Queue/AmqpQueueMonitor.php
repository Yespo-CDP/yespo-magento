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
use Magento\Framework\Amqp\Config as AmqpConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfigInterface;

/**
 * Checks the AMQP queues for missing consumers and backlog.
 */
class AmqpQueueMonitor
{
    private const XML_PATH_AMQP_NO_CONSUMER_SINCE_QUEUE = 'yespo_cdp_options/advanced/amqp_no_consumer_since_queue';
    private const XML_PATH_AMQP_NO_CONSUMER_SINCE = 'yespo_cdp_options/advanced/amqp_no_consumer_since';
    private const XML_PATH_AMQP_NO_CONSUMER_DETECTED_QUEUE
        = 'yespo_cdp_options/advanced/amqp_no_consumer_detected_queue';
    private const XML_PATH_AMQP_BACKLOG_DETECTED_QUEUE = 'yespo_cdp_options/advanced/amqp_backlog_detected_queue';

    /**
     * @param AmqpConfig $amqpConfig
     * @param PublisherConfigInterface $publisherConfig
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     */
    public function __construct(
        private readonly AmqpConfig $amqpConfig,
        private readonly PublisherConfigInterface $publisherConfig,
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger
    ) {
    }

    /**
     * @return void
     */
    public function check(): void
    {
        $stats = $this->collectStats();
        $this->checkNoConsumer($stats);
        $this->checkBacklog($stats);
    }

    /**
     * @return array<string, array{messages: int, consumers: int}>
     */
    private function collectStats(): array
    {
        $result = [];
        foreach (Topics::ALL as $queueName) {
            if (!$this->isAmqpConnection($queueName)) {
                continue;
            }
            $stat = $this->declarePassive($queueName);
            if ($stat !== null) {
                $result[$queueName] = $stat;
            }
        }
        return $result;
    }

    /**
     * @param string $topic
     * @return bool
     */
    private function isAmqpConnection(string $topic): bool
    {
        try {
            return $this->publisherConfig->getPublisher($topic)->getConnection()->getName() === 'amqp';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param string $queueName
     * @return array{messages: int, consumers: int}|null
     */
    private function declarePassive(string $queueName): ?array
    {
        try {
            $result = $this->amqpConfig->getChannel()->queue_declare($queueName, true);
            if ($result === null) {
                return null;
            }
            [, $messages, $consumers] = $result;
            return ['messages' => (int) $messages, 'consumers' => (int) $consumers];
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Yespo CDP: could not inspect amqp queue "%s": %s',
                $queueName,
                $e->getMessage()
            ));
            if (method_exists($this->amqpConfig, '_resetState')) {
                $this->amqpConfig->_resetState();
            }
            return null;
        }
    }

    /**
     * @param array<string, array{messages: int, consumers: int}> $stats
     * @return void
     */
    private function checkNoConsumer(array $stats): void
    {
        $found = null;
        foreach ($stats as $queueName => $stat) {
            if ($stat['consumers'] === 0 && $stat['messages'] > 0) {
                $found = $queueName;
                break;
            }
        }

        if ($found === null) {
            $this->clearNoConsumerCandidate();
            $this->clearNoConsumerIfNeeded();
            return;
        }

        if ($this->config->getAmqpNoConsumerDetectedQueueRaw() === $found) {
            return;
        }

        $now = time();
        if ($this->config->getAmqpNoConsumerSinceQueueRaw() !== $found
            || $this->config->getAmqpNoConsumerSinceRaw() <= 0
        ) {
            $this->saveNoConsumerCandidate($found, $now);
            return;
        }

        $thresholdSeconds = $this->config->getAmqpNoConsumerThresholdMinutes() * 60;
        $idleSeconds       = $now - $this->config->getAmqpNoConsumerSinceRaw();
        if ($idleSeconds < $thresholdSeconds) {
            return;
        }

        $this->markNoConsumerDetected($found, $idleSeconds);
        $this->clearNoConsumerCandidate();
    }

    /**
     * @param string $queueName
     * @param int $now
     * @return void
     */
    private function saveNoConsumerCandidate(string $queueName, int $now): void
    {
        $this->configWriter->save(
            self::XML_PATH_AMQP_NO_CONSUMER_SINCE_QUEUE,
            $queueName,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->configWriter->save(
            self::XML_PATH_AMQP_NO_CONSUMER_SINCE,
            (string) $now,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
    }

    /**
     * @return void
     */
    private function clearNoConsumerCandidate(): void
    {
        if ($this->config->getAmqpNoConsumerSinceQueueRaw() === '') {
            return;
        }
        $this->configWriter->save(
            self::XML_PATH_AMQP_NO_CONSUMER_SINCE_QUEUE,
            '',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
        $this->configWriter->save(
            self::XML_PATH_AMQP_NO_CONSUMER_SINCE,
            '0',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );
    }

    /**
     * @param string $queueName
     * @param int $idleSeconds
     * @return void
     */
    private function markNoConsumerDetected(string $queueName, int $idleSeconds): void
    {
        $this->configWriter->save(
            self::XML_PATH_AMQP_NO_CONSUMER_DETECTED_QUEUE,
            $queueName,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        $message = sprintf(
            'Yespo CDP: amqp queue "%s" has had 0 consumers for %d minute(s) -- nobody is listening, '
            . 'even if a consumer process is still alive at the OS level.',
            $queueName,
            (int) round($idleSeconds / 60)
        );
        $this->logger->error($message);
        $this->monitoringLogger->logError(
            EventCode::AMQP_NO_CONSUMER_DETECTED,
            $message,
            $this->monitoringLogger->buildData(['queue' => $queueName, 'idleSeconds' => $idleSeconds])
        );
    }

    /**
     * @return void
     */
    private function clearNoConsumerIfNeeded(): void
    {
        $previous = $this->config->getAmqpNoConsumerDetectedQueueRaw();
        if ($previous === '') {
            return;
        }
        $this->configWriter->save(
            self::XML_PATH_AMQP_NO_CONSUMER_DETECTED_QUEUE,
            '',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        $this->logger->info(sprintf('Yespo CDP: amqp queue "%s" has a consumer again.', $previous));
        $this->monitoringLogger->logInfo(
            EventCode::AMQP_NO_CONSUMER_RESOLVED,
            $this->monitoringLogger->buildData(['queue' => $previous])
        );
    }

    /**
     * @param array<string, array{messages: int, consumers: int}> $stats
     * @return void
     */
    private function checkBacklog(array $stats): void
    {
        $threshold = $this->config->getQueueBacklogThreshold();

        foreach ($stats as $queueName => $stat) {
            if ($stat['messages'] > $threshold) {
                $this->markBacklogDetected($queueName, $stat['messages'], $threshold);
                return;
            }
        }

        $this->clearBacklogIfNeeded();
    }

    /**
     * @param string $queueName
     * @param int $depth
     * @param int $threshold
     * @return void
     */
    private function markBacklogDetected(string $queueName, int $depth, int $threshold): void
    {
        if ($this->config->getAmqpBacklogDetectedQueueRaw() === $queueName) {
            return;
        }

        $this->configWriter->save(
            self::XML_PATH_AMQP_BACKLOG_DETECTED_QUEUE,
            $queueName,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        $message = sprintf(
            'Yespo CDP: amqp queue "%s" has %d ready message(s) (threshold %d) -- consumer may be '
            . 'stalled or falling behind.',
            $queueName,
            $depth,
            $threshold
        );
        $this->logger->error($message);
        $this->monitoringLogger->logError(
            EventCode::AMQP_BACKLOG_DETECTED,
            $message,
            $this->monitoringLogger->buildData(['queue' => $queueName, 'depth' => $depth, 'threshold' => $threshold])
        );
    }

    /**
     * @return void
     */
    private function clearBacklogIfNeeded(): void
    {
        $previous = $this->config->getAmqpBacklogDetectedQueueRaw();
        if ($previous === '') {
            return;
        }

        $this->configWriter->save(
            self::XML_PATH_AMQP_BACKLOG_DETECTED_QUEUE,
            '',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        $this->logger->info(sprintf('Yespo CDP: amqp queue backlog on "%s" cleared.', $previous));
        $this->monitoringLogger->logInfo(
            EventCode::AMQP_BACKLOG_RESOLVED,
            $this->monitoringLogger->buildData(['queue' => $previous])
        );
    }
}
