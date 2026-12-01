<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;

/**
 * Tells whether the request is the customer's own storefront session.
 */
class StorefrontGuard
{
    private const LOGIN_AS_CUSTOMER_ROUTE = 'loginascustomer';

    private const SESSION_ASSISTING_ADMIN_ID = 'logged_as_customer_admind_id';

    /**
     * @param State $appState
     * @param RequestInterface $request
     * @param CustomerSession $customerSession
     * @param UserContextInterface $userContext
     */
    public function __construct(
        private readonly State $appState,
        private readonly RequestInterface $request,
        private readonly CustomerSession $customerSession,
        private readonly UserContextInterface $userContext
    ) {
    }

    /**
     * @return bool
     */
    public function isCustomerSession(): bool
    {
        return $this->isStorefront() && !$this->isAssistedSession();
    }

    /**
     * @param int $customerId
     * @return bool
     */
    public function isOwnStorefrontSession(int $customerId): bool
    {
        try {
            return $customerId > 0
                && $this->isCustomerSession()
                && (int) $this->customerSession->getCustomerId() === $customerId;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param int $customerId
     * @return bool
     */
    public function isOwnApiRequest(int $customerId): bool
    {
        try {
            $area = $this->appState->getAreaCode();
            if ($area !== Area::AREA_WEBAPI_REST && $area !== Area::AREA_GRAPHQL) {
                return false;
            }
            return $customerId > 0
                && (int) $this->userContext->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
                && (int) $this->userContext->getUserId() === $customerId;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param int $customerId
     * @return bool
     */
    public function isOwnSessionApiRequest(int $customerId): bool
    {
        try {
            return $this->isOwnApiRequest($customerId)
                && !$this->isAssistedSession()
                && (int) $this->customerSession->getCustomerId() === $customerId;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return bool
     */
    public function isAssistedSession(): bool
    {
        try {
            if ($this->request->getModuleName() === self::LOGIN_AS_CUSTOMER_ROUTE) {
                return true;
            }
            return (int) $this->customerSession->getData(self::SESSION_ASSISTING_ADMIN_ID) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return bool
     */
    public function isAdminArea(): bool
    {
        try {
            return $this->appState->getAreaCode() === Area::AREA_ADMINHTML;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return bool
     */
    public function isShopperChannel(): bool
    {
        try {
            $area = $this->appState->getAreaCode();
            if ($area === Area::AREA_FRONTEND) {
                return true;
            }
            if ($area !== Area::AREA_WEBAPI_REST && $area !== Area::AREA_GRAPHQL) {
                return false;
            }
            return !in_array(
                $this->userContext->getUserType(),
                [UserContextInterface::USER_TYPE_ADMIN, UserContextInterface::USER_TYPE_INTEGRATION],
                true
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return bool
     */
    public function isStorefront(): bool
    {
        try {
            return $this->appState->getAreaCode() === Area::AREA_FRONTEND;
        } catch (\Throwable) {
            return false;
        }
    }
}
