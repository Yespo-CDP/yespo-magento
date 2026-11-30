<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\DataSyncStatus;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DataSyncStatusTest extends TestCase
{
    private JsonFactory&MockObject $resultJsonFactory;
    private DataSyncState&MockObject $dataSyncState;
    private DataSyncStatus $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getSession')->willReturn($this->createMock(Session::class));

        $this->resultJsonFactory = $this->createMock(JsonFactory::class);
        $this->dataSyncState     = $this->createMock(DataSyncState::class);

        $this->controller = new DataSyncStatus($context, $this->resultJsonFactory, $this->dataSyncState);
    }

    public function testExecuteReturnsSuccessWithSnapshot(): void
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($json);

        $this->dataSyncState->method('getLiveSnapshot')->willReturn([
            'dataSyncEnabled' => true,
            'sectionState'    => 'loading',
            'total'           => 100,
        ]);

        $json->expects($this->once())->method('setData')->with([
            'success'         => true,
            'dataSyncEnabled' => true,
            'sectionState'    => 'loading',
            'total'           => 100,
        ]);

        $this->controller->execute();
    }
}
