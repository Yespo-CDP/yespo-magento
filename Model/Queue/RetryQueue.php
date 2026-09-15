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
    private const TABLE = 'yespo_cdp_contact_retry';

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
     * @param array<string, mixed> $payload
     * @param int|null $delayMinutes minutes until the first retry attempt; defaults to
     *     {@see Config::getContactRetryIntervalMinutes()} when omitted
     * @return void
     */
    public function createFirstFailure(string $topic, array $payload, ?int $delayMinutes = null): void
    {
        $this->insertRow($topic, $payload, 1, $delayMinutes);
    }

    /**
     * @param string $topic
     * @param array<string, mixed> $payload
     * @return void
     */
    public function createDeferred(string $topic, array $payload): void
    {
        $this->insertRow($topic, $payload, 0);
    }

    /**
     * @param int $retryId
     * @param string $eventCode
     * @param string $errorMessage
     * @param array<string, mixed> $logContext
     * @param int|null $delayMinutes
     * @return bool
     */
    public function recordAttemptFailure(
        int $retryId,
        string $eventCode,
        string $errorMessage,
        array $logContext = [],
        ?int $delayMinutes = null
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

        if ($attemptCount >= $this->config->getContactRetryMaxAttempts()) {
            $this->delete($retryId);
            $this->monitoringLogger->logError($eventCode, $errorMessage, $this->monitoringLogger->buildData($logContext));
            return true;
        }

        $connection->update(
            $table,
            ['attempt_count' => $attemptCount + 1, 'next_attempt_at' => $this->nextAttemptAt($delayMinutes)],
            ['retry_id = ?' => $retryId]
        );
        return false;
    }

    /**
     * @param string $topic
     * @param array<string, mixed> $payload
     * @param int $attemptCount
     * @param int|null $delayMinutes
     * @return void
     */
    private function insertRow(string $topic, array $payload, int $attemptCount, ?int $delayMinutes = null): void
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
            ['next_attempt_at' => $this->nextAttemptAt()],
            ['retry_id = ?' => $retryId]
        );
    }

    /**
     * @param int|null $delayMinutes
     * @return string
     */
    private function nextAttemptAt(?int $delayMinutes = null): string
    {
        $minutes   = $delayMinutes ?? $this->config->getContactRetryIntervalMinutes();
        $timestamp = strtotime('+' . $minutes . ' minutes');
        return $this->dateTime->gmtDate('Y-m-d H:i:s', $timestamp !== false ? $timestamp : null);
    }
}
