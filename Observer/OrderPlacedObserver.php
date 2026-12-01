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
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Tracking\CustomerDataBuilder;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\PurchasedItemsBuilder;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\Tracking\TrackedOrderRegistry;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

/**
 * Sends PurchasedItems once a placed order is committed.
 */
class OrderPlacedObserver implements ObserverInterface
{
    public const PLACED_FLAG = 'yespo_cdp_placed';

    private const TOPIC = 'yespo.event.publish';

    /**
     * @param Config $config
     * @param PurchasedItemsBuilder $purchasedItemsBuilder
     * @param IdentityResolver $identityResolver
     * @param Publisher $publisher
     * @param ScCookieReader $scCookieReader
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param CustomerRegistry $customerRegistry
     * @param CustomerDataBuilder $customerDataBuilder
     * @param StorefrontGuard $storefrontGuard
     * @param TrackedOrderRegistry $trackedOrders
     */
    public function __construct(
        private readonly Config $config,
        private readonly PurchasedItemsBuilder $purchasedItemsBuilder,
        private readonly IdentityResolver $identityResolver,
        private readonly Publisher $publisher,
        private readonly ScCookieReader $scCookieReader,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly CustomerRegistry $customerRegistry,
        private readonly CustomerDataBuilder $customerDataBuilder,
        private readonly StorefrontGuard $storefrontGuard,
        private readonly TrackedOrderRegistry $trackedOrders
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $order = $this->trackableOrder($observer);
            if ($order !== null) {
                $this->trackPurchase($order);
            }
        } catch (\Throwable $e) {
            $this->logger->error('OrderPlacedObserver: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param Observer $observer
     * @return Order|null
     */
    private function trackableOrder(Observer $observer): ?Order
    {
        $order = $observer->getEvent()->getData('order');
        if (!$order instanceof Order || !$order->getData(self::PLACED_FLAG)) {
            return null;
        }
        $order->unsetData(self::PLACED_FLAG);

        $storeId = (int) $order->getStoreId();
        if (!$this->config->isEnabled($storeId)
            || !$this->config->isWebTrackingEnabled()
            || !$this->config->isPurchasedItemsTrackingEnabled()
            || !$this->websiteScopeValidator->isWebsiteAllowed((int) $order->getStore()->getWebsiteId())
        ) {
            return null;
        }

        return $order;
    }

    /**
     * @param Order $order
     * @return void
     * @throws \Throwable
     */
    private function trackPurchase(Order $order): void
    {
        $storeId  = (int) $order->getStoreId();
        $identity = $this->resolveIdentity($order, $storeId);
        $scCookie = $this->shopperCookie();
        $payload  = $this->purchasedItemsBuilder->build($order, $identity, $scCookie);

        $orderId = (int) $order->getId();
        if ($orderId > 0 && !$this->trackedOrders->claim($orderId, (string) ($payload['TrackedOrderId'] ?? ''))) {
            return;
        }

        try {
            $this->publishPurchase($order, $payload, $identity, $storeId, $scCookie);
        } catch (\Throwable $e) {
            if ($orderId > 0) {
                $this->trackedOrders->release($orderId);
            }
            throw $e;
        }
    }

    /**
     * @return string|null
     */
    private function shopperCookie(): ?string
    {
        if ($this->storefrontGuard->isAdminArea() || $this->storefrontGuard->isAssistedSession()) {
            return null;
        }

        $cookie = $this->scCookieReader->read();

        return $cookie !== '' ? $cookie : null;
    }

    /**
     * @param Order $order
     * @param array<string, mixed> $payload
     * @param array<string, string> $identity
     * @param int $storeId
     * @param string|null $scCookie
     * @return void
     */
    private function publishPurchase(Order $order, array $payload, array $identity, int $storeId, ?string $scCookie): void
    {
        if ($this->isGuest($order)
            && isset($identity['user_email'])
            && $this->config->isCustomerDataTrackingEnabled()
        ) {
            $this->publisher->publish(self::TOPIC, [
                'batch'   => [$this->customerDataBuilder->build($storeId, $identity, $scCookie), $payload],
                'delayMs' => $this->config->getCustomerDataLeadMs($storeId),
            ]);
            return;
        }

        $this->publisher->publish(self::TOPIC, $payload);
    }

    /**
     * @param Order $order
     * @param int $storeId
     * @return array<string, string>
     */
    private function resolveIdentity(Order $order, int $storeId): array
    {
        $customerId    = (int) $order->getCustomerId();
        $orderIdentity = $this->identityResolver->resolve(
            $customerId > 0 ? $customerId : null,
            (string) $order->getCustomerEmail(),
            (string) $order->getCustomerFirstname(),
            (string) $order->getCustomerLastname(),
            (string) ($order->getBillingAddress()?->getTelephone() ?? ''),
            $storeId
        );
        if ($this->isGuest($order)) {
            return $orderIdentity;
        }

        try {
            $identity = $this->identityResolver->resolveForCustomer($this->customerRegistry->retrieve((string) $customerId));
        } catch (\Throwable $e) {
            $this->logger->error('OrderPlacedObserver (identity): ' . ThrowableFormatter::describe($e));
            return $orderIdentity;
        }

        return $identity + array_intersect_key($orderIdentity, ['user_phone' => true]);
    }

    /**
     * @param Order $order
     * @return bool
     */
    private function isGuest(Order $order): bool
    {
        return (int) $order->getCustomerId() <= 0 || (bool) $order->getCustomerIsGuest();
    }
}
