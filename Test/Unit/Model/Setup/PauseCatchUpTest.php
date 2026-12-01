<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Setup;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\PendingReplayTrigger;
use Yespo\Cdp\Model\Setup\PauseCatchUp;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PauseCatchUpTest extends TestCase
{
    private Config&MockObject $config;
    private AdapterInterface&MockObject $connection;
    private PendingReplayTrigger&MockObject $replayTrigger;
    private PauseCatchUp $catchUp;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config        = $this->createMock(Config::class);
        $this->connection    = $this->createMock(AdapterInterface::class);
        $this->replayTrigger = $this->createMock(PendingReplayTrigger::class);
        $resource            = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'p_' . $table);

        $this->config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);

        $this->catchUp = new PauseCatchUp($resource, $this->config, $this->replayTrigger);
    }

    /**
     * @param int $rows
     * @return \Zend_Db_Statement_Interface&MockObject
     */
    private function statement(int $rows): \Zend_Db_Statement_Interface&MockObject
    {
        $statement = $this->createMock(\Zend_Db_Statement_Interface::class);
        $statement->method('rowCount')->willReturn($rows);

        return $statement;
    }

    /**
     * @return void
     */
    public function testQueuesCustomersAddressOwnersAndOrdersChangedSinceTheFirstFailure(): void
    {
        $queries = [];
        $this->connection->method('query')->willReturnCallback(
            function (string $sql, array $bind) use (&$queries): \Zend_Db_Statement_Interface {
                $queries[] = [$sql, $bind];
                return $this->statement(str_contains($sql, 'p_yespo_cdp_pending_resync') ? 3 : 2);
            }
        );
        $this->replayTrigger->expects($this->once())->method('trigger');

        $result = $this->catchUp->queue('2026-10-05 10:00:00');

        $this->assertSame(['customers' => 6, 'orders' => 2], $result);
        $this->assertCount(3, $queries);
        $this->assertStringContainsString('INSERT IGNORE INTO `p_yespo_cdp_pending_resync`', $queries[0][0]);
        $this->assertStringContainsString('`p_customer_entity`', $queries[0][0]);
        $this->assertSame([1, '2026-10-05 09:55:00'], $queries[0][1], 'five minutes before the first failure');
        $this->assertStringContainsString('INSERT IGNORE INTO `p_yespo_cdp_pending_resync`', $queries[1][0]);
        $this->assertStringContainsString('`p_customer_address_entity`', $queries[1][0]);
        $this->assertSame([1, '2026-10-05 09:55:00'], $queries[1][1]);
        $this->assertStringContainsString('INSERT IGNORE INTO `p_yespo_cdp_pending_order_resync`', $queries[2][0]);
        $this->assertStringContainsString('`p_sales_order`', $queries[2][0]);
        $this->assertSame([1, '2026-10-05 09:55:00'], $queries[2][1]);
    }

    /**
     * @return void
     */
    public function testTriggersTheReplayEvenWhenTheScanFindsNothing(): void
    {
        $this->connection->method('query')->willReturn($this->statement(0));
        $this->replayTrigger->expects($this->once())->method('trigger');

        $this->assertSame(['customers' => 0, 'orders' => 0], $this->catchUp->queue('2026-10-05 10:00:00'));
    }

    /**
     * @return void
     */
    public function testWithoutAKnownStartItLooksAnHourAndFiveMinutesBack(): void
    {
        $bound = [];
        $this->connection->method('query')->willReturnCallback(
            function (string $sql, array $bind) use (&$bound): \Zend_Db_Statement_Interface {
                $bound[] = $bind[1];
                return $this->statement(0);
            }
        );

        $this->catchUp->queue('');

        $expected = time() - 3900;
        $this->assertEqualsWithDelta($expected, (int) strtotime($bound[0] . ' UTC'), 5);
    }

    /**
     * @return void
     */
    public function testDoesNothingWhenDataSyncIsOff(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getConnectedWebsiteIdRaw')->willReturn(1);
        $config->method('isDataSyncEnabledRaw')->willReturn(false);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects($this->never())->method('getConnection');
        $this->replayTrigger->expects($this->never())->method('trigger');

        $catchUp = new PauseCatchUp($resource, $config, $this->replayTrigger);

        $this->assertSame(['customers' => 0, 'orders' => 0], $catchUp->queue('2026-10-05 10:00:00'));
    }

    /**
     * @return void
     */
    public function testDoesNothingWithoutAConnectedWebsite(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getConnectedWebsiteIdRaw')->willReturn(null);
        $config->method('isDataSyncEnabledRaw')->willReturn(true);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects($this->never())->method('getConnection');

        $catchUp = new PauseCatchUp($resource, $config, $this->replayTrigger);

        $this->assertSame(['customers' => 0, 'orders' => 0], $catchUp->queue(''));
    }

    /**
     * @return void
     */
    public function testQueuesCustomersOfEveryWebsiteWhenAccountsAreShared(): void
    {
        $this->config->method('areCustomersSharedAcrossWebsites')->willReturn(true);
        $queries = [];
        $this->connection->method('query')->willReturnCallback(
            function (string $sql, array $bind) use (&$queries): \Zend_Db_Statement_Interface {
                $queries[] = [$sql, $bind];
                return $this->statement(1);
            }
        );

        $this->catchUp->queue('2026-10-05 10:00:00');

        $this->assertStringNotContainsString('website_id', $queries[0][0]);
        $this->assertSame(['2026-10-05 09:55:00'], $queries[0][1]);
        $this->assertStringNotContainsString('website_id', $queries[1][0]);
        $this->assertSame(['2026-10-05 09:55:00'], $queries[1][1]);
        $this->assertStringContainsString('s.website_id = ?', $queries[2][0], 'orders stay on the connected website');
        $this->assertSame([1, '2026-10-05 09:55:00'], $queries[2][1]);
    }
}
