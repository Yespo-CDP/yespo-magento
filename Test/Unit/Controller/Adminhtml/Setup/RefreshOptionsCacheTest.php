<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Controller\Adminhtml\Setup;

use Yespo\Cdp\Controller\Adminhtml\Setup\RefreshOptionsCache;
use Yespo\Cdp\Model\Config\Source\Groups;
use Yespo\Cdp\Model\Contact\CustomFieldRegistry;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RefreshOptionsCacheTest extends TestCase
{
    private JsonFactory&MockObject $resultJsonFactory;
    private TypeListInterface&MockObject $cacheTypeList;
    private CustomFieldRegistry&MockObject $customFieldRegistry;
    private Groups&MockObject $groupsSource;
    private RefreshOptionsCache $controller;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();

        $this->resultJsonFactory   = $this->createMock(JsonFactory::class);
        $this->cacheTypeList       = $this->createMock(TypeListInterface::class);
        $this->customFieldRegistry = $this->createMock(CustomFieldRegistry::class);
        $this->groupsSource        = $this->createMock(Groups::class);

        $this->controller = new RefreshOptionsCache(
            $context,
            $this->resultJsonFactory,
            $this->cacheTypeList,
            $this->customFieldRegistry,
            $this->groupsSource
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

    public function testExecuteCleansConfigCacheAndReturnsFreshCounts(): void
    {
        $json = $this->makeJson();
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
        $this->customFieldRegistry->method('getFields')->willReturn([
            ['id' => 1, 'name' => 'Field A', 'type' => 'textfield'],
            ['id' => 2, 'name' => 'Field B', 'type' => 'number'],
        ]);
        $this->groupsSource->method('toOptionArray')->willReturn([
            ['value' => 'VIP', 'label' => 'VIP (1)'],
        ]);

        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'groupsCount' => 1, 'fieldsCount' => 2]);

        $this->controller->execute();
    }

    public function testExecuteReportsZeroCountsWhenNothingIsLoaded(): void
    {
        $json = $this->makeJson();
        $this->customFieldRegistry->method('getFields')->willReturn([]);
        $this->groupsSource->method('toOptionArray')->willReturn([]);

        $json->expects($this->once())->method('setData')
            ->with(['success' => true, 'groupsCount' => 0, 'fieldsCount' => 0]);

        $this->controller->execute();
    }
}
