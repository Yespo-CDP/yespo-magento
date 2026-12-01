<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Backend;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Backend\DataSyncLocked;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DataSyncLockedTest extends TestCase
{
    private Config&MockObject $yespoConfig;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->yespoConfig = $this->createMock(Config::class);
    }

    /**
     * @return DataSyncLocked&MockObject
     */
    private function makeModel(): DataSyncLocked&MockObject
    {
        $model = $this->getMockBuilder(DataSyncLocked::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOldValue'])
            ->getMock();
        $model->method('getOldValue')->willReturn('mobile_phone');

        $prop = new \ReflectionProperty(DataSyncLocked::class, 'yespoConfig');
        $prop->setValue($model, $this->yespoConfig);

        return $model;
    }

    /**
     * @return void
     */
    public function testAPostedValueIsReplacedByTheStoredOneWhileLocked(): void
    {
        $this->yespoConfig->method('isDataSyncLockedRaw')->willReturn(true);
        $model = $this->makeModel();
        $model->setData('value', 'telephone');

        $model->beforeSave();

        $this->assertSame('mobile_phone', $model->getValue());
    }

    /**
     * @return void
     */
    public function testUseDefaultCannotRemoveTheValueWhileLocked(): void
    {
        $this->yespoConfig->method('isDataSyncLockedRaw')->willReturn(true);
        $model = $this->makeModel();

        $this->assertSame($model, $model->delete());
    }

}
