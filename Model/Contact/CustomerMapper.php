<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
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
use Magento\Framework\Stdlib\DateTime;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Maps a Magento customer to a Yespo contact.
 */
class CustomerMapper
{
    /**
     * @param Config $config
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param EavConfig $eavConfig
     * @param PhoneNormalizer $phoneNormalizer
     * @param EventManager $eventManager
     * @param DateTime $dateTime
     * @param CustomFieldRegistry $customFieldRegistry
     * @param CustomerPhoneResolver $customerPhoneResolver
     * @param ContactNameValidator $nameValidator
     * @param CustomerStoreResolver $customerStoreResolver
     * @param string[] $additionalContactFields
     */
    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly EavConfig $eavConfig,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly EventManager $eventManager,
        private readonly DateTime $dateTime,
        private readonly CustomFieldRegistry $customFieldRegistry,
        private readonly CustomerPhoneResolver $customerPhoneResolver,
        private readonly ContactNameValidator $nameValidator,
        private readonly CustomerStoreResolver $customerStoreResolver,
        private readonly array $additionalContactFields = []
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
        $storeId = $this->customerStoreResolver->resolve($customer);

        $email = mb_strtolower(trim((string) $customer->getData('email')));

        $contact->setData('externalCustomerId', (string) $customer->getId());
        $firstName = $this->nameValidator->sanitize((string) $customer->getData('firstname'), true);
        if ($firstName !== null) {
            $contact->setData('firstName', $firstName);
        }
        $lastName = $this->nameValidator->sanitize((string) $customer->getData('lastname'), false);
        if ($lastName !== null) {
            $contact->setData('lastName', $lastName);
        }
        $contact->setData('email', $email);

        $channels = [];
        if ($email !== '') {
            $channels[] = ['type' => 'email', 'value' => $email];
        }

        if ($this->config->isSyncPhoneEnabled($storeId)) {
            $phone = $this->resolvePhone($customer, $storeId, $defaultAddress);
            if ($phone !== '') {
                $contact->setData('phone', $phone);
                $channels[] = ['type' => 'sms', 'value' => $phone];
            }
        }
        $contact->setData('channels', $channels);

        if ($this->config->isSyncAddressEnabled($storeId)) {
            $address = $defaultAddress ?? $this->customerPhoneResolver->defaultAddress($customer);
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
     * @param int $websiteId
     * @return string[]
     */
    public function getAttributeCodesToSelect(int $websiteId): array
    {
        $codes = ['firstname', 'lastname', 'email'];
        foreach ($this->getWebsiteStoreIds($websiteId) as $storeId) {
            $phoneAttributeCode = $this->config->getPhoneAttributeCode($storeId);
            if ($phoneAttributeCode !== '' && $this->config->isSyncPhoneEnabled($storeId)) {
                $codes[] = $phoneAttributeCode;
            }
            foreach (array_keys($this->config->getContactFieldsMapping($storeId)) as $attributeCode) {
                $codes[] = (string) $attributeCode;
            }
        }

        return array_values(array_filter(
            array_unique($codes),
            fn (string $code): bool => $this->isCustomerAttribute($code)
        ));
    }

    /**
     * @param int $websiteId
     * @return string[]
     */
    public function getContactFieldsToUpdate(int $websiteId): array
    {
        $fields = ['externalCustomerId', 'firstName', 'lastName', 'email', 'languageCode', 'timeZone'];
        foreach ($this->getWebsiteStoreIds($websiteId) as $storeId) {
            if ($this->config->isSyncPhoneEnabled($storeId)) {
                $fields[] = 'sms';
            }
            if ($this->config->isSyncAddressEnabled($storeId)) {
                array_push($fields, 'address', 'town', 'region', 'postcode', 'countryCode');
            }
        }

        return array_values(array_unique(array_merge($fields, $this->additionalContactFields)));
    }

    /**
     * @param int $websiteId
     * @return array<int, int|null>
     */
    private function getWebsiteStoreIds(int $websiteId): array
    {
        try {
            $website = $this->storeManager->getWebsite($websiteId);
            /** @var \Magento\Store\Model\Website $website */
            $storeIds = array_map('intval', array_values($website->getStoreIds()));
        } catch (\Throwable) {
            $storeIds = [];
        }

        return $storeIds !== [] ? $storeIds : [null];
    }

    /**
     * @param string $code
     * @return bool
     */
    private function isCustomerAttribute(string $code): bool
    {
        try {
            $attribute = $this->eavConfig->getAttribute('customer', $code);
            return $attribute !== false && (int) $attribute->getId() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param Customer $customer
     * @param int $storeId
     * @param Address|null $defaultAddress
     * @return string
     */
    private function resolvePhone(Customer $customer, int $storeId, ?Address $defaultAddress = null): string
    {
        $raw     = $this->customerPhoneResolver->resolveRaw($customer, $defaultAddress);
        return $raw !== '' ? $this->phoneNormalizer->normalize($raw) : '';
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
            if (is_array($optionText)) {
                $labels = array_filter(
                    array_map(static fn ($label): string => trim((string) $label), $optionText),
                    static fn (string $label): bool => $label !== ''
                );
                if ($labels !== []) {
                    return implode(', ', $labels);
                }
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
}
