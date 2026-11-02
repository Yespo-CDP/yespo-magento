<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Console\Command;

use Yespo\Cdp\Console\Command\SyncOrdersCommand;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Model\Order\OrderBulkSyncService;
use Magento\Framework\Console\Cli;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class SyncOrdersCommandTest extends TestCase
{
    private OrderBulkSyncService&MockObject $service;
    private CommandTester $tester;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->service = $this->createMock(OrderBulkSyncService::class);
        $this->tester  = new CommandTester(new SyncOrdersCommand($this->service));
    }

    /**
     * @return void
     */
    public function testReturnsFailureWhenNotConnected(): void
    {
        $this->service->method('run')->willReturn(['status' => 'not-connected', 'total' => 0, 'error' => null]);

        $this->assertSame(Cli::RETURN_FAILURE, $this->tester->execute([]));
        $this->assertStringContainsString('Connect the integration first.', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testReturnsSuccessWhenEmpty(): void
    {
        $this->service->method('run')->willReturn(['status' => 'empty', 'total' => 0, 'error' => null]);

        $this->assertSame(Cli::RETURN_SUCCESS, $this->tester->execute([]));
        $this->assertStringContainsString('No orders to sync.', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testReturnsFailureWithTheApiErrorMessageWhenFailed(): void
    {
        $this->service->method('run')->willReturn([
            'status' => 'failed',
            'total'  => 0,
            'error'  => new ApiException('Yespo API error: HTTP 500', true, 500),
        ]);

        $this->assertSame(Cli::RETURN_FAILURE, $this->tester->execute([]));
        $this->assertStringContainsString('Yespo API error: HTTP 500', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testFailsAndNamesThePageWhenTheRunStoppedPartway(): void
    {
        $this->service->method('run')->willReturn([
            'status'        => 'started',
            'total'         => 1000,
            'rejected'      => 0,
            'stoppedAtPage' => 2,
            'error'         => new ApiException('Yespo API error: HTTP 503', true, 503),
        ]);

        $this->assertSame(Cli::RETURN_FAILURE, $this->tester->execute([]));
        $this->assertStringContainsString('Stopped at page 2', $this->tester->getDisplay());
        $this->assertStringContainsString('HTTP 503', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testPrintsTheRejectedOrdersWhenYespoRefusedSome(): void
    {
        $this->service->method('run')->willReturn([
            'status'   => 'started',
            'total'    => 40,
            'rejected' => 2,
            'error'    => new ApiException('Yespo rejected 2 order(s): Invalid date format', false),
        ]);

        $this->assertSame(Cli::RETURN_SUCCESS, $this->tester->execute([]));
        $this->assertStringContainsString('Yespo rejected 2 order(s)', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testReturnsSuccessWithTheOrderCountWhenStarted(): void
    {
        $this->service->method('run')->willReturn(['status' => 'started', 'total' => 42, 'error' => null]);

        $this->assertSame(Cli::RETURN_SUCCESS, $this->tester->execute([]));
        $this->assertStringContainsString('Sync started (42 orders)', $this->tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testPassesBatchSizeAndFromDateThroughToTheService(): void
    {
        $this->service->expects($this->once())->method('run')->with(250, '2026-01-01')
            ->willReturn(['status' => 'started', 'total' => 1, 'error' => null]);

        $this->tester->execute(['--batch-size' => '250', '--from-date' => '2026-01-01']);
    }

    /**
     * @return void
     */
    public function testTreatsZeroBatchSizeAsUnset(): void
    {
        $this->service->expects($this->once())->method('run')->with(null, null)
            ->willReturn(['status' => 'empty', 'total' => 0, 'error' => null]);

        $this->tester->execute(['--batch-size' => '0']);
    }
}
