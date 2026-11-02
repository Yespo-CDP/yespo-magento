<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\DisableDataSync;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DisableDataSyncTest extends TestCase
{
    private JsonFactory&MockObject $resultJsonFactory;
    private DataSyncState&MockObject $dataSyncState;
    private MonitoringLogger&MockObject $monitoringLogger;
    private LockManagerInterface&MockObject $lockManager;
    private DisableDataSync $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));
        $context->method('getMessageManager')->willReturn($this->createMock(ManagerInterface::class));

        $this->resultJsonFactory = $this->createMock(JsonFactory::class);
        $this->dataSyncState     = $this->createMock(DataSyncState::class);
        $this->monitoringLogger  = $this->createMock(MonitoringLogger::class);
        $this->lockManager       = $this->createMock(LockManagerInterface::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );
        $this->lockManager->method('lock')->willReturn(true);

        $this->controller = new DisableDataSync(
            $context,
            $this->resultJsonFactory,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->lockManager
        );
    }

    public function testExecuteDisablesSyncBumpsRunIdAndReturnsSnapshot(): void
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);

        $this->dataSyncState->expects($this->once())->method('save')->with(['data_sync_enabled' => false]);
        $this->dataSyncState->expects($this->once())->method('startNewRun')->willReturn(4);
        $this->dataSyncState->method('getSnapshot')->willReturn(['dataSyncEnabled' => false, 'sectionState' => 'error']);
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_data_sync');

        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::DATA_SYNC_DISABLED, $this->anything());
        $this->monitoringLogger->expects($this->never())->method('logError');

        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'dataSyncEnabled' => false, 'sectionState' => 'error']);

        $this->controller->execute();
    }

    public function testExecuteReturnsErrorWhenAnotherRequestHoldsTheLock(): void
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);

        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));
        $this->controller = new DisableDataSync(
            $context,
            $this->resultJsonFactory,
            $this->dataSyncState,
            $this->monitoringLogger,
            $this->lockManager
        );

        $this->dataSyncState->expects($this->never())->method('save');
        $this->dataSyncState->expects($this->never())->method('startNewRun');

        $json->expects($this->once())->method('setData')->with([
            'success' => false,
            'error'   => 'Data sync is already being updated. Please refresh the page in a moment.',
        ]);

        $this->controller->execute();
    }

    public function testExecuteLogsDataSyncFailedAndReturnsErrorWhenSaveThrows(): void
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);

        $this->dataSyncState->method('save')->willThrowException(new \RuntimeException('DB gone'));

        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::DATA_SYNC_FAILED, $this->stringContains('DB gone'), $this->anything());
        $this->monitoringLogger->expects($this->never())->method('logInfo');

        $json->expects($this->once())->method('setData')
            ->with([
                'success' => false,
                'error'   => 'Could not disable Data sync. Please try again.',
            ]);

        $this->controller->execute();
    }
}
