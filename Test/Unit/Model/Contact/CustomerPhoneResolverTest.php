<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Contact;

use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\CustomerPhoneResolver;

/**
 * Covers where the contact phone comes from: the chosen attribute only, or the default address.
 */
class CustomerPhoneResolverTest extends TestCase
{
    private Config&MockObject $config;
    private CustomerPhoneResolver $resolver;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config   = $this->createMock(Config::class);
        $this->resolver = new CustomerPhoneResolver($this->config);
    }

    /**
     * @param string $attributeValue
     * @return Customer&MockObject
     */
    private function makeCustomer(string $attributeValue): Customer&MockObject
    {
        $customer = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDefaultBillingAddress', 'getDefaultShippingAddress'])
            ->getMock();
        $customer->setData('mobile_phone', $attributeValue);

        return $customer;
    }

    /**
     * @param string $telephone
     * @return Address&MockObject
     */
    private function makeAddress(string $telephone): Address&MockObject
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setData('telephone', $telephone);

        return $address;
    }

    /**
     * @return void
     */
    public function testChosenAttributeValueIsReturned(): void
    {
        $this->config->method('getPhoneAttributeCode')->willReturn('mobile_phone');
        $customer = $this->makeCustomer('+380501112233');
        $customer->expects($this->never())->method('getDefaultBillingAddress');

        $this->assertSame('+380501112233', $this->resolver->resolveRaw($customer));
    }

    /**
     * @return void
     */
    public function testChosenAttributeWithoutValueDoesNotFallBackToTheAddress(): void
    {
        $this->config->method('getPhoneAttributeCode')->willReturn('mobile_phone');
        $customer = $this->makeCustomer('');
        $customer->expects($this->never())->method('getDefaultBillingAddress');
        $customer->expects($this->never())->method('getDefaultShippingAddress');

        $this->assertSame('', $this->resolver->resolveRaw($customer, $this->makeAddress('0671112233')));
        $this->assertSame('', $this->resolver->resolveRaw($customer));
    }

    /**
     * @return void
     */
    public function testWithoutAChosenAttributeTheBillingAddressTelephoneIsUsed(): void
    {
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $customer = $this->makeCustomer('');
        $customer->method('getDefaultBillingAddress')->willReturn($this->makeAddress('0671112233'));
        $customer->expects($this->never())->method('getDefaultShippingAddress');

        $this->assertSame('0671112233', $this->resolver->resolveRaw($customer));
    }

    /**
     * @return void
     */
    public function testWithoutAChosenAttributeOrBillingAddressTheShippingTelephoneIsUsed(): void
    {
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $customer = $this->makeCustomer('');
        $customer->method('getDefaultBillingAddress')->willReturn(false);
        $customer->method('getDefaultShippingAddress')->willReturn($this->makeAddress('0509998877'));

        $this->assertSame('0509998877', $this->resolver->resolveRaw($customer));
    }

    /**
     * @return void
     */
    public function testWithoutAnyAddressThePhoneIsEmpty(): void
    {
        $this->config->method('getPhoneAttributeCode')->willReturn('');
        $customer = $this->makeCustomer('');
        $customer->method('getDefaultBillingAddress')->willReturn(false);
        $customer->method('getDefaultShippingAddress')->willReturn(false);

        $this->assertSame('', $this->resolver->resolveRaw($customer));
    }
}
