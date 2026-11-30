<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PendingOrderResyncTrackerTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private Select&MockObject $select;
    private PendingOrderResyncTracker $tracker;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->connection         = $this->createMock(AdapterInterface::class);
        $this->select             = $this->createMock(Select::class);

        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);
        $this->connection->method('select')->willReturn($this->select);
        $this->select->method('from')->willReturnSelf();

        $this->tracker = new PendingOrderResyncTracker($this->resourceConnection);
    }

    /**
     * @return void
     */
    public function testRecordUpsertsOrderIdIntoTheTable(): void
    {
        $this->connection->expects($this->once())->method('insertOnDuplicate')
            ->with('yespo_cdp_pending_order_resync', ['order_id' => 401], ['order_id']);

        $this->tracker->record(401);
    }

    /**
     * @return void
     */
    public function testGetAllReturnsOrderIdsAsIntegers(): void
    {
        $this->connection->method('fetchCol')->with($this->select)->willReturn(['12', '34']);

        $this->assertSame([12, 34], $this->tracker->getAll());
    }

    /**
     * @return void
     */
    public function testGetBatchReadsAtMostTheLimitInIdOrder(): void
    {
        $this->select->expects($this->once())->method('order')->with('order_id ASC')->willReturnSelf();
        $this->select->expects($this->once())->method('limit')->with(500)->willReturnSelf();
        $this->connection->method('fetchCol')->with($this->select)->willReturn(['5', '9']);

        $this->assertSame([5, 9], $this->tracker->getBatch(500));
    }

    /**
     * @return void
     */
    public function testGetAllReturnsEmptyArrayWhenTableEmpty(): void
    {
        $this->connection->method('fetchCol')->willReturn([]);

        $this->assertSame([], $this->tracker->getAll());
    }

    /**
     * @return void
     */
    public function testDeleteRemovesGivenOrderIds(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with('yespo_cdp_pending_order_resync', ['order_id IN (?)' => [12, 34]]);

        $this->tracker->delete([12, 34]);
    }

    /**
     * @return void
     */
    public function testDeleteDoesNothingForEmptyList(): void
    {
        $this->connection->expects($this->never())->method('delete');

        $this->tracker->delete([]);
    }

    /**
     * @return void
     */
    public function testClearDeletesEverythingInTheTable(): void
    {
        $this->connection->expects($this->once())->method('delete')->with('yespo_cdp_pending_order_resync');

        $this->tracker->clear();
    }
}
