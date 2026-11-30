<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use PHPUnit\Framework\Attributes\DataProvider;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\PurchasedItemsBuilder;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\Tracking\TrackedOrderRegistry;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\OrderPlacedObserver;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderPlacedObserverTest extends TestCase
{
    private StorefrontGuard&MockObject $storefrontGuard;

    private Config&MockObject $config;
    private PurchasedItemsBuilder&MockObject $purchasedItemsBuilder;
    private IdentityResolver&MockObject $identityResolver;
    private Publisher&MockObject $publisher;
    private CookieManagerInterface&MockObject $cookieManager;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private CustomerRegistry&MockObject $customerRegistry;
    private CustomerDataBuilder&MockObject $customerDataBuilder;
    private TrackedOrderRegistry&MockObject $trackedOrders;
    private OrderPlacedObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->storefrontGuard = $this->createMock(StorefrontGuard::class);
        $this->trackedOrders   = $this->createMock(TrackedOrderRegistry::class);
        $this->trackedOrders->method('claim')->willReturn(true);
        $this->config                = $this->createMock(Config::class);
        $this->purchasedItemsBuilder = $this->createMock(PurchasedItemsBuilder::class);
        $this->identityResolver      = $this->createMock(IdentityResolver::class);
        $this->publisher             = $this->createMock(Publisher::class);
        $this->cookieManager         = $this->createMock(CookieManagerInterface::class);
        $this->logger                = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->customerRegistry      = $this->createMock(CustomerRegistry::class);
        $this->customerDataBuilder   = $this->createMock(CustomerDataBuilder::class);

        $this->observer = new OrderPlacedObserver(
            $this->config,
            $this->purchasedItemsBuilder,
            $this->identityResolver,
            $this->publisher,
            new ScCookieReader($this->cookieManager),
            $this->logger,
            $this->websiteScopeValidator,
            $this->customerRegistry,
            $this->customerDataBuilder,
            $this->storefrontGuard,
            $this->trackedOrders
        );
    }

    /**
     * @param (Order&MockObject)|null $order
     * @return Observer
     */
    private function makeObserver(?Order $order): Observer
    {
        $event = $this->getMockBuilder(Event::class)->disableOriginalConstructor()->getMock();
        $event->method('getData')->with('order')->willReturn($order);

        $observer = $this->getMockBuilder(Observer::class)->disableOriginalConstructor()->getMock();
        $observer->method('getEvent')->willReturn($event);
        return $observer;
    }

    /**
     * @param int $websiteId
     * @return Order&MockObject
     */
    private function makeOrder(int $websiteId = 1): Order&MockObject
    {
        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getWebsiteId')->willReturn($websiteId);

        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getStore')->willReturn($store);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getId')->willReturn(77);
        $order->method('getCustomerId')->willReturn(5);
        $order->method('getCustomerEmail')->willReturn('john@example.com');
        $order->method('getData')->willReturnCallback(
            static fn ($key = null): ?bool => $key === OrderPlacedObserver::PLACED_FLAG ? true : null
        );
        return $order;
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenPurchasedItemsTrackingDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteReadsTheTrackingTogglesOfTheOrdersStore(): void
    {
        $this->config->expects($this->once())->method('isEnabled')->with(1)->willReturn(true);
        $this->config->expects($this->once())->method('isWebTrackingEnabled')->with()->willReturn(true);
        $this->config->expects($this->once())->method('isPurchasedItemsTrackingEnabled')->with()->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecutePublishesToTrackingTopicOnHappyPath(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->purchasedItemsBuilder->method('build')->willReturn(['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.event.publish', ['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecutePublishesNothingWhenTheOrderWasAlreadyReported(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->purchasedItemsBuilder->method('build')->willReturn(['TrackedOrderId' => 'abc', 'GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $trackedOrders = $this->createMock(TrackedOrderRegistry::class);
        $trackedOrders->expects($this->once())->method('claim')->with(77, 'abc')->willReturn(false);
        $this->observer = $this->observerWith($trackedOrders);

        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteReleasesTheOrderWhenPublishingFails(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->purchasedItemsBuilder->method('build')->willReturn(['TrackedOrderId' => 'abc', 'GeneralInfo' => ['eventName' => 'PurchasedItems']]);
        $this->publisher->method('publish')->willThrowException(new \RuntimeException('broker down'));

        $trackedOrders = $this->createMock(TrackedOrderRegistry::class);
        $trackedOrders->method('claim')->willReturn(true);
        $trackedOrders->expects($this->once())->method('release')->with(77);
        $this->observer = $this->observerWith($trackedOrders);

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @param TrackedOrderRegistry $trackedOrders
     * @return OrderPlacedObserver
     */
    private function observerWith(TrackedOrderRegistry $trackedOrders): OrderPlacedObserver
    {
        return new OrderPlacedObserver(
            $this->config,
            $this->purchasedItemsBuilder,
            $this->identityResolver,
            $this->publisher,
            new ScCookieReader($this->cookieManager),
            $this->logger,
            $this->websiteScopeValidator,
            $this->customerRegistry,
            $this->customerDataBuilder,
            $this->storefrontGuard,
            $trackedOrders
        );
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: string|null}>
     */
    public static function browserCookieProvider(): array
    {
        return [
            'the customer on the storefront' => [false, false, 'browser-sc'],
            'an order created in the admin'  => [true, false, null],
            'an admin logged in as the customer' => [false, true, null],
        ];
    }

    /**
     * The browser cookie goes with the purchase only when the browser is the customer's
     *
     * @param bool $adminArea
     * @param bool $assisted
     * @param string|null $expectedCookie
     * @return void
     * @dataProvider browserCookieProvider
     */
    #[DataProvider('browserCookieProvider')]
    public function testExecuteSendsTheBrowserCookieOnlyFromTheCustomersOwnBrowser(
        bool $adminArea,
        bool $assisted,
        ?string $expectedCookie
    ): void {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->storefrontGuard->method('isAdminArea')->willReturn($adminArea);
        $this->storefrontGuard->method('isAssistedSession')->willReturn($assisted);
        $this->cookieManager->method('getCookie')->willReturn('browser-sc');

        $this->purchasedItemsBuilder->expects($this->once())->method('build')
            ->with($this->anything(), $this->anything(), $expectedCookie)
            ->willReturn(['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotGenerateFakeExternalCustomerIdForGuests(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);

        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getWebsiteId')->willReturn(1);
        $guestOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $guestOrder->method('getStore')->willReturn($store);
        $guestOrder->method('getStoreId')->willReturn(1);
        $guestOrder->method('getCustomerId')->willReturn(null);
        $guestOrder->method('getCustomerEmail')->willReturn('guest@example.com');
        $guestOrder->method('getCustomerIsGuest')->willReturn(true);
        $guestOrder->method('getData')->willReturnCallback(
            static fn ($key = null): ?bool => $key === OrderPlacedObserver::PLACED_FLAG ? true : null
        );

        $this->customerRegistry->expects($this->never())->method('retrieve');

        $this->identityResolver->expects($this->once())->method('resolve')
            ->with(null, 'guest@example.com', '', '', '', 1)
            ->willReturn(['user_email' => 'guest@example.com']);

        $this->observer->execute($this->makeObserver($guestOrder));
    }

    /**
     * @return void
     */
    public function testExecuteIgnoresAnOrderThatWasNotPlacedInThisRequest(): void
    {
        $this->enableTracking();
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getData')->willReturn(null);

        $this->purchasedItemsBuilder->expects($this->never())->method('build');
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeObserver($order));
    }

    /**
     * @return void
     */
    public function testExecuteClearsThePlacedFlagSoALaterSaveIsNotReportedAgain(): void
    {
        $order = $this->makeOrder();
        $order->expects($this->once())->method('unsetData')->with(OrderPlacedObserver::PLACED_FLAG);
        $this->config->method('isEnabled')->willReturn(false);

        $this->observer->execute($this->makeObserver($order));
    }

    /**
     * @return void
     */
    public function testExecuteCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('OrderPlacedObserver'));

        $this->observer->execute($this->makeObserver($this->makeOrder()));
        $this->assertTrue(true);
    }

    /**
     * @return void
     */
    public function testExecuteResolvesRegisteredCustomerIdentityFromAccount(): void
    {
        $this->enableTracking();
        $customer = $this->createMock(Customer::class);
        $this->customerRegistry->method('retrieve')->with('5')->willReturn($customer);
        $this->identityResolver->method('resolve')
            ->willReturn(['externalCustomerId' => '5', 'user_phone' => '380509999999']);
        $this->identityResolver->method('resolveForCustomer')->with($customer)
            ->willReturn(['externalCustomerId' => '5', 'user_email' => 'john@example.com', 'user_phone' => '380501111111']);

        $this->purchasedItemsBuilder->expects($this->once())->method('build')
            ->with(
                $this->anything(),
                ['externalCustomerId' => '5', 'user_email' => 'john@example.com', 'user_phone' => '380501111111']
            )
            ->willReturn([]);

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteFallsBackToOrderPhoneWhenAccountHasNone(): void
    {
        $this->enableTracking();
        $this->customerRegistry->method('retrieve')->willReturn($this->createMock(Customer::class));
        $this->identityResolver->method('resolve')
            ->willReturn(['externalCustomerId' => '5', 'user_phone' => '380509999999']);
        $this->identityResolver->method('resolveForCustomer')
            ->willReturn(['externalCustomerId' => '5', 'user_email' => 'john@example.com']);

        $this->purchasedItemsBuilder->expects($this->once())->method('build')
            ->with(
                $this->anything(),
                ['externalCustomerId' => '5', 'user_email' => 'john@example.com', 'user_phone' => '380509999999']
            )
            ->willReturn([]);

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteFallsBackToOrderIdentityWhenCustomerCannotBeLoaded(): void
    {
        $this->enableTracking();
        $this->customerRegistry->method('retrieve')->willThrowException(new \RuntimeException('gone'));
        $this->identityResolver->method('resolve')->willReturn(['externalCustomerId' => '5']);
        $this->identityResolver->expects($this->never())->method('resolveForCustomer');

        $this->purchasedItemsBuilder->expects($this->once())->method('build')
            ->with($this->anything(), ['externalCustomerId' => '5'])
            ->willReturn([]);
        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return void
     */
    public function testExecutePublishesGuestCustomerDataAheadOfPurchasedItemsInOneBatch(): void
    {
        $this->enableTracking();
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->config->method('getCustomerDataLeadMs')->willReturn(1000);
        $identity = ['user_email' => 'guest@example.com', 'user_name' => 'Guest Buyer'];
        $this->identityResolver->method('resolve')->willReturn($identity);
        $this->customerDataBuilder->expects($this->once())->method('build')
            ->with(1, $identity, null)
            ->willReturn(['GeneralInfo' => ['eventName' => 'CustomerData']]);
        $this->purchasedItemsBuilder->method('build')->willReturn(['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->publisher->expects($this->once())->method('publish')->with('yespo.event.publish', [
            'batch'   => [
                ['GeneralInfo' => ['eventName' => 'CustomerData']],
                ['GeneralInfo' => ['eventName' => 'PurchasedItems']],
            ],
            'delayMs' => 1000,
        ]);

        $this->observer->execute($this->makeObserver($this->makeGuestOrder()));
    }

    /**
     * @return void
     */
    public function testExecutePublishesOnlyPurchasedItemsForGuestWhenCustomerDataTrackingDisabled(): void
    {
        $this->enableTracking();
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(false);
        $this->identityResolver->method('resolve')->willReturn(['user_email' => 'guest@example.com']);
        $this->customerDataBuilder->expects($this->never())->method('build');
        $this->purchasedItemsBuilder->method('build')->willReturn(['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.event.publish', ['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->observer->execute($this->makeObserver($this->makeGuestOrder()));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotPrependCustomerDataForRegisteredCustomer(): void
    {
        $this->enableTracking();
        $this->config->method('isCustomerDataTrackingEnabled')->willReturn(true);
        $this->customerRegistry->method('retrieve')->willReturn($this->createMock(Customer::class));
        $this->identityResolver->method('resolveForCustomer')->willReturn(['user_email' => 'john@example.com']);
        $this->customerDataBuilder->expects($this->never())->method('build');
        $this->purchasedItemsBuilder->method('build')->willReturn(['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.event.publish', ['GeneralInfo' => ['eventName' => 'PurchasedItems']]);

        $this->observer->execute($this->makeObserver($this->makeOrder()));
    }

    /**
     * @return Order&MockObject
     */
    private function makeGuestOrder(): Order&MockObject
    {
        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getWebsiteId')->willReturn(1);

        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getStore')->willReturn($store);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getCustomerId')->willReturn(null);
        $order->method('getCustomerEmail')->willReturn('guest@example.com');
        $order->method('getCustomerIsGuest')->willReturn(true);
        $order->method('getData')->willReturnCallback(
            static fn ($key = null): ?bool => $key === OrderPlacedObserver::PLACED_FLAG ? true : null
        );
        return $order;
    }

    /**
     * @return void
     */
    private function enableTracking(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isPurchasedItemsTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
    }
}
