<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Tracking\CartGuidRegistry;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CartGuidRegistryTest extends TestCase
{
    private AdapterInterface&MockObject $connection;
    private CartGuidRegistry $registry;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $resource         = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'pfx_' . $table);
        $this->registry = new CartGuidRegistry($resource);
    }

    /**
     * @return void
     */
    public function testSaveReplacesTheGuidOfTheSameQuote(): void
    {
        $this->connection->expects($this->once())->method('insertOnDuplicate')
            ->with('pfx_yespo_cdp_cart_guid', ['quote_id' => 77, 'guid' => 'g-1'], ['guid']);

        $this->registry->save(77, 'g-1');
    }

    /**
     * @return void
     */
    public function testGetReadsTheGuidOfTheQuote(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())->method('from')->with('pfx_yespo_cdp_cart_guid', 'guid')->willReturnSelf();
        $select->expects($this->once())->method('where')->with('quote_id = ?', 77)->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->expects($this->once())->method('fetchOne')->with($select)->willReturn('g-1');

        $this->assertSame('g-1', $this->registry->get(77));
    }

    /**
     * @return void
     */
    public function testGetIsEmptyWhenTheQuoteHasNoGuid(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchOne')->willReturn(false);

        $this->assertSame('', $this->registry->get(99));
    }

    /**
     * @return void
     */
    public function testGetStateHashReadsTheHashOfTheQuote(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())->method('from')->with('pfx_yespo_cdp_cart_guid', 'state_hash')->willReturnSelf();
        $select->expects($this->once())->method('where')->with('quote_id = ?', 77)->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->expects($this->once())->method('fetchOne')->with($select)->willReturn('abc');

        $this->assertSame('abc', $this->registry->getStateHash(77));
    }

    /**
     * @return void
     */
    public function testGetStateHashIsEmptyWhenNothingWasReported(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchOne')->willReturn(false);

        $this->assertSame('', $this->registry->getStateHash(77));
    }

    /**
     * @return void
     */
    public function testSaveStateHashUpdatesTheRowOfTheQuote(): void
    {
        $this->connection->expects($this->once())->method('update')
            ->with('pfx_yespo_cdp_cart_guid', ['state_hash' => 'abc'], ['quote_id = ?' => 77]);

        $this->registry->saveStateHash(77, 'abc');
    }
}
