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
use Yespo\Cdp\Model\Contact\ContactNameValidator;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RealtimeSyncDispatcher;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Queues a contact sync when a customer is saved with changed synced fields.
 */
class CustomerUpdateObserver implements ObserverInterface
{
    private const TRACKING_TOPIC = 'yespo.event.publish';

    private const QUEUED_CAP = 10000;

    /**
     * @var array<int, string>
     */
    private static array $queued = [];

    /**
     * @param Config $config
     * @param Publisher $publisher
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param RealtimeSyncDispatcher $syncDispatcher
     * @param CustomerDataBuilder $customerDataBuilder
     * @param IdentityResolver $identityResolver
     * @param ScCookieReader $scCookieReader
     * @param StorefrontGuard $storefrontGuard
     * @param ContactNameValidator $nameValidator
     */
    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly RealtimeSyncDispatcher $syncDispatcher,
        private readonly CustomerDataBuilder $customerDataBuilder,
        private readonly IdentityResolver $identityResolver,
        private readonly ScCookieReader $scCookieReader,
        private readonly StorefrontGuard $storefrontGuard,
        private readonly ContactNameValidator $nameValidator
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $customer = $this->savedCustomer($observer);
            if ($customer === null) {
                return;
            }

            if (!$this->hasRelevantChange($customer)) {
                return;
            }

            if ($this->websiteScopeValidator->isCurrentStoreAllowed()) {
                $this->trackCustomerData($customer);
            }

            if ($this->config->isSyncOnUpdateEnabled()
                && $this->websiteScopeValidator->isCustomerWebsiteAllowed((int) $customer->getWebsiteId())
                && !$this->isQueuedAlready($customer)
            ) {
                $this->queueSync($customer);
            }
        } catch (\Throwable $e) {
            $this->logger->error('CustomerUpdateObserver: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param Observer $observer
     * @return Customer|null
     */
    private function savedCustomer(Observer $observer): ?Customer
    {
        if (!$this->syncDispatcher->isTracking()) {
            return null;
        }

        $customer = $observer->getData('customer');
        if (!$customer instanceof Customer || (int) $customer->getId() <= 0) {
            return null;
        }

        return $customer;
    }

    /**
     * @param Customer $customer
     * @return bool
     */
    private function isQueuedAlready(Customer $customer): bool
    {
        $customerId  = (int) $customer->getId();
        $fingerprint = $this->fingerprint($customer);
        if ((self::$queued[$customerId] ?? null) === $fingerprint) {
            return true;
        }
        if (count(self::$queued) >= self::QUEUED_CAP) {
            self::$queued = [];
        }
        self::$queued[$customerId] = $fingerprint;

        return false;
    }

    /**
     * @param Customer $customer
     * @return void
     */
    private function queueSync(Customer $customer): void
    {
        $this->syncDispatcher->customer(
            (int) $customer->getId(),
            (int) $customer->getStoreId(),
            $this->clearsAValue($customer)
        );
    }

    /**
     * @param Customer $customer
     * @return bool
     */
    private function clearsAValue(Customer $customer): bool
    {
        if (empty($customer->getOrigData())) {
            return false;
        }

        foreach ($this->watchedFields($customer) as $field) {
            if (!$customer->dataHasChangedFor($field)) {
                continue;
            }
            if ($field === 'default_billing' || $field === 'default_shipping') {
                return true;
            }

            $new = $this->normalize($customer->getData($field));
            $old = $this->normalize($customer->getOrigData($field));
            if ($old !== '' && $new === '') {
                return true;
            }
            if (($field === 'firstname' || $field === 'lastname')
                && $this->nameValidator->sanitize($new, $field === 'firstname') === null
                && $this->nameValidator->sanitize($old, $field === 'firstname') !== null
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function normalize(mixed $value): string
    {
        if (is_array($value)) {
            $value = implode(',', array_map(static fn ($item): string => is_scalar($item) ? (string) $item : '', $value));
        }

        return trim(is_scalar($value) ? (string) $value : '');
    }

    /**
     * @param Customer $customer
     * @return string[]
     */
    private function watchedFields(Customer $customer): array
    {
        $storeId = (int) $customer->getStoreId();
        $watched = ['firstname', 'lastname', 'email'];

        $phoneAttributeCode = $this->config->getPhoneAttributeCode($storeId);
        if ($this->config->isSyncPhoneEnabled($storeId) && $phoneAttributeCode !== '') {
            $watched[] = $phoneAttributeCode;
        }

        $addressFeedsContact = $this->config->isSyncAddressEnabled($storeId)
            || ($this->config->isSyncPhoneEnabled($storeId) && $phoneAttributeCode === '');
        if ($addressFeedsContact) {
            $watched[] = 'default_billing';
            $watched[] = 'default_shipping';
        }

        $watched = array_merge($watched, array_keys($this->config->getContactFieldsMapping($storeId)));

        return array_values(array_unique($watched));
    }

    /**
     * @param Customer $customer
     * @return bool
     */
    private function hasRelevantChange(Customer $customer): bool
    {
        foreach ($this->watchedFields($customer) as $field) {
            if ($customer->dataHasChangedFor($field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Customer $customer
     * @return string
     */
    private function fingerprint(Customer $customer): string
    {
        $values = [];
        foreach ($this->watchedFields($customer) as $field) {
            $values[$field] = $customer->getData($field);
        }

        return hash('sha256', (string) json_encode($values));
    }

    /**
     * @param Customer $customer
     * @return void
     */
    private function trackCustomerData(Customer $customer): void
    {
        try {
            if (!$this->config->isEnabled()
                || !$this->config->isWebTrackingEnabled()
                || !$this->config->isCustomerDataTrackingEnabled()
            ) {
                return;
            }
            $customerId = (int) $customer->getId();
            $ownSession = $this->storefrontGuard->isOwnStorefrontSession($customerId);
            if (!$ownSession && !$this->storefrontGuard->isOwnApiRequest($customerId)) {
                return;
            }
            if (empty($customer->getOrigData())) {
                return;
            }

            $storeId  = (int) $customer->getStoreId();
            $identity = $this->identityResolver->resolveForCustomer($customer);

            $scCookie = $ownSession || $this->storefrontGuard->isOwnSessionApiRequest($customerId)
                ? $this->scCookieReader->read()
                : '';
            $payload  = $this->customerDataBuilder->build(
                $storeId,
                $identity,
                $scCookie !== '' ? $scCookie : null
            );

            $this->publisher->publish(self::TRACKING_TOPIC, $payload);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerUpdateObserver (tracking): ' . ThrowableFormatter::describe($e));
        }
    }
}
