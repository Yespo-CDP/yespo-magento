<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\CustomerPhoneResolver;
use Yespo\Cdp\Model\PhoneNormalizer;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Test\Unit\Helper\MagicMethodsDouble;

class IdentityResolverTest extends TestCase
{
    private Config&MockObject $config;
    private CookieManagerInterface&MockObject $cookieManager;
    private IdentityResolver $resolver;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config        = $this->createMock(Config::class);
        $this->cookieManager = $this->createMock(CookieManagerInterface::class);
        $this->resolver      = new IdentityResolver(
            $this->config,
            new PhoneNormalizer(),
            new CustomerPhoneResolver($this->config),
            $this->cookieManager
        );
    }

    /**
     * @return void
     */
    public function testResolveIncludesAllProvidedFields(): void
    {
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getDefaultCallingCode')->willReturn('380');

        $identity = $this->resolver->resolve(5, 'john@example.com', 'John', 'Doe', '501234567', 1);

        $this->assertSame([
            'externalCustomerId' => '5',
            'user_email'         => 'john@example.com',
            'user_name'          => 'John Doe',
            'user_phone'         => '+380501234567',
        ], $identity);
    }

    /**
     * @return void
     */
    public function testResolveOmitsExternalCustomerIdForGuests(): void
    {
        $identity = $this->resolver->resolve(null, 'guest@example.com');

        $this->assertArrayNotHasKey('externalCustomerId', $identity);
        $this->assertSame('guest@example.com', $identity['user_email']);
    }

    /**
     * @return void
     */
    public function testResolveOmitsEmptyFields(): void
    {
        $identity = $this->resolver->resolve(5, '', '', '');

        $this->assertSame(['externalCustomerId' => '5'], $identity);
    }

    /**
     * @return void
     */
    public function testResolveSkipsPhoneWhenSyncPhoneDisabled(): void
    {
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);

        $identity = $this->resolver->resolve(5, 'john@example.com', '', '', '501234567', 1);

        $this->assertArrayNotHasKey('user_phone', $identity);
    }

    /**
     * @return void
     */
    public function testResolveSkipsPhoneWhenRawPhoneEmpty(): void
    {
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);

        $identity = $this->resolver->resolve(5, 'john@example.com', '', '', '');

        $this->assertArrayNotHasKey('user_phone', $identity);
    }

    /**
     * @return void
     */
    public function testResolveForCustomerPrefersPhoneAttributeOverDefaultAddress(): void
    {
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getDefaultCallingCode')->willReturn('380');
        $this->config->method('getPhoneAttributeCode')->willReturn('mobile');

        $customer = $this->createCustomer(['mobile' => '501111111']);
        $customer->expects($this->never())->method('getDefaultBillingAddress');

        $this->assertSame(
            [
                'externalCustomerId' => '7',
                'user_email'         => 'john@example.com',
                'user_name'          => 'John Doe',
                'user_phone'         => '+380501111111',
            ],
            $this->resolver->resolveForCustomer($customer)
        );
    }

    /**
     * @return void
     */
    public function testResolveForCustomerFallsBackToDefaultBillingAddressPhone(): void
    {
        $this->config->method('isSyncPhoneEnabled')->willReturn(true);
        $this->config->method('getDefaultCallingCode')->willReturn('380');
        $this->config->method('getPhoneAttributeCode')->willReturn('');

        $address = $this->createMock(Address::class);
        $address->method('getData')->with('telephone')->willReturn('502222222');
        $customer = $this->createCustomer();
        $customer->method('getDefaultBillingAddress')->willReturn($address);

        $this->assertSame('+380502222222', $this->resolver->resolveForCustomer($customer)['user_phone']);
    }

    /**
     * @return void
     */
    public function testResolveForCustomerSkipsPhoneLookupWhenSyncPhoneDisabled(): void
    {
        $this->config->method('isSyncPhoneEnabled')->willReturn(false);
        $this->config->expects($this->never())->method('getPhoneAttributeCode');

        $customer = $this->createCustomer();
        $customer->expects($this->never())->method('getDefaultBillingAddress');

        $this->assertArrayNotHasKey('user_phone', $this->resolver->resolveForCustomer($customer));
    }

    /**
     * @return void
     */
    public function testResolveAddsWebPushContactIdFromCookie(): void
    {
        $this->cookieManager->method('getCookie')->with('yespo_es_contact_id', '')->willReturn('255830499');

        $this->assertSame(
            ['user_email' => 'guest@example.com', 'user_es_contact_id' => '255830499'],
            $this->resolver->resolve(null, 'guest@example.com')
        );
    }

    /**
     * @return void
     */
    public function testResolveIgnoresNonNumericWebPushContactIdCookie(): void
    {
        $this->cookieManager->method('getCookie')->willReturn('<script>');

        $this->assertArrayNotHasKey('user_es_contact_id', $this->resolver->resolve(null, 'guest@example.com'));
    }

    /**
     * @param array<string, string> $extraData
     * @return Customer&MockObject
     */
    private function createCustomer(array $extraData = []): Customer&MockObject
    {
        $data = $extraData + ['email' => 'john@example.com', 'firstname' => 'John', 'lastname' => 'Doe'];

        $customer = $this->getMockBuilder(MagicMethodsDouble::of(Customer::class, ['getStoreId']))
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getData', 'getDefaultBillingAddress', 'getDefaultShippingAddress', 'getStoreId'])
            ->getMock();
        $customer->method('getId')->willReturn('7');
        $customer->method('getStoreId')->willReturn('1');
        $customer->method('getData')->willReturnCallback(
            static fn ($key = '') => $data[$key] ?? null
        );
        return $customer;
    }
}
