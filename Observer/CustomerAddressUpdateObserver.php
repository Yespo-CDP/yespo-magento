<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressSnapshotRegistry;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Re-syncs the contact when a mapped address field changes.
 */
class CustomerAddressUpdateObserver implements ObserverInterface
{
    private const TRACKING_TOPIC = 'yespo.event.publish';

    /** @var string[] */
    private const WATCHED_ADDRESS_FIELDS = ['street', 'city', 'region', 'postcode', 'country_id'];

    /**
     * @param Config $config
     * @param Publisher $publisher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param CustomerFactory $customerFactory
     * @param CustomerResource $customerResource
     * @param RealtimeSyncDispatcher $syncDispatcher
     * @param IdentityResolver $identityResolver
     * @param CustomerDataBuilder $customerDataBuilder
     * @param ScCookieReader $scCookieReader
     * @param StorefrontGuard $storefrontGuard
     * @param AddressSnapshotRegistry $snapshots
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly CustomerFactory $customerFactory,
        private readonly CustomerResource $customerResource,
        private readonly RealtimeSyncDispatcher $syncDispatcher,
        private readonly IdentityResolver $identityResolver,
        private readonly CustomerDataBuilder $customerDataBuilder,
        private readonly ScCookieReader $scCookieReader,
        private readonly StorefrontGuard $storefrontGuard,
        private readonly AddressSnapshotRegistry $snapshots
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $address = $this->savedAddress($observer);
            if ($address === null) {
                return;
            }

            $stored = $this->snapshots->take((int) $address->getId());

            $trackPhone     = $this->isTrackedPhoneChange($address, $stored);
            $syncOnUpdate   = $this->config->isSyncOnUpdateEnabled();
            $contentChanged = $syncOnUpdate && $this->hasRelevantChange($address, $stored);
            $defaultFlagSet = $syncOnUpdate && $this->hasTrackedDefaultFlag($address);
            if (!$trackPhone && !$contentChanged && !$defaultFlagSet) {
                return;
            }

            $this->handleChange($address, $stored, $trackPhone, $contentChanged, $defaultFlagSet);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerAddressUpdateObserver: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param Observer $observer
     * @return Address|null
     */
    private function savedAddress(Observer $observer): ?Address
    {
        if (!$this->syncDispatcher->isTracking()) {
            return null;
        }

        $address = $observer->getData('customer_address');
        if (!$address instanceof Address || (int) $address->getCustomerId() <= 0) {
            return null;
        }

        return $address;
    }

    /**
     * @param Address $address
     * @param array<string, mixed>|null $stored
     * @param bool $trackPhone
     * @param bool $contentChanged
     * @param bool $defaultFlagSet
     * @return void
     */
    private function handleChange(
        Address $address,
        ?array $stored,
        bool $trackPhone,
        bool $contentChanged,
        bool $defaultFlagSet
    ): void {
        $customerId = (int) $address->getCustomerId();
        $customer   = $this->customerFactory->create();
        $this->customerResource->load($customer, $customerId);
        if (!$customer->getId()) {
            return;
        }

        $sourceChanged  = $contentChanged && $this->isPhoneSource($customer, $address);
        $movesDefault   = $defaultFlagSet && $this->changesTrackedDefault($customer, $address);
        $gainsDefault   = $defaultFlagSet && $this->setsFirstDefault($customer, $address);
        $leavesShipping = $gainsDefault && $this->replacesShippingFallback($customer, $address);

        if ($trackPhone && $this->websiteScopeValidator->isCurrentStoreAllowed()) {
            $this->trackCustomerData($customer, $address);
        }

        if (($sourceChanged || $movesDefault || $gainsDefault)
            && $this->websiteScopeValidator->isCustomerWebsiteAllowed((int) $customer->getWebsiteId())
        ) {
            $this->syncDispatcher->customer(
                $customerId,
                (int) $customer->getStoreId(),
                $movesDefault || $leavesShipping || $this->clearsAValue($address, $stored)
            );
        }
    }

    /**
     * @param Address $address
     * @param array<string, mixed>|null $stored
     * @return bool
     */
    private function isTrackedPhoneChange(Address $address, ?array $stored): bool
    {
        return $this->config->isEnabled()
            && $this->config->isWebTrackingEnabled()
            && $this->config->isCustomerDataTrackingEnabled()
            && $this->config->isSyncPhoneEnabled()
            && $this->config->getPhoneAttributeCode() === ''
            && $this->hasChanged($address, 'telephone', $stored)
            && $this->isOwnRequest((int) $address->getCustomerId());
    }

    /**
     * @param int $customerId
     * @return bool
     */
    private function isOwnRequest(int $customerId): bool
    {
        return $this->storefrontGuard->isOwnStorefrontSession($customerId)
            || $this->storefrontGuard->isOwnApiRequest($customerId);
    }

