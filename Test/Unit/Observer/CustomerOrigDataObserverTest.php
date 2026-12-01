<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Observer\CustomerOrigDataObserver;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerOrigDataObserverTest extends TestCase
{
    private Config&MockObject $config;
    private CustomerFactory&MockObject $customerFactory;
    private CustomerResource&MockObject $customerResource;
    private CustomerOrigDataObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config           = $this->createMock(Config::class);
        $this->customerFactory  = $this->createMock(CustomerFactory::class);
        $this->customerResource = $this->createMock(CustomerResource::class);
        $this->config->method('isEnabled')->willReturn(true);

        $this->observer = new CustomerOrigDataObserver(
            $this->config,
            $this->customerFactory,
            $this->customerResource,
            $this->createMock(Logger::class)
        );
    }

    /**
     * @return void
     */
    public function testFillsTheStoredValuesOfAnExistingCustomerSavedWithoutThem(): void
    {
        $stored = $this->makeCustomer();
        $this->customerFactory->method('create')->willReturn($stored);
        $this->customerResource->expects($this->once())->method('load')->willReturnCallback(
            static function (Customer $customer, int $id): void {
                $customer->setData(['lastname' => 'Shevchenko', 'mobile_phone' => '+380501234567']);
                $customer->setId($id);
            }
        );
        $customer = $this->makeCustomer();
        $customer->setData(['lastname' => 'Franko', 'mobile_phone' => '']);
        $customer->setId(7);

        $this->observer->execute($this->makeObserver($customer));

        $this->assertSame('Shevchenko', $customer->getOrigData('lastname'));
        $this->assertTrue($customer->dataHasChangedFor('mobile_phone'));
        $this->assertSame('Franko', $customer->getData('lastname'));
    }

    /**
     * @return void
     */
    public function testLeavesStoredValuesTheRepositoryAlreadySet(): void
    {
        $customer = $this->makeCustomer();
        $customer->setData(['lastname' => 'Franko']);
        $customer->setId(7);
        $customer->setOrigData('lastname', 'Shevchenko');
        $this->customerResource->expects($this->never())->method('load');

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return void
     */
    public function testSkipsANewCustomer(): void
    {
        $customer = $this->makeCustomer();
        $customer->setData('lastname', 'Franko');
        $this->customerResource->expects($this->never())->method('load');

        $this->observer->execute($this->makeObserver($customer));
    }

    /**
     * @return Customer
     */
    private function makeCustomer(): Customer
    {
        return $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
    }

    /**
     * @param Customer $customer
     * @return Observer&MockObject
     */
    private function makeObserver(Customer $customer): Observer&MockObject
    {
        $observer = $this->createMock(Observer::class);
        $observer->method('getData')->with('customer')->willReturn($customer);

        return $observer;
    }
}
