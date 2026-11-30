<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Logger;

use Yespo\Cdp\Logger\Handler;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Filesystem\DriverInterface;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class HandlerTest extends TestCase
{
    /**
     * @param bool $debugEnabled
     * @return Handler
     */
    private function makeHandler(bool $debugEnabled): Handler
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->with('yespo_cdp_options/advanced/debug_enabled')
            ->willReturn($debugEnabled ? '1' : '0');

        return new Handler($this->createMock(DriverInterface::class), $scopeConfig);
    }

    /**
     * Monolog 3 hands handlers a LogRecord, Monolog 1 and 2 an array.
     *
     * @param int $level
     * @return LogRecord|array<string, mixed>
     */
    private function record(int $level)
    {
        if (class_exists(LogRecord::class)) {
            return new LogRecord(new \DateTimeImmutable(), 'YespoCdp', Level::from($level), 'message');
        }

        return [
            'message' => 'message',
            'context' => [],
            'level' => $level,
            'level_name' => (string) $level,
            'channel' => 'YespoCdp',
            'datetime' => new \DateTimeImmutable(),
            'extra' => [],
        ];
    }

    /**
     * @return void
     */
    public function testDebugRecordsAreWrittenOnlyWithDebugModeOn(): void
    {
        $this->assertFalse($this->makeHandler(false)->isHandling($this->record(100)));
        $this->assertTrue($this->makeHandler(true)->isHandling($this->record(100)));
    }

    /**
     * @return void
     */
    public function testInfoAndErrorsAreAlwaysWritten(): void
    {
        foreach ([200, 300, 400] as $level) {
            $this->assertTrue($this->makeHandler(false)->isHandling($this->record($level)), (string) $level);
        }
    }
}
