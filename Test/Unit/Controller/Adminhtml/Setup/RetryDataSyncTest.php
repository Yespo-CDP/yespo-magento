<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\RetryDataSync;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncResumer;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Publisher;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RetryDataSyncTest extends TestCase
{
    private JsonFactory&MockObject $resultJsonFactory;
    private Config&MockObject $config;
    private DataSyncState&MockObject $dataSyncState;
    private Publisher&MockObject $publisher;
    private LockManagerInterface&MockObject $lockManager;
    private RetryDataSync $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));

        $this->resultJsonFactory = $this->createMock(JsonFactory::class);
        $this->config             = $this->createMock(Config::class);
        $this->dataSyncState      = $this->createMock(DataSyncState::class);
        $this->publisher          = $this->createMock(Publisher::class);
        $this->lockManager        = $this->createMock(LockManagerInterface::class);

        $this->lockManager->method('lock')->willReturn(true);
        $this->dataSyncState->method('startNewRun')->willReturn(5);

        $this->controller = new RetryDataSync(
            $context,
            $this->resultJsonFactory,
            $this->config,
            $this->dataSyncState,
            new DataSyncResumer($this->config, $this->dataSyncState, $this->publisher, $this->lockManager),
            $this->lockManager,
            $this->createMock(MonitoringLogger::class)
        );
    }

    /**
     * @return Json&MockObject
     */
    private function makeJson(): Json&MockObject
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);
        return $json;
    }

    public function testExecuteReturnsErrorWhenDataSyncDisabled(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Data sync is disabled.']);

        $this->controller->execute();
    }

    public function testExecuteReturnsErrorWhenErrorTypeIsInvalidKey(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Invalid API key. Disable integration and try again using a valid API key with Full access permissions. The configuration will restart, but any data already transferred will not be lost.']);

        $this->controller->execute();
    }

    public function testExecuteReturnsErrorWhenOrdersErrorTypeIsInvalidKey(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);
        $this->config->method('getOrdersErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_INVALID_KEY);
        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Invalid API key. Disable integration and try again using a valid API key with Full access permissions. The configuration will restart, but any data already transferred will not be lost.']);

        $this->controller->execute();
    }

    public function testExecuteRetriesTheOrdersRowWhenOrdersAreInError(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);
        $this->config->method('getOrdersErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_BATCH);
        $this->config->method('getOrdersNextBatch')->willReturn(12);
        $this->dataSyncState->method('getSnapshot')->willReturn(['sectionState' => 'loading']);

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'data_sync_state'   => Config::DATA_SYNC_STATE_LOADING,
            'orders_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'orders_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.order.bulk_batch', ['batch' => 12, 'run_id' => 5]);

        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'sectionState' => 'loading']);

        $this->controller->execute();
    }

    public function testExecuteResumesAtCurrentNextBatch(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_BATCH);
        $this->config->method('getContactsNextBatch')->willReturn(7);
        $this->dataSyncState->method('getSnapshot')->willReturn(['sectionState' => 'loading']);

        $this->dataSyncState->expects($this->once())->method('save')->with([
            'data_sync_state'     => Config::DATA_SYNC_STATE_LOADING,
            'contacts_row_state'  => Config::DATA_SYNC_STATE_LOADING,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_NONE,
        ]);
        $this->dataSyncState->expects($this->once())->method('startNewRun')->willReturn(5);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.contact.bulk_batch', ['batch' => 7, 'run_id' => 5]);
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_data_sync');

        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'sectionState' => 'loading']);

        $this->controller->execute();
    }

    /**
     * @return void
     */
    public function testExecuteChangesNothingWhenNoRowIsInError(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);
        $this->config->method('getOrdersErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_NONE);
        $this->dataSyncState->method('getSnapshot')->willReturn(['sectionState' => 'loading']);

        $this->dataSyncState->expects($this->never())->method('save');
        $this->dataSyncState->expects($this->never())->method('startNewRun');
        $this->publisher->expects($this->never())->method('publish');
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_data_sync');
        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'sectionState' => 'loading']);

        $this->controller->execute();
    }

    /**
     * @return void
     */
    public function testExecutePutsTheRowBackIntoARetryableErrorWhenTheBatchCannotBeQueued(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getOrdersErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_BATCH);
        $this->config->method('getOrdersNextBatch')->willReturn(3);
        $this->dataSyncState->method('getSnapshot')->willReturn(['sectionState' => 'error']);
        $this->publisher->method('publish')->willThrowException(new \RuntimeException('Broker unavailable'));

        $this->dataSyncState->expects($this->once())->method('markRowFailed')->with('orders');
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_data_sync');
        $json->expects($this->once())->method('setData')->with([
            'sectionState' => 'error',
            'success'      => false,
            'error'        => 'Could not restart Data sync. Please try again.',
        ]);

        $this->controller->execute();
    }

    public function testExecuteReturnsErrorWhenAnotherRequestHoldsTheLock(): void
    {
        $json = $this->makeJson();
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $this->config->method('getContactsErrorTypeRaw')->willReturn(Config::CONTACTS_ERROR_TYPE_BATCH);

        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));
        $this->controller = new RetryDataSync(
            $context,
            $this->resultJsonFactory,
            $this->config,
            $this->dataSyncState,
            new DataSyncResumer($this->config, $this->dataSyncState, $this->publisher, $this->lockManager),
            $this->lockManager,
            $this->createMock(MonitoringLogger::class)
        );

        $this->dataSyncState->expects($this->never())->method('save');
        $this->publisher->expects($this->never())->method('publish');

        $json->expects($this->once())->method('setData')->with([
            'success' => false,
            'error'   => 'Data sync is already being updated. Please refresh the page in a moment.',
        ]);

        $this->controller->execute();
    }
}
