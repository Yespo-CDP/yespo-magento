<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BulkSessionTrackerTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private Select&MockObject $select;
    private BulkSessionTracker $tracker;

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
        $this->select->method('where')->willReturnSelf();
        $this->select->method('order')->willReturnSelf();
        $this->select->method('limit')->willReturnSelf();

        $this->tracker = new BulkSessionTracker($this->resourceConnection);
    }

    /**
     * @return void
     */
    public function testCreateInsertsSessionRow(): void
    {
        $insertedTable = '';
        /** @var array<string, mixed> $insertedData */
        $insertedData = [];
        $this->connection->expects($this->once())->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$insertedTable, &$insertedData): int {
                $insertedTable = $table;
                $insertedData  = $data;
                return 1;
            }
        );

        $this->tracker->create(3, 'async-session-1', 250);

        $this->assertSame('yespo_cdp_contact_bulk_session', $insertedTable);
        $this->assertSame([
            'async_session_id' => 'async-session-1',
            'batch_number'     => 3,
            'batch_count'      => 250,
        ], $insertedData);
    }

    /**
     * @return void
     */
    public function testGetPendingMapsRowsToArrayShape(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['session_row_id' => '1', 'async_session_id' => 'sess-1', 'batch_number' => '2', 'batch_count' => '100'],
            ['session_row_id' => '2', 'async_session_id' => 'sess-2', 'batch_number' => '3', 'batch_count' => '50'],
        ]);

        $result = $this->tracker->getPending(50);

        $this->assertSame([
            ['sessionRowId' => 1, 'asyncSessionId' => 'sess-1', 'batch' => 2, 'count' => 100],
            ['sessionRowId' => 2, 'asyncSessionId' => 'sess-2', 'batch' => 3, 'count' => 50],
        ], $result);
    }

    /**
     * @return void
     */
    public function testGetPendingReturnsEmptyArrayWhenNoRowsPending(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->assertSame([], $this->tracker->getPending(50));
    }

    /**
     * @return void
     */
    public function testGetStaleMapsRowsAndFiltersByAge(): void
    {
        $where = '';
        $this->select->method('where')->willReturnCallback(
            function (string $condition) use (&$where): Select {
                $where = $condition;
                return $this->select;
            }
        );
        $this->connection->method('fetchAll')->willReturn([
            ['session_row_id' => '8', 'async_session_id' => 'sess-8', 'batch_number' => '8', 'batch_count' => '3000'],
        ]);

        $result = $this->tracker->getStale(172800);

        $this->assertStringContainsString('created_at <', $where);
        $this->assertSame([
            ['sessionRowId' => 8, 'asyncSessionId' => 'sess-8', 'batch' => 8, 'count' => 3000],
        ], $result);
    }

    /**
     * @return void
     */
    public function testGetStaleReturnsEmptyArrayForNonPositiveTtl(): void
    {
        $this->connection->expects($this->never())->method('fetchAll');
        $this->assertSame([], $this->tracker->getStale(0));
    }

    /**
     * @return void
     */
    public function testDeleteIssuesDeleteKeyedBySessionRowId(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with('yespo_cdp_contact_bulk_session', ['session_row_id = ?' => 7]);

        $this->tracker->delete(7);
    }

    /**
     * @return void
     */
    public function testCountPendingReturnsRowCount(): void
    {
        $this->connection->method('fetchOne')->willReturn('4');
        $this->assertSame(4, $this->tracker->countPending());
    }
}
