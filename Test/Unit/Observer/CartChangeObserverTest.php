<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Observer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Tracking\CartEventBuilder;
use Yespo\Cdp\Model\Tracking\CartGuidRegistry;
use Yespo\Cdp\Model\Tracking\IdentityResolver;
use Yespo\Cdp\Model\Tracking\ScCookieReader;
use Yespo\Cdp\Model\Tracking\StorefrontGuard;
use Yespo\Cdp\Model\WebsiteScopeValidator;
use Yespo\Cdp\Observer\CartChangeObserver;
use Yespo\Cdp\Test\Unit\Helper\MagicMethodsDouble;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address as QuoteAddress;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Store\Model\Store;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CartChangeObserverTest extends TestCase
{
    private StorefrontGuard&MockObject $storefrontGuard;
    private Config&MockObject $config;
    private CartEventBuilder&MockObject $cartEventBuilder;
    private IdentityResolver&MockObject $identityResolver;
    private Publisher&MockObject $publisher;
    private CookieManagerInterface&MockObject $cookieManager;
    private Logger&MockObject $logger;
    private WebsiteScopeValidator&MockObject $websiteScopeValidator;
    private CustomerRegistry&MockObject $customerRegistry;
    private CartGuidRegistry&MockObject $cartGuidRegistry;

    /** @var array<int, string> */
    private array $reported = [];

    private int $registryReads = 0;

    private CartChangeObserver $observer;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->storefrontGuard = $this->createMock(StorefrontGuard::class);
        $this->storefrontGuard->method('isShopperChannel')->willReturn(true);
        $this->storefrontGuard->method('isAssistedSession')->willReturn(false);
        $this->config               = $this->createMock(Config::class);
        $this->cartEventBuilder     = $this->createMock(CartEventBuilder::class);
        $this->identityResolver     = $this->createMock(IdentityResolver::class);
        $this->publisher            = $this->createMock(Publisher::class);
        $this->cookieManager        = $this->createMock(CookieManagerInterface::class);
        $this->logger               = $this->createMock(Logger::class);
        $this->websiteScopeValidator = $this->createMock(WebsiteScopeValidator::class);
        $this->customerRegistry     = $this->createMock(CustomerRegistry::class);

        $this->reported         = [];
        $this->registryReads    = 0;
        $this->cartGuidRegistry = $this->createMock(CartGuidRegistry::class);
        $this->cartGuidRegistry->method('getStateHash')->willReturnCallback(
            function (int $quoteId): string {
                $this->registryReads++;
                return $this->reported[$quoteId] ?? '';
            }
        );
        $this->cartGuidRegistry->method('saveStateHash')->willReturnCallback(
            function (int $quoteId, string $hash): void {
                $this->reported[$quoteId] = $hash;
            }
        );

        $this->identityResolver->method('resolve')->willReturn(['user_email' => 'buyer@example.com']);

        $this->observer = $this->makeObserverUnderTest();
    }

    /**
     * @return CartChangeObserver
     */
    private function makeObserverUnderTest(): CartChangeObserver
    {
        return new CartChangeObserver(
            $this->config,
            $this->cartEventBuilder,
            $this->identityResolver,
            $this->publisher,
            new ScCookieReader($this->cookieManager),
            $this->logger,
            $this->websiteScopeValidator,
            $this->customerRegistry,
            $this->storefrontGuard,
            $this->cartGuidRegistry
        );
    }

    /**
     * @param Quote&MockObject $quote
     * @return Observer
     */
    private function makeEvent(Quote $quote): Observer
    {
        $event = $this->getMockBuilder(Event::class)->disableOriginalConstructor()->getMock();
        $event->method('getData')->with('quote')->willReturn($quote);

        $observer = $this->getMockBuilder(Observer::class)->disableOriginalConstructor()->getMock();
        $observer->method('getEvent')->willReturn($event);
        return $observer;
    }

    /**
     * @param int $quoteId
     * @param int|null $customerId
     * @param array<int, QuoteItem> $items
     * @param string $currency
     * @param bool|null $active
     * @param string $email
     * @return Quote&MockObject
     */
    private function makeQuote(
        int $quoteId = 55,
        ?int $customerId = null,
        array $items = [],
        string $currency = 'USD',
        ?bool $active = true,
        string $email = 'buyer@example.com'
    ): Quote&MockObject {
        $billingAddress = $this->createMock(QuoteAddress::class);
        $billingAddress->method('getFirstname')->willReturn('Guest');
        $billingAddress->method('getLastname')->willReturn('Buyer');
        $billingAddress->method('getTelephone')->willReturn('501234567');
        $billingAddress->method('getEmail')->willReturn('address@example.com');

        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getWebsiteId')->willReturn(1);

        $magic = ['getCustomerId', 'getCustomerEmail', 'getCustomerFirstname', 'getCustomerLastname', 'getQuoteCurrencyCode', 'getIsActive'];
        $quote = $this->getMockBuilder(MagicMethodsDouble::of(Quote::class, $magic))
            ->disableOriginalConstructor()
            ->onlyMethods(array_merge(['getId', 'getStore', 'getAllVisibleItems', 'getBillingAddress', 'getStoreId'], $magic))
            ->getMock();
        $quote->method('getId')->willReturn($quoteId);
        $quote->method('getStore')->willReturn($store);
        $quote->method('getAllVisibleItems')->willReturn($items);
        $quote->method('getBillingAddress')->willReturn($billingAddress);
        $quote->method('getStoreId')->willReturn(1);
        $quote->method('getCustomerId')->willReturn($customerId);
        $quote->method('getCustomerEmail')->willReturn($email);
        $quote->method('getQuoteCurrencyCode')->willReturn($currency);
        $quote->method('getIsActive')->willReturn($active);
        return $quote;
    }

    /**
     * @param int $id
     * @param float $qty
     * @param float $price
     * @return QuoteItem&MockObject
     */
    private function makeItem(int $id = 1, float $qty = 1.0, float $price = 5535.0): QuoteItem&MockObject
    {
        $item = $this->createMock(QuoteItem::class);
        $item->method('getId')->willReturn($id);
        $item->method('getChildren')->willReturn([]);
        $item->method('getData')->willReturnMap([
            ['product_id', null, 279],
            ['qty', null, $qty],
            ['base_price', null, $price],
            ['base_discount_amount', null, 0.0],
            ['base_row_total', null, $price * $qty],
        ]);
        return $item;
    }

    /**
     * @return void
     */
    private function enableTracking(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isStatusCartTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $this->cartEventBuilder->method('build')->willReturn(['GeneralInfo' => ['eventName' => 'StatusCart']]);
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenIntegrationDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote()));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNothingWhenWebsiteNotAllowed(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isStatusCartTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(false);
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(55, null, [$this->makeItem()])));
    }

    /**
     * @return void
     */
    public function testExecuteIgnoresSavesOutsideTheShopperChannels(): void
    {
        $guard = $this->createMock(StorefrontGuard::class);
        $guard->method('isShopperChannel')->willReturn(false);
        $this->storefrontGuard = $guard;
        $this->observer = $this->makeObserverUnderTest();
        $this->enableTracking();
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(55, null, [$this->makeItem()])));
    }

    /**
     * @return void
     */
    public function testExecuteIgnoresAssistedSessions(): void
    {
        $guard = $this->createMock(StorefrontGuard::class);
        $guard->method('isShopperChannel')->willReturn(true);
        $guard->method('isAssistedSession')->willReturn(true);
        $this->storefrontGuard = $guard;
        $this->observer = $this->makeObserverUnderTest();
        $this->enableTracking();
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(55, null, [$this->makeItem()])));
    }

    /**
     * @return void
     */
    public function testExecutePublishesToTrackingTopicAndRemembersTheState(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->once())->method('publish')
            ->with('yespo.event.publish', ['GeneralInfo' => ['eventName' => 'StatusCart']]);

        $this->observer->execute($this->makeEvent($this->makeQuote(55, null, [$this->makeItem()])));

        $this->assertArrayHasKey(55, $this->reported);
        $this->assertSame(64, strlen($this->reported[55]));
    }

    /**
     * @return void
     */
    public function testExecuteSkipsAnIdenticalStateAlreadyReportedByAnEarlierRequest(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(56, null, [$this->makeItem()])));
        // Next request
        $this->observer = $this->makeObserverUnderTest();
        $this->observer->execute($this->makeEvent($this->makeQuote(56, null, [$this->makeItem()])));
    }

    /**
     * @return void
     */
    public function testExecuteReadsTheRegistryOnceForRepeatedSavesOfOneRequest(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->once())->method('publish');
        $quote = $this->makeQuote(57, null, [$this->makeItem()]);

        $this->observer->execute($this->makeEvent($quote));
        $this->observer->execute($this->makeEvent($quote));
        $this->observer->execute($this->makeEvent($quote));

        $this->assertSame(1, $this->registryReads);
    }

    /**
     * @return void
     */
    public function testExecuteSendsAgainWhenTheCartContentChanges(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->exactly(2))->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(58, null, [$this->makeItem(1, 1.0)])));
        $this->observer->execute($this->makeEvent($this->makeQuote(58, null, [$this->makeItem(1, 2.0)])));
    }

    /**
     * @return void
     */
    public function testExecuteSendsAgainWhenTheShopperSwitchesCurrency(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->exactly(2))->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(60, null, [$this->makeItem()], 'UAH')));
        $this->observer->execute($this->makeEvent($this->makeQuote(60, null, [$this->makeItem()], 'UAH')));
        $this->observer->execute($this->makeEvent($this->makeQuote(60, null, [$this->makeItem()], 'EUR')));
    }

    /**
     * @return void
     */
    public function testExecuteReportsTheCartEmptiedByTheShopper(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->exactly(2))->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(61, null, [$this->makeItem()])));
        $this->observer->execute($this->makeEvent($this->makeQuote(61, null, [])));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotReportAnEmptyCartThatWasNeverReported(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(62, null, [])));
    }

    /**
     * @return void
     */
    public function testExecuteReportsAnEmptyCartWhenTheOrderClosesTheQuote(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isStatusCartTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $calls = [];
        $this->cartEventBuilder->method('build')->willReturnCallback(
            function (Quote $quote, array $identity, ?string $sc, bool $empty = false) use (&$calls): array {
                $calls[] = $empty;
                return [];
            }
        );
        $this->publisher->expects($this->exactly(2))->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(63, null, [$this->makeItem()])));
        // Order placed: the quote is closed
        $this->observer->execute($this->makeEvent($this->makeQuote(63, null, [$this->makeItem()], 'USD', false)));

        $this->assertSame([false, true], $calls);
    }

    /**
     * @return void
     */
    public function testExecuteTreatsANewQuoteWithoutTheActiveFlagAsOpen(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(68, null, [$this->makeItem()], 'USD', null)));
    }

    /**
     * @return void
     */
    public function testExecuteDoesNotReportAClosedQuoteThatWasNeverReported(): void
    {
        $this->enableTracking();
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(64, null, [$this->makeItem()], 'USD', false)));
    }

    /**
     * @return void
     */
    public function testExecuteSkipsAnAnonymousHeadlessCartWithoutTheBrowserCookie(): void
    {
        $this->enableTracking();
        $resolver = $this->createMock(IdentityResolver::class);
        $resolver->method('resolve')->willReturn(['user_name' => 'Guest Buyer']);
        $this->identityResolver = $resolver;
        $this->observer = $this->makeObserverUnderTest();
        $this->publisher->expects($this->never())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(65, null, [$this->makeItem()])));

        $this->assertArrayNotHasKey(65, $this->reported);
    }

    /**
     * @return void
     */
    public function testExecuteSendsAnAnonymousCartWhenTheBrowserCookieIsThere(): void
    {
        $this->enableTracking();
        $resolver = $this->createMock(IdentityResolver::class);
        $resolver->method('resolve')->willReturn([]);
        $this->identityResolver = $resolver;
        $this->cookieManager->method('getCookie')->willReturn('C0FB125A-9EC7-E8CB-9B9B-9DF45C165062');
        $this->observer = $this->makeObserverUnderTest();
        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(66, null, [$this->makeItem()])));
    }

    /**
     * @return void
     */
    public function testExecuteCatchesExceptionAndNeverRethrows(): void
    {
        $this->config->method('isEnabled')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('CartChangeObserver'));

        $this->observer->execute($this->makeEvent($this->makeQuote(67)));
        $this->assertTrue(true);
    }

    /**
     * @return void
     */
    public function testExecuteResolvesRegisteredCustomerIdentityFromAccount(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isWebTrackingEnabled')->willReturn(true);
        $this->config->method('isStatusCartTrackingEnabled')->willReturn(true);
        $this->websiteScopeValidator->method('isWebsiteAllowed')->willReturn(true);
        $customer = $this->createMock(Customer::class);
        $this->customerRegistry->method('retrieve')->with('7')->willReturn($customer);

        $identity = ['externalCustomerId' => '7', 'user_email' => 'john@example.com', 'user_phone' => '380501111111'];
        $resolver = $this->createMock(IdentityResolver::class);
        $resolver->expects($this->once())->method('resolveForCustomer')->with($customer)->willReturn($identity);
        $resolver->expects($this->never())->method('resolve');
        $this->identityResolver = $resolver;
        $builder = $this->createMock(CartEventBuilder::class);
        $builder->expects($this->once())->method('build')
            ->with($this->anything(), $identity)->willReturn([]);
        $this->cartEventBuilder = $builder;
        $this->observer = $this->makeObserverUnderTest();

        $this->observer->execute($this->makeEvent($this->makeQuote(71, 7, [$this->makeItem()])));
    }

    /**
     * @return void
     */
    public function testExecuteResolvesGuestIdentityFromQuoteBillingAddress(): void
    {
        $this->enableTracking();
        $this->customerRegistry->expects($this->never())->method('retrieve');
        $resolver = $this->createMock(IdentityResolver::class);
        $resolver->expects($this->once())->method('resolve')
            ->with(null, 'buyer@example.com', 'Guest', 'Buyer', '501234567', 1)
            ->willReturn(['user_email' => 'buyer@example.com']);
        $this->identityResolver = $resolver;
        $this->observer = $this->makeObserverUnderTest();

        $this->observer->execute($this->makeEvent($this->makeQuote(72, null, [$this->makeItem()])));
    }

    /**
     * @return void
     */
    public function testExecuteTakesTheGuestEmailFromTheBillingAddressUntilTheQuoteHasOne(): void
    {
        $this->enableTracking();
        $resolver = $this->createMock(IdentityResolver::class);
        $resolver->expects($this->once())->method('resolve')
            ->with(null, 'address@example.com', 'Guest', 'Buyer', '501234567', 1)
            ->willReturn(['user_email' => 'address@example.com']);
        $this->identityResolver = $resolver;
        $this->observer = $this->makeObserverUnderTest();
        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(74, null, [$this->makeItem()], 'USD', true, '')));
    }

    /**
     * @return void
     */
    public function testExecuteFallsBackToQuoteIdentityWhenCustomerCannotBeLoaded(): void
    {
        $this->enableTracking();
        $this->customerRegistry->method('retrieve')->willThrowException(new \RuntimeException('gone'));
        $resolver = $this->createMock(IdentityResolver::class);
        $resolver->expects($this->once())->method('resolve')
            ->with(7, 'buyer@example.com', 'Guest', 'Buyer', '501234567', 1)
            ->willReturn(['externalCustomerId' => '7']);
        $this->identityResolver = $resolver;
        $this->observer = $this->makeObserverUnderTest();
        $this->publisher->expects($this->once())->method('publish');

        $this->observer->execute($this->makeEvent($this->makeQuote(73, 7, [$this->makeItem()])));
    }
}
