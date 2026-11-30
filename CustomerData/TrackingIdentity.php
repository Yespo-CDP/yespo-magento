<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\CustomerData;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\CustomerData\SectionSourceInterface;
use Magento\Customer\Model\Session as CustomerSession;

/**
 * Customer data section with the visitor identity for tracking.
 */
class TrackingIdentity implements SectionSourceInterface
{
    /**
     * Fields documented for eS() GeneralInfo; user_name belongs to CustomerData only
     */
    private const GENERAL_INFO_KEYS = ['externalCustomerId', 'user_email', 'user_phone'];

    /**
     * @param CustomerSession $customerSession
     * @param IdentityResolver $identityResolver
     * @param Config $config
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param Logger $logger
     * @param StorefrontGuard $storefrontGuard
     */
    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly IdentityResolver $identityResolver,
        private readonly Config $config,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly Logger $logger,
        private readonly StorefrontGuard $storefrontGuard
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function getSectionData(): array
    {
        try {
            if (!$this->customerSession->isLoggedIn()
                || !$this->config->isEnabled()
                || !$this->config->isWebTrackingEnabled()
                || !$this->websiteScopeValidator->isCurrentStoreAllowed()
                || $this->storefrontGuard->isAssistedSession()
            ) {
                return [];
            }

            $identity = $this->identityResolver->resolveForCustomer($this->customerSession->getCustomer());

            return array_intersect_key($identity, array_flip(self::GENERAL_INFO_KEYS));
        } catch (\Throwable $e) {
            $this->logger->error('TrackingIdentity: ' . ThrowableFormatter::describe($e));
            return [];
        }
    }
}
