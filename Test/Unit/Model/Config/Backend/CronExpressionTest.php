<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Backend;

use Yespo\Cdp\Model\Config\Backend\CronExpression;
use Magento\Cron\Model\Schedule;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\CronException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Class CronExpressionTest
 * @package Yespo\Cdp\Test\Unit\Model\Config\Backend
 */
class CronExpressionTest extends TestCase
{
    private Schedule&MockObject $schedule;

    protected function setUp(): void
    {
        $this->schedule = $this->createMock(Schedule::class);
    }

    /** @param array<string, mixed> $data */
    private function makeModel(array $data = []): CronExpression
    {
        $context = $this->createMock(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createMock(ManagerInterface::class));

        return new CronExpression(
            $context,
            $this->createMock(Registry::class),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(TypeListInterface::class),
            $this->schedule,
            null,
            null,
            $data
        );
    }

    public function testAllowsEmptyValue(): void
    {
        $this->schedule->expects($this->never())->method('matchCronExpression');
        $model = $this->makeModel(['value' => '']);

        $model->beforeSave();

        $this->assertSame('', $model->getValue());
    }

    public function testAllowsValidFiveFieldExpression(): void
    {
        $this->schedule->expects($this->exactly(5))->method('matchCronExpression');
        $model = $this->makeModel(['value' => '*/30 * * * *']);

        $model->beforeSave();

        $this->assertSame('*/30 * * * *', $model->getValue());
    }

    public function testThrowsWhenFieldCountIsWrong(): void
    {
        $this->schedule->expects($this->never())->method('matchCronExpression');
        $model = $this->makeModel(['value' => '* * *']);

        $this->expectException(LocalizedException::class);
        $model->beforeSave();
    }

    public function testThrowsWhenAFieldFailsMagentosOwnCronParser(): void
    {
        $this->schedule->method('matchCronExpression')
            ->willThrowException(new CronException(__('bad field')));
        $model = $this->makeModel(['value' => '* * * * garbage']);

        $this->expectException(LocalizedException::class);
        $model->beforeSave();
    }

    public function testTrimsSurroundingWhitespaceBeforeValidating(): void
    {
        $this->schedule->expects($this->exactly(5))->method('matchCronExpression');
        $model = $this->makeModel(['value' => '  */30 * * * *  ']);

        $model->beforeSave();
    }
}
