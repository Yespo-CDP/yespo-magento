<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Queue;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\BulkPageCursor;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BulkPageCursorTest extends TestCase
{
    private Config&MockObject $config;
    private AdapterInterface&MockObject $connection;
    private Select&MockObject $select;
    private BulkPageCursor $cursor;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config     = $this->createMock(Config::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->select     = $this->createMock(Select::class);
        $this->select->method('from')->willReturnSelf();
        $this->select->method('where')->willReturnSelf();
        $this->select->method('order')->willReturnSelf();
        $this->connection->method('select')->willReturn($this->select);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->cursor = new BulkPageCursor($this->config, $resource);
    }

    /**
     * @return void
     */
    public function testTheExpectedNextBatchContinuesAfterTheStoredLastId(): void
    {
        $this->config->method('getContactsNextBatch')->willReturn(4);
        $this->config->method('getContactsLastIdRaw')->willReturn(6120);
        $this->connection->expects($this->never())->method('fetchOne');

        $this->assertSame(6120, $this->cursor->contactsAfterId(4, 1, 2000));
    }

    /**
     * @return void
     */
    public function testTheFirstBatchStartsFromTheBeginning(): void
    {
        $this->config->method('getContactsNextBatch')->willReturn(1);
        $this->config->method('getContactsLastIdRaw')->willReturn(0);
        $this->connection->expects($this->never())->method('fetchOne');

        $this->assertSame(0, $this->cursor->contactsAfterId(1, 1, 2000));
    }

    /**
     * @return void
     */
    public function testABatchWithoutAStoredPositionIsPlacedByItsOffset(): void
    {
        $this->config->method('getOrdersNextBatch')->willReturn(3);
        $this->config->method('getOrdersLastIdRaw')->willReturn(0);
        $this->select->expects($this->once())->method('limit')->with(1, 1999)->willReturnSelf();
        $this->connection->method('fetchOne')->willReturn('2210');

        $this->assertSame(2210, $this->cursor->ordersAfterId(3, [1, 2], 1000));
    }

    /**
     * @return void
     */
    public function testAnOffsetPastTheLastRecordLeavesNothingToSend(): void
    {
        $this->config->method('getContactsNextBatch')->willReturn(9);
        $this->config->method('getContactsLastIdRaw')->willReturn(0);
        $this->select->method('limit')->willReturnSelf();
        $this->connection->method('fetchOne')->willReturn(false);

        $this->assertSame(PHP_INT_MAX, $this->cursor->contactsAfterId(9, 1, 2000));
    }
}
