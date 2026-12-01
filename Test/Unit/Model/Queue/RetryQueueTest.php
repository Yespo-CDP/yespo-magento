<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RetryQueueTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private EncryptorInterface&MockObject $encryptor;
    private SerializerInterface&MockObject $serializer;
    private DateTime&MockObject $dateTime;
    private Config&MockObject $config;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private Select&MockObject $select;
    private RetryQueue $retryQueue;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->connection         = $this->createMock(AdapterInterface::class);
        $this->encryptor          = $this->createMock(EncryptorInterface::class);
        $this->serializer         = $this->createMock(SerializerInterface::class);
        $this->dateTime           = $this->createMock(DateTime::class);
        $this->config             = $this->createMock(Config::class);
        $this->monitoringLogger   = $this->createMock(MonitoringLogger::class);
        $this->logger             = $this->createMock(Logger::class);
        $this->select             = $this->createMock(Select::class);

        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $this->connection->method('select')->willReturn($this->select);
        $this->select->method('from')->willReturnSelf();
        $this->select->method('where')->willReturnSelf();
        $this->select->method('order')->willReturnSelf();
        $this->select->method('limit')->willReturnSelf();

        $this->config->method('getRetryMaxAttempts')->willReturn(5);
        $this->config->method('getBulkRetrySchedule')->willReturn([1, 5, 10]);
        $this->config->method('getRealtimeRetrySchedule')->willReturn([1, 2, 5]);
        $this->dateTime->method('gmtDate')->willReturn('2026-08-14 10:05:00');
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->retryQueue = new RetryQueue(
            $this->resourceConnection,
            $this->encryptor,
            $this->serializer,
            $this->dateTime,
            $this->config,
            $this->monitoringLogger,
            $this->logger
        );
    }

    /**
     * @return void
     */
    public function testCreateFirstFailureEncryptsAndSerializesPayloadWithAttemptCountOne(): void
    {
        $payload = ['customer_id' => 5];
        $this->serializer->expects($this->once())->method('serialize')
            ->with($payload)
            ->willReturn('{"customer_id":5}');
        $this->encryptor->expects($this->once())->method('encrypt')
            ->with('{"customer_id":5}')
            ->willReturn('enc:{"customer_id":5}');

        /** @var string $insertedTable */
        $insertedTable = '';
        /** @var array<string, mixed> $insertedData */
        $insertedData = [];
        $this->connection->expects($this->once())->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$insertedTable, &$insertedData): int {
                $insertedTable = $table;
                $insertedData  = $data;
                return 1;
            }
        );

        $this->retryQueue->createFirstFailure('yespo.contact.sync', $payload);

        $this->assertSame('yespo_cdp_contact_retry', $insertedTable);
        $this->assertSame('yespo.contact.sync', $insertedData['topic']);
        $this->assertSame('enc:{"customer_id":5}', $insertedData['payload']);
        $this->assertSame(1, $insertedData['attempt_count']);
        $this->assertSame('2026-08-14 10:05:00', $insertedData['next_attempt_at']);
    }

    /**
     * @return void
     */
    public function testCreateDeferredEncryptsAndSerializesPayloadWithAttemptCountZero(): void
    {
        $payload = ['customer_id' => 5, 'erase' => true];
        $this->serializer->expects($this->once())->method('serialize')
            ->with($payload)
            ->willReturn('{"customer_id":5,"erase":true}');
        $this->encryptor->expects($this->once())->method('encrypt')
            ->with('{"customer_id":5,"erase":true}')
            ->willReturn('enc:{"customer_id":5,"erase":true}');

        /** @var array<string, mixed> $insertedData */
        $insertedData = [];
        $this->connection->expects($this->once())->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$insertedData): int {
                $insertedData = $data;
                return 1;
            }
        );

        $this->retryQueue->createDeferred('yespo.contact.delete', $payload);

        $this->assertSame('yespo.contact.delete', $insertedData['topic']);
        $this->assertSame('enc:{"customer_id":5,"erase":true}', $insertedData['payload']);
        $this->assertSame(0, $insertedData['attempt_count']);
        $this->assertSame('2026-08-14 10:05:00', $insertedData['next_attempt_at']);
    }

    /**
     * @return void
     */
    public function testRecordAttemptFailureIncrementsAttemptCountWhenUnderMaxAttempts(): void
    {
        $this->connection->method('fetchOne')->willReturn(2);

        $updatedTable = null;
        $updatedData  = null;
        $updatedWhere = null;
        $this->connection->expects($this->once())->method('update')->willReturnCallback(
            function (string $table, array $data, array $where) use (&$updatedTable, &$updatedData, &$updatedWhere): int {
                $updatedTable = $table;
                $updatedData  = $data;
                $updatedWhere = $where;
                return 1;
            }
        );
        $this->connection->expects($this->never())->method('delete');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $exhausted = $this->retryQueue->recordAttemptFailure(7, 'SEND_CONTACT_FAILED', 'boom');

        $this->assertFalse($exhausted);
        $this->assertSame('yespo_cdp_contact_retry', $updatedTable);
        $this->assertSame(['attempt_count' => 3, 'next_attempt_at' => '2026-08-14 10:05:00'], $updatedData);
        $this->assertSame(['retry_id = ?' => 7], $updatedWhere);
    }

    /**
     * @return void
     */
    public function testRecordAttemptFailureAcceptsTheRealtimeProfile(): void
    {
        $this->connection->method('fetchOne')->willReturn(2);

        $updatedData = null;
        $this->connection->method('update')->willReturnCallback(
            function (string $table, array $data) use (&$updatedData): int {
                $updatedData = $data;
                return 1;
            }
        );

        $this->retryQueue->recordAttemptFailure(7, 'SEND_CONTACT_FAILED', 'boom', [], RetryQueue::PROFILE_REALTIME);

        $this->assertSame(['attempt_count' => 3, 'next_attempt_at' => '2026-08-14 10:05:00'], $updatedData);
    }

    /**
     * @return void
     */
    public function testBulkScheduleDrivesThePerAttemptDelay(): void
    {
        $capturedMinutes = [];
        $this->dateTime->method('gmtDate')->willReturnCallback(
            function (string $format, $timestamp) use (&$capturedMinutes): string {
                $capturedMinutes[] = (int) round(((int) $timestamp - time()) / 60);
                return '2026-08-14 10:05:00';
            }
        );
        $this->connection->method('update')->willReturn(1);

        $this->retryQueue->createFirstFailure('yespo.order.bulk_batch', ['batch' => 1], RetryQueue::PROFILE_BULK);
        $this->connection->method('fetchOne')->willReturn(1);
        $this->retryQueue->recordAttemptFailure(7, 'SEND_ORDERS_BULK_FAILED', 'boom', [], RetryQueue::PROFILE_BULK);

        $this->assertSame([1, 5], $capturedMinutes);
    }

    /**
     * @return void
     */
    public function testRecordAttemptFailureDeletesAndLogsWhenMaxAttemptsReached(): void
    {
        $this->connection->method('fetchOne')->willReturn(5);

        $deletedTable = null;
        $deletedWhere = null;
        $this->connection->expects($this->once())->method('delete')->willReturnCallback(
            function (string $table, $where) use (&$deletedTable, &$deletedWhere): int {
                $deletedTable = $table;
                $deletedWhere = $where;
                return 1;
            }
        );
        $this->connection->expects($this->never())->method('update');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with('SEND_CONTACT_FAILED', 'boom', $this->anything());

        $exhausted = $this->retryQueue->recordAttemptFailure(7, 'SEND_CONTACT_FAILED', 'boom', ['customerId' => 5]);

        $this->assertTrue($exhausted);
        $this->assertSame('yespo_cdp_contact_retry', $deletedTable);
        $this->assertSame(['retry_id = ?' => 7], $deletedWhere);
    }

    /**
     * @return void
     */
    public function testRecordAttemptFailureDoesNothingWhenRowAlreadyGone(): void
    {
        $this->connection->method('fetchOne')->willReturn(false);

        $this->connection->expects($this->never())->method('update');
        $this->connection->expects($this->never())->method('delete');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $exhausted = $this->retryQueue->recordAttemptFailure(7, 'SEND_CONTACT_FAILED', 'boom');

        $this->assertTrue($exhausted);
    }

    /**
     * @return void
     */
    public function testRecordAttemptFailureIncrementsFromZeroForDeferredRow(): void
    {
        $this->connection->method('fetchOne')->willReturn(0);

        $updatedData = null;
        $this->connection->expects($this->once())->method('update')->willReturnCallback(
            function (string $table, array $data) use (&$updatedData): int {
                $updatedData = $data;
                return 1;
            }
        );
        $this->connection->expects($this->never())->method('delete');

        $this->retryQueue->recordAttemptFailure(7, 'DELETE_CONTACT_FAILED', 'boom');

        $this->assertSame(['attempt_count' => 1, 'next_attempt_at' => '2026-08-14 10:05:00'], $updatedData);
    }

    /**
     * @return void
     */
    public function testDeleteIssuesDeleteKeyedByRetryId(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with('yespo_cdp_contact_retry', ['retry_id = ?' => 42]);

        $this->retryQueue->delete(42);
    }

    /**
     * @return void
     */
    public function testGetDueRowsDecryptsAndUnserializesEachRowsPayload(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['retry_id' => '1', 'topic' => 'yespo.contact.sync', 'payload' => 'enc-blob-1'],
            ['retry_id' => '2', 'topic' => 'yespo.contact.delete', 'payload' => 'enc-blob-2'],
        ]);
        $this->encryptor->method('decrypt')->willReturnMap([
            ['enc-blob-1', '{"customer_id":5}'],
            ['enc-blob-2', '{"customer_id":9,"erase":true}'],
        ]);
        $this->serializer->method('unserialize')->willReturnMap([
            ['{"customer_id":5}', ['customer_id' => 5]],
            ['{"customer_id":9,"erase":true}', ['customer_id' => 9, 'erase' => true]],
        ]);

        $result = $this->retryQueue->getDueRows(100);

        $this->assertSame(
            [
                ['retry_id' => 1, 'topic' => 'yespo.contact.sync', 'payload' => ['customer_id' => 5]],
                ['retry_id' => 2, 'topic' => 'yespo.contact.delete', 'payload' => ['customer_id' => 9, 'erase' => true]],
            ],
            $result
        );
    }

    /**
     * @return void
     */
    public function testGetDueRowsDropsAnUnreadableRowAndKeepsTheRest(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['retry_id' => '1', 'topic' => 'yespo.contact.sync', 'payload' => 'broken'],
            ['retry_id' => '2', 'topic' => 'yespo.contact.sync', 'payload' => 'enc-blob-2'],
        ]);
        $this->encryptor->method('decrypt')->willReturnMap([
            ['broken', ''],
            ['enc-blob-2', '{"customer_id":9}'],
        ]);
        $this->serializer->method('unserialize')->willReturnCallback(
            static fn (string $value): array => $value === ''
                ? throw new \InvalidArgumentException('Unable to unserialize value.')
                : ['customer_id' => 9]
        );
        $this->connection->expects($this->once())->method('delete')
            ->with($this->anything(), ['retry_id = ?' => 1]);
        $this->logger->expects($this->once())->method('error');

        $this->assertSame(
            [['retry_id' => 2, 'topic' => 'yespo.contact.sync', 'payload' => ['customer_id' => 9]]],
            $this->retryQueue->getDueRows(100)
        );
    }

    /**
     * @return void
     */
    public function testGetDueRowsReturnsEmptyArrayWhenNoRowsDue(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->assertSame([], $this->retryQueue->getDueRows(100));
    }

    /**
     * @return void
     */
    public function testRescheduleUpdatesNextAttemptAt(): void
    {
        $updatedTable = null;
        $updatedData  = null;
        $updatedWhere = null;
        $this->connection->expects($this->once())->method('update')->willReturnCallback(
            function (string $table, array $data, array $where) use (&$updatedTable, &$updatedData, &$updatedWhere): int {
                $updatedTable = $table;
                $updatedData  = $data;
                $updatedWhere = $where;
                return 1;
            }
        );

        $this->retryQueue->reschedule(7);

        $this->assertSame('yespo_cdp_contact_retry', $updatedTable);
        $this->assertSame(['next_attempt_at' => '2026-08-14 10:05:00'], $updatedData);
        $this->assertSame(['retry_id = ?' => 7], $updatedWhere);
    }

    /**
     * @return void
     */
    public function testRetryAfterStretchesButNeverShortensTheScheduledDelay(): void
    {
        $capturedMinutes = [];
        $dateTime        = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturnCallback(
            function (string $format, $timestamp) use (&$capturedMinutes): string {
                $capturedMinutes[] = (int) round(((int) $timestamp - time()) / 60);
                return '2026-08-14 10:05:00';
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->select);
        $connection->method('fetchOne')->willReturn(1);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $retryQueue = new RetryQueue($resource, $this->encryptor, $this->serializer, $dateTime, $this->config, $this->monitoringLogger, $this->logger);

        $retryQueue->createFirstFailure('yespo.contact.sync', ['customer_id' => 1], RetryQueue::PROFILE_REALTIME, 600);
        $retryQueue->createFirstFailure('yespo.contact.sync', ['customer_id' => 2], RetryQueue::PROFILE_REALTIME, 20);
        $retryQueue->recordAttemptFailure(7, 'SEND_CONTACT_FAILED', 'HTTP 429', [], RetryQueue::PROFILE_REALTIME, 181);

        $this->assertSame([10, 1, 4], $capturedMinutes);
    }

    /**
     * @return void
     */
    public function testDeferredRowsWaitAtLeastFiveMinutesOrUntilTheGivenDelay(): void
    {
        $capturedMinutes = [];
        $dateTime        = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturnCallback(
            function (string $format, $timestamp) use (&$capturedMinutes): string {
                $capturedMinutes[] = (int) round(((int) $timestamp - time()) / 60);
                return '2026-08-14 10:05:00';
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $updates    = [];
        $connection->method('update')->willReturnCallback(
            function (string $table, array $data, array $where) use (&$updates): int {
                $updates[] = $where;
                return 1;
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $retryQueue = new RetryQueue($resource, $this->encryptor, $this->serializer, $dateTime, $this->config, $this->monitoringLogger, $this->logger);

        $retryQueue->createDeferred('yespo.contact.delete', ['customer_id' => 1]);
        $retryQueue->createDeferred('yespo.contact.delete', ['customer_id' => 2], 1800);
        $retryQueue->postpone(7, 30);
        $retryQueue->postpone(8, 3000);

        $this->assertSame([5, 30, 5, 50], $capturedMinutes);
        $this->assertSame([['retry_id = ?' => 7], ['retry_id = ?' => 8]], $updates);
    }

    /**
     * @return void
     */
    public function testGetDueRowsPutsDeletesAfterTheOtherTopics(): void
    {
        $orders = [];
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('order')->willReturnCallback(
            function ($spec) use (&$orders, $select): Select {
                $orders[] = (string) $spec;
                return $select;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $connection->method('fetchAll')->willReturn([]);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $retryQueue = new RetryQueue($resource, $this->encryptor, $this->serializer, $this->dateTime, $this->config, $this->monitoringLogger, $this->logger);

        $retryQueue->getDueRows(100);

        $this->assertSame(["topic = 'yespo.contact.delete' ASC", 'retry_id ASC'], $orders);
    }
}
