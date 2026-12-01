<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Backend;

use Yespo\Cdp\Model\Config\Backend\ApiKeyReadOnly;
use PHPUnit\Framework\TestCase;

class ApiKeyReadOnlyTest extends TestCase
{
    /**
     * @return void
     */
    public function testTheConfigurationFormCannotSaveTheKey(): void
    {
        $model = $this->getMockBuilder(ApiKeyReadOnly::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $model->setData('value', 'typed-key');

        $model->beforeSave();

        $this->assertFalse($model->isSaveAllowed());
    }

    /**
     * @return void
     */
    public function testTheConfigurationFormCannotDeleteTheKey(): void
    {
        $model = $this->getMockBuilder(ApiKeyReadOnly::class)->disableOriginalConstructor()->onlyMethods(['getResource'])->getMock();
        $model->expects($this->never())->method('getResource');

        $this->assertSame($model, $model->delete());
    }
}
