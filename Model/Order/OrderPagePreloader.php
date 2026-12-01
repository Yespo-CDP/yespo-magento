<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Order;

use Magento\Directory\Model\RegionFactory;
use Magento\Directory\Model\ResourceModel\Region as RegionResource;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\ResourceModel\Order\Address\CollectionFactory as AddressCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Payment\CollectionFactory as PaymentCollectionFactory;

/**
 * Preloads items, addresses and payments for a page of orders.
 */
class OrderPagePreloader
{
    /**
     * @var array<string, array<string, string>>
     */
    private array $regionNames = [];

    /**
     * @param OrderItemRepositoryInterface $orderItemRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param AddressCollectionFactory $addressCollectionFactory
     * @param PaymentCollectionFactory $paymentCollectionFactory
     * @param RegionFactory $regionFactory
     * @param RegionResource $regionResource
     */
    public function __construct(
        private readonly OrderItemRepositoryInterface $orderItemRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly AddressCollectionFactory $addressCollectionFactory,
        private readonly PaymentCollectionFactory $paymentCollectionFactory,
        private readonly RegionFactory $regionFactory,
        private readonly RegionResource $regionResource
    ) {
    }

    /**
     * @param list<Order> $orders
     * @return void
     */
    public function preload(array $orders): void
    {
        $ordersById = [];
        foreach ($orders as $order) {
            $orderId = (int) $order->getId();
            if ($orderId > 0) {
                $ordersById[$orderId] = $order;
            }
        }
        if ($ordersById === []) {
            return;
        }

        $this->preloadItems($ordersById);
        $this->preloadAddresses($ordersById);
        $this->preloadPayments($ordersById);
    }

    /**
     * @param array<int, Order> $ordersById
     * @return void
     */
    private function preloadItems(array $ordersById): void
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter(OrderItem::ORDER_ID, array_keys($ordersById), 'in')
            ->create();

        $itemsByOrder = [];
        foreach ($this->orderItemRepository->getList($searchCriteria)->getItems() as $item) {
            /** @var OrderItem $item */
            $orderId = (int) $item->getOrderId();
            if (isset($ordersById[$orderId])) {
                $item->setOrder($ordersById[$orderId]);
                $itemsByOrder[$orderId][] = $item;
            }
        }

        foreach ($itemsByOrder as $orderId => $items) {
            $ordersById[$orderId]->setData('items', $items);
        }
    }

    /**
     * @param array<int, Order> $ordersById
     * @return void
     */
    private function preloadAddresses(array $ordersById): void
    {
        $collection = $this->addressCollectionFactory->create();
        $collection->addFieldToFilter('parent_id', ['in' => array_keys($ordersById)]);

        $addressesByOrder = [];
        foreach ($collection as $address) {
            /** @var Address $address */
            $orderId = (int) $address->getParentId();
            if (!isset($ordersById[$orderId])) {
                continue;
            }
            $this->localizeRegion($address);
            $address->setOrder($ordersById[$orderId]);
            $addressesByOrder[$orderId][] = $address;
        }

        foreach ($addressesByOrder as $orderId => $addresses) {
            $ordersById[$orderId]->setData('addresses', $addresses);
        }
    }

    /**
     * @param array<int, Order> $ordersById
     * @return void
     */
    private function preloadPayments(array $ordersById): void
    {
        $collection = $this->paymentCollectionFactory->create();
        $collection->addFieldToFilter('parent_id', ['in' => array_keys($ordersById)]);

        foreach ($collection as $payment) {
            /** @var Payment $payment */
            $orderId = (int) $payment->getParentId();
            if (isset($ordersById[$orderId]) && $ordersById[$orderId]->getData('payment') === null) {
                $ordersById[$orderId]->setData('payment', $payment);
            }
        }
    }

    /**
     * @param Address $address
     * @return void
     */
    private function localizeRegion(Address $address): void
    {
        $countryId = (string) $address->getCountryId();
        $region    = (string) $address->getRegion();

        if (!isset($this->regionNames[$countryId][$region])) {
            $regionModel = $this->regionFactory->create();
            $this->regionResource->loadByName($regionModel, $region, $countryId);
            $this->regionNames[$countryId][$region] = (string) $regionModel->getName();
        }

        if ($this->regionNames[$countryId][$region] !== '') {
            $address->setRegion($this->regionNames[$countryId][$region]);
        }
    }
}
