<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class StorefrontGuardTest extends TestCase
{
    /**
     * @param string $areaCode
     * @param string $route
     * @param int $assistingAdminId
     * @param int|null $userType
     * @param int|null $userId
     * @param int|null $sessionCustomerId
     * @return StorefrontGuard
     */
    private function makeGuard(
        string $areaCode,
        string $route = 'checkout',
        int $assistingAdminId = 0,
        ?int $userType = null,
        ?int $userId = null,
        ?int $sessionCustomerId = null
    ): StorefrontGuard {
        $state = $this->createMock(State::class);
        $state->method('getAreaCode')->willReturn($areaCode);
        $request = $this->createMock(RequestInterface::class);
        $request->method('getModuleName')->willReturn($route);
        $session = $this->createMock(CustomerSession::class);
        $session->method('getData')->willReturnCallback(
            static fn (string $key = ''): ?int => $key === 'logged_as_customer_admind_id' ? $assistingAdminId : null
        );
        $session->method('getCustomerId')->willReturn($sessionCustomerId);
        $userContext = $this->createMock(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($userType);
        $userContext->method('getUserId')->willReturn($userId);
        return new StorefrontGuard($state, $request, $session, $userContext);
    }

    /**
     * @return void
     */
    public function testFrontendAreaIsTheStorefront(): void
    {
        $this->assertTrue($this->makeGuard(Area::AREA_FRONTEND)->isStorefront());
    }

    /**
     * @return void
     */
    public function testEveryOtherAreaIsNotTheStorefront(): void
    {
        foreach ([
            Area::AREA_ADMINHTML,
            Area::AREA_WEBAPI_REST,
            Area::AREA_WEBAPI_SOAP,
            Area::AREA_GRAPHQL,
            Area::AREA_CRONTAB,
            Area::AREA_GLOBAL,
        ] as $areaCode) {
            $this->assertFalse($this->makeGuard($areaCode)->isStorefront(), $areaCode);
        }
    }

    /**
     * @return void
     */
    public function testUnsetAreaIsNotTheStorefront(): void
    {
        $state = $this->createMock(State::class);
        $state->method('getAreaCode')->willThrowException(new LocalizedException(__('Area code is not set')));

        $guard = new StorefrontGuard(
            $state,
            $this->createMock(RequestInterface::class),
            $this->createMock(CustomerSession::class),
            $this->createMock(UserContextInterface::class)
        );
        $this->assertFalse($guard->isStorefront());
    }

    /**
     * @return void
     */
    public function testTheCustomersOwnStorefrontSessionIsTheCustomerSession(): void
    {
        $guard = $this->makeGuard(Area::AREA_FRONTEND);

        $this->assertFalse($guard->isAssistedSession());
        $this->assertTrue($guard->isCustomerSession());
    }

    /**
     * @return void
     */
    public function testTheLoginAsCustomerRouteIsAnAssistedSession(): void
    {
        $guard = $this->makeGuard(Area::AREA_FRONTEND, 'loginascustomer');

        $this->assertTrue($guard->isAssistedSession());
        $this->assertFalse($guard->isCustomerSession());
    }

    /**
     * @return void
     */
    public function testASessionMarkedByLoginAsCustomerIsAnAssistedSession(): void
    {
        $guard = $this->makeGuard(Area::AREA_FRONTEND, 'checkout', 3);

        $this->assertTrue($guard->isAssistedSession());
        $this->assertFalse($guard->isCustomerSession());
    }

    /**
     * @return void
     */
    public function testTheAdminAreaIsNotACustomerSession(): void
    {
        $guard = $this->makeGuard(Area::AREA_ADMINHTML);

        $this->assertTrue($guard->isAdminArea());
        $this->assertFalse($guard->isCustomerSession());
        $this->assertFalse($this->makeGuard(Area::AREA_FRONTEND)->isAdminArea());
    }

    /**
     * @return void
     */
    public function testTheStorefrontAndTheHeadlessApisAreShopperChannels(): void
    {
        foreach ([Area::AREA_FRONTEND, Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL] as $area) {
            $this->assertTrue($this->makeGuard($area)->isShopperChannel(), $area);
        }
    }

    /**
     * @return void
     */
    public function testTheAdminAndTheCronAreNotShopperChannels(): void
    {
        foreach ([Area::AREA_ADMINHTML, Area::AREA_CRONTAB, Area::AREA_GLOBAL] as $area) {
            $this->assertFalse($this->makeGuard($area)->isShopperChannel(), $area);
        }
    }

    /**
     * @return void
     */
    public function testHeadlessApisCalledByAShopperAreShopperChannels(): void
    {
        foreach ([Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL] as $area) {
            foreach ([UserContextInterface::USER_TYPE_CUSTOMER, UserContextInterface::USER_TYPE_GUEST] as $type) {
                $this->assertTrue($this->makeGuard($area, 'checkout', 0, $type)->isShopperChannel(), $area . '/' . $type);
            }
        }
    }

    /**
     * @return void
     */
    public function testHeadlessApisCalledWithAnAdminOrIntegrationTokenAreNotShopperChannels(): void
    {
        foreach ([Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL] as $area) {
            foreach ([UserContextInterface::USER_TYPE_ADMIN, UserContextInterface::USER_TYPE_INTEGRATION] as $type) {
                $this->assertFalse($this->makeGuard($area, 'checkout', 0, $type)->isShopperChannel(), $area . '/' . $type);
            }
        }
    }

    /**
     * @return void
     */
    public function testTheStorefrontIgnoresTheApiUserType(): void
    {
        $guard = $this->makeGuard(Area::AREA_FRONTEND, 'checkout', 0, UserContextInterface::USER_TYPE_ADMIN);

        $this->assertTrue($guard->isShopperChannel());
    }

    /**
     * @return void
     */
    public function testOwnStorefrontSessionRequiresTheSameLoggedInCustomer(): void
    {
        $this->assertTrue($this->makeGuard(Area::AREA_FRONTEND, 'customer', 0, null, null, 7)->isOwnStorefrontSession(7));
        $this->assertFalse($this->makeGuard(Area::AREA_FRONTEND, 'customer', 0, null, null, 8)->isOwnStorefrontSession(7));
        $this->assertFalse($this->makeGuard(Area::AREA_FRONTEND, 'customer', 0, null, null, null)->isOwnStorefrontSession(7));
        $this->assertFalse($this->makeGuard(Area::AREA_FRONTEND, 'customer', 3, null, null, 7)->isOwnStorefrontSession(7));
        $this->assertFalse($this->makeGuard(Area::AREA_WEBAPI_REST, 'customer', 0, null, null, 7)->isOwnStorefrontSession(7));
    }

    /**
     * @return void
     */
    public function testOwnApiRequestRequiresThatCustomersToken(): void
    {
        $customer = UserContextInterface::USER_TYPE_CUSTOMER;
        $this->assertTrue($this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, $customer, 7)->isOwnApiRequest(7));
        $this->assertTrue($this->makeGuard(Area::AREA_GRAPHQL, 'graphql', 0, $customer, 7)->isOwnApiRequest(7));
        $this->assertFalse($this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, $customer, 8)->isOwnApiRequest(7));
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, UserContextInterface::USER_TYPE_ADMIN, 7)->isOwnApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, UserContextInterface::USER_TYPE_INTEGRATION, 7)->isOwnApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, UserContextInterface::USER_TYPE_GUEST, null)->isOwnApiRequest(7)
        );
        $this->assertFalse($this->makeGuard(Area::AREA_FRONTEND, 'customer', 0, $customer, 7)->isOwnApiRequest(7));
        $this->assertFalse($this->makeGuard(Area::AREA_WEBAPI_SOAP, 'soap', 0, $customer, 7)->isOwnApiRequest(7));
        $this->assertFalse($this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, $customer, 0)->isOwnApiRequest(0));
    }

    /**
     * @return void
     */
    public function testOwnSessionApiRequestNeedsTheCustomersStorefrontSessionBehindTheApiCall(): void
    {
        $customer = UserContextInterface::USER_TYPE_CUSTOMER;

        $this->assertTrue(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, $customer, 7, 7)->isOwnSessionApiRequest(7)
        );
        $this->assertTrue(
            $this->makeGuard(Area::AREA_GRAPHQL, 'graphql', 0, $customer, 7, 7)->isOwnSessionApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, $customer, 7, null)->isOwnSessionApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, $customer, 7, 8)->isOwnSessionApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 55, $customer, 7, 7)->isOwnSessionApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, $customer, 8, 8)->isOwnSessionApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_FRONTEND, 'customer', 0, $customer, 7, 7)->isOwnSessionApiRequest(7)
        );
        $this->assertFalse(
            $this->makeGuard(Area::AREA_WEBAPI_REST, 'V1', 0, UserContextInterface::USER_TYPE_ADMIN, 7, 7)
                ->isOwnSessionApiRequest(7)
        );
    }
}
