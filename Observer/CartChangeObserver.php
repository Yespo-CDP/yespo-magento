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
use Yespo\Cdp\Model\Tracking\CartEventBuilder;
use Yespo\Cdp\Model\Tracking\CartGuidRegistry;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Quote\Model\Quote\Item\AbstractItem;

/**
 * Sends StatusCart when a quote is saved.
 */
class CartChangeObserver implements ObserverInterface
{
    private const TOPIC = 'yespo.event.publish';

    /** @var array<int, string> */
    private array $seen = [];

    /**
     * @param Config $config
     * @param CartEventBuilder $cartEventBuilder
     * @param IdentityResolver $identityResolver
     * @param Publisher $publisher
     * @param ScCookieReader $scCookieReader
     * @param Logger $logger
     * @param WebsiteScopeValidator $websiteScopeValidator
     * @param CustomerRegistry $customerRegistry
     * @param StorefrontGuard $storefrontGuard
     * @param CartGuidRegistry $cartGuidRegistry
     */
    public function __construct(
        private readonly Config $config,
        private readonly CartEventBuilder $cartEventBuilder,
        private readonly IdentityResolver $identityResolver,
        private readonly Publisher $publisher,
        private readonly ScCookieReader $scCookieReader,
        private readonly Logger $logger,
        private readonly WebsiteScopeValidator $websiteScopeValidator,
        private readonly CustomerRegistry $customerRegistry,
        private readonly StorefrontGuard $storefrontGuard,
        private readonly CartGuidRegistry $cartGuidRegistry
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $quote = $this->trackableQuote($observer);
            if ($quote === null) {
                return;
            }

            // A new quote has no is_active yet
            $active  = $quote->getIsActive();
            $empty   = $active !== null && !$active;
            $quoteId = (int) $quote->getId();
            $hash    = $this->buildCartHash($quote, $empty);
            if (($this->seen[$quoteId] ?? null) === $hash) {
                return;
            }
            $this->seen[$quoteId] = $hash;

            $reported = $this->cartGuidRegistry->getStateHash($quoteId);
            if ($reported === $hash || ($reported === '' && $this->isEmpty($quote, $empty))) {
                return;
            }

            $scCookie = $this->scCookieReader->read();
            $identity = $this->resolveIdentity($quote);
            if ($scCookie === '' && !$this->isKnownShopper($identity)) {
                return;
            }

            $payload = $this->cartEventBuilder->build($quote, $identity, $scCookie !== '' ? $scCookie : null, $empty);
            $this->publisher->publish(self::TOPIC, $payload);
            $this->cartGuidRegistry->saveStateHash($quoteId, $hash);
        } catch (\Throwable $e) {
            $this->logger->error('CartChangeObserver: ' . ThrowableFormatter::describe($e));
        }
    }

    /**
     * @param Observer $observer
     * @return Quote|null
     */
    private function trackableQuote(Observer $observer): ?Quote
    {
        if (!$this->config->isEnabled()
            || !$this->config->isWebTrackingEnabled()
            || !$this->config->isStatusCartTrackingEnabled()
        ) {
            return null;
        }

        if (!$this->storefrontGuard->isShopperChannel() || $this->storefrontGuard->isAssistedSession()) {
            return null;
        }

        $quote = $observer->getEvent()->getData('quote');
        if (!$quote instanceof Quote
            || (int) $quote->getId() <= 0
            || !$this->websiteScopeValidator->isWebsiteAllowed((int) $quote->getStore()->getWebsiteId())
        ) {
            return null;
        }

        return $quote;
    }

    /**
     * @param Quote $quote
     * @param bool $closed
     * @return bool
     */
    private function isEmpty(Quote $quote, bool $closed): bool
    {
        return $closed || $quote->getAllVisibleItems() === [];
    }

    /**
     * @param array<string, string> $identity
     * @return bool
     */
    private function isKnownShopper(array $identity): bool
    {
        return isset($identity['externalCustomerId']) || isset($identity['user_email'])
            || isset($identity['user_es_contact_id']);
    }

    /**
     * @param Quote $quote
     * @return array<string, string>
     */
    private function resolveIdentity(Quote $quote): array
    {
        $customerId = (int) $quote->getCustomerId();
        if ($customerId > 0) {
            try {
                return $this->identityResolver->resolveForCustomer($this->customerRegistry->retrieve((string) $customerId));
            } catch (\Throwable $e) {
                $this->logger->error('CartChangeObserver (identity): ' . ThrowableFormatter::describe($e));
            }
        }

        $billingAddress = $quote->getBillingAddress();
        $storeId        = (int) $quote->getStoreId();

        return $this->identityResolver->resolve(
            $customerId > 0 ? $customerId : null,
            (string) ($quote->getCustomerEmail() ?: $billingAddress->getEmail()),
            (string) ($quote->getCustomerFirstname() ?: $billingAddress->getFirstname()),
            (string) ($quote->getCustomerLastname() ?: $billingAddress->getLastname()),
            (string) $billingAddress->getTelephone(),
            $storeId
        );
    }

    /**
     * Hashes base amounts and the cart currency.
     *
     * @param Quote $quote
     * @param bool $empty
     * @return string
     */
    private function buildCartHash(Quote $quote, bool $empty): string
    {
        $map = [];
        foreach ($empty ? [] : $quote->getAllVisibleItems() as $item) {
            /** @var QuoteItem $item */
            $map[(int) $item->getId()] = [
                (int) $item->getData('product_id'),
                (float) $item->getData('qty'),
                (float) $item->getData('base_price'),
                (float) $item->getData('base_discount_amount'),
                (float) $item->getData('base_row_total'),
                array_map(
                    static fn (AbstractItem $child): array => [
                        (int) $child->getData('product_id'),
                        (float) $child->getData('qty'),
                        (float) $child->getData('base_row_total'),
                        (float) $child->getData('base_discount_amount'),
                    ],
                    array_values($item->getChildren())
                ),
            ];
        }
        ksort($map);
        return hash('sha256', (string) json_encode([(string) $quote->getQuoteCurrencyCode(), $map]));
    }
}
