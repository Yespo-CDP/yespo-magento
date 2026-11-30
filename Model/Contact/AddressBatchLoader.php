<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Address\CollectionFactory as AddressCollectionFactory;

/**
 * Loads the default addresses of a batch of customers in one query.
 */
class AddressBatchLoader
{
    /**
     * @param AddressCollectionFactory $addressCollectionFactory
     */
    public function __construct(
        private readonly AddressCollectionFactory $addressCollectionFactory
    ) {
    }

    /**
     * @param iterable<Customer> $customers
     * @return array<int, Address>
     */
    public function loadDefaultAddress(iterable $customers): array
    {
        $customerIdToAddressIds = [];
        $addressIds = [];
        foreach ($customers as $customer) {
            $billingId  = (int) $customer->getData('default_billing');
            $shippingId = (int) $customer->getData('default_shipping');
            $customerIdToAddressIds[(int) $customer->getId()] = [$billingId, $shippingId];
            $addressIds[] = $billingId;
            $addressIds[] = $shippingId;
        }
        $addressIds = array_values(array_unique(array_filter($addressIds, static fn (int $id): bool => $id > 0)));
        if ($addressIds === []) {
            return [];
        }

        $addressCollection = $this->addressCollectionFactory->create();
        $addressCollection->addFieldToFilter('entity_id', ['in' => $addressIds]);

        $byId = [];
        foreach ($addressCollection as $address) {
            /** @var Address $address */
            $byId[(int) $address->getId()] = $address;
        }

        $result = [];
        foreach ($customerIdToAddressIds as $customerId => [$billingId, $shippingId]) {
            $address = $byId[$billingId] ?? $byId[$shippingId] ?? null;
            if ($address !== null) {
                $result[$customerId] = $address;
            }
        }
        return $result;
    }
}
