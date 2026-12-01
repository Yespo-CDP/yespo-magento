<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Order\DownloadablePurchasedLinksResolver;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DownloadablePurchasedLinksResolverTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private StoreManagerInterface&MockObject $storeManager;
    private DownloadablePurchasedLinksResolver $resolver;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->connection         = $this->createMock(AdapterInterface::class);
        $this->storeManager       = $this->createMock(StoreManagerInterface::class);

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);

        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getUrl')->willReturnCallback(
            static fn (string $route, array $params): string =>
                'https://shop.example.com/' . $route . '/id/' . $params['id'] . '/'
        );
        $this->storeManager->method('getStore')->willReturn($store);

        $this->resolver = new DownloadablePurchasedLinksResolver(
            $this->resourceConnection,
            $this->storeManager,
            $this->createMock(Logger::class)
        );
    }

    /**
     * @return void
     */
    public function testForOrderItemReturnsEmptyWhenNothingPrimed(): void
    {
        $this->assertSame([], $this->resolver->forOrderItem(563));
    }

    /**
     * @return void
     */
    public function testPrimeExposesAvailableLinksAndSkipsPendingOnes(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            [
                'order_item_id' => '563',
                'link_hash'     => 'HASH-AVAILABLE',
                'link_title'    => 'Demo Download 1',
                'status'        => 'available',
            ],
            [
                'order_item_id' => '564',
                'link_hash'     => 'HASH-PENDING',
                'link_title'    => 'Not Paid Yet',
                'status'        => 'pending',
            ],
        ]);

        $this->resolver->prime([488], 1);

        $this->assertSame(
            [[
                'title' => 'Demo Download 1',
                'url'   => 'https://shop.example.com/downloadable/download/link/id/HASH-AVAILABLE/',
            ]],
            $this->resolver->forOrderItem(563)
        );
        $this->assertSame([], $this->resolver->forOrderItem(564));
    }

    /**
     * @return void
     */
    public function testPrimeOnlyQueriesOrderIdsItHasNotSeenBefore(): void
    {
        $this->connection->expects($this->once())->method('fetchAll')->willReturn([]);

        $this->resolver->prime([488], 1);
        $this->resolver->prime([488], 1);
    }

    /**
     * @return void
     */
    public function testResetReadsTheOrderAgainSoLinksAvailableSinceThenAreExposed(): void
    {
        $row = ['order_item_id' => '563', 'link_hash' => 'HASH', 'link_title' => 'Demo', 'status' => 'pending'];
        $this->connection->expects($this->exactly(2))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [$row],
            [['status' => 'available'] + $row]
        );

        $this->resolver->prime([488], 1);
        $this->assertSame([], $this->resolver->forOrderItem(563));

        $this->resolver->reset();
        $this->assertSame([], $this->resolver->forOrderItem(563), 'nothing kept after reset');
        $this->resolver->prime([488], 1);

        $this->assertCount(1, $this->resolver->forOrderItem(563));
    }
}
