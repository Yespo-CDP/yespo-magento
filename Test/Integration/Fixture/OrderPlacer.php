<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Fixture;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Places a real order through the checkout services.
 */
class OrderPlacer
{
    /**
     * @var list<array{0: int, 1: array<string, mixed>}>
     */
    private array $lines = [];

    private ?int $customerId = null;

    private string $email = '';

    /**
     * @param QuoteFactory $quoteFactory
     * @param QuoteResource $quoteResource
     * @param ProductRepositoryInterface $productRepository
     * @param CartManagementInterface $cartManagement
     * @param OrderRepositoryInterface $orderRepository
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly QuoteFactory $quoteFactory,
        private readonly QuoteResource $quoteResource,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly CartManagementInterface $cartManagement,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param int $productId
     * @param array<string, mixed> $buyRequest
     * @return $this
     */
    public function add(int $productId, array $buyRequest = ['qty' => 1]): self
    {
        $this->lines[] = [$productId, $buyRequest];
        return $this;
    }

    /**
     * @param int $customerId
     * @param string $email
     * @return $this
     */
    public function asCustomer(int $customerId, string $email): self
    {
        $this->customerId = $customerId;
        $this->email      = $email;
        return $this;
    }

    /**
     * @param string $email
     * @return $this
     */
    public function asGuest(string $email): self
    {
        $this->customerId = null;
        $this->email      = $email;
        return $this;
    }

    /**
     * @param int $storeId
     * @return Order
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function place(int $storeId = 1): Order
    {
        $this->storeManager->setCurrentStore($storeId);

        /** @var Quote $quote */
        $quote = $this->quoteFactory->create();
        $quote->setStoreId($storeId)->setIsActive(true)->setCustomerEmail($this->email);
        if ($this->customerId !== null) {
            $quote->setCustomerId($this->customerId)->setCustomerIsGuest(false)->setCustomerGroupId(1);
        } else {
            $quote->setData('customer_id', null);
            $quote->setCustomerIsGuest(true)
                ->setCustomerGroupId(0)->setCheckoutMethod('guest');
        }

        foreach ($this->lines as [$productId, $buyRequest]) {
            $product = $this->productRepository->getById($productId, false, $storeId, true);
            if (!$product instanceof Product) {
                throw new \RuntimeException('Unexpected product class');
            }
            try {
                $result = $quote->addProduct($product, new DataObject($buyRequest));
            } catch (\Magento\Framework\Exception\LocalizedException $e) {
                throw new \RuntimeException('Cannot add product ' . $productId . ': ' . $e->getMessage(), 0, $e);
            }
            if (is_string($result)) {
                throw new \RuntimeException('Cannot add product ' . $productId . ': ' . $result);
            }
        }

        $addressData = [
            'firstname' => 'Yespo', 'lastname' => 'Order', 'street' => 'Main St 1', 'city' => 'Los Angeles',
            'postcode'  => '90001', 'country_id' => 'US', 'region_id' => 12, 'telephone' => '+380501234567', 'email' => $this->email,
        ];
        $quote->getBillingAddress()->addData($addressData);
        /** @var Address $shipping */
        $shipping = $quote->getShippingAddress()->addData($addressData);
        $shipping->setCollectShippingRates(true)->collectShippingRates()->setShippingMethod('flatrate_flatrate');
        $quote->getPayment()->setMethod('checkmo');
        $quote->collectTotals();
        $this->quoteResource->save($quote);

        $orderId = $this->cartManagement->placeOrder((int) $quote->getId());
        $order   = $this->orderRepository->get((int) $orderId);
        $this->lines = [];

        return $order instanceof Order ? $order : throw new \RuntimeException('Unexpected order class');
    }
}
