<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config\Source\MagentoOrderStatus;
use Magento\Sales\Model\ResourceModel\Order\Status\Collection as OrderStatusCollection;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory as OrderStatusCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MagentoOrderStatusTest extends TestCase
{
    private OrderStatusCollectionFactory&MockObject $collectionFactory;
    private OrderStatusCollection&MockObject $collection;
    private MagentoOrderStatus $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->collectionFactory = $this->createMock(OrderStatusCollectionFactory::class);
        $this->collection        = $this->createMock(OrderStatusCollection::class);
        $this->collectionFactory->method('create')->willReturn($this->collection);
        $this->collection->method('setOrder')->willReturnSelf();

        $this->source = new MagentoOrderStatus($this->collectionFactory);
    }

    /**
     * @return void
     */
    public function testToOptionArrayReturnsEveryStatusRowIncludingCustomOnes(): void
    {
        $this->collection->method('toOptionArray')->willReturn([
            ['value' => '', 'label' => '-- Please Select --'],
            ['value' => 'processing', 'label' => 'Processing'],
            ['value' => 'awaiting_stock', 'label' => 'Awaiting stock'],
        ]);

        $this->assertSame(
            [
                ['value' => 'processing', 'label' => 'Processing'],
                ['value' => 'awaiting_stock', 'label' => 'Awaiting stock'],
            ],
            $this->source->toOptionArray()
        );
    }

    /**
     * @return void
     */
    public function testToOptionArraySortsTheCollectionByLabel(): void
    {
        $this->collection->expects($this->once())->method('setOrder')->with('label', 'ASC')->willReturnSelf();
        $this->collection->method('toOptionArray')->willReturn([]);

        $this->source->toOptionArray();
    }
}
