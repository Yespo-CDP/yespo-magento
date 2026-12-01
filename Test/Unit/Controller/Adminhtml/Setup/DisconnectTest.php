<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\Disconnect;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Setup\DisconnectService;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DisconnectTest extends TestCase
{
    private JsonFactory&MockObject $resultJsonFactory;
    private DisconnectService&MockObject $disconnectService;
    private Logger&MockObject $logger;
    private MonitoringLogger&MockObject $monitoringLogger;
    private ManagerInterface&MockObject $messageManager;
    private LockManagerInterface&MockObject $lockManager;
    private Disconnect $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->messageManager = $this->createMock(ManagerInterface::class);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getMessageManager')->willReturn($this->messageManager);

        $this->resultJsonFactory = $this->createMock(JsonFactory::class);
        $this->disconnectService = $this->createMock(DisconnectService::class);
        $this->logger            = $this->createMock(Logger::class);
        $this->monitoringLogger  = $this->createMock(MonitoringLogger::class);
        $this->lockManager       = $this->createMock(LockManagerInterface::class);

        $this->monitoringLogger->method('buildData')->willReturnCallback(
            static fn (array $context = []): string => (string) json_encode($context)
        );

        $this->controller = new Disconnect(
            $context,
            $this->resultJsonFactory,
            $this->disconnectService,
            $this->logger,
            $this->monitoringLogger,
            $this->lockManager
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

    public function testExecuteRefusesWhileDataSyncIsBeingUpdated(): void
    {
        $json = $this->makeJson();
        $this->lockManager->method('lock')->with('yespo_cdp_data_sync', 10)->willReturn(false);
        $this->lockManager->expects($this->never())->method('unlock');
        $this->disconnectService->expects($this->never())->method('reset');
        $this->messageManager->expects($this->once())->method('addErrorMessage');

        $json->expects($this->once())->method('setData')
            ->with(['success' => false, 'error' => 'Disconnect failed. Please try again later.']);

        $this->controller->execute();
    }

    public function testExecuteReleasesTheLockWhenResetThrows(): void
    {
        $this->makeJson();
        $this->lockManager->method('lock')->willReturn(true);
        $this->disconnectService->method('reset')->willThrowException(new \RuntimeException('db down'));
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_data_sync');

        $this->controller->execute();
    }

    public function testExecuteReportsSuccessWhenResetLeavesNothingBehind(): void
    {
        $json = $this->makeJson();
        $this->lockManager->method('lock')->willReturn(true);
        $this->disconnectService->method('reset')->willReturn([]);

        $this->monitoringLogger->expects($this->once())->method('logInfo')
            ->with(EventCode::DISCONNECT_SUCCESS, $this->anything());
        $this->monitoringLogger->expects($this->never())->method('logError');
        $this->messageManager->expects($this->once())->method('addWarningMessage');

        $json->expects($this->once())->method('setData')->with(['success' => true]);

        $this->controller->execute();
    }

    public function testExecuteReportsFailureWhenResetLeavesArtifacts(): void
    {
        $json = $this->makeJson();
        $this->lockManager->method('lock')->willReturn(true);
        $this->disconnectService->method('reset')->willReturn(['push-yespo-sw-5.js']);

        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(EventCode::DISCONNECT_FAILED, $this->stringContains('push-yespo-sw-5.js'), $this->anything());
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('push-yespo-sw-5.js'));
        $this->messageManager->expects($this->never())->method('addWarningMessage');
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->stringContains('Disconnect did not fully complete'));

        $json->expects($this->once())->method('setData')
            ->with($this->callback(static fn (array $d): bool => $d['success'] === false && isset($d['error'])));

        $this->controller->execute();
    }

    public function testExecuteReportsFailureWhenResetThrows(): void
    {
        $json = $this->makeJson();
        $this->lockManager->method('lock')->willReturn(true);
        $this->disconnectService->method('reset')
            ->willThrowException(new \RuntimeException('db locked'));

        $this->monitoringLogger->expects($this->never())->method('logInfo');
        $this->monitoringLogger->expects($this->once())->method('logError')
            ->with(
                EventCode::DISCONNECT_FAILED,
                $this->logicalAnd($this->stringContains('db locked'), $this->logicalNot($this->stringContains(__FILE__))),
                $this->anything()
            );
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with('Disconnect failed. Please try again later.');

        $json->expects($this->once())->method('setData')
            ->with($this->callback(static fn (array $d): bool => $d['success'] === false));

        $this->controller->execute();
    }
}
