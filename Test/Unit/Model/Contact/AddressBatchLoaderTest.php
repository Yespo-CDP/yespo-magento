<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Yespo\Cdp\Model\Contact\AddressBatchLoader;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Address\Collection as AddressCollection;
use Magento\Customer\Model\ResourceModel\Address\CollectionFactory as AddressCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AddressBatchLoaderTest extends TestCase
{
    private AddressCollectionFactory&MockObject $addressCollectionFactory;
    private AddressBatchLoader $loader;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->addressCollectionFactory = $this->createMock(AddressCollectionFactory::class);
        $this->loader = new AddressBatchLoader($this->addressCollectionFactory);
    }

    /**
     * @param int $id
     * @param int $addressId
     * @param string $attributeCode
     * @return Customer&MockObject
     */
    private function makeCustomer(int $id, int $addressId, string $attributeCode = 'default_billing'): Customer&MockObject
    {
        $customer = $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $customer->setId($id);
        $customer->setData($attributeCode, $addressId);
        return $customer;
    }

    /**
     * @param int $id
     * @return Address&MockObject
     */
    private function makeAddress(int $id): Address&MockObject
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setId($id);
        return $address;
    }

    public function testLoadDefaultAddressReturnsEmptyArrayWhenNoCustomers(): void
    {
        $this->addressCollectionFactory->expects($this->never())->method('create');

        $this->assertSame([], $this->loader->loadDefaultAddress([]));
    }

    public function testLoadDefaultAddressReturnsEmptyArrayWhenNoCustomerHasAnAddressId(): void
    {
        $this->addressCollectionFactory->expects($this->never())->method('create');

        $result = $this->loader->loadDefaultAddress([$this->makeCustomer(1, 0)]);

        $this->assertSame([], $result);
    }

    public function testLoadDefaultAddressKeysAddressesByCustomerId(): void
    {
        $address10 = $this->makeAddress(10);
        $address20 = $this->makeAddress(20);

        $addressCollection = $this->createMock(AddressCollection::class);
        $addressCollection->expects($this->once())->method('addFieldToFilter')
            ->with('entity_id', ['in' => [10, 20]])
            ->willReturnSelf();
        $addressCollection->method('getIterator')->willReturn(new \ArrayIterator([$address10, $address20]));
        $this->addressCollectionFactory->method('create')->willReturn($addressCollection);

        $result = $this->loader->loadDefaultAddress([
            $this->makeCustomer(1, 10),
            $this->makeCustomer(2, 20),
        ]);

        $this->assertSame(['1' => $address10, '2' => $address20], $result);
    }

    public function testLoadDefaultAddressSkipsCustomersWithoutAnAddressId(): void
    {
        $address10 = $this->makeAddress(10);

        $addressCollection = $this->createMock(AddressCollection::class);
        $addressCollection->method('addFieldToFilter')->willReturnSelf();
        $addressCollection->method('getIterator')->willReturn(new \ArrayIterator([$address10]));
        $this->addressCollectionFactory->method('create')->willReturn($addressCollection);

        $result = $this->loader->loadDefaultAddress([
            $this->makeCustomer(1, 10),
            $this->makeCustomer(2, 0),
        ]);

        $this->assertSame(['1' => $address10], $result);
    }

    public function testLoadDefaultAddressFallsBackToTheShippingAddressWithoutABillingOne(): void
    {
        $address30 = $this->makeAddress(30);

        $addressCollection = $this->createMock(AddressCollection::class);
        $addressCollection->expects($this->once())->method('addFieldToFilter')
            ->with('entity_id', ['in' => [30]])
            ->willReturnSelf();
        $addressCollection->method('getIterator')->willReturn(new \ArrayIterator([$address30]));
        $this->addressCollectionFactory->method('create')->willReturn($addressCollection);

        $result = $this->loader->loadDefaultAddress([$this->makeCustomer(1, 30, 'default_shipping')]);

        $this->assertSame(['1' => $address30], $result);
    }

    public function testLoadDefaultAddressPrefersBillingOverShipping(): void
    {
        $billing  = $this->makeAddress(10);
        $shipping = $this->makeAddress(20);

        $addressCollection = $this->createMock(AddressCollection::class);
        $addressCollection->method('addFieldToFilter')->willReturnSelf();
        $addressCollection->method('getIterator')->willReturn(new \ArrayIterator([$shipping, $billing]));
        $this->addressCollectionFactory->method('create')->willReturn($addressCollection);

        $customer = $this->makeCustomer(1, 10);
        $customer->setData('default_shipping', 20);

        $this->assertSame(['1' => $billing], $this->loader->loadDefaultAddress([$customer]));
    }
}
