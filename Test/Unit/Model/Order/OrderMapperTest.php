<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Order\DownloadablePurchasedLinksResolver;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Order\OrderProductDataResolver;
use Yespo\Cdp\Model\Order\OrderStatusMapper;
use Yespo\Cdp\Model\Contact\ContactNameValidator;
use Yespo\Cdp\Model\PhoneNormalizer;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Product\BundlePriceAllocator;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Model\Product\BundleSplitter;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Yespo\Cdp\Model\Product\ProductKeyResolver;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address as OrderAddress;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderMapperTest extends TestCase
{
    private OrderStatusMapper&MockObject $orderStatusMapper;
    private State&MockObject $appState;
    private ShopperPrice&MockObject $shopperPrice;
    private OrderProductDataResolver&MockObject $productDataResolver;
    private DownloadablePurchasedLinksResolver&MockObject $downloadableLinksResolver;
    private OrderMapper $mapper;
    private Config&MockObject $yespoConfig;
    private Logger&MockObject $logger;
    private string $billingTelephone = '+15551234567';
    private string $billingFirstname = 'John';
    private string $billingLastname = 'Doe';
    private bool $phoneSync = true;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->appState = $this->createMock(State::class);
        $this->shopperPrice = $this->createMock(ShopperPrice::class);
        $this->orderStatusMapper = $this->createMock(OrderStatusMapper::class);
        $this->orderStatusMapper->method('resolve')->willReturn(Config::ORDER_STATUS_IN_PROGRESS);

        $this->productDataResolver = $this->createMock(OrderProductDataResolver::class);
        $this->productDataResolver->method('category')->willReturn('Watches');
        $this->productDataResolver->method('url')->willReturn(null);
        $this->productDataResolver->method('imageUrl')->willReturn(null);

        $this->downloadableLinksResolver = $this->createMock(DownloadablePurchasedLinksResolver::class);
        $this->downloadableLinksResolver->method('forOrderItem')->willReturn([]);

        $this->logger = $this->createMock(Logger::class);
        $this->yespoConfig = $this->createMock(Config::class);
        $this->yespoConfig->method('isSyncPhoneEnabled')->willReturnCallback(fn (): bool => $this->phoneSync);

        $this->mapper = $this->newMapper($this->productDataResolver, $this->downloadableLinksResolver);
    }

    /**
     * @param OrderProductDataResolver&MockObject $resolver
     * @param DownloadablePurchasedLinksResolver&MockObject $linksResolver
     * @return OrderMapper
     */
    private function newMapper(
        OrderProductDataResolver&MockObject $resolver,
        DownloadablePurchasedLinksResolver&MockObject $linksResolver
    ): OrderMapper {
        return new OrderMapper(
            $this->orderStatusMapper,
            $resolver,
            $linksResolver,
            new ProductKeyResolver(),
            new BundleSplitter(
                new BundlePriceAllocator(),
                $this->createMock(ProductCollectionFactory::class),
                $this->createMock(Logger::class)
            ),
            $this->shopperPrice,
            $this->appState,
            $this->logger,
            $this->yespoConfig,
            new PhoneNormalizer(),
            new ContactNameValidator()
        );
    }

    /**
     * @param int $productId
     * @param string $type
     * @param list<OrderItem&MockObject> $children
     * @return OrderItem&MockObject
     */
    private function makeItem(
        int $productId = 789,
        string $type = 'simple',
        array $children = []
    ): OrderItem&MockObject {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductId')->willReturn($productId);
        $item->method('getProductType')->willReturn($type);
        $item->method('getSku')->willReturn('SKU-' . $productId);
        $item->method('getName')->willReturn('Smart Watch');
        $item->method('getQtyOrdered')->willReturn(2.0);
        $item->method('getPrice')->willReturn(49.5);
        $item->method('getChildrenItems')->willReturn($children);
        $item->method('getProductOptions')->willReturn(null);
        return $item;
    }

    /**
     * @param int $productId
     * @param string $type
     * @param float $price
     * @param float $qty
     * @param float|null $rowTotal
     * @param float $discount
     * @param list<OrderItem&MockObject> $children
     * @return OrderItem&MockObject
     */
    private function makePricedItem(
        int $productId,
        string $type,
        float $price,
        float $qty,
        ?float $rowTotal,
        float $discount,
        array $children = []
    ): OrderItem&MockObject {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductId')->willReturn($productId);
        $item->method('getProductType')->willReturn($type);
        $item->method('getName')->willReturn('Item ' . $productId);
        $item->method('getQtyOrdered')->willReturn($qty);
        $item->method('getPrice')->willReturn($price);
        $item->method('getRowTotal')->willReturn($rowTotal);
        $item->method('getDiscountAmount')->willReturn($discount);
        $item->method('getChildrenItems')->willReturn($children);
        $item->method('getProductOptions')->willReturn([]);
        return $item;
    }

    /**
     * @param bool $withBilling
     * @param int|null $customerId
     * @param list<OrderItem&MockObject> $items
     * @param (Payment&MockObject)|null $payment
     * @param string $customerEmail
     * @return Order&MockObject
     */
    private function makeOrder(
        bool $withBilling = true,
        ?int $customerId = null,
        array $items = [],
        ?Payment $payment = null,
        string $customerEmail = 'john.doe@example.com'
    ): Order&MockObject {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getIncrementId')->willReturn('000000123');
        $order->method('getEntityId')->willReturn(123);
        $order->method('getGrandTotal')->willReturn(199.99);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getStatusLabel')->willReturn('Processing');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getCreatedAt')->willReturn('2026-08-29 13:10:49');
        $order->method('getOrderCurrencyCode')->willReturn('USD');
        $order->method('getCustomerEmail')->willReturn($customerEmail);
        $order->method('getShippingDescription')->willReturn('Flat Rate - Fixed');
        $order->method('getShippingAmount')->willReturn(5.0);
        $order->method('getDiscountAmount')->willReturn(-10.0);
        $order->method('getTaxAmount')->willReturn(3.25);
        $order->method('getCustomerId')->willReturn($customerId);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getShippingAddress')->willReturn(null);
        $order->method('getAllVisibleItems')->willReturn($items);

        if ($withBilling) {
            $billingAddress = $this->getMockBuilder(OrderAddress::class)->disableOriginalConstructor()->getMock();
            $billingAddress->method('getTelephone')->willReturn($this->billingTelephone);
            $billingAddress->method('getFirstname')->willReturn($this->billingFirstname);
            $billingAddress->method('getLastname')->willReturn($this->billingLastname);
            $billingAddress->method('getStreet')->willReturn(['1 Main St']);
            $billingAddress->method('getCity')->willReturn('Springfield');
            $billingAddress->method('getRegion')->willReturn('IL');
            $billingAddress->method('getPostcode')->willReturn('62701');
            $billingAddress->method('getCountryId')->willReturn('US');
            $order->method('getBillingAddress')->willReturn($billingAddress);
        } else {
            $order->method('getBillingAddress')->willReturn(null);
        }

        return $order;
    }

    /**
     * @return void
     */
    public function testMapSendsTheCustomerEmailInLowerCase(): void
    {
        $order  = $this->makeOrder(true, null, [], null, ' John.Doe@Example.COM ');
        $result = $this->mapper->map($order);

        $this->assertSame('john.doe@example.com', $result['email']);
    }

    /**
     * @return void
     */
    public function testMapIncludesTheBaseRequiredFields(): void
    {
        $order  = $this->makeOrder();
        $result = $this->mapper->map($order);

        $this->assertSame('000000123', $result['externalOrderId']);
        $this->assertSame(199.99, $result['totalCost']);
        $this->assertSame(Config::ORDER_STATUS_IN_PROGRESS, $result['status']);
        $this->assertSame('Processing', $result['statusDescription']);
        $this->assertSame('2026-08-29T13:10:49Z', $result['date']);
        $this->assertSame('USD', $result['currency']);
        $this->assertSame('john.doe@example.com', $result['email']);
        $this->assertSame(5.0, $result['shipping']);
        $this->assertSame(10.0, $result['discount']);
        $this->assertSame(3.25, $result['taxes']);
    }

    /**
     * @return void
     */
    public function testMapLeavesOutANameYespoWouldRejectAndKeepsTheOrder(): void
    {
        $this->billingFirstname = 'Ivan (Vanya)';
        $this->billingLastname  = 'Shevchenko';

        $result = $this->mapper->map($this->makeOrder(true));

        $this->assertArrayNotHasKey('firstName', $result);
        $this->assertSame('Shevchenko', $result['lastName']);
        $this->assertSame('000000123', $result['externalOrderId']);
    }

    /**
     * @return void
     */
    public function testMapUsesIncrementIdNotEntityIdForExternalOrderId(): void
    {
        $this->assertSame('000000123', $this->mapper->map($this->makeOrder())['externalOrderId']);
    }

    /**
     * @return void
     */
    public function testMapReadsPhoneFirstNameLastNameFromBillingAddress(): void
    {
        $order  = $this->makeOrder(true);
        $result = $this->mapper->map($order);

        $this->assertSame('+15551234567', $result['phone']);
        $this->assertSame('John', $result['firstName']);
        $this->assertSame('Doe', $result['lastName']);
    }

    /**
     * @return void
     */
    public function testMapNormalizesTheOrderPhoneLikeTheContactPhone(): void
    {
        $this->billingTelephone = '+38 (067) 123-45-67';

        $this->assertSame('+380671234567', $this->mapper->map($this->makeOrder(true))['phone']);
    }

    /**
     * @return void
     */
    public function testMapLeavesOutAnEmptyBillingPhone(): void
    {
        $this->billingTelephone = ' ';

        $this->assertArrayNotHasKey('phone', $this->mapper->map($this->makeOrder(true)));
    }

    /**
     * @return void
     */
    public function testMapLeavesThePhoneOutWhenPhoneSyncIsOff(): void
    {
        $this->phoneSync = false;

        $this->assertArrayNotHasKey('phone', $this->mapper->map($this->makeOrder(true)));
    }

    /**
     * @return void
     */
    public function testMapOmitsContactFieldsWhenNoBillingAddress(): void
    {
        $order  = $this->makeOrder(false);
        $result = $this->mapper->map($order);

        $this->assertArrayNotHasKey('phone', $result);
        $this->assertArrayNotHasKey('firstName', $result);
        $this->assertArrayNotHasKey('lastName', $result);
    }

    /**
     * @return void
     */
    public function testMapIncludesExternalCustomerIdOnlyForRegisteredCustomers(): void
    {
        $guestOrder = $this->makeOrder();
        $this->assertArrayNotHasKey('externalCustomerId', $this->mapper->map($guestOrder));

        $registeredOrder = $this->makeOrder(true, 456);
        $this->assertSame('456', $this->mapper->map($registeredOrder)['externalCustomerId']);
    }

    /**
     * @return void
     */
    public function testMapUsesNumericProductIdForItemsAndNeverTheSku(): void
    {
        $order = $this->makeOrder(true, null, [$this->makeItem(789)]);

        $items = $this->mapper->map($order)['items'];

        $this->assertSame('789', $items[0]['externalItemId']);
        $this->assertStringNotContainsString('SKU', (string) $items[0]['externalItemId']);
    }

    /**
     * @return void
     */
    public function testMapPutsACategoryOnEveryItem(): void
    {
        $order = $this->makeOrder(true, null, [$this->makeItem(789), $this->makeItem(790)]);

        $items = $this->mapper->map($order)['items'];

        $this->assertSame('Watches', $items[0]['category']);
        $this->assertSame('Watches', $items[1]['category']);
    }

    /**
     * @return void
     */
    public function testMapSendsOneLineForAConfigurableKeyedByTheChildSimpleId(): void
    {
        $childSimple = $this->makeItem(5001, 'simple');
        $configurable = $this->makeItem(4000, 'configurable', [$childSimple]);

        $order = $this->makeOrder(true, null, [$configurable]);
        $items = $this->mapper->map($order)['items'];

        $this->assertCount(1, $items);
        $this->assertSame('5001', $items[0]['externalItemId']);
        $this->assertSame('Smart Watch', $items[0]['name']);
    }

    /**
     * @return void
     */
    public function testMapConfigurableItemAlwaysLinksToTheParentUrlNeverTheSimple(): void
    {
        $resolver = $this->createMock(OrderProductDataResolver::class);
        $resolver->method('category')->willReturn('Watches');
        $resolver->method('url')->willReturnCallback(static fn (int $id): ?string => match ($id) {
            5001    => 'https://example.test/smart-watch-red.html',
            4000    => 'https://example.test/smart-watch.html',
            default => null,
        });
        $resolver->method('imageUrl')->willReturn(null);
        $mapper = $this->newMapper($resolver, $this->downloadableLinksResolver);

        $childSimple  = $this->makeItem(5001, 'simple');
        $configurable = $this->makeItem(4000, 'configurable', [$childSimple]);

        $items = $mapper->map($this->makeOrder(true, null, [$configurable]))['items'];

        $this->assertSame('https://example.test/smart-watch.html', $items[0]['url']);
    }

    /**
     * @return void
     */
    public function testMapExpandsABundleToItsChildSimpleLines(): void
    {
        $childA = $this->makePricedItem(6001, 'simple', 30.0, 1.0, 30.0, 0.0);
        $childB = $this->makePricedItem(6002, 'simple', 20.0, 1.0, 20.0, 0.0);
        $bundle = $this->makePricedItem(6000, 'bundle', 50.0, 1.0, 50.0, 0.0, [$childA, $childB]);

        $order = $this->makeOrder(true, null, [$bundle]);
        $items = $this->mapper->map($order)['items'];

        $this->assertCount(2, $items);
        $this->assertSame('6001', $items[0]['externalItemId']);
        $this->assertSame('6002', $items[1]['externalItemId']);
    }

    /**
     * @return void
     */
    public function testMapNeverExposesCustomOptionTextAnywhere(): void
    {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductId')->willReturn(700);
        $item->method('getProductType')->willReturn('simple');
        $item->method('getName')->willReturn('Engraved Ring');
        $item->method('getQtyOrdered')->willReturn(1.0);
        $item->method('getPrice')->willReturn(120.0);
        $item->method('getChildrenItems')->willReturn([]);
        $item->method('getProductOptions')->willReturn([
            'options' => [
                ['label' => 'Engraving', 'print_value' => 'For Jane'],
                ['label' => 'Gift wrap', 'value' => 'Yes'],
            ],
        ]);

        $order  = $this->makeOrder(true, null, [$item]);
        $result = $this->mapper->map($order);

        $this->assertArrayNotHasKey('description', $result['items'][0]);
        $this->assertArrayNotHasKey('additionalInfo', $result);
    }

    /**
     * @return void
     */
    public function testMapPutsTheCatalogShortDescriptionOnTheItemDescription(): void
    {
        $resolver = $this->createMock(OrderProductDataResolver::class);
        $resolver->method('category')->willReturn('Watches');
        $resolver->method('url')->willReturn(null);
        $resolver->method('imageUrl')->willReturn(null);
        $resolver->method('shortDescription')->willReturnCallback(
            static fn (int $id): ?string => $id === 789 ? 'A rugged field watch.' : null
        );
        $mapper = $this->newMapper($resolver, $this->downloadableLinksResolver);

        $items = $mapper->map($this->makeOrder(true, null, [$this->makeItem(789)]))['items'];

        $this->assertSame('A rugged field watch.', $items[0]['description']);
    }

    /**
     * @return void
     */
    public function testMapNeverIncludesAdditionalInfo(): void
    {
        $order = $this->makeOrder(true, null, [$this->makeItem(789)]);
        $this->assertArrayNotHasKey('additionalInfo', $this->mapper->map($order));
    }

    /**
     * @return void
     */
    public function testMapReadsPaymentMethodTitleFromMethodInstance(): void
    {
        $methodInstance = $this->getMockBuilder(\Magento\Payment\Model\MethodInterface::class)->getMock();
        $methodInstance->method('getTitle')->willReturn('Check / Money order');

        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $payment->method('getMethodInstance')->willReturn($methodInstance);

        $order = $this->makeOrder(true, null, [], $payment);

        $this->assertSame('Check / Money order', $this->mapper->map($order)['paymentMethod']);
    }

    /**
     * @return void
     */
    public function testMapFallsBackToRawPaymentMethodCodeWhenMethodInstanceUnavailable(): void
    {
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $payment->method('getMethodInstance')->willThrowException(new \Exception('no such method'));
        $payment->method('getMethod')->willReturn('checkmo');

        $order = $this->makeOrder(true, null, [], $payment);

        $this->assertSame('checkmo', $this->mapper->map($order)['paymentMethod']);
    }

    /**
     * @return void
     */
    public function testStatusLabelIsLoadedOncePerStoreAndStatus(): void
    {
        $firstInStore1  = $this->makeOrderWithStatus(1);
        $secondInStore1 = $this->makeOrderWithStatus(1);
        $firstInStore2  = $this->makeOrderWithStatus(2);
        $firstInStore1->expects($this->once())->method('getStatusLabel')->willReturn('Processing');
        $secondInStore1->expects($this->never())->method('getStatusLabel');
        $firstInStore2->expects($this->once())->method('getStatusLabel')->willReturn('В обробці');

        $this->assertSame('Processing', $this->mapper->map($firstInStore1)['statusDescription']);
        $this->assertSame('Processing', $this->mapper->map($secondInStore1)['statusDescription']);
        $this->assertSame('В обробці', $this->mapper->map($firstInStore2)['statusDescription']);
    }

    /**
     * @param int $storeId
     * @return Order&MockObject
     */
    private function makeOrderWithStatus(int $storeId): Order&MockObject
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getStatus')->willReturn('processing');
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getAllVisibleItems')->willReturn([]);
        return $order;
    }

    /**
     * @return void
     */
    public function testItemCostIsTheUnitPriceAfterTheLineDiscount(): void
    {
        $item = $this->makePricedItem(700, 'simple', 100.0, 1.0, 100.0, 10.0);

        $result = $this->mapper->map($this->makeOrder(true, null, [$item]));

        $this->assertSame(90.0, $result['items'][0]['cost']);
    }

    /**
     * @param float $price
     * @param float $qty
     * @param float $rowTotal
     * @param float $discount
     * @param float $tax
     * @param float $rowInclTax
     * @return OrderItem&MockObject
     */
    private function makeTaxedItem(
        float $price,
        float $qty,
        float $rowTotal,
        float $discount,
        float $tax,
        float $rowInclTax
    ): OrderItem&MockObject {
        $item = $this->makePricedItem(111, 'simple', $price, $qty, $rowTotal, $discount);
        $item->method('getTaxAmount')->willReturn($tax);
        $item->method('getRowTotalInclTax')->willReturn($rowInclTax);

        return $item;
    }

    /**
     * @return void
     */
    public function testItemCostIncludesTaxWhenOrdersAreShownWithTax(): void
    {
        $this->shopperPrice->method('ordersIncludeTax')->willReturn(true);
        $item = $this->makeTaxedItem(225.0, 1.0, 225.0, -22.5, 20.25, 247.5);

        $result = $this->mapper->map($this->makeOrder(true, null, [$item]));

        $this->assertSame(222.75, $result['items'][0]['cost']);
    }

    /**
     * @return void
     */
    public function testItemCostWithTaxIsSpreadOverTheQuantity(): void
    {
        $this->shopperPrice->method('ordersIncludeTax')->willReturn(true);
        $item = $this->makeTaxedItem(360.0, 6.0, 2160.0, -216.0, 194.4, 2376.0);

        $result = $this->mapper->map($this->makeOrder(true, null, [$item]));

        $this->assertSame(356.4, $result['items'][0]['cost']);
    }

    /**
     * @return void
     */
    public function testShippingIncludesTaxWhenOrdersAreShownWithTax(): void
    {
        $this->shopperPrice->method('ordersIncludeTax')->willReturn(true);
        $order = $this->makeOrder(true, null, []);
        $order->method('getShippingInclTax')->willReturn(6.0);

        $this->assertSame(6.0, $this->mapper->map($order)['shipping']);
    }

    /**
     * @return void
     */
    public function testItemCostStaysNetWhenOrdersAreShownWithoutTax(): void
    {
        $this->shopperPrice->method('ordersIncludeTax')->willReturn(false);
        $item = $this->makeTaxedItem(225.0, 1.0, 225.0, -22.5, 20.25, 247.5);

        $result = $this->mapper->map($this->makeOrder(true, null, [$item]));

        $this->assertSame(202.5, $result['items'][0]['cost']);
    }

    /**
     * @return void
     */
    public function testItemCostSpreadsTheLineDiscountOverTheQuantity(): void
    {
        $item = $this->makePricedItem(700, 'simple', 33.33, 3.0, 99.99, 10.0);

        $result = $this->mapper->map($this->makeOrder(true, null, [$item]));

        $this->assertSame(30.0, $result['items'][0]['cost']);
    }

    /**
     * @return void
     */
    public function testItemCostWithoutDiscountIsThePrice(): void
    {
        $withRowTotal    = $this->makePricedItem(700, 'simple', 49.5, 2.0, 99.0, 0.0);
        $withoutRowTotal = $this->makePricedItem(701, 'simple', 49.5, 2.0, null, 0.0);

        $result = $this->mapper->map($this->makeOrder(true, null, [$withRowTotal, $withoutRowTotal]));

        $this->assertSame(49.5, $result['items'][0]['cost']);
        $this->assertSame(49.5, $result['items'][1]['cost']);
    }

    /**
     * @return void
     */
    public function testConfigurableItemCostUsesTheDiscountOnTheParentLine(): void
    {
        $child        = $this->makePricedItem(5001, 'simple', 0.0, 1.0, 0.0, 0.0);
        $configurable = $this->makePricedItem(4000, 'configurable', 494.55, 1.0, 494.55, 49.46, [$child]);

        $result = $this->mapper->map($this->makeOrder(true, null, [$configurable]));

        $this->assertSame('5001', $result['items'][0]['externalItemId']);
        $this->assertSame(445.09, $result['items'][0]['cost']);
    }

    /**
     * @return void
     */
    public function testDynamicBundleChildCostUsesTheChildLineDiscount(): void
    {
        $child  = $this->makePricedItem(254, 'simple', 450.0, 1.0, 450.0, 22.5);
        $bundle = $this->makePricedItem(255, 'bundle', 450.0, 1.0, 450.0, 0.0, [$child]);

        $result = $this->mapper->map($this->makeOrder(true, null, [$bundle]));

        $this->assertSame('254', $result['items'][0]['externalItemId']);
        $this->assertSame(427.5, $result['items'][0]['cost']);
    }

    /**
     * @return void
     */
    public function testMapSendsTheConfigurableVariantNameAndChosenAttributesButNotCustomOptions(): void
    {
        $childSimple = $this->makeItem(5001, 'simple');
        $configurable = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $configurable->method('getProductId')->willReturn(4000);
        $configurable->method('getProductType')->willReturn('configurable');
        $configurable->method('getName')->willReturn('Configurable Demo Product 1');
        $configurable->method('getQtyOrdered')->willReturn(1.0);
        $configurable->method('getPrice')->willReturn(494.55);
        $configurable->method('getChildrenItems')->willReturn([$childSimple]);
        $configurable->method('getProductOptions')->willReturn([
            'attributes_info' => [
                ['label' => 'Demo Color', 'value' => 'Red'],
            ],
            'options' => [
                ['label' => 'Fl', 'print_value' => 'ssssssss'],
            ],
            'simple_name' => 'Configurable Demo Product 1 - Red',
            'simple_sku'  => 'demo-configurable-1-red',
        ]);

        $result = $this->mapper->map($this->makeOrder(true, null, [$configurable]));

        $this->assertCount(1, $result['items']);
        $this->assertSame('5001', $result['items'][0]['externalItemId']);
        $this->assertSame('Configurable Demo Product 1 - Red', $result['items'][0]['name']);
        $this->assertSame('Demo Color: Red', $result['items'][0]['description']);
        $this->assertArrayNotHasKey('additionalInfo', $result);
    }

    /**
     * @return void
     */
    public function testMapNeverExposesAFileCustomOptionAnywhere(): void
    {
        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductId')->willReturn(279);
        $item->method('getProductType')->willReturn('simple');
        $item->method('getSku')->willReturn('SimpleOptions-Fl-sku');
        $item->method('getName')->willReturn('SimpleOptions');
        $item->method('getQtyOrdered')->willReturn(1.0);
        $item->method('getPrice')->willReturn(6030.0);
        $item->method('getChildrenItems')->willReturn([]);
        $item->method('getProductOptions')->willReturn([
            'options' => [
                [
                    'label'        => 'Fl',
                    'value'        => '<a href="https://shop.test/sales/download/downloadCustomOption/id/280/key/abc/"'
                        . ' target="_blank">pdf6.png</a> 1000 x 600 px.',
                    'print_value'  => 'pdf6.png 1000 x 600 px.',
                    'option_type'  => 'file',
                    'option_value' => '{"title":"pdf6.png","width":1000,"height":600,"size":20876}',
                ],
            ],
        ]);

        $result = $this->mapper->map($this->makeOrder(true, null, [$item]));

        $this->assertArrayNotHasKey('description', $result['items'][0]);
        $this->assertArrayNotHasKey('additionalInfo', $result);
    }

    /**
     * @return void
     */
    public function testMapPutsBundleSelectionTextOnEachChildItemsDescription(): void
    {
        $child = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $child->method('getProductId')->willReturn(254);
        $child->method('getProductType')->willReturn('simple');
        $child->method('getSku')->willReturn('demo-bundle-1-item-2');
        $child->method('getName')->willReturn('Bundle Item 1.2');
        $child->method('getQtyOrdered')->willReturn(1.0);
        $child->method('getPrice')->willReturn(450.0);
        $child->method('getRowTotal')->willReturn(450.0);
        $child->method('getDiscountAmount')->willReturn(0.0);
        $child->method('getChildrenItems')->willReturn([]);
        $child->method('getProductOptions')->willReturn([]);

        $bundle = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $bundle->method('getProductId')->willReturn(255);
        $bundle->method('getProductType')->willReturn('bundle');
        $bundle->method('getName')->willReturn('Bundle Demo Product 1');
        $bundle->method('getQtyOrdered')->willReturn(1.0);
        $bundle->method('getPrice')->willReturn(450.0);
        $bundle->method('getRowTotal')->willReturn(450.0);
        $bundle->method('getDiscountAmount')->willReturn(0.0);
        $bundle->method('getChildrenItems')->willReturn([$child]);
        $bundle->method('getProductOptions')->willReturn([
            'bundle_options' => [
                ['label' => 'Choose your item', 'value' => [['title' => 'Bundle Item 1.2']]],
            ],
        ]);

        $result = $this->mapper->map($this->makeOrder(true, null, [$bundle]));

        $this->assertCount(1, $result['items']);
        $this->assertSame('254', $result['items'][0]['externalItemId']);
        $this->assertSame(
            'Part of bundle "Bundle Demo Product 1"; Choose your item: Bundle Item 1.2',
            $result['items'][0]['description']
        );
        $this->assertArrayNotHasKey('additionalInfo', $result);
    }

    /**
     * @return void
     */
    public function testMapGroupedLineBorrowsUrlAndImageFromTheGroupedParent(): void
    {
        $resolver = $this->createMock(OrderProductDataResolver::class);
        $resolver->method('category')->willReturnCallback(
            static fn (int $id, ?int $fallback = null): string =>
                in_array(262, [$id, $fallback], true) ? 'Demo Apparel' : 'Uncategorized'
        );
        $resolver->method('url')->willReturnCallback(
            static fn (int $id): ?string => $id === 262 ? 'https://example.test/demo-grouped-1.html' : null
        );
        $resolver->method('imageUrl')->willReturnCallback(
            static fn (int $id): ?string => $id === 262 ? 'https://example.test/media/grouped.png' : null
        );
        $mapper = $this->newMapper($resolver, $this->downloadableLinksResolver);

        $grouped = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $grouped->method('getProductId')->willReturn(259);
        $grouped->method('getProductType')->willReturn('grouped');
        $grouped->method('getName')->willReturn('Grouped Item 1.1');
        $grouped->method('getQtyOrdered')->willReturn(1.0);
        $grouped->method('getPrice')->willReturn(337.5);
        $grouped->method('getChildrenItems')->willReturn([]);
        $grouped->method('getProductOptions')->willReturn([
            'super_product_config' => ['product_type' => 'grouped', 'product_id' => '262'],
        ]);

        $item = $mapper->map($this->makeOrder(true, null, [$grouped]))['items'][0];

        $this->assertSame('259', $item['externalItemId']);
        $this->assertSame('Demo Apparel', $item['category']);
        $this->assertSame('https://example.test/demo-grouped-1.html', $item['url']);
        $this->assertSame('https://example.test/media/grouped.png', $item['imageUrl']);
    }

    /**
     * @return void
     */
    public function testMapPutsAvailableDownloadableLinkTitlesOnTheItemDescription(): void
    {
        $links = [['title' => 'Demo Download 1', 'url' => 'https://shop.test/downloadable/download/link/id/HASH/']];

        $linksResolver = $this->createMock(DownloadablePurchasedLinksResolver::class);
        $linksResolver->method('forOrderItem')->willReturnCallback(
            static fn (int $orderItemId): array => $orderItemId === 777 ? $links : []
        );
        $mapper = $this->newMapper($this->productDataResolver, $linksResolver);

        $item = $this->getMockBuilder(OrderItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getItemId')->willReturn(777);
        $item->method('getProductId')->willReturn(243);
        $item->method('getProductType')->willReturn('downloadable');
        $item->method('getSku')->willReturn('demo-downloadable-1');
        $item->method('getName')->willReturn('Downloadable Demo Product 1');
        $item->method('getQtyOrdered')->willReturn(1.0);
        $item->method('getPrice')->willReturn(629.55);
        $item->method('getChildrenItems')->willReturn([]);
        $item->method('getProductOptions')->willReturn(null);

        $result = $mapper->map($this->makeOrder(true, null, [$item]));

        $this->assertSame('Downloads: Demo Download 1', $result['items'][0]['description']);
        $this->assertArrayNotHasKey('additionalInfo', $result);
    }

    /**
     * @return void
     */
    public function testResetCachesClearsBothResolvers(): void
    {
        $this->productDataResolver->expects($this->once())->method('reset');
        $this->downloadableLinksResolver->expects($this->once())->method('reset');

        $this->mapper->resetCaches();
    }

    /**
     * @return void
     */
    public function testStatusLabelFallsBackToTheStorefrontAreaWhenTheCliHasNone(): void
    {
        $calls = 0;
        $order = $this->makeOrderWithStatus(1);
        $order->method('getStatusLabel')->willReturnCallback(
            static function () use (&$calls): string {
                if (++$calls === 1) {
                    throw new LocalizedException(__('Area code is not set'));
                }
                return 'Processing';
            }
        );
        $this->appState->expects($this->once())->method('emulateAreaCode')
            ->with(Area::AREA_FRONTEND, $this->callback('is_callable'))
            ->willReturnCallback(static fn (string $area, callable $callback): mixed => $callback());

        $this->assertSame('Processing', $this->mapper->map($order)['statusDescription']);
    }

    /**
     * @return void
     */
    public function testLogSkippedListsIncrementIdsAndStatuses(): void
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getIncrementId')->willReturn('000000032');
        $order->method('getStatus')->willReturn('custom');

        $this->logger->expects($this->once())->method('info')->with(
            'Yespo CDP: skipped 1 order(s), status not in Order status mapping: #000000032 (custom)'
        );

        $this->mapper->logSkipped([$order]);
    }

    /**
     * @return void
     */
    public function testLogSkippedTruncatesALongList(): void
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->getMock();
        $order->method('getIncrementId')->willReturn('1');
        $order->method('getStatus')->willReturn('custom');

        $this->logger->expects($this->once())->method('info')->with($this->stringEndsWith('(custom) and 2 more'));

        $this->mapper->logSkipped(array_fill(0, 52, $order));
    }

    /**
     * @return void
     */
    public function testLogSkippedIsSilentWithoutOrders(): void
    {
        $this->logger->expects($this->never())->method('info');

        $this->mapper->logSkipped([]);
    }
}
