<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DeleteEraseRateLimiter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DeleteEraseRateLimiterTest extends TestCase
{
    private const XML_PATH_WINDOW_STARTED_AT = 'yespo_cdp_contacts/delete_throttle/erase_window_started_at';
    private const XML_PATH_WINDOW_COUNT      = 'yespo_cdp_contacts/delete_throttle/erase_window_count';

    private Config&MockObject $config;
    private AdapterInterface&MockObject $connection;
    private DateTime&MockObject $dateTime;
    private LockManagerInterface&MockObject $lockManager;
    private DeleteEraseRateLimiter $rateLimiter;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config           = $this->createMock(Config::class);
        $this->connection       = $this->createMock(AdapterInterface::class);
        $this->dateTime         = $this->createMock(DateTime::class);
        $this->lockManager      = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);

        $this->config->method('getContactDeleteEraseRateLimit')->willReturn(13);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->rateLimiter = new DeleteEraseRateLimiter(
            $this->config,
            $resource,
            $this->dateTime,
            $this->lockManager
        );
    }

    /**
     * @param int $windowStartedAt
     * @param int $count
     * @return void
     */
    private function mockStoredWindow(int $windowStartedAt, int $count): void
    {
        $this->config->method('getStoredValue')->willReturnCallback(
            static fn (string $path) => match ($path) {
                self::XML_PATH_WINDOW_STARTED_AT => (string) $windowStartedAt,
                self::XML_PATH_WINDOW_COUNT       => (string) $count,
                default                           => '',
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
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$saved): int {
                foreach ($rows as $row) {
                    $saved[$row['path']] = $row['value'];
                }
                return 2;
            }
        );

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
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$saved): int {
                foreach ($rows as $row) {
                    $saved[$row['path']] = $row['value'];
                }
                return 2;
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
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$saved): int {
                foreach ($rows as $row) {
                    $saved[$row['path']] = $row['value'];
                }
                return 2;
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
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$saved): int {
                foreach ($rows as $row) {
                    $saved[$row['path']] = $row['value'];
                }
                return 2;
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
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $this->rateLimiter = new DeleteEraseRateLimiter(
            $this->config,
            $resource,
            $this->dateTime,
            $this->lockManager
        );

        $this->mockStoredWindow(1000, 2);
        $this->dateTime->method('gmtTimestamp')->willReturn(1200);

        $this->assertFalse($this->rateLimiter->tryReserveSlot());
    }

    /**
     * @return void
     */
    public function testTryReserveSlotDefersWhenTheLockIsBusy(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->with('yespo_cdp_erase_slot', 5)->willReturn(false);
        $lockManager->expects($this->never())->method('unlock');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $limiter = new DeleteEraseRateLimiter($this->config, $resource, $this->dateTime, $lockManager);
        $this->connection->expects($this->never())->method('insertOnDuplicate');

        $this->assertFalse($limiter->tryReserveSlot());
    }

    /**
     * @return void
     */
    public function testTryReserveSlotReleasesTheLock(): void
    {
        $this->mockStoredWindow(1000, 3);
        $this->dateTime->method('gmtTimestamp')->willReturn(1200);
        $this->lockManager->expects($this->once())->method('unlock')->with('yespo_cdp_erase_slot');

        $this->assertTrue($this->rateLimiter->tryReserveSlot());
    }

    /**
     * @return void
     */
    public function testReleaseSlotGivesTheSlotBackInTheSameWindow(): void
    {
        $this->mockStoredWindow(1000, 5);
        $this->dateTime->method('gmtTimestamp')->willReturn(1200);

        $saved = [];
        $this->connection->expects($this->once())->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows) use (&$saved): int {
                foreach ($rows as $row) {
                    $saved[$row['path']] = $row['value'];
                }
                return 2;
            }
        );
        $this->lockManager->expects($this->once())->method('unlock');

        $this->rateLimiter->releaseSlot();

        $this->assertSame('1000', $saved[self::XML_PATH_WINDOW_STARTED_AT]);
        $this->assertSame('4', $saved[self::XML_PATH_WINDOW_COUNT]);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function nothingToReleaseProvider(): array
    {
        return [
            'window expired' => [1000, 5000],
            'counter empty'  => [1000, 1200],
        ];
    }

    /**
     * @dataProvider nothingToReleaseProvider
     * @param int $windowStartedAt
     * @param int $now
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nothingToReleaseProvider')]
    public function testReleaseSlotChangesNothingOutsideTheWindowOrAtZero(int $windowStartedAt, int $now): void
    {
        $this->mockStoredWindow($windowStartedAt, $now === 1200 ? 0 : 5);
        $this->dateTime->method('gmtTimestamp')->willReturn($now);
        $this->connection->expects($this->never())->method('insertOnDuplicate');

        $this->rateLimiter->releaseSlot();
    }

    /**
     * @return void
     */
    public function testSecondsUntilNextSlotIsTheRestOfAFullWindow(): void
    {
        $this->mockStoredWindow(1000, 13);
        $this->dateTime->method('gmtTimestamp')->willReturn(1600);

        $this->assertSame(3000, $this->rateLimiter->secondsUntilNextSlot());
    }

    /**
     * @return void
     */
    public function testSecondsUntilNextSlotIsZeroWhileSlotsAreLeft(): void
    {
        $this->mockStoredWindow(1000, 12);
        $this->dateTime->method('gmtTimestamp')->willReturn(1600);

        $this->assertSame(0, $this->rateLimiter->secondsUntilNextSlot());
    }

    /**
     * @return void
     */
    public function testSecondsUntilNextSlotIsZeroOnceTheWindowExpired(): void
    {
        $this->mockStoredWindow(1000, 13);
        $this->dateTime->method('gmtTimestamp')->willReturn(4600);

        $this->assertSame(0, $this->rateLimiter->secondsUntilNextSlot());
    }
}
