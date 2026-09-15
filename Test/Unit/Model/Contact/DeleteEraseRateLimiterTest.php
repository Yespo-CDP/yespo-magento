<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DeleteEraseRateLimiter;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DeleteEraseRateLimiterTest extends TestCase
{
    private const XML_PATH_WINDOW_STARTED_AT = 'yespo_cdp_contacts/delete_throttle/erase_window_started_at';
    private const XML_PATH_WINDOW_COUNT      = 'yespo_cdp_contacts/delete_throttle/erase_window_count';

    private Config&MockObject $config;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private WriterInterface&MockObject $configWriter;
    private TypeListInterface&MockObject $cacheTypeList;
    private ReinitableConfigInterface&MockObject $reinitableConfig;
    private DateTime&MockObject $dateTime;
    private DeleteEraseRateLimiter $rateLimiter;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config           = $this->createMock(Config::class);
        $this->scopeConfig      = $this->createMock(ScopeConfigInterface::class);
        $this->configWriter     = $this->createMock(WriterInterface::class);
        $this->cacheTypeList    = $this->createMock(TypeListInterface::class);
        $this->reinitableConfig = $this->createMock(ReinitableConfigInterface::class);
        $this->dateTime         = $this->createMock(DateTime::class);

        $this->config->method('getContactDeleteEraseRateLimit')->willReturn(13);

        $this->rateLimiter = new DeleteEraseRateLimiter(
            $this->config,
            $this->scopeConfig,
            $this->configWriter,
            $this->cacheTypeList,
            $this->reinitableConfig,
            $this->dateTime
        );
    }

    /**
     * @param int $windowStartedAt
     * @param int $count
     * @return void
     */
    private function mockStoredWindow(int $windowStartedAt, int $count): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path) => match ($path) {
                self::XML_PATH_WINDOW_STARTED_AT => $windowStartedAt,
                self::XML_PATH_WINDOW_COUNT       => $count,
                default                           => null,
            }
        );
    }

    /**
     * @return void
     */
    public function testTryReserveSlotStartsFreshWindowWhenNoneStoredYet(): void
    {
        $this->mockStoredWindow(0, 0);
        $this->dateTime->method('gmtTimestamp')->willReturn(1000);

        $saved = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');
        $this->reinitableConfig->expects($this->once())->method('reinit');

        $this->assertTrue($this->rateLimiter->tryReserveSlot());
        $this->assertSame('1000', $saved[self::XML_PATH_WINDOW_STARTED_AT]);
        $this->assertSame('1', $saved[self::XML_PATH_WINDOW_COUNT]);
    }

    /**
     * @return void
     */
    public function testTryReserveSlotIncrementsWithinWindowWhenUnderLimit(): void
    {
        $this->mockStoredWindow(1000, 5);
        $this->dateTime->method('gmtTimestamp')->willReturn(1500);

        $saved = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );

        $this->assertTrue($this->rateLimiter->tryReserveSlot());
        $this->assertSame('1000', $saved[self::XML_PATH_WINDOW_STARTED_AT]);
        $this->assertSame('6', $saved[self::XML_PATH_WINDOW_COUNT]);
    }

    /**
     * @return void
     */
    public function testTryReserveSlotReturnsFalseWhenLimitReachedWithinWindow(): void
    {
        $this->mockStoredWindow(1000, 13);
        $this->dateTime->method('gmtTimestamp')->willReturn(1500);

        $saved = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );

        $this->assertFalse($this->rateLimiter->tryReserveSlot());
        $this->assertSame('13', $saved[self::XML_PATH_WINDOW_COUNT]);
    }

    /**
     * @return void
     */
    public function testTryReserveSlotResetsWindowOnceExpired(): void
    {
        $this->mockStoredWindow(1000, 13);
        $this->dateTime->method('gmtTimestamp')->willReturn(4600);

        $saved = [];
        $this->configWriter->method('save')->willReturnCallback(
            function (string $path, $value) use (&$saved): void {
                $saved[$path] = $value;
            }
        );

        $this->assertTrue($this->rateLimiter->tryReserveSlot());
        $this->assertSame('4600', $saved[self::XML_PATH_WINDOW_STARTED_AT]);
        $this->assertSame('1', $saved[self::XML_PATH_WINDOW_COUNT]);
    }

    /**
     * @return void
     */
    public function testTryReserveSlotUsesConfiguredLimit(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getContactDeleteEraseRateLimit')->willReturn(2);
        $this->rateLimiter = new DeleteEraseRateLimiter(
            $this->config,
            $this->scopeConfig,
            $this->configWriter,
            $this->cacheTypeList,
            $this->reinitableConfig,
            $this->dateTime
        );

        $this->mockStoredWindow(1000, 2);
        $this->dateTime->method('gmtTimestamp')->willReturn(1200);

        $this->assertFalse($this->rateLimiter->tryReserveSlot());
    }
}
