<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PendingResyncTrackerTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private Select&MockObject $select;
    private PendingResyncTracker $tracker;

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

        $this->tracker = new PendingResyncTracker($this->resourceConnection);
    }

    /**
     * @return void
     */
    public function testRecordUpsertsCustomerIdIntoTheTable(): void
    {
        $this->connection->expects($this->once())->method('insertOnDuplicate')
            ->with(
                'yespo_cdp_pending_resync',
                ['customer_id' => 55, 'reset_absent' => 0],
                $this->callback(static fn (array $update): bool => array_keys($update) === ['reset_absent']
                    && (string) $update['reset_absent'] === 'GREATEST(`reset_absent`, VALUES(`reset_absent`))')
            );

        $this->tracker->record(55);
    }

    /**
     * @return void
     */
    public function testRecordWithResetAbsentKeepsTheFlagOnLaterChanges(): void
    {
        $this->connection->expects($this->once())->method('insertOnDuplicate')
            ->with(
                'yespo_cdp_pending_resync',
                ['customer_id' => 55, 'reset_absent' => 1],
                $this->callback(static fn (array $update): bool => str_starts_with((string) $update['reset_absent'], 'GREATEST('))
            );

        $this->tracker->record(55, true);
    }

    /**
     * @return void
     */
    public function testGetAllReturnsCustomerIdsAsIntegers(): void
    {
        $this->connection->method('fetchCol')->with($this->select)->willReturn(['5', '9']);

        $this->assertSame([5, 9], $this->tracker->getAll());
    }

    /**
     * @return void
     */
    public function testGetBatchReadsAtMostTheLimitInIdOrder(): void
    {
        $this->select->expects($this->once())->method('order')->with('customer_id ASC')->willReturnSelf();
        $this->select->expects($this->once())->method('limit')->with(500)->willReturnSelf();
        $this->connection->method('fetchPairs')->with($this->select)->willReturn(['5' => '0', '9' => '1']);

        $this->assertSame([5 => false, 9 => true], $this->tracker->getBatch(500));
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
    public function testDeleteRemovesGivenCustomerIds(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with('yespo_cdp_pending_resync', ['customer_id IN (?)' => [55, 56]]);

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

    /**
     * @return void
     */
    public function testClearDeletesEverythingInTheTable(): void
    {
        $this->connection->expects($this->once())->method('delete')->with('yespo_cdp_pending_resync');

        $this->tracker->clear();
    }

    /**
     * @return void
     */
    public function testDeleteReplayedKeepsARowThatGotResetAbsentAfterItWasRead(): void
    {
        $deletes = [];
        $this->connection->method('delete')->willReturnCallback(
            static function (string $table, array $where) use (&$deletes): int {
                $deletes[] = [$table, $where];
                return 1;
            }
        );

        $this->tracker->deleteReplayed([55 => false, 56 => true, 57 => false]);

        $this->assertSame([
            ['yespo_cdp_pending_resync', ['customer_id IN (?)' => [56]]],
            ['yespo_cdp_pending_resync', ['customer_id IN (?)' => [55, 57], 'reset_absent = ?' => 0]],
        ], $deletes);
    }

    /**
     * @return void
     */
    public function testDeleteReplayedDoesNothingForAnEmptyBatch(): void
    {
        $this->connection->expects($this->never())->method('delete');

        $this->tracker->deleteReplayed([]);
    }
}
