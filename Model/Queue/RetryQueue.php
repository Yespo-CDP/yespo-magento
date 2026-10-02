<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Class RetryQueue
 * @package Yespo\Cdp\Model\Queue
 */
class RetryQueue
{
    public const PROFILE_BULK     = 'bulk';
    public const PROFILE_REALTIME = 'realtime';

    private const TABLE = 'yespo_cdp_contact_retry';

    private const REDELIVERY_LEASE_MINUTES = 10;

    private const DEFERRED_RETRY_MINUTES = 5;

    /**
     * RetryQueue constructor.
     * @param ResourceConnection $resourceConnection
     * @param EncryptorInterface $encryptor
     * @param SerializerInterface $serializer
     * @param DateTime $dateTime
     * @param Config $config
     * @param MonitoringLogger $monitoringLogger
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EncryptorInterface $encryptor,
        private readonly SerializerInterface $serializer,
        private readonly DateTime $dateTime,
        private readonly Config $config,
        private readonly MonitoringLogger $monitoringLogger
    ) {
    }

    /**
     * @param string $topic
     * @param array $payload
     * @param string $profile
     * @return void
     */
    public function createFirstFailure(string $topic, array $payload, string $profile = self::PROFILE_BULK): void
    {
        $this->insertRow($topic, $payload, 1, $this->delayForAttempt(1, $profile));
    }

    /**
     * @param string $topic
     * @param array<string, mixed> $payload
     * @return void
     */
    public function createDeferred(string $topic, array $payload): void
    {
        $this->insertRow($topic, $payload, 0, self::DEFERRED_RETRY_MINUTES);
    }

    /**
     * @param int $retryId
     * @param string $eventCode
     * @param string $errorMessage
     * @param array $logContext
     * @param string $profile
     * @return bool
     */
    public function recordAttemptFailure(
        int $retryId,
        string $eventCode,
        string $errorMessage,
        array $logContext = [],
        string $profile = self::PROFILE_BULK
    ): bool {
        $connection = $this->resourceConnection->getConnection();
        $table      = $this->resourceConnection->getTableName(self::TABLE);

        $attemptCountRaw = $connection->fetchOne(
            $connection->select()->from($table, ['attempt_count'])->where('retry_id = ?', $retryId)
        );
        // @phpstan-ignore-next-line identical.alwaysFalse (AdapterInterface::fetchOne()'s docblock return type is wrong -- it returns false, not '', when no row matches)
        if ($attemptCountRaw === false) {
            return true;
        }
        $attemptCount = (int) $attemptCountRaw;

        if ($attemptCount >= $this->config->getRetryMaxAttempts()) {
            $this->delete($retryId);
            $this->monitoringLogger->logError($eventCode, $errorMessage, $this->monitoringLogger->buildData($logContext));
            return true;
        }

        $nextAttempt = $attemptCount + 1;
        $connection->update(
            $table,
            [
                'attempt_count'   => $nextAttempt,
                'next_attempt_at' => $this->nextAttemptAt($this->delayForAttempt($nextAttempt, $profile)),
            ],
            ['retry_id = ?' => $retryId]
        );
        return false;
    }

    /**
     * @param string $topic
     * @param array<string, mixed> $payload
     * @param int $attemptCount
     * @param int $delayMinutes
     * @return void
     */
    private function insertRow(string $topic, array $payload, int $attemptCount, int $delayMinutes): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->resourceConnection->getTableName(self::TABLE), [
            'topic'           => $topic,
            'payload'         => $this->encryptor->encrypt((string) $this->serializer->serialize($payload)),
            'attempt_count'   => $attemptCount,
            'next_attempt_at' => $this->nextAttemptAt($delayMinutes),
        ]);
    }

    /**
     * @param int $retryId
     * @return void
     */
    public function delete(int $retryId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->delete($this->resourceConnection->getTableName(self::TABLE), ['retry_id = ?' => $retryId]);
    }

    /**
     * @param int $limit
     * @return list<array{retry_id: int, topic: string, payload: array<string, mixed>}>
     */
    public function getDueRows(int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select     = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE))
            ->where('next_attempt_at <= ?', $this->dateTime->gmtDate())
            ->order('retry_id ASC')
            ->limit($limit);

        $rows   = $connection->fetchAll($select);
        $result = [];
        foreach ($rows as $row) {
            $decrypted = $this->encryptor->decrypt((string) $row['payload']);
            /** @var array<string, mixed> $payload */
            $payload  = (array) $this->serializer->unserialize($decrypted);
            $result[] = [
                'retry_id' => (int) $row['retry_id'],
                'topic'    => (string) $row['topic'],
                'payload'  => $payload,
            ];
        }
        return $result;
    }

    /**
     * @param int $retryId
     * @return void
     */
    public function reschedule(int $retryId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->update(
            $this->resourceConnection->getTableName(self::TABLE),
            ['next_attempt_at' => $this->nextAttemptAt(self::REDELIVERY_LEASE_MINUTES)],
            ['retry_id = ?' => $retryId]
        );
    }

    /**
     * @param int $attempt
     * @param string $profile
     * @return int
     */
    private function delayForAttempt(int $attempt, string $profile): int
    {
        $schedule = $profile === self::PROFILE_REALTIME
            ? $this->config->getRealtimeRetrySchedule()
            : $this->config->getBulkRetrySchedule();

        $index = min(max($attempt - 1, 0), count($schedule) - 1);
        return $schedule[$index];
    }

    /**
     * @param int $delayMinutes
     * @return string
     */
    private function nextAttemptAt(int $delayMinutes): string
    {
        $timestamp = strtotime('+' . max($delayMinutes, 1) . ' minutes');
        return $this->dateTime->gmtDate('Y-m-d H:i:s', $timestamp !== false ? $timestamp : null);
    }
}
