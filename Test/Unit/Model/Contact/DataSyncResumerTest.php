<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncResumer;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DataSyncResumerTest extends TestCase
{
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private Publisher&MockObject $publisher;
    private LockManagerInterface&MockObject $lockManager;
    private DataSyncResumer $resumer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config        = $this->createMock(Config::class);
        $this->dataSyncState = $this->createMock(DataSyncState::class);
        $this->publisher     = $this->createMock(Publisher::class);
        $this->lockManager   = $this->createMock(LockManagerInterface::class);

        $this->config->method('getContactsNextBatch')->willReturn(4);
        $this->config->method('getOrdersNextBatch')->willReturn(9);
        $this->dataSyncState->method('startNewRun')->willReturn(7);

        $this->resumer = new DataSyncResumer($this->config, $this->dataSyncState, $this->publisher, $this->lockManager);
    }

    /**
     * @param string $contactsError
     * @param string $ordersError
     * @param bool $dataSyncEnabled
     * @return void
     */
    private function givenState(string $contactsError, string $ordersError, bool $dataSyncEnabled = true): void
    {
        $this->config->method('isDataSyncEnabledRaw')->willReturn($dataSyncEnabled);
        $this->config->method('getContactsErrorTypeRaw')->willReturn($contactsError);
        $this->config->method('getOrdersErrorTypeRaw')->willReturn($ordersError);
    }

    /**
     * @return void
     */
    public function testResumeRowRestartsContactsFromTheUnfinishedBatchUnderANewRun(): void
    {
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'data_sync_state'     => Config::DATA_SYNC_STATE_LOADING,
            'contacts_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 4, 'run_id' => 7]);

        $this->resumer->resumeRow('contacts');
    }

    /**
     * @return void
     */
    public function testResumeRowRestartsOrders(): void
    {
        $this->dataSyncState->expects($this->once())->method('save')->with([
            'data_sync_state'   => Config::DATA_SYNC_STATE_LOADING,
            'orders_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.bulk_batch', ['batch' => 9, 'run_id' => 7]);

        $this->resumer->resumeRow('orders');
    }

    /**
     * @return void
     */
    public function testResumesTheContactsRowStoppedByTheInvalidKey(): void
    {
        $this->givenState(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, Config::CONTACTS_ERROR_TYPE_NONE);
        $this->lockManager->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 4, 'run_id' => 7]);

        $this->assertSame('contacts', $this->resumer->resumeAfterInvalidKey());
    }

    /**
     * @return void
     */
    public function testResumesTheOrdersRowStoppedByTheInvalidKey(): void
    {
        $this->givenState(Config::CONTACTS_ERROR_TYPE_NONE, Config::CONTACTS_ERROR_TYPE_INVALID_KEY);
        $this->lockManager->method('lock')->willReturn(true);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.bulk_batch', ['batch' => 9, 'run_id' => 7]);

        $this->assertSame('orders', $this->resumer->resumeAfterInvalidKey());
    }

    /**
     * @return void
     */
    public function testLeavesOtherErrorsForTryAgain(): void
    {
        $this->givenState(Config::CONTACTS_ERROR_TYPE_HTTP_400, Config::CONTACTS_ERROR_TYPE_NONE);
        $this->lockManager->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $this->assertNull($this->resumer->resumeAfterInvalidKey());
    }

    /**
     * @return void
     */
    public function testDoesNothingWhileDataSyncIsDisabled(): void
    {
        $this->givenState(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, Config::CONTACTS_ERROR_TYPE_NONE, false);
        $this->lockManager->method('lock')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->assertNull($this->resumer->resumeAfterInvalidKey());
    }

    /**
     * @return void
     */
    public function testSkipsWhenTheDataSyncLockIsTaken(): void
    {
        $this->givenState(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, Config::CONTACTS_ERROR_TYPE_NONE);
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->publisher->expects($this->never())->method('publish');

        $this->assertNull($this->resumer->resumeAfterInvalidKey());
    }

    /**
     * @return void
     */
    public function testReleasesTheLockWhenPublishingFails(): void
    {
        $this->givenState(Config::CONTACTS_ERROR_TYPE_INVALID_KEY, Config::CONTACTS_ERROR_TYPE_NONE);
        $this->lockManager->method('lock')->willReturn(true);
        $this->lockManager->expects($this->once())->method('unlock');
        $this->publisher->method('publish')->willThrowException(new \RuntimeException('queue down'));

        $this->expectException(\RuntimeException::class);
        $this->resumer->resumeAfterInvalidKey();
    }
}
