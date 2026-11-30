<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PendingDeleteTrackerTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private Select&MockObject $select;
    private PendingDeleteTracker $tracker;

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

        $this->tracker = new PendingDeleteTracker($this->resourceConnection);
    }

    /**
     * @return void
     */
    public function testRecordUpsertsCustomerIdEraseFlagAndStoreId(): void
    {
        $this->connection->expects($this->once())->method('insertOnDuplicate')
            ->with(
                'yespo_cdp_pending_delete',
                ['customer_id' => 55, 'erase' => true, 'store_id' => 2],
                ['customer_id']
            );

        $this->tracker->record(55, true, 2);
    }

    /**
     * @return void
     */
    public function testGetAllReturnsCustomerIdsEraseFlagsAndStoreIdsCastToNativeTypes(): void
    {
        $this->connection->method('fetchAll')->with($this->select)->willReturn([
            ['customer_id' => '5', 'erase' => '1', 'store_id' => '1'],
            ['customer_id' => '9', 'erase' => '0', 'store_id' => '2'],
        ]);

        $this->assertSame(
            [
                ['customer_id' => 5, 'erase' => true, 'store_id' => 1],
                ['customer_id' => 9, 'erase' => false, 'store_id' => 2],
            ],
            $this->tracker->getAll()
        );
    }

    /**
     * @return void
     */
    public function testGetBatchReadsAtMostTheLimitInIdOrder(): void
    {
        $this->select->expects($this->once())->method('order')->with('customer_id ASC')->willReturnSelf();
        $this->select->expects($this->once())->method('limit')->with(500)->willReturnSelf();
        $this->connection->method('fetchAll')->with($this->select)->willReturn([
            ['customer_id' => '5', 'erase' => '1', 'store_id' => '1'],
        ]);

        $this->assertSame([['customer_id' => 5, 'erase' => true, 'store_id' => 1]], $this->tracker->getBatch(500));
    }

    /**
     * @return void
     */
    public function testGetAllReturnsEmptyArrayWhenTableEmpty(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);

        $this->assertSame([], $this->tracker->getAll());
    }

    /**
     * @return void
     */
    public function testDeleteRemovesGivenCustomerIds(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with('yespo_cdp_pending_delete', ['customer_id IN (?)' => [55, 56]]);

        $this->tracker->delete([55, 56]);
    }

    /**
     * @return void
     */
    public function testDeleteDoesNothingForEmptyList(): void
    {
        $this->connection->expects($this->never())->method('delete');

        $this->tracker->delete([]);
    }
}