    /**
     * @param Customer $customer
     * @param Address $address
     * @return void
     */
    private function trackCustomerData(Customer $customer, Address $address): void
    {
        try {
            $storeId = (int) $customer->getStoreId();
            if (!$this->isPhoneSource($customer, $address)) {
                return;
            }

            $identity = $this->identityResolver->resolve(
                (int) $customer->getId(),
                (string) $customer->getData('email'),
                (string) $customer->getData('firstname'),
                (string) $customer->getData('lastname'),
                (string) $address->getData('telephone'),
                $storeId
            );

            $customerId = (int) $customer->getId();
            $scCookie   = $this->storefrontGuard->isOwnStorefrontSession($customerId)
                || $this->storefrontGuard->isOwnSessionApiRequest($customerId)
                ? $this->scCookieReader->read()
                : '';
            $this->publisher->publish(
                self::TRACKING_TOPIC,
                $this->customerDataBuilder->build($storeId, $identity, $scCookie !== '' ? $scCookie : null)
            );
        } catch (\Throwable $e) {
            $this->logger->error('CustomerAddressUpdateObserver (tracking): ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param Customer $customer
     * @param Address $address
     * @return bool
     */
    private function isPhoneSource(Customer $customer, Address $address): bool
    {
        if ($this->isDefaultFor($customer, $address, 'billing')) {
            return true;
        }

        return $this->isDefaultFor($customer, $address, 'shipping') && (int) $customer->getData('default_billing') <= 0;
    }

    /**
     * @param Customer $customer
     * @param Address $address
     * @param string $type
     * @return bool
     */
    private function isDefaultFor(Customer $customer, Address $address, string $type): bool
    {
        $defaultId = (int) $customer->getData('default_' . $type);

        return (bool) $address->getData('is_default_' . $type)
            || ($defaultId > 0 && $defaultId === (int) $address->getId());
    }

    /**
     * @param Address $address
     * @return bool
     */
    private function hasTrackedDefaultFlag(Address $address): bool
    {
        $usesAddress = $this->config->isSyncAddressEnabled()
            || ($this->config->isSyncPhoneEnabled() && $this->config->getPhoneAttributeCode() === '');

        return $usesAddress
            && ($address->getData('is_default_billing') !== null || $address->getData('is_default_shipping') !== null);
    }

    /**
     * @param Customer $customer
     * @param Address $address
     * @return bool
     */
    private function changesTrackedDefault(Customer $customer, Address $address): bool
    {
        $addressId = (int) $address->getId();
        foreach (['billing', 'shipping'] as $type) {
            $flag = $address->getData('is_default_' . $type);
            if ($flag === null) {
                continue;
            }

            $currentDefaultId = (int) $customer->getData('default_' . $type);
            if ((bool) $flag) {
                if ($currentDefaultId > 0 && $currentDefaultId !== $addressId) {
                    return true;
                }
            } elseif ($currentDefaultId === $addressId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Customer $customer
     * @param Address $address
     * @return bool
     */
    private function setsFirstDefault(Customer $customer, Address $address): bool
    {
        foreach (['billing', 'shipping'] as $type) {
            if ((bool) $address->getData('is_default_' . $type) && (int) $customer->getData('default_' . $type) <= 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Customer $customer
     * @param Address $address
     * @return bool
     */
    private function replacesShippingFallback(Customer $customer, Address $address): bool
    {
        $shippingId = (int) $customer->getData('default_shipping');

        return (bool) $address->getData('is_default_billing')
            && (int) $customer->getData('default_billing') <= 0
            && $shippingId > 0
            && $shippingId !== (int) $address->getId();
    }

    /**
     * @param Address $address
     * @param array<string, mixed>|null $stored
     * @return bool
     */
    private function hasRelevantChange(Address $address, ?array $stored): bool
    {
        if ($this->config->isSyncAddressEnabled()) {
            foreach (self::WATCHED_ADDRESS_FIELDS as $field) {
                if ($this->hasChanged($address, $field, $stored)) {
                    return true;
                }
            }
        }

        if ($this->config->isSyncPhoneEnabled()
            && $this->config->getPhoneAttributeCode() === ''
            && $this->hasChanged($address, 'telephone', $stored)
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param Address $address
     * @param array<string, mixed>|null $stored
     * @return bool
     */
    private function clearsAValue(Address $address, ?array $stored): bool
    {
        $fields = $this->config->isSyncAddressEnabled() ? self::WATCHED_ADDRESS_FIELDS : [];
        if ($this->config->isSyncPhoneEnabled() && $this->config->getPhoneAttributeCode() === '') {
            $fields[] = 'telephone';
        }

        foreach ($fields as $field) {
            $old = $stored !== null && array_key_exists($field, $stored) ? $stored[$field] : $address->getOrigData($field);
            if ($this->normalize($old) !== '' && $this->normalize($address->getData($field)) === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Address $address
     * @param string $field
     * @param array<string, mixed>|null $stored
     * @return bool
     */
    private function hasChanged(Address $address, string $field, ?array $stored): bool
    {
        if ($stored === null || !array_key_exists($field, $stored)) {
            return $address->dataHasChangedFor($field);
        }

        return $this->normalize($address->getData($field)) !== $this->normalize($stored[$field]);
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function normalize(mixed $value): string
    {
        if (is_array($value)) {
            $value = implode("\n", array_map(static fn ($line): string => (string) $line, $value));
        }

        return trim(is_scalar($value) ? (string) $value : '');
    }
}
