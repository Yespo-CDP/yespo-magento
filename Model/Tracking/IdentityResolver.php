<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\CustomerPhoneResolver;
use Yespo\Cdp\Model\PhoneNormalizer;
use Magento\Customer\Model\Customer;
use Magento\Framework\Stdlib\CookieManagerInterface;

/**
 * Builds the customer identity for the tracking events.
 */
class IdentityResolver
{
    private const ES_CONTACT_ID_COOKIE = 'yespo_es_contact_id';

    /**
     * @param Config $config
     * @param PhoneNormalizer $phoneNormalizer
     * @param CustomerPhoneResolver $customerPhoneResolver
     * @param CookieManagerInterface $cookieManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly CustomerPhoneResolver $customerPhoneResolver,
        private readonly CookieManagerInterface $cookieManager
    ) {
    }

    /**
     * @param Customer $customer
     * @return array<string, string>
     */
    public function resolveForCustomer(Customer $customer): array
    {
        $storeId    = (int) $customer->getStoreId();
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
            $phone = $this->phoneNormalizer->normalize($rawPhone, $this->config->getDefaultCallingCode($storeId));
            if ($phone !== '') {
                $identity['user_phone'] = $phone;
            }
        }

        $esContactId = (string) $this->cookieManager->getCookie(self::ES_CONTACT_ID_COOKIE, '');
        if ($esContactId !== '' && ctype_digit($esContactId)) {
            $identity['user_es_contact_id'] = $esContactId;
        }

        return $identity;
    }
}
