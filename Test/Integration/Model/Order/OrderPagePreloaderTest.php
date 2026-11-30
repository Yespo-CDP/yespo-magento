<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Order;

use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Order\OrderPagePreloader;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;

/**
 * Order page preloading gives the same payload with fewer queries.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class OrderPagePreloaderTest extends AbstractYespoIntegrationTestCase
{
    private const PAGE_SIZE = 40;

    /**
     * @return int[]
     */
    private function orderIds(): array
    {
        $ids = array_map('intval', $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('sales_order'), ['entity_id'])
                ->order('entity_id DESC')->limit(self::PAGE_SIZE)
        ));
        if ($ids === []) {
            $this->markTestSkipped('The test database has no orders.');
        }
        return $ids;
    }

    /**
     * @param int[] $orderIds
     * @return array<int, array<string, mixed>>
     */
    private function mapOneByOne(array $orderIds): array
    {
        $mapper = $this->objectManager->create(OrderMapper::class);
        $result = [];
        foreach ($orderIds as $orderId) {
            $order            = $this->objectManager->create(OrderFactory::class)->create()->load($orderId);
            $result[$orderId] = $mapper->map($order);
        }
        return $result;
    }

    /**
     * @param int[] $orderIds
     * @return array<int, array<string, mixed>>
     */
    private function mapPreloadedPage(array $orderIds): array
    {
        $collection = $this->objectManager->create(CollectionFactory::class)->create()
            ->addFieldToFilter('entity_id', ['in' => $orderIds]);
        /** @var list<Order> $orders */
        $orders = array_values($collection->getItems());

        $this->objectManager->create(OrderPagePreloader::class)->preload($orders);
        $mapper = $this->objectManager->create(OrderMapper::class);
        $result = [];
        foreach ($orders as $order) {
            $result[(int) $order->getId()] = $mapper->map($order);
        }
        return $result;
    }

    /**
     * @return void
     */
    public function testAPreloadedPageMapsExactlyLikeOrdersLoadedOneByOne(): void
    {
        $orderIds = $this->orderIds();

        $expected = $this->mapOneByOne($orderIds);
        $actual   = $this->mapPreloadedPage($orderIds);

        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * @return void
     */
    public function testAPreloadedPageNeedsFarFewerQueries(): void
    {
        $orderIds = $this->orderIds();
        $profiler = $this->objectManager->get(ResourceConnection::class)->getConnection()->getProfiler();
        $profiler->setEnabled(true);

        $profiler->clear();
        $this->mapOneByOne($orderIds);
        $oneByOne = $profiler->getTotalNumQueries();

        $profiler->clear();
        $this->mapPreloadedPage($orderIds);
        $preloaded = $profiler->getTotalNumQueries();
        $profiler->setEnabled(false);

        $this->assertLessThan(
            $oneByOne / 2,
            $preloaded,
            sprintf('%d orders: %d queries one by one, %d preloaded', count($orderIds), $oneByOne, $preloaded)
        );
    }
}
