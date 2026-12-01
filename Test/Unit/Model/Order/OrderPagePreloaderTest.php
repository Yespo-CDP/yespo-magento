<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Model\Order\OrderPagePreloader;
use Magento\Directory\Model\Region;
use Magento\Directory\Model\RegionFactory;
use Magento\Directory\Model\ResourceModel\Region as RegionResource;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Api\Data\OrderItemSearchResultInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\ResourceModel\Order\Address\Collection as AddressCollection;
use Magento\Sales\Model\ResourceModel\Order\Address\CollectionFactory as AddressCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Payment\Collection as PaymentCollection;
use Magento\Sales\Model\ResourceModel\Order\Payment\CollectionFactory as PaymentCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderPagePreloaderTest extends TestCase
{
    private OrderItemRepositoryInterface&MockObject $itemRepository;
    private SearchCriteriaBuilder&MockObject $searchCriteriaBuilder;
    private AddressCollectionFactory&MockObject $addressCollectionFactory;
    private PaymentCollectionFactory&MockObject $paymentCollectionFactory;
    private RegionFactory&MockObject $regionFactory;
    private RegionResource&MockObject $regionResource;
    private OrderPagePreloader $preloader;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->itemRepository           = $this->createMock(OrderItemRepositoryInterface::class);
        $this->searchCriteriaBuilder    = $this->createMock(SearchCriteriaBuilder::class);
        $this->addressCollectionFactory = $this->createMock(AddressCollectionFactory::class);
        $this->paymentCollectionFactory = $this->createMock(PaymentCollectionFactory::class);
        $this->regionFactory            = $this->createMock(RegionFactory::class);
        $this->regionResource           = $this->createMock(RegionResource::class);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $this->preloader = new OrderPagePreloader(
            $this->itemRepository,
            $this->searchCriteriaBuilder,
            $this->addressCollectionFactory,
            $this->paymentCollectionFactory,
            $this->regionFactory,
            $this->regionResource
        );
    }

    /**
     * @param int $id
     * @return Order&MockObject
     */
    private function makeOrder(int $id): Order&MockObject
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $order->setId($id);
        return $order;
    }

    /**
     * @param list<OrderItem> $items
     * @param list<Address> $addresses
     * @param list<Payment> $payments
     * @return void
     */
    private function stubRows(array $items, array $addresses, array $payments): void
    {
        $searchResult = $this->createMock(OrderItemSearchResultInterface::class);
        $searchResult->method('getItems')->willReturn($items);
        $this->itemRepository->method('getList')->willReturn($searchResult);

        $addressCollection = $this->createMock(AddressCollection::class);
        $addressCollection->method('addFieldToFilter')->willReturnSelf();
        $addressCollection->method('getIterator')->willReturn(new \ArrayIterator($addresses));
        $this->addressCollectionFactory->method('create')->willReturn($addressCollection);

        $paymentCollection = $this->createMock(PaymentCollection::class);
        $paymentCollection->method('addFieldToFilter')->willReturnSelf();
        $paymentCollection->method('getIterator')->willReturn(new \ArrayIterator($payments));
        $this->paymentCollectionFactory->method('create')->willReturn($paymentCollection);
    }

    /**
     * @param int $orderId
     * @return OrderItem&MockObject
     */
    private function makeItem(int $orderId): OrderItem&MockObject
    {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->onlyMethods(['setOrder'])->getMock();
        $item->setData('order_id', $orderId);
        return $item;
    }

    /**
     * @param int $orderId
     * @return Address&MockObject
     */
    private function makeAddress(int $orderId): Address&MockObject
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods(['setOrder'])->getMock();
        $address->setData('parent_id', (string) $orderId);
        return $address;
    }

    /**
     * @param int $orderId
     * @return Payment&MockObject
     */
    private function makePayment(int $orderId): Payment&MockObject
    {
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->onlyMethods(['setOrder'])->getMock();
        $payment->setData('parent_id', $orderId);
        return $payment;
    }

    /**
     * @return void
     */
    public function testAttachesEachOrdersOwnItemsAddressesAndPayment(): void
    {
        $order1 = $this->makeOrder(1);
        $order2 = $this->makeOrder(2);
        $item1a = $this->makeItem(1);
        $item1b = $this->makeItem(1);
        $item2  = $this->makeItem(2);
        $item2->expects($this->once())->method('setOrder')->with($order2);
        $address2 = $this->makeAddress(2);
        $payment1 = $this->makePayment(1);
        $this->stubRows([$item1a, $item2, $item1b], [$address2], [$payment1]);
        $region = $this->createMock(Region::class);
        $region->method('getName')->willReturn('');
        $this->regionFactory->method('create')->willReturn($region);

        $this->preloader->preload([$order1, $order2]);

        $this->assertSame([$item1a, $item1b], $order1->getData('items'));
        $this->assertSame([$item2], $order2->getData('items'));
        $this->assertNull($order1->getData('addresses'));
        $this->assertSame([$address2], $order2->getData('addresses'));
        $this->assertSame($payment1, $order1->getData('payment'));
        $this->assertNull($order2->getData('payment'));
    }

    /**
     * @return void
     */
    public function testLocalizesAddressRegionsLikeTheOrderDoesAndLooksEachRegionUpOnce(): void
    {
        $orders    = [$this->makeOrder(1), $this->makeOrder(2)];
        $addresses = [];
        foreach ([1, 2] as $orderId) {
            $address = $this->makeAddress($orderId);
            $address->setData('country_id', 'UA');
            $address->setData('region', 'Kyiv');
            $addresses[] = $address;
        }
        $this->stubRows([], $addresses, []);

        $region = $this->createMock(Region::class);
        $region->method('getName')->willReturn('Київ');
        $this->regionFactory->expects($this->once())->method('create')->willReturn($region);
        $this->regionResource->expects($this->once())->method('loadByName')->with($region, 'Kyiv', 'UA');

        $this->preloader->preload($orders);

        $this->assertSame('Київ', $addresses[0]->getRegion());
        $this->assertSame('Київ', $addresses[1]->getRegion());
    }

    /**
     * @return void
     */
    public function testDoesNothingForAnEmptyPage(): void
    {
        $this->itemRepository->expects($this->never())->method('getList');
        $this->addressCollectionFactory->expects($this->never())->method('create');

        $this->preloader->preload([]);
    }
}
