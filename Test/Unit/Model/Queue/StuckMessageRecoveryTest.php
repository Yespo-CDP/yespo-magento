<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\StuckMessageRecovery;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\Consumer\Config\ConsumerConfigItemInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfigInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\MysqlMq\Model\QueueManagement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class StuckMessageRecoveryTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private Select&MockObject $select;
    private QueueManagement&MockObject $queueManagement;
    private ConsumerConfigInterface&MockObject $consumerConfig;
    private SerializerInterface&MockObject $serializer;
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private StuckMessageRecovery $recovery;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->connection         = $this->createMock(AdapterInterface::class);
        $this->select             = $this->createMock(Select::class);
        $this->queueManagement    = $this->createMock(QueueManagement::class);
        $this->consumerConfig     = $this->createMock(ConsumerConfigInterface::class);
        $this->serializer         = $this->createMock(SerializerInterface::class);
        $this->config             = $this->createMock(Config::class);
        $this->dataSyncState      = $this->createMock(DataSyncState::class);
        $this->monitoringLogger   = $this->createMock(MonitoringLogger::class);
        $this->logger             = $this->createMock(Logger::class);

        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $this->connection->method('select')->willReturn($this->select);
        $this->select->method('from')->willReturnSelf();
        $this->select->method('joinInner')->willReturnSelf();
        $this->select->method('where')->willReturnSelf();
        $this->select->method('order')->willReturnSelf();
        $this->select->method('limit')->willReturnSelf();

        $this->config->method('getStuckMessageThresholdMinutes')->willReturn(15);
        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $consumers = [];
        foreach (['yespo.contact.sync', 'yespo.contact.bulk_batch', 'yespo.order.bulk_batch'] as $name) {
            $consumer = $this->createMock(ConsumerConfigItemInterface::class);
            $consumer->method('getName')->willReturn($name);
            $consumer->method('getQueue')->willReturn($name);
            $consumers[] = $consumer;
        }
        $this->consumerConfig->method('getConsumers')->willReturn($consumers);

        $this->recovery = new StuckMessageRecovery(
            $this->resourceConnection,
            $this->queueManagement,
            $this->consumerConfig,
            $this->serializer,
            $this->config,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->logger
        );
    }

    /**
     * @param array<int, array<string, string>> $rows
     * @return void
     */
    private function mockRows(array $rows): void
    {
        $this->connection->method('fetchAll')->willReturn(array_map(
            static fn (array $row): array => $row + ['messageId' => '500'],
            $rows
        ));
    }

    /**
     * @return void
     */
    public function testRetryReleasesTheLeftoverQueueLockBeforePushingBack(): void
    {
        $this->mockRows([
            ['relationId' => '10', 'messageId' => '77', 'numberOfTrials' => '0', 'queueName' => 'yespo.contact.sync', 'body' => '{}'],
        ]);

        $calls = [];
        $this->connection->expects($this->once())->method('delete')
            ->with('queue_lock', ['message_code IN (?)' => [hash('md5', 'yespo.contact.sync-77')]])
            ->willReturnCallback(static function () use (&$calls): int {
                $calls[] = 'delete-lock';
                return 1;
            });
        $this->queueManagement->expects($this->once())->method('pushToQueueForRetry')->with(10)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'push-back';
            });

        $this->recovery->check();

        $this->assertSame(['delete-lock', 'push-back'], $calls);
    }

    /**
     * @return void
     */
    public function testRetryStillPushesBackWhenLockReleaseFails(): void
    {
        $this->mockRows([
            ['relationId' => '10', 'messageId' => '77', 'numberOfTrials' => '0', 'queueName' => 'yespo.contact.sync', 'body' => '{}'],
        ]);

        $this->connection->method('delete')->willThrowException(new \RuntimeException('db gone'));
        $this->queueManagement->expects($this->once())->method('pushToQueueForRetry')->with(10);
        $this->logger->expects($this->exactly(2))->method('warning');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testFailDoesNotTouchQueueLock(): void
    {
        $this->mockRows([
            ['relationId' => '10', 'messageId' => '77', 'numberOfTrials' => '1', 'queueName' => 'yespo.contact.sync', 'body' => '{}'],
        ]);

        $this->connection->expects($this->never())->method('delete');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckDoesNothingWhenNoStuckMessages(): void
    {
        $this->mockRows([]);

        $this->queueManagement->expects($this->never())->method('pushToQueueForRetry');
        $this->queueManagement->expects($this->never())->method('changeStatus');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckPushesFirstStuckMessageBackForRetry(): void
    {
        $this->mockRows([
            ['relationId' => '10', 'numberOfTrials' => '0', 'queueName' => 'yespo.contact.sync', 'body' => '{}'],
        ]);

        $this->queueManagement->expects($this->once())->method('pushToQueueForRetry')->with(10);
        $this->queueManagement->expects($this->never())->method('changeStatus');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('yespo.contact.sync'));
        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::QUEUE_MESSAGE_STUCK_RETRIED,
            $this->anything(),
            $this->anything()
        );

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckFailsSimpleQueueMessageAfterSecondStuckAndStaysSilentOtherwise(): void
    {
        $this->mockRows([
            ['relationId' => '11', 'numberOfTrials' => '1', 'queueName' => 'yespo.contact.sync', 'body' => '{}'],
        ]);

        $this->queueManagement->expects($this->never())->method('pushToQueueForRetry');
        $this->queueManagement->expects($this->once())->method('changeStatus')
            ->with([11], QueueManagement::MESSAGE_STATUS_ERROR);
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('yespo.contact.sync'));
        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::QUEUE_MESSAGE_STUCK_FAILED,
            $this->anything(),
            $this->anything()
        );
        $this->dataSyncState->expects($this->never())->method('save');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckMarksContactsRowFailedWhenBulkBatchQueueSticksAgain(): void
    {
        $this->mockRows([
            [
                'relationId'     => '12',
                'numberOfTrials' => '1',
                'queueName'      => 'yespo.contact.bulk_batch',
                'body'           => '{"batch":12,"run_id":2}',
            ],
        ]);
        $this->serializer->method('unserialize')->willReturn(['batch' => 12, 'run_id' => 2]);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncRunId')->willReturn(2);

        $this->queueManagement->expects($this->once())->method('changeStatus')
            ->with([12], QueueManagement::MESSAGE_STATUS_ERROR);
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);
        $this->monitoringLogger->expects($this->exactly(2))->method('logError');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckMarksOrdersRowFailedWhenOrderBulkBatchQueueSticksAgain(): void
    {
        $this->mockRows([
            [
                'relationId'     => '13',
                'numberOfTrials' => '2',
                'queueName'      => 'yespo.order.bulk_batch',
                'body'           => '{"batch":5,"run_id":9}',
            ],
        ]);
        $this->serializer->method('unserialize')->willReturn(['batch' => 5, 'run_id' => 9]);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncRunId')->willReturn(9);

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ]);

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testStaleRunIsRecognisedInARealDoubleEncodedBody(): void
    {
        $this->mockRows([[
            'relationId'     => '12',
            'numberOfTrials' => '1',
            'queueName'      => 'yespo.contact.bulk_batch',
            'body'           => (string) json_encode((string) json_encode(['batch' => 12, 'run_id' => 1])),
        ]]);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncRunId')->willReturn(2);

        $this->dataSyncState->expects($this->never())->method('save');

        $this->makeRecoveryWithRealSerializer()->check();
    }

    /**
     * @return void
     */
    public function testCurrentRunIsMarkedFailedFromARealDoubleEncodedBody(): void
    {
        $this->mockRows([[
            'relationId'     => '12',
            'numberOfTrials' => '1',
            'queueName'      => 'yespo.contact.bulk_batch',
            'body'           => (string) json_encode((string) json_encode(['batch' => 12, 'run_id' => 2])),
        ]]);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncRunId')->willReturn(2);

        $this->dataSyncState->expects($this->once())->method('save');
        $this->monitoringLogger->expects($this->exactly(2))->method('logError')->willReturnCallback(
            function (string $code, string $message, string $data): void {
                if ($code === EventCode::SEND_CONTACTS_BULK_FAILED) {
                    $this->assertSame('{"batch":12}', $data);
                }
            }
        );

        $this->makeRecoveryWithRealSerializer()->check();
    }

    /**
     * @return StuckMessageRecovery
     */
    private function makeRecoveryWithRealSerializer(): StuckMessageRecovery
    {
        return new StuckMessageRecovery(
            $this->resourceConnection,
            $this->queueManagement,
            $this->consumerConfig,
            new \Magento\Framework\Serialize\Serializer\Json(),
            $this->config,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->logger
        );
    }

    /**
     * @return void
     */
    public function testCheckSkipsMarkingRowFailedWhenDataSyncDisabled(): void
    {
        $this->mockRows([
            [
                'relationId'     => '14',
                'numberOfTrials' => '1',
                'queueName'      => 'yespo.contact.bulk_batch',
                'body'           => '{"batch":1,"run_id":1}',
            ],
        ]);
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, 'run_id' => 1]);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);

        $this->queueManagement->expects($this->once())->method('changeStatus');
        $this->dataSyncState->expects($this->never())->method('save');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckSkipsMarkingRowFailedWhenRunIdIsStale(): void
    {
        $this->mockRows([
            [
                'relationId'     => '15',
                'numberOfTrials' => '1',
                'queueName'      => 'yespo.contact.bulk_batch',
                'body'           => '{"batch":1,"run_id":1}',
            ],
        ]);
        $this->serializer->method('unserialize')->willReturn(['batch' => 1, 'run_id' => 1]);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getDataSyncRunId')->willReturn(2);

        $this->dataSyncState->expects($this->never())->method('save');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckMarksRowFailedWhenBodyHasNoRunId(): void
    {
        $this->mockRows([
            [
                'relationId'     => '16',
                'numberOfTrials' => '1',
                'queueName'      => 'yespo.contact.bulk_batch',
                'body'           => '{"batch":1}',
            ],
        ]);
        $this->serializer->method('unserialize')->willReturn(['batch' => 1]);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);

        $this->dataSyncState->expects($this->once())->method('save');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckTreatsUnparsableBodyAsEmptyPayload(): void
    {
        $this->mockRows([
            [
                'relationId'     => '17',
                'numberOfTrials' => '1',
                'queueName'      => 'yespo.order.bulk_batch',
                'body'           => 'not json',
            ],
        ]);
        $this->serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('bad json'));
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);

        $this->dataSyncState->expects($this->once())->method('save');

        $this->recovery->check();
    }

    /**
     * @return void
     */
    public function testCheckHandlesMultipleRowsInOnePass(): void
    {
        $this->mockRows([
            ['relationId' => '20', 'numberOfTrials' => '0', 'queueName' => 'yespo.contact.sync', 'body' => '{}'],
            ['relationId' => '21', 'numberOfTrials' => '1', 'queueName' => 'yespo.contact.delete', 'body' => '{}'],
        ]);

        $this->queueManagement->expects($this->once())->method('pushToQueueForRetry')->with(20);
        $this->queueManagement->expects($this->once())->method('changeStatus')->with([21], QueueManagement::MESSAGE_STATUS_ERROR);

        $this->recovery->check();
    }
}
