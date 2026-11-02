<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Tracking\StorefrontGuard;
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
     * @return StorefrontGuard
     */
    private function makeGuard(string $areaCode, string $route = 'checkout', int $assistingAdminId = 0): StorefrontGuard
    {
        $state = $this->createMock(State::class);
        $state->method('getAreaCode')->willReturn($areaCode);
        $request = $this->createMock(RequestInterface::class);
        $request->method('getModuleName')->willReturn($route);
        $session = $this->createMock(CustomerSession::class);
        $session->method('getData')->willReturnCallback(
            static fn (string $key = ''): ?int => $key === 'logged_as_customer_admind_id' ? $assistingAdminId : null
        );
        return new StorefrontGuard($state, $request, $session);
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
            $this->createMock(CustomerSession::class)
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
}
