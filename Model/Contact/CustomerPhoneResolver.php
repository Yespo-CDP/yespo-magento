<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;

/**
 * Finds the phone number of a customer.
 */
class CustomerPhoneResolver
{
    /**
     * @param Config $config
     */
    public function __construct(
        private readonly Config $config
    ) {
    }

    /**
     * @param Customer $customer
     * @param Address|null $defaultAddress
     * @return string
     */
    public function resolveRaw(Customer $customer, ?Address $defaultAddress = null): string
    {
        $storeId  = (int) $customer->getStoreId();
        $attrCode = $this->config->getPhoneAttributeCode($storeId);
        if ($attrCode !== '') {
            return (string) ($customer->getData($attrCode) ?? '');
        }

        $address = $defaultAddress ?? $this->defaultAddress($customer);
        return $address !== null ? (string) $address->getData('telephone') : '';
    }

    /**
     * Default billing address, else default shipping address.
     *
     * @param Customer $customer
     * @return Address|null
     */
    // @phpstan-ignore-next-line return.unusedType
    public function defaultAddress(Customer $customer): ?Address
    {
        // @phpstan-ignore-next-line ternary.alwaysTrue
        $address = $customer->getDefaultBillingAddress() ?: $customer->getDefaultShippingAddress();
        // @phpstan-ignore-next-line ternary.elseUnreachable
        return $address instanceof Address ? $address : null;
    }
}
