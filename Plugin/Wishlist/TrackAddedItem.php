<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Plugin\Wishlist;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Product\ConfigurableVariantResolver;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\Tracking\WishlistEventBuilder;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Wishlist\Model\Item as WishlistItem;
use Magento\Wishlist\Model\Wishlist;

/**
 * Sends AddToWishlist for every way of adding a product.
 */
class TrackAddedItem
{
    private const TOPIC = 'yespo.event.publish';

    private int $updating = 0;

    /**
     * @param Config $config
     * @param WishlistEventBuilder $wishlistEventBuilder
     * @param IdentityResolver $identityResolver
     * @param CustomerRegistry $customerRegistry
     * @param StoreManagerInterface $storeManager
     * @param Publisher $publisher
     * @param ScCookieReader $scCookieReader
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param ConfigurableVariantResolver $variantResolver
     * @param StorefrontGuard $storefrontGuard
     */
    public function __construct(
        private readonly Config $config,
        private readonly WishlistEventBuilder $wishlistEventBuilder,
        private readonly IdentityResolver $identityResolver,
        private readonly CustomerRegistry $customerRegistry,
        private readonly StoreManagerInterface $storeManager,
        private readonly Publisher $publisher,
        private readonly ScCookieReader $scCookieReader,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly ConfigurableVariantResolver $variantResolver,
        private readonly StorefrontGuard $storefrontGuard
    ) {
    }

    /**
     * @param Wishlist $subject
     * @param callable $proceed
     * @param mixed ...$args
     * @return mixed
     */
    public function aroundUpdateItem(Wishlist $subject, callable $proceed, ...$args)
    {
        $this->updating++;
        try {
            return $proceed(...$args);
        } finally {
            $this->updating--;
        }
    }

    /**
     * @param Wishlist $subject
     * @param WishlistItem|string $result
     * @return WishlistItem|string
     */
    public function afterAddNewItem(Wishlist $subject, WishlistItem|string $result): WishlistItem|string
    {
        try {
            if ($result instanceof WishlistItem && $this->updating === 0 && $this->isTracked()) {
                $this->track($subject, $result);
            }
        } catch (\Throwable $e) {
            $this->logger->error('TrackAddedItem: ' . ThrowableFormatter::describe($e));
        }

        return $result;
    }

    /**
     * @return bool
     */
    private function isTracked(): bool
    {
        return $this->config->isEnabled()
            && $this->config->isWebTrackingEnabled()
            && $this->config->isAddToWishlistTrackingEnabled()
            && $this->storefrontGuard->isShopperChannel()
            && !$this->storefrontGuard->isAssistedSession()
            && $this->websiteScopeValidator->isCurrentStoreAllowed();
    }

    /**
     * @param Wishlist $wishlist
     * @param WishlistItem $item
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function track(Wishlist $wishlist, WishlistItem $item): void
    {
        $product = $item->getProduct();
        if ($product->getTypeId() === 'bundle') {
            return;
        }

        $customerId = (int) $wishlist->getData('customer_id');
        $identity   = $customerId > 0
            ? $this->identityResolver->resolveForCustomer($this->customerRegistry->retrieve((string) $customerId))
            : [];
        $superAttributes = $item->getBuyRequest()->getData('super_attribute');
        $scCookie        = $this->scCookieReader->read();

        $payload = $this->wishlistEventBuilder->build(
            $this->variantResolver->resolve($product, is_array($superAttributes) ? $superAttributes : []),
            (int) $this->storeManager->getStore()->getId(),
            $identity,
            $scCookie !== '' ? $scCookie : null
        );

        $this->publisher->publish(self::TOPIC, $payload);
    }
}
