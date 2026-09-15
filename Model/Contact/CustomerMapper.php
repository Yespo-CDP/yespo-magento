<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Contact;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\PhoneNormalizer;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class CustomerMapper
 * @package Yespo\Cdp\Model\Contact
 */
class CustomerMapper
{
    /**
     * CustomerMapper constructor.
     * @param Config $config
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param EavConfig $eavConfig
     * @param PhoneNormalizer $phoneNormalizer
     * @param EventManager $eventManager
     * @param DateTime $dateTime
     * @param CustomFieldRegistry $customFieldRegistry
     */
    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly EavConfig $eavConfig,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly EventManager $eventManager,
        private readonly DateTime $dateTime,
        private readonly CustomFieldRegistry $customFieldRegistry
    ) {
    }

    /**
     * @param Customer $customer
     * @param Address|null $defaultAddress
     * @return array<string, mixed>
     */
    public function map(Customer $customer, ?Address $defaultAddress = null): array
    {
        $contact = new DataObject();
        $storeId = (int) $customer->getStoreId();

        $email = (string) $customer->getData('email');

        $contact->setData('externalCustomerId', (string) $customer->getId());
        $contact->setData('firstName', substr((string) $customer->getData('firstname'), 0, 40));
        $contact->setData('lastName', substr((string) $customer->getData('lastname'), 0, 40));
        $contact->setData('email', $email);

        $channels = [];
        if ($email !== '') {
            $channels[] = ['type' => 'email', 'value' => $email];
        }

        $phone = '';
        if ($this->config->isSyncPhoneEnabled($storeId)) {
            $phone = $this->resolvePhone($customer, $defaultAddress);
            if ($phone !== '') {
                $contact->setData('phone', $phone);
                $channels[] = ['type' => 'sms', 'value' => $phone];
            }
        }
        $contact->setData('channels', $channels);

        if ($this->config->isSyncAddressEnabled($storeId)) {
            $address = $defaultAddress ?? $this->resolveDefaultAddress($customer, $storeId);
            if ($address !== null) {
                $contact->setData('address', [
                    'address'     => implode(', ', (array) $address->getStreet()),
                    'town'        => (string) $address->getData('city'),
                    'region'      => (string) $address->getData('region'),
                    'postcode'    => (string) $address->getData('postcode'),
                    'countryCode' => (string) $address->getData('country_id'),
                ]);
            }
        }

        $contact->setData('languageCode', $this->resolveLanguageCode($storeId));
        $contact->setData('timeZone', $this->resolveTimeZone($storeId));

        $fields = $this->buildContactFields($customer, $storeId);
        if ($fields !== []) {
            $contact->setData('fields', $fields);
        }

        $this->eventManager->dispatch('yespo_cdp_contact_map_after', [
            'contact'  => $contact,
            'customer' => $customer,
        ]);

        return $contact->getData();
    }

    /**
     * @param Customer $customer
     * @param Address|null $defaultAddress
     * @return string
     */
    private function resolvePhone(Customer $customer, ?Address $defaultAddress = null): string
    {
        $storeId  = (int) $customer->getStoreId();
        $attrCode = $this->config->getPhoneAttributeCode($storeId);
        if ($attrCode !== '') {
            $phone = $this->resolvePhoneFromAttribute($customer, $attrCode);
            if ($phone !== '') {
                return $this->phoneNormalizer->normalize($phone, $this->config->getDefaultCallingCode($storeId));
            }
        }

        $address = $defaultAddress ?? $this->resolveDefaultAddress($customer, $storeId);
        $raw = '';
        if ($address !== null) {
            $raw = (string) $address->getData('telephone');
        }
        return $raw !== '' ? $this->phoneNormalizer->normalize($raw, $this->config->getDefaultCallingCode($storeId)) : '';
    }

    /**
     * @param Customer $customer
     * @param int $storeId
     * @return Address|null
     */
    // @phpstan-ignore-next-line return.unusedType (the docblock this method relies on is wrong, see above)
    private function resolveDefaultAddress(Customer $customer, int $storeId): ?Address
    {
        $address = $this->config->getAddressType($storeId) === Config::ADDRESS_TYPE_SHIPPING
            ? $customer->getDefaultShippingAddress()
            : $customer->getDefaultBillingAddress();
        // @phpstan-ignore-next-line ternary.elseUnreachable (the docblock this relies on is wrong, see above)
        return $address !== false ? $address : null;
    }

    /**
     * @param Customer $customer
     * @param string $attributeCode
     * @return string
     */
    private function resolvePhoneFromAttribute(Customer $customer, string $attributeCode): string
    {
        return (string) ($customer->getData($attributeCode) ?? '');
    }

    /**
     * @param Customer $customer
     * @param int $storeId
     * @return list<array{id: int, value: string}>
     */
    private function buildContactFields(Customer $customer, int $storeId): array
    {
        $mapping = $this->config->getContactFieldsMapping($storeId);
        $fields  = [];

        foreach ($mapping as $attributeCode => $fieldId) {
            $value = $this->resolveCustomerAttributeValue($customer, $attributeCode, $fieldId);
            if ($value === '') {
                continue;
            }

            $fields[] = ['id' => $fieldId, 'value' => $value];
        }

        return $fields;
    }

    /**
     * @param Customer $customer
     * @param string $attributeCode
     * @param int $fieldId
     * @return string
     */
    private function resolveCustomerAttributeValue(Customer $customer, string $attributeCode, int $fieldId): string
    {
        $raw   = $customer->getData($attributeCode) ?? '';
        $value = is_array($raw)
            ? implode(', ', array_filter(array_map(static fn ($v): string => (string) $v, $raw), static fn (string $s): bool => $s !== ''))
            : (string) $raw;

        if ($value === '') {
            return '';
        }

        try {
            $attribute = $this->eavConfig->getAttribute('customer', $attributeCode);
            // @phpstan-ignore-next-line
            if ($attribute === false) {
                return $value;
            }
            $backendType   = (string) $attribute->getBackendType();
            $frontendInput = (string) $attribute->getFrontendInput();
            if ($backendType === 'datetime' || $frontendInput === 'date') {
                $timestamp = strtotime($value);
                if ($timestamp === false) {
                    return '';
                }
                return $this->isDateOnlyField($attribute, $fieldId)
                    ? (string) $this->dateTime->formatDate((string) $timestamp, false)
                    : (new \DateTime('@' . $timestamp))->format('Y-m-d\TH:i:s\Z');
            }
            /** @var mixed $optionText */
            $optionText = $attribute->getSource()->getOptionText($value);
            if (is_string($optionText) && $optionText !== '') {
                return $optionText;
            }

            $frontendInput = (string) $attribute->getFrontendInput();
            if ($frontendInput === 'select' || $frontendInput === 'multiselect') {
                return '';
            }
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
        }

        return $value;
    }

    /**
     * @param AbstractAttribute $attribute
     * @param int $fieldId
     * @return bool
     */
    private function isDateOnlyField(AbstractAttribute $attribute, int $fieldId): bool
    {
        $yespoType = $this->customFieldRegistry->getType($fieldId);
        if ($yespoType !== null) {
            return $yespoType === 'date';
        }

        return $attribute->getFrontendInput() === 'date';
    }

    /**
     * @param int $storeId
     * @return string
     */
    private function resolveLanguageCode(int $storeId): string
    {
        $locale = (string) $this->scopeConfig->getValue(
            'general/locale/code',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $locale !== '' ? strtolower(substr($locale, 0, 2)) : 'en';
    }

    /**
     * @param int $storeId
     * @return string
     */
    private function resolveTimeZone(int $storeId): string
    {
        return (string) $this->scopeConfig->getValue(
            'general/locale/timezone',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @param Customer $customer
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    // @phpstan-ignore-next-line
    private function resolveMarketId(Customer $customer): string
    {
        try {
            $website = $this->storeManager->getWebsite((int) $customer->getWebsiteId());
            return $website->getCode();
        } catch (NoSuchEntityException) {
            return (string) $customer->getWebsiteId();
        }
    }
}
