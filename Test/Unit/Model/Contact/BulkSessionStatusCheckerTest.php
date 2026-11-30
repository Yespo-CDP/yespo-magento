<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\BulkSessionStatusChecker;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BulkSessionStatusCheckerTest extends TestCase
{
    private BulkSessionTracker&MockObject $bulkSessionTracker;
    private ApiClientInterface&MockObject $apiClient;
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private Publisher&MockObject $publisher;
    private OrderCollectionFactory&MockObject $orderCollectionFactory;
    private StoreManagerInterface&MockObject $storeManager;
    private BulkSessionStatusChecker $checker;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->bulkSessionTracker    = $this->createMock(BulkSessionTracker::class);
        $this->apiClient             = $this->createMock(ApiClientInterface::class);
        $this->config                = $this->createMock(Config::class);
        $this->dataSyncState         = $this->createMock(DataSyncState::class);
        $this->monitoringLogger      = $this->createMock(MonitoringLogger::class);
        $this->logger                = $this->createMock(Logger::class);
        $this->publisher             = $this->createMock(Publisher::class);
        $this->orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $this->storeManager          = $this->createMock(StoreManagerInterface::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->config->method('isContactsAllBatchesDispatched')->willReturn(false);

        $this->checker = $this->buildChecker();
    }

    /**
     * @return BulkSessionStatusChecker
     */
    private function buildChecker(): BulkSessionStatusChecker
    {
        return new BulkSessionStatusChecker(
            $this->bulkSessionTracker,
            $this->apiClient,
            $this->config,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->logger,
            $this->publisher,
            $this->orderCollectionFactory,
            $this->storeManager
        );
    }

    /**
     * @param string $status
     * @param int $totalCount
     * @param int $mappingCount
     * @return array{status: string, totalCount: int, mapping: list<array<string, mixed>>}
     */
    private function makeStatus(string $status, int $totalCount, int $mappingCount): array
    {
        return ['status' => $status, 'totalCount' => $totalCount, 'mapping' => array_fill(0, $mappingCount, ['contactId' => 1])];
    }

    public function testRunUpdatesCountersAndDeletesSessionWhenFinished(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')->with('sess-1')
            ->willReturn($this->makeStatus('FINISHED', 100, 90));
        $this->config->method('getContactsSuccess')->willReturn(400);
        $this->config->method('getContactsFailed')->willReturn(20);

        $this->dataSyncState->expects($this->once())->method('increment')->with([
            'contacts_success' => 90,
            'contacts_failed'  => 10,
        ]);
        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(1);
        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('batch #2'));

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testASessionOfOneContactCountsOneNotTheKeysOfTheMappingObject(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 4, 'count' => 1],
        ]);
        $this->apiClient->method('getImportSessionStatus')->willReturn([
            'status'    => 'FINISHED',
            'timestamp' => '2026-10-02T14:45:24',
            'mapping'   => ['dedupeValue' => 'sim-calib-9', 'contactId' => 3618241519],
        ]);
        $this->config->method('getContactsSuccess')->willReturn(10);
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->dataSyncState->expects($this->once())->method('increment')->with([
            'contacts_success' => 1,
            'contacts_failed'  => 0,
        ]);

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testAFinishedSessionWithoutAnyMappingCountsEveryContactAsFailed(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 4, 'count' => 3],
        ]);
        $this->apiClient->method('getImportSessionStatus')->willReturn(['status' => 'FINISHED', 'timestamp' => '2026-10-02T14:45:24']);
        $this->config->method('getContactsSuccess')->willReturn(0);
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->dataSyncState->expects($this->once())->method('increment')->with([
            'contacts_success' => 0,
            'contacts_failed'  => 3,
        ]);

        $this->checker->run();
    }

    public function testRunUpdatesCountersAndDeletesSessionWhenErrorStatus(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 5, 'asyncSessionId' => 'sess-5', 'batch' => 7, 'count' => 50],
        ]);
        $this->apiClient->method('getImportSessionStatus')->willReturn($this->makeStatus('ERROR', 50, 10));
        $this->config->method('getContactsSuccess')->willReturn(0);
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->dataSyncState->expects($this->once())->method('increment')->with([
            'contacts_success' => 10,
            'contacts_failed'  => 40,
        ]);
        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(5);

        $this->checker->run();
    }

    public function testRunLeavesSessionPendingWhenStatusNotYetResolved(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')->willReturn($this->makeStatus('PROCESSING', 100, 0));

        $this->dataSyncState->expects($this->never())->method('save');
        $this->bulkSessionTracker->expects($this->never())->method('delete');

        $this->checker->run();
    }

    public function testRunLogsErrorAndLeavesSessionPendingOnApiException(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')->willThrowException(new ApiException('Yespo unavailable'));

        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('batch #2'));
        $this->dataSyncState->expects($this->never())->method('save');
        $this->bulkSessionTracker->expects($this->never())->method('delete');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testRateLimitedStatusCheckLeavesThatSessionPendingAndResolvesTheOthers(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
            ['sessionRowId' => 2, 'asyncSessionId' => 'sess-2', 'batch' => 3, 'count' => 50],
        ]);
        $this->apiClient->method('getImportSessionStatus')->willReturnCallback(
            fn (string $sessionId): array => $sessionId === 'sess-1'
                ? throw new ApiException('HTTP 429', true, 429)
                : $this->makeStatus('FINISHED', 50, 50)
        );
        $this->config->method('getContactsSuccess')->willReturn(0);
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(2);
        $this->dataSyncState->expects($this->once())->method('increment')
            ->with(['contacts_success' => 50, 'contacts_failed' => 0]);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('batch #2'));

        $this->checker->run();
    }

    public function testRunFailsBatchAndDeletesSessionOnHttp404FromImportStatus(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 8, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException('Cannot find import session status', false, 404));
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->dataSyncState->expects($this->once())->method('increment')->with([
            'contacts_failed' => 100,
        ]);
        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(1);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('batch #8'));
        $this->logger->expects($this->never())->method('error');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testRunFailsBatchAndDeletesSessionOnHttp400WrongSessionId(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 8, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException("Yespo API error: HTTP 400 - Wrong sessionId 'sess-1'", false, 400));
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->dataSyncState->expects($this->once())->method('increment')->with(['contacts_failed' => 100]);
        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(1);
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('HTTP 400'));
        $this->logger->expects($this->never())->method('error');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testRunKeepsPollingASessionOnATransientServerError(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 8, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')->willThrowException(new ApiException('Bad gateway', true, 502));

        $this->dataSyncState->expects($this->never())->method('increment');
        $this->bulkSessionTracker->expects($this->never())->method('delete');

        $this->checker->run();
    }

    public function testRunPrunesStaleSessionsAndCountsThemFailed(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getBulkSessionTtlHours')->willReturn(48);
        $this->config->method('getContactsFailed')->willReturn(10);
        $this->bulkSessionTracker->expects($this->once())->method('getStale')->with(172800)->willReturn([
            ['sessionRowId' => 9, 'asyncSessionId' => 'sess-9', 'batch' => 9, 'count' => 500],
        ]);

        $this->dataSyncState->expects($this->once())->method('increment')->with([
            'contacts_failed' => 500,
        ]);
        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(9);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->logicalAnd($this->stringContains('batch #9'), $this->stringContains('48h')));

        $this->checker->run();
    }

    public function testRunSetsInvalidKeyErrorStateOnHttp401FromImportStatus(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);

        $this->logger->expects($this->once())->method('error')->with($this->stringContains('batch #2'));
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::SEND_CONTACTS_BULK_FAILED, 'Unauthorized', $this->anything());
        $this->bulkSessionTracker->expects($this->never())->method('delete');

        $this->checker->run();
    }

    public function testRunDoesNotReLogWhenAlreadyInInvalidKeyErrorState(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException('Unauthorized', false, 401));
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->checker->run();
    }

    public function testRunLeavesOrdersInARecoverableErrorWhenTheFirstOrderBatchCannotBeQueued(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isContactsAllBatchesDispatched')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsRowStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(false);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(null);
        $this->config->method('getOrdersNextBatch')->willReturn(1);
        $this->config->method('getDataSyncRunId')->willReturn(3);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);
        $this->checker = $this->buildChecker();

        $this->publisher->method('publish')->willThrowException(new \RuntimeException('Broker unavailable'));

        $saves = [];
        $this->dataSyncState->method('save')->willReturnCallback(
            function (array $values) use (&$saves): void {
                $saves[] = $values;
            }
        );
        $this->monitoringLogger->expects($this->once())->method('logError')->with(
            EventCode::SEND_ORDERS_BULK_FAILED,
            $this->stringContains('Broker unavailable'),
            $this->anything()
        );
        $this->monitoringLogger->expects($this->once())->method('logInfo')->with(EventCode::SEND_CONTACTS_BULK_SUCCESS);

        $this->checker->run();

        $this->assertSame([
            'orders_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'   => Config::DATA_SYNC_STATE_ERROR,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
        ], end($saves));
    }

    public function testRunMarksContactsCompleteAndStartsOrderImportWhenDispatchDoneAndNoSessionsPending(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isContactsAllBatchesDispatched')->willReturn(true);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsRowStateRaw')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('getContactsTotalRaw')->willReturn(1000);
        $this->config->method('isOrdersImportCompleteRaw')->willReturn(false);
        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('getOrdersNextBatch')->willReturn(1);
        $this->config->method('getDataSyncRunId')->willReturn(3);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);

        $website = $this->getMockBuilder(Website::class)->disableOriginalConstructor()->getMock();
        $website->method('getStoreIds')->willReturn([1]);
        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);
        $orderCollection = $this->createMock(OrderCollection::class);
        $orderCollection->method('addFieldToFilter')->willReturnSelf();
        $orderCollection->method('getSize')->willReturn(25);
        $this->orderCollectionFactory->method('create')->willReturn($orderCollection);

        $this->checker = $this->buildChecker();

        $saves = [];
        $this->dataSyncState->expects($this->exactly(2))->method('save')->willReturnCallback(
            function (array $values) use (&$saves): void {
                $saves[] = $values;
            }
        );
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.bulk_batch', ['batch' => 1, 'run_id' => 3]);

        $loggedInfoCodes = [];
        $this->monitoringLogger->expects($this->exactly(2))->method('logInfo')->willReturnCallback(
            function (string $eventCode) use (&$loggedInfoCodes): void {
                $loggedInfoCodes[] = $eventCode;
            }
        );

        $this->checker->run();

        $this->assertSame([EventCode::SEND_CONTACTS_BULK_SUCCESS, EventCode::SEND_ORDERS_BULK_STARTED], $loggedInfoCodes);
        $this->assertSame([
            'contacts_row_state'       => Config::DATA_SYNC_STATE_SUCCESS,
            'contacts_import_complete' => '1',
        ], $saves[0]);
        $this->assertSame([
            'orders_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'orders_total'      => 25,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ], $saves[1]);
    }

    public function testRunDoesNotMarkCompleteWhenSessionsStillPending(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('isContactsAllBatchesDispatched')->willReturn(true);
        $this->bulkSessionTracker->method('countPending')->willReturn(3);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testRunDoesNotMarkCompleteOrStartOrdersWhileDataSyncIsDisabled(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('isContactsAllBatchesDispatched')->willReturn(true);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testRunDoesNotMarkCompleteOrStartOrdersWhileTheIntegrationIsPaused(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('isContactsAllBatchesDispatched')->willReturn(true);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('isPausedRaw')->willReturn(true);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $this->checker->run();
    }

    public function testRunDoesNotMarkCompleteWhenDispatchNotFinished(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->checker->run();
    }

    public function testRunDoesNotReLogWhenAlreadyMarkedComplete(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isContactsImportCompleteRaw')->willReturn(true);
        $this->checker = $this->buildChecker();

        $this->config->expects($this->never())->method('isContactsAllBatchesDispatched');
        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->checker->run();
    }

    public function testRunDoesNotOverwriteExistingErrorState(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isContactsAllBatchesDispatched')->willReturn(true);
        $this->config->method('getContactsRowStateRaw')->willReturn(Config::DATA_SYNC_STATE_ERROR);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);
        $this->checker = $this->buildChecker();

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->checker->run();
    }

    public function testRunSkipsCliBulkSyncCheckWhenNoBulkSyncEverRan(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn('');

        $this->apiClient->expects($this->never())->method('getImportSessionStatus');
        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }

    public function testRunSkipsCliBulkSyncCheckWhenLastRunAlreadyResolved(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_COMPLETED);

        $this->apiClient->expects($this->never())->method('getImportSessionStatus');
        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }

    public function testRunMarksCliBulkSyncCompletedWhenYespoSessionFinished(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionIdRaw')->willReturn('cli-sess-1');
        $this->apiClient->method('getImportSessionStatus')->with('cli-sess-1')
            ->willReturn($this->makeStatus('FINISHED', 100, 90));

        $this->dataSyncState->expects($this->once())->method('save')
            ->with(['last_bulk_status' => Config::BULK_SYNC_STATUS_COMPLETED]);
        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('cli-sess-1'));

        $this->checker->run();
    }

    public function testRunMarksCliBulkSyncFailedWhenYespoSessionErrored(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionIdRaw')->willReturn('cli-sess-2');
        $this->apiClient->method('getImportSessionStatus')->willReturn($this->makeStatus('ERROR', 50, 10));

        $this->dataSyncState->expects($this->once())->method('save')
            ->with(['last_bulk_status' => Config::BULK_SYNC_STATUS_FAILED]);

        $this->checker->run();
    }

    public function testRunLeavesCliBulkSyncRunningWhenYespoSessionNotYetResolved(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionIdRaw')->willReturn('cli-sess-3');
        $this->apiClient->method('getImportSessionStatus')->willReturn($this->makeStatus('PROCESSING', 100, 0));

        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }

    public function testRunMarksCliBulkSyncFailedOnHttp404FromImportStatus(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionIdRaw')->willReturn('cli-sess-4');
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException('Cannot find import session status', false, 404));

        $this->dataSyncState->expects($this->once())->method('save')
            ->with(['last_bulk_status' => Config::BULK_SYNC_STATUS_FAILED]);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('cli-sess-4'));

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testRunMarksCliBulkSyncFailedOnHttp400WrongSessionId(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionIdRaw')->willReturn('cli-sess-4');
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException("Wrong sessionId 'cli-sess-4'", false, 400));

        $this->dataSyncState->expects($this->once())->method('save')
            ->with(['last_bulk_status' => Config::BULK_SYNC_STATUS_FAILED]);

        $this->checker->run();
    }

    public function testRunLogsErrorAndLeavesCliBulkSyncRunningOnTransientApiException(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionIdRaw')->willReturn('cli-sess-5');
        $this->apiClient->method('getImportSessionStatus')->willThrowException(new ApiException('Yespo unavailable'));

        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('cli-sess-5'));
        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testNothingIsPolledWhilePausedByConnectionFailures(): void
    {
        $this->config->method('isPausedRaw')->willReturn(true);

        $this->bulkSessionTracker->expects($this->never())->method('getPending');
        $this->apiClient->expects($this->never())->method('getImportSessionStatus');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testNothingIsPolledWithAnInvalidKey(): void
    {
        $this->config->method('isEnabledRaw')->willReturn(false);
        $this->config->method('getDisabledReasonRaw')->willReturn(Config::DISABLED_REASON_INVALID_KEY);
        $this->config->method('isPausedRaw')->willReturn(true);
        $this->config->method('getLastBulkStatusRaw')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);

        $this->bulkSessionTracker->expects($this->never())->method('getPending');
        $this->apiClient->expects($this->never())->method('getImportSessionStatus');

        $this->checker->run();
    }

    /**
     * @return void
     */
    public function testStopsPollingTheRestOnceASessionCheckDisablesTheIntegration(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
            ['sessionRowId' => 2, 'asyncSessionId' => 'sess-2', 'batch' => 3, 'count' => 50],
        ]);
        $this->config->method('isPausedRaw')->willReturnOnConsecutiveCalls(false, true);
        $this->apiClient->expects($this->once())->method('getImportSessionStatus')
            ->willThrowException(new ApiException('Unauthorized', false, 401));

        $this->checker->run();
    }
}
