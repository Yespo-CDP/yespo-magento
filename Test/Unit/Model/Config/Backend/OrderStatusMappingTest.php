<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Backend;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Backend\OrderStatusMapping;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderStatusMappingTest extends TestCase
{
    private Config&MockObject $yespoConfig;

    private const STORED = '{"pending":{"magento_status":"pending","yespo_status":"INITIALIZED"}}';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->yespoConfig = $this->createMock(Config::class);
    }

    /**
     * @return OrderStatusMapping&MockObject
     */
    private function makeModel(): OrderStatusMapping&MockObject
    {
        $model = $this->getMockBuilder(OrderStatusMapping::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOldValue'])
            ->getMock();
        $model->method('getOldValue')->willReturn(self::STORED);

        $prop = new \ReflectionProperty(OrderStatusMapping::class, 'yespoConfig');
        $prop->setValue($model, $this->yespoConfig);

        return $model;
    }

    /**
     * @return void
     */
    public function testSubmittedGridIsDiscardedWhileDataSyncIsEnabled(): void
    {
        $this->yespoConfig->method('isDataSyncEnabled')->willReturn(true);
        $this->yespoConfig->method('wasDataSyncEverStarted')->willReturn(false);

        $model = $this->makeModel();
        $model->setData('value',['x' => ['magento_status' => 'processing', 'yespo_status' => 'DELIVERED']]);

        $this->assertSame($model, $model->beforeSave());
        $this->assertSame(self::STORED, $model->getValue());
    }

    /**
     * @return void
     */
    public function testSubmittedGridIsDiscardedAfterSyncStoppedWhenItRanBefore(): void
    {
        $this->yespoConfig->method('isDataSyncEnabled')->willReturn(false);
        $this->yespoConfig->method('wasDataSyncEverStarted')->willReturn(true);

        $model = $this->makeModel();
        $model->setData('value',['__empty' => '', 'x' => ['magento_status' => 'complete', 'yespo_status' => 'CANCELLED']]);

        $model->beforeSave();

        $this->assertSame(self::STORED, $model->getValue());
    }

    /**
     * @return void
     */
    public function testSubmittedGridIsSavedAsJsonBeforeTheFirstSync(): void
    {
        $this->yespoConfig->method('isDataSyncEnabled')->willReturn(false);
        $this->yespoConfig->method('wasDataSyncEverStarted')->willReturn(false);

        /** @var OrderStatusMapping $model */
        $model = (new ObjectManager($this))->getObject(OrderStatusMapping::class, [
            'yespoConfig' => $this->yespoConfig,
            'serializer'  => new Json(),
        ]);
        $model->setData('value', [
            '__empty' => '',
            'row_1'   => ['magento_status' => 'complete', 'yespo_status' => 'DELIVERED'],
        ]);

        $model->beforeSave();

        $this->assertSame(
            '{"row_1":{"magento_status":"complete","yespo_status":"DELIVERED"}}',
            $model->getValue()
        );
    }
}
