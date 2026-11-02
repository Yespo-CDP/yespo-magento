<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Tracking;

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

    /**
     * Session key of the assisting admin ID (sic: "admind")
     */
    private const SESSION_ASSISTING_ADMIN_ID = 'logged_as_customer_admind_id';

    /**
     * @param State $appState
     * @param RequestInterface $request
     * @param CustomerSession $customerSession
     */
    public function __construct(
        private readonly State $appState,
        private readonly RequestInterface $request,
        private readonly CustomerSession $customerSession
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
     * Storefront or the REST / GraphQL API of a headless one.
     *
     * @return bool
     */
    public function isShopperChannel(): bool
    {
        try {
            return in_array(
                $this->appState->getAreaCode(),
                [Area::AREA_FRONTEND, Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL],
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
