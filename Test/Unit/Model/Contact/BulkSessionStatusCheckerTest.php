<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\BulkSessionStatusChecker;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BulkSessionStatusCheckerTest extends TestCase
{
    private BulkSessionTracker&MockObject $bulkSessionTracker;
    private ApiClient&MockObject $apiClient;
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private MonitoringLogger&MockObject $monitoringLogger;
    private Logger&MockObject $logger;
    private BulkSessionStatusChecker $checker;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->bulkSessionTracker = $this->createMock(BulkSessionTracker::class);
        $this->apiClient          = $this->createMock(ApiClient::class);
        $this->config              = $this->createMock(Config::class);
        $this->dataSyncState       = $this->createMock(DataSyncState::class);
        $this->monitoringLogger    = $this->createMock(MonitoringLogger::class);
        $this->logger              = $this->createMock(Logger::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->config->method('isContactsAllBatchesDispatched')->willReturn(false);

        $this->checker = new BulkSessionStatusChecker(
            $this->bulkSessionTracker,
            $this->apiClient,
            $this->config,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->logger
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

        $this->dataSyncState->expects($this->once())->method('saveProgress')->with([
            'contacts_success' => '490',
            'contacts_failed'  => '30',
        ]);
        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(1);
        $this->logger->expects($this->once())->method('info')
            ->with($this->stringContains('batch #2'));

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

        $this->dataSyncState->expects($this->once())->method('saveProgress')->with([
            'contacts_success' => '10',
            'contacts_failed'  => '40',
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

    public function testRunFailsBatchAndDeletesSessionOnHttp404FromImportStatus(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 8, 'count' => 100],
        ]);
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException('Cannot find import session status', false, 404));
        $this->config->method('getContactsFailed')->willReturn(0);

        $this->dataSyncState->expects($this->once())->method('saveProgress')->with([
            'contacts_failed' => '100',
        ]);
        $this->bulkSessionTracker->expects($this->once())->method('delete')->with(1);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('batch #8'));
        $this->logger->expects($this->never())->method('error');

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

        $this->dataSyncState->expects($this->once())->method('saveProgress')->with([
            'contacts_failed' => '510',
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
        $this->config->method('getContactsErrorType')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);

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
        $this->config->method('getContactsErrorType')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logError');

        $this->checker->run();
    }

    public function testRunMarksImportCompleteWhenDispatchDoneAndNoSessionsPending(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isContactsAllBatchesDispatched')->willReturn(true);
        $this->config->method('getContactsRowState')->willReturn(Config::DATA_SYNC_STATE_LOADING);
        $this->config->method('getContactsTotal')->willReturn(1000);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);
        $this->checker = new BulkSessionStatusChecker(
            $this->bulkSessionTracker,
            $this->apiClient,
            $this->config,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->logger
        );

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'contacts_row_state'       => Config::DATA_SYNC_STATE_SUCCESS,
            'data_sync_state'          => Config::DATA_SYNC_STATE_SUCCESS,
            'contacts_import_complete' => '1',
        ]);
        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::SEND_CONTACTS_BULK_SUCCESS, $this->anything());

        $this->checker->run();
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
        $this->config->method('isContactsImportComplete')->willReturn(true);
        $this->checker = new BulkSessionStatusChecker(
            $this->bulkSessionTracker,
            $this->apiClient,
            $this->config,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->logger
        );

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
        $this->config->method('getContactsRowState')->willReturn(Config::DATA_SYNC_STATE_ERROR);
        $this->bulkSessionTracker->method('countPending')->willReturn(0);
        $this->checker = new BulkSessionStatusChecker(
            $this->bulkSessionTracker,
            $this->apiClient,
            $this->config,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->logger
        );

        $this->dataSyncState->expects($this->never())->method('save');
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $this->checker->run();
    }

    public function testRunSkipsCliBulkSyncCheckWhenNoBulkSyncEverRan(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatus')->willReturn('');

        $this->apiClient->expects($this->never())->method('getImportSessionStatus');
        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }

    public function testRunSkipsCliBulkSyncCheckWhenLastRunAlreadyResolved(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatus')->willReturn(Config::BULK_SYNC_STATUS_COMPLETED);

        $this->apiClient->expects($this->never())->method('getImportSessionStatus');
        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }

    public function testRunMarksCliBulkSyncCompletedWhenYespoSessionFinished(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatus')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionId')->willReturn('cli-sess-1');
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
        $this->config->method('getLastBulkStatus')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionId')->willReturn('cli-sess-2');
        $this->apiClient->method('getImportSessionStatus')->willReturn($this->makeStatus('ERROR', 50, 10));

        $this->dataSyncState->expects($this->once())->method('save')
            ->with(['last_bulk_status' => Config::BULK_SYNC_STATUS_FAILED]);

        $this->checker->run();
    }

    public function testRunLeavesCliBulkSyncRunningWhenYespoSessionNotYetResolved(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatus')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionId')->willReturn('cli-sess-3');
        $this->apiClient->method('getImportSessionStatus')->willReturn($this->makeStatus('PROCESSING', 100, 0));

        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }

    public function testRunMarksCliBulkSyncFailedOnHttp404FromImportStatus(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatus')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionId')->willReturn('cli-sess-4');
        $this->apiClient->method('getImportSessionStatus')
            ->willThrowException(new ApiException('Cannot find import session status', false, 404));

        $this->dataSyncState->expects($this->once())->method('save')
            ->with(['last_bulk_status' => Config::BULK_SYNC_STATUS_FAILED]);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('cli-sess-4'));

        $this->checker->run();
    }

    public function testRunLogsErrorAndLeavesCliBulkSyncRunningOnTransientApiException(): void
    {
        $this->bulkSessionTracker->method('getPending')->willReturn([]);
        $this->config->method('getLastBulkStatus')->willReturn(Config::BULK_SYNC_STATUS_RUNNING);
        $this->config->method('getLastBulkSessionId')->willReturn('cli-sess-5');
        $this->apiClient->method('getImportSessionStatus')->willThrowException(new ApiException('Yespo unavailable'));

        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('cli-sess-5'));
        $this->dataSyncState->expects($this->never())->method('save');

        $this->checker->run();
    }
}
