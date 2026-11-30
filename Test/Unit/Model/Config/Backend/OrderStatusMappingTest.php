<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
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

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->yespoConfig = $this->createMock(Config::class);
    }

    /**
     * @return OrderStatusMapping
     */
    private function makeModel(): OrderStatusMapping
    {
        /** @var OrderStatusMapping $model */
        $model = (new ObjectManager($this))->getObject(OrderStatusMapping::class, [
            'yespoConfig' => $this->yespoConfig,
            'serializer'  => new Json(),
        ]);

        return $model;
    }

    /**
     * @return void
     */
    public function testMappedRowsKeepTheirSavedValueWhileLockedButNewRowsAreAccepted(): void
    {
        $this->yespoConfig->method('isDataSyncLockedRaw')->willReturn(true);
        $this->yespoConfig->method('getOrderStatusMapping')->willReturn(['pending' => 'INITIALIZED']);

        $model = $this->makeModel();
        $model->setData('value', [
            'a' => ['magento_status' => 'pending', 'yespo_status' => 'DELIVERED'],
            'b' => ['magento_status' => 'custom', 'yespo_status' => 'CANCELLED'],
        ]);

        $model->beforeSave();

        $saved = json_decode((string) $model->getValue(), true);
        $this->assertSame('INITIALIZED', $saved['pending']['yespo_status']);
        $this->assertSame('CANCELLED', $saved['custom']['yespo_status']);
    }

    /**
     * @return void
     */
    public function testDuplicatesAreDroppedAndClearedRowsAreStored(): void
    {
        $this->yespoConfig->method('isDataSyncLockedRaw')->willReturn(false);
        $model = $this->makeModel();
        $model->setData('value', [
            'a' => ['magento_status' => 'pending', 'yespo_status' => 'INITIALIZED'],
            'b' => ['magento_status' => 'pending', 'yespo_status' => 'DELIVERED'],
            'c' => ['magento_status' => 'custom', 'yespo_status' => ''],
        ]);

        $model->beforeSave();

        $this->assertSame(
            [
                'pending' => ['magento_status' => 'pending', 'yespo_status' => 'INITIALIZED'],
                'custom'  => ['magento_status' => 'custom', 'yespo_status' => ''],
            ],
            json_decode((string) $model->getValue(), true)
        );
    }

    /**
     * @return void
     */
    public function testSubmittedGridIsSavedAsJsonBeforeTheFirstSync(): void
    {
        $this->yespoConfig->method('isDataSyncLockedRaw')->willReturn(false);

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
            '{"complete":{"magento_status":"complete","yespo_status":"DELIVERED"}}',
            $model->getValue()
        );
    }

    /**
     * @return void
     */
    public function testUseDefaultCannotRemoveTheMappingWhileLocked(): void
    {
        $this->yespoConfig->method('isDataSyncLockedRaw')->willReturn(true);
        $model = $this->makeModel();

        $this->assertSame($model, $model->delete());
    }
}
