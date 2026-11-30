<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Plugin\Wishlist;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Product\ConfigurableVariantResolver;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\Tracking\WishlistEventBuilder;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Plugin\Wishlist\TrackAddedItem;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\DataObject;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Wishlist\Model\Item as WishlistItem;
use Magento\Wishlist\Model\Wishlist;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TrackAddedItemTest extends TestCase
{
    private StorefrontGuard&MockObject $storefrontGuard;
    private Config&MockObject $config;
    private WishlistEventBuilder&MockObject $wishlistEventBuilder;
    private IdentityResolver&MockObject $identityResolver;
    private CustomerRegistry&MockObject $customerRegistry;
    private Publisher&MockObject $publisher;
    private CookieManagerInterface&MockObject $cookieManager;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private ConfigurableVariantResolver&MockObject $variantResolver;
    private TrackAddedItem $plugin;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->storefrontGuard = $this->createMock(StorefrontGuard::class);
        $this->storefrontGuard->method('isShopperChannel')->willReturn(true);
        $this->storefrontGuard->method('isAssistedSession')->willReturn(false);
        $this->config               = $this->createMock(Config::class);
        $this->wishlistEventBuilder = $this->createMock(WishlistEventBuilder::class);
        $this->identityResolver     = $this->createMock(IdentityResolver::class);
        $this->customerRegistry     = $this->createMock(CustomerRegistry::class);
        $this->publisher            = $this->createMock(Publisher::class);
        $this->cookieManager        = $this->createMock(CookieManagerInterface::class);
        $this->logger               = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->variantResolver      = $this->createMock(ConfigurableVariantResolver::class);
        $this->variantResolver->method('resolve')->willReturnArgument(0);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->plugin = new TrackAddedItem(
            $this->config,
            $this->wishlistEventBuilder,
            $this->identityResolver,
            $this->customerRegistry,
            $storeManager,
            $this->publisher,
            new ScCookieReader($this->cookieManager),
            $this->logger,
            $this->websiteScopeValidator,
            $this->variantResolver,
            $this->storefrontGuard
        );
    }

    /**
     * @return void
     */
    private function enableTracking(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isAddToWishlistTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(true);
    }

    /**
     * @param int $customerId
     * @return Wishlist&MockObject
     */
    private function makeWishlist(int $customerId = 7): Wishlist&MockObject
    {
        $wishlist = $this->getMockBuilder(Wishlist::class)->disableOriginalConstructor()->onlyMethods(['getData'])->getMock();
        $wishlist->method('getData')->willReturnCallback(
            static fn (string $key = '') => $key === 'customer_id' ? $customerId : null
        );
        return $wishlist;
    }

    /**
     * @param string $type
     * @param array<string, mixed> $buyRequest
     * @param (Product&MockObject)|null $product
     * @return WishlistItem&MockObject
     */
    private function makeItem(string $type = 'simple', array $buyRequest = [], ?Product $product = null): WishlistItem&MockObject
    {
        $product ??= $this->getMockBuilder(Product::class)->disableOriginalConstructor()->getMock();
        $product->method('getTypeId')->willReturn($type);
        $item = $this->createMock(WishlistItem::class);
        $item->method('getProduct')->willReturn($product);
        $item->method('getBuyRequest')->willReturn(new DataObject($buyRequest));
        return $item;
    }

    /**
     * @return void
     */
    public function testAddedItemIsReturnedUnchangedWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');
        $item = $this->makeItem();

        $this->assertSame($item, $this->plugin->afterAddNewItem($this->makeWishlist(), $item));
    }

    /**
     * @return void
     */
    public function testNothingIsSentWhenAddToWishlistTrackingIsOff(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isAddToWishlistTrackingEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->plugin->afterAddNewItem($this->makeWishlist(), $this->makeItem());
    }

    /**
     * @return void
     */
    public function testNothingIsSentWhenTheStoreIsNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isAddToWishlistTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isCurrentStoreAllowed')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->plugin->afterAddNewItem($this->makeWishlist(), $this->makeItem());
    }

    /**
     * @return void
     */
    public function testNothingIsSentOutsideTheShopperChannels(): void
    {
        $guard = $this->createMock(StorefrontGuard::class);
        $guard->method('isShopperChannel')->willReturn(false);
        $this->storefrontGuard = $guard;
        $this->setUp();
        $this->config->method('isEnabled')->willReturn(true);
        $this->publisher->expects($this->never())->method('publish');

        $this->plugin->afterAddNewItem($this->makeWishlist(), $this->makeItem());
    }

    /**
     * @return void
     */
    public function testAnErrorStringOfTheWishlistIsPassedThrough(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->never())->method('publish');

        $this->assertSame('out of stock', $this->plugin->afterAddNewItem($this->makeWishlist(), 'out of stock'));
    }

    /**
     * @return void
     */
    public function testPublishesTheEventOfTheWishlistOwner(): void
    {
        $this->enableTracking();
        $customer = $this->createMock(Customer::class);
        $this->customerRegistry->method('retrieve')->with('7')->willReturn($customer);
        $identity = ['externalCustomerId' => '7', 'user_email' => 'john@example.com'];
        $this->identityResolver->expects($this->once())->method('resolveForCustomer')
            ->with($customer)->willReturn($identity);
        $this->wishlistEventBuilder->expects($this->once())->method('build')
            ->with($this->anything(), 1, $identity, null)
            ->willReturn(['GeneralInfo' => ['eventName' => 'AddToWishlist']]);
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.event.publish', ['GeneralInfo' => ['eventName' => 'AddToWishlist']]);

        $this->plugin->afterAddNewItem($this->makeWishlist(7), $this->makeItem());
    }

    /**
     * @return void
     */
    public function testReportsTheVariantChosenInTheBuyRequest(): void
    {
        $this->enableTracking();
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->getMock();
        $variant = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->getMock();
        $item    = $this->makeItem('configurable', ['super_attribute' => ['93' => '52']], $product);

        $variantResolver = $this->createMock(ConfigurableVariantResolver::class);
        $variantResolver->expects($this->once())->method('resolve')
            ->with($product, ['93' => '52'])->willReturn($variant);
        $this->customerRegistry->method('retrieve')->willReturn($this->createMock(Customer::class));
        $this->wishlistEventBuilder->expects($this->once())->method('build')->with($variant)->willReturn([]);
        $this->rebuildWith($variantResolver)->afterAddNewItem($this->makeWishlist(), $item);
    }

    /**
     * @return void
     */
    public function testSkipsABundleWhoseComponentsAreNotChosenYet(): void
    {
        $this->enableTracking();
        $this->wishlistEventBuilder->expects($this->never())->method('build');
        $this->publisher->expects($this->never())->method('publish');

        $this->plugin->afterAddNewItem($this->makeWishlist(), $this->makeItem('bundle'));
    }

    /**
     * @return void
     */
    public function testEditingAnItemInsideUpdateItemIsNotANewProduct(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->never())->method('publish');
        $wishlist = $this->makeWishlist();
        $item     = $this->makeItem();

        $result = $this->plugin->aroundUpdateItem(
            $wishlist,
            fn () => $this->plugin->afterAddNewItem($wishlist, $item)
        );

        $this->assertSame($item, $result);
    }

    /**
     * @return void
     */
    public function testAnAddAfterAnUpdateIsTrackedAgain(): void
    {
        $this->enableTracking();
        $this->customerRegistry->method('retrieve')->willReturn($this->createMock(Customer::class));
        $this->wishlistEventBuilder->method('build')->willReturn([]);
        $this->publisher->expects($this->once())->method('publish');
        $wishlist = $this->makeWishlist();

        try {
            $this->plugin->aroundUpdateItem($wishlist, static function (): never {
                throw new \RuntimeException('failed update');
            });
        } catch (\RuntimeException) {
        }
        $this->plugin->afterAddNewItem($wishlist, $this->makeItem());
    }

    /**
     * @return void
     */
    public function testCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('TrackAddedItem'));
        $item = $this->makeItem();

        $this->assertSame($item, $this->plugin->afterAddNewItem($this->makeWishlist(), $item));
    }

    /**
     * @param ConfigurableVariantResolver $variantResolver
     * @return TrackAddedItem
     */
    private function rebuildWith(ConfigurableVariantResolver $variantResolver): TrackAddedItem
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new TrackAddedItem(
            $this->config,
            $this->wishlistEventBuilder,
            $this->identityResolver,
            $this->customerRegistry,
            $storeManager,
            $this->publisher,
            new ScCookieReader($this->cookieManager),
            $this->logger,
            $this->websiteScopeValidator,
            $variantResolver,
            $this->storefrontGuard
        );
    }
}
