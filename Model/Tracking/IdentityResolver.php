<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\CustomerPhoneResolver;
use Yespo\Cdp\Model\Contact\CustomerStoreResolver;
use Yespo\Cdp\Model\PhoneNormalizer;
use Magento\Customer\Model\Customer;

/**
 * Builds the customer identity for the tracking events.
 */
class IdentityResolver
{
    /**
     * @param Config $config
     * @param PhoneNormalizer $phoneNormalizer
     * @param CustomerPhoneResolver $customerPhoneResolver
     * @param CustomerStoreResolver $customerStoreResolver
     */
    public function __construct(
        private readonly Config $config,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly CustomerPhoneResolver $customerPhoneResolver,
        private readonly CustomerStoreResolver $customerStoreResolver
    ) {
    }

    /**
     * @param Customer $customer
     * @return array<string, string>
     */
    public function resolveForCustomer(Customer $customer): array
    {
        $storeId    = $this->customerStoreResolver->resolve($customer);
        $customerId = (int) $customer->getId();

        return $this->resolve(
            $customerId > 0 ? $customerId : null,
            (string) $customer->getData('email'),
            (string) $customer->getData('firstname'),
            (string) $customer->getData('lastname'),
            $this->config->isSyncPhoneEnabled($storeId) ? $this->customerPhoneResolver->resolveRaw($customer) : '',
            $storeId
        );
    }

    /**
     * @param int|null $customerId
     * @param string $email
     * @param string $firstname
     * @param string $lastname
     * @param string $rawPhone
     * @param int $storeId
     * @return array<string, string>
     */
    public function resolve(
        ?int $customerId,
        string $email,
        string $firstname = '',
        string $lastname = '',
        string $rawPhone = '',
        int $storeId = 0
    ): array {
        $identity = [];
        $email    = mb_strtolower(trim($email));

        if ($customerId !== null) {
            $identity['externalCustomerId'] = (string) $customerId;
        }
        if ($email !== '') {
            $identity['user_email'] = $email;
        }

        $fullName = trim($firstname . ' ' . $lastname);
        if ($fullName !== '') {
            $identity['user_name'] = $fullName;
        }

        if ($rawPhone !== '' && $this->config->isSyncPhoneEnabled($storeId)) {
            $phone = $this->phoneNormalizer->normalize($rawPhone);
            if ($phone !== '') {
                $identity['user_phone'] = $phone;
            }
        }

        return $identity;
    }
}
