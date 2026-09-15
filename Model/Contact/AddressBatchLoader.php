<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Address\CollectionFactory as AddressCollectionFactory;

/**
 * Class AddressBatchLoader
 * @package Yespo\Cdp\Model\Contact
 */
class AddressBatchLoader
{
    /**
     * AddressBatchLoader constructor.
     * @param AddressCollectionFactory $addressCollectionFactory
     */
    public function __construct(
        private readonly AddressCollectionFactory $addressCollectionFactory
    ) {
    }

    /**
     * @param iterable<Customer> $customers
     * @param string $attributeCode
     * @return array<int, Address>
     */
    public function loadDefaultAddress(iterable $customers, string $attributeCode): array
    {
        $addressIdToCustomerId = [];
        foreach ($customers as $customer) {
            $addressId = (int) $customer->getData($attributeCode);
            if ($addressId > 0) {
                $addressIdToCustomerId[$addressId] = (int) $customer->getId();
            }
        }
        if ($addressIdToCustomerId === []) {
            return [];
        }

        $addressCollection = $this->addressCollectionFactory->create();
        $addressCollection->addFieldToFilter('entity_id', ['in' => array_keys($addressIdToCustomerId)]);

        $result = [];
        foreach ($addressCollection as $address) {
            $customerId = $addressIdToCustomerId[(int) $address->getId()] ?? null;
            if ($customerId !== null) {
                /** @var Address $address */
                $result[$customerId] = $address;
            }
        }
        return $result;
    }
}
