<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Console\Command;

use Yespo\Cdp\Console\Command\SyncCustomersCommand;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Contact\BulkSyncService;
use Magento\Framework\Console\Cli;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class SyncCustomersCommandTest extends TestCase
{
    private BulkSyncService&MockObject $bulkSyncService;
    private CommandTester $tester;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->bulkSyncService = $this->createMock(BulkSyncService::class);
        $command                = new SyncCustomersCommand($this->bulkSyncService);
        $this->tester            = new CommandTester($command);
    }

    public function testExecuteReturnsFailureWhenNotConnected(): void
    {
        $this->bulkSyncService->method('run')
            ->willReturn(['status' => 'not-connected', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Cli::RETURN_FAILURE, $exitCode);
        $this->assertStringContainsString('Connect the integration first.', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testExecuteRefusesWhileDataSyncIsDisabled(): void
    {
        $this->bulkSyncService->method('run')
            ->willReturn(['status' => 'sync-disabled', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $this->assertSame(Cli::RETURN_FAILURE, $this->tester->execute([]));
        $this->assertStringContainsString('Enable Data sync', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testExecuteRefusesWhileTheAdminImportIsRunning(): void
    {
        $this->bulkSyncService->method('run')
            ->willReturn(['status' => 'import-running', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $this->assertSame(Cli::RETURN_FAILURE, $this->tester->execute([]));
        $this->assertStringContainsString('Data sync import is running in admin', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testExecuteRefusesWhileTheIntegrationIsPaused(): void
    {
        $this->bulkSyncService->method('run')
            ->willReturn(['status' => 'paused', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $this->assertSame(Cli::RETURN_FAILURE, $this->tester->execute([]));
        $this->assertStringContainsString('Data transfer is paused', $this->tester->getDisplay());
    }

    public function testExecuteReturnsSuccessWhenEmpty(): void
    {
        $this->bulkSyncService->method('run')
            ->willReturn(['status' => 'empty', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Cli::RETURN_SUCCESS, $exitCode);
        $this->assertStringContainsString('No customers to sync.', $this->tester->getDisplay());
    }

    public function testExecuteReturnsSuccessWhenStarted(): void
    {
        $this->bulkSyncService->method('run')
            ->willReturn(['status' => 'started', 'sessionId' => 'sess-1', 'total' => 42, 'error' => null]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Cli::RETURN_SUCCESS, $exitCode);
        $this->assertStringContainsString('Sent 42 customers to Yespo (last import session sess-1)', $this->tester->getDisplay());
        $this->assertStringNotContainsString('stats table', $this->tester->getDisplay());
    }

    public function testExecuteFailsAndNamesThePageWhenTheRunStoppedPartway(): void
    {
        $this->bulkSyncService->method('run')->willReturn([
            'status'        => 'started',
            'sessionId'     => 'sess-1',
            'total'         => 2000,
            'stoppedAtPage' => 2,
            'error'         => new ApiException('Yespo API error: HTTP 503', true, 503),
        ]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Cli::RETURN_FAILURE, $exitCode);
        $this->assertStringContainsString('sess-1', $this->tester->getDisplay());
        $this->assertStringContainsString('Stopped at page 2', $this->tester->getDisplay());
        $this->assertStringContainsString('HTTP 503', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testExecuteReportsTheContactsYespoRejected(): void
    {
        $this->bulkSyncService->method('run')->willReturn([
            'status'        => 'started',
            'sessionId'     => 'sess-1',
            'total'         => 5101,
            'rejected'      => 1,
            'stoppedAtPage' => null,
            'error'         => new ApiException('Yespo rejected 1 contact(s): First name must not contain numbers', false),
        ]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Cli::RETURN_SUCCESS, $exitCode);
        $this->assertStringContainsString('5101', $this->tester->getDisplay());
        $this->assertStringContainsString('Yespo rejected 1 customer(s) and did not import them', $this->tester->getDisplay());
        $this->assertStringContainsString('First name must not contain numbers', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testExecuteSaysNothingAboutRejectionsWhenThereWereNone(): void
    {
        $this->bulkSyncService->method('run')->willReturn([
            'status' => 'started', 'sessionId' => 'sess-1', 'total' => 3, 'rejected' => 0, 'stoppedAtPage' => null, 'error' => null,
        ]);

        $this->tester->execute([]);

        $this->assertStringNotContainsString('rejected', $this->tester->getDisplay());
    }

    public function testExecuteReturnsFailureWithErrorMessageWhenFailed(): void
    {
        $this->bulkSyncService->method('run')->willReturn([
            'status'    => 'failed',
            'sessionId' => null,
            'total'     => 0,
            'error'     => new ApiException('Server error', true, 500),
        ]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Cli::RETURN_FAILURE, $exitCode);
        $this->assertStringContainsString('Server error', $this->tester->getDisplay());
    }

    public function testExecuteReturnsFailureWithFallbackMessageWhenFailedErrorIsNull(): void
    {
        $this->bulkSyncService->method('run')
            ->willReturn(['status' => 'failed', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Cli::RETURN_FAILURE, $exitCode);
        $this->assertStringContainsString('The contact sync could not be started.', $this->tester->getDisplay());
    }

    public function testExecutePassesPositiveBatchSizeOptionAsOverride(): void
    {
        $this->bulkSyncService->expects($this->once())->method('run')->with(500)
            ->willReturn(['status' => 'empty', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $this->tester->execute(['--batch-size' => '500']);
    }

    public function testExecutePassesNullWhenBatchSizeOptionOmitted(): void
    {
        $this->bulkSyncService->expects($this->once())->method('run')->with(null)
            ->willReturn(['status' => 'empty', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $this->tester->execute([]);
    }

    public function testExecutePassesNullWhenBatchSizeOptionIsNotPositive(): void
    {
        $this->bulkSyncService->expects($this->once())->method('run')->with(null)
            ->willReturn(['status' => 'empty', 'sessionId' => null, 'total' => 0, 'error' => null]);

        $this->tester->execute(['--batch-size' => '0']);
    }
}
