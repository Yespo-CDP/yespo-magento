<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Tracking\TrackedOrderRegistry;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class TrackedOrderRegistryTest extends TestCase
{
    /**
     * @return void
     */
    public function testDeleteOlderThanRemovesRowsPastTheRetention(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('quoteInto')
            ->with('created_at < DATE_SUB(NOW(), INTERVAL ? DAY)', 30, 'INTEGER')
            ->willReturn('created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
        $connection->expects($this->once())->method('delete')
            ->with('yespo_cdp_tracked_order', 'created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)')
            ->willReturn(2);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->assertSame(2, (new TrackedOrderRegistry($resource))->deleteOlderThan(30));
    }
}
