<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Sends CustomerData on customer login.
 */
class CustomerLoginObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.event.publish';

    /**
     * @param Config $config
     * @param CustomerDataBuilder $customerDataBuilder
     * @param IdentityResolver $identityResolver
     * @param Publisher $publisher
     * @param ScCookieReader $scCookieReader
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param StorefrontGuard $storefrontGuard
     */
    public function __construct(
        private readonly Config $config,
        private readonly CustomerDataBuilder $customerDataBuilder,
        private readonly IdentityResolver $identityResolver,
        private readonly Publisher $publisher,
        private readonly ScCookieReader $scCookieReader,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly StorefrontGuard $storefrontGuard
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            if (!$this->config->isEnabled()
                || !$this->config->isWebTrackingEnabled()
                || !$this->config->isCustomerDataTrackingEnabled()
            ) {
                return;
            }

            if ($this->storefrontGuard->isAssistedSession()) {
                return;
            }

            $customer = $observer->getEvent()->getData('customer');
            if (!$customer instanceof Customer) {
                return;
            }

            $storeId = (int) $customer->getStoreId();
            if (!$this->websiteScopeValidator->isWebsiteAllowed((int) $customer->getWebsiteId())) {
                return;
            }

            $identity = $this->identityResolver->resolveForCustomer($customer);

            $scCookie = $this->scCookieReader->read();
            $payload  = $this->customerDataBuilder->build(
                $storeId,
                $identity,
                $scCookie !== '' ? $scCookie : null
            );

            $this->publisher->publish(self::TOPIC, $payload);
        } catch (\Throwable $e) {
            $this->logger->error('CustomerLoginObserver: ' . ThrowableFormatter::describe($e));
        }
    }
}
