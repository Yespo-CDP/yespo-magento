<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Tracking;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Pricing\ShopperPrice;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Product\BundlePriceAllocator;
use Yespo\Cdp\Model\Product\BundleSplitter;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Yespo\Cdp\Model\Product\ProductKeyResolver;
use Yespo\Cdp\Model\Tracking\CartGuidRegistry;
use Yespo\Cdp\Model\Tracking\CartEventBuilder;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CartEventBuilderTest extends TestCase
{
    private Config&MockObject $config;
    private ProductKeyResolver&MockObject $productKeyResolver;
    private CartGuidRegistry&MockObject $cartGuidRegistry;
    private CartEventBuilder $builder;
    private ShopperPrice&MockObject $shopperPrice;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->config             = $this->createMock(Config::class);
        $this->productKeyResolver = $this->createMock(ProductKeyResolver::class);
        $this->cartGuidRegistry   = $this->createMock(CartGuidRegistry::class);
        $this->shopperPrice       = $this->createMock(ShopperPrice::class);
        $this->builder            = new CartEventBuilder(
            $this->config,
            $this->productKeyResolver,
            $this->cartGuidRegistry,
            new BundleSplitter(new BundlePriceAllocator(), $this->createMock(ProductCollectionFactory::class), $this->createMock(Logger::class)),
            $this->shopperPrice,
            $this->createMock(Logger::class)
        );
    }

    /**
     * @return void
     */
    public function testBuildSendsPricesInTheCartCurrencyWithoutConversion(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $quote = $this->makeQuote([$this->makeItem('456', 49.5, 2.0, 9.0)], null, 'EUR');

        $payload = $this->builder->build($quote);

        $this->assertSame([
            [
                'productKey'          => '456',
                'price'               => '49.50',
                'discount'            => '4.50',
                'quantity'            => 2,
                'price_currency_code' => 'EUR',
            ],
        ], $payload['StatusCart']['Products']);
    }

    /**
     * @param list<QuoteItem&MockObject> $items
     * @param int|null $id
     * @param string $currency
     * @return Quote&MockObject
     */
    private function makeQuote(array $items, ?int $id = null, string $currency = 'USD'): Quote&MockObject
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId', 'getAllVisibleItems'])
            ->getMock();
        $quote->method('getId')->willReturn($id);
        $quote->method('getStoreId')->willReturn(1);
        $quote->method('getAllVisibleItems')->willReturn($items);
        $quote->setData('quote_currency_code', $currency);
        return $quote;
    }

    /**
     * @param string $productKey
     * @param float $price
     * @param float $qty
     * @param float $discountAmount
     * @return QuoteItem&MockObject
     */
    private function makeItem(
        string $productKey,
        float $price,
        float $qty,
        float $discountAmount = 0.0
    ): QuoteItem&MockObject
    {
        $item = $this->getMockBuilder(QuoteItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getData')->willReturnMap([
            ['qty', null, $qty],
            ['row_total', null, $price * $qty],
            ['discount_amount', null, $discountAmount],
        ]);
        $this->productKeyResolver->method('resolveFromQuoteItem')->with($item)->willReturn($productKey);
        return $item;
    }

    /**
     * @return void
     */
    public function testBuildMapsProductsWithCurrencyCode(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $quote = $this->makeQuote([$this->makeItem('456', 49.5, 2.0, 9.0)]);

        $payload = $this->builder->build($quote);

        $this->assertSame([
            [
                'productKey'          => '456',
                'price'               => '49.50',
                'discount'            => '4.50',
                'quantity'            => 2,
                'price_currency_code' => 'USD',
            ],
        ], $payload['StatusCart']['Products']);
        $this->assertSame('StatusCart', $payload['GeneralInfo']['eventName']);
    }

    /**
     * @return void
     */
    public function testBuildRoundsAFractionalQuantityUpToAWholeNumber(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $quote = $this->makeQuote([
            $this->makeItem('1', 10.0, 0.5),
            $this->makeItem('2', 10.0, 2.5),
            $this->makeItem('3', 10.0, 3.0),
        ]);

        $payload = $this->builder->build($quote);

        $this->assertSame([1, 3, 3], array_column($payload['StatusCart']['Products'], 'quantity'));
    }

    /**
     * @return void
     */
    public function testBuildSendsPriceAndDiscountWithTaxWhenTheCartShowsTax(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $this->shopperPrice->method('cartIncludesTax')->willReturn(true);
        $item = $this->getMockBuilder(QuoteItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getData')->willReturnMap([
            ['price', null, 225.0],
            ['qty', null, 1.0],
            ['discount_amount', null, 22.5],
            ['row_total', null, 225.0],
            ['tax_amount', null, 20.25],
            ['row_total_incl_tax', null, 247.5],
        ]);
        $this->productKeyResolver->method('resolveFromQuoteItem')->with($item)->willReturn('111');

        $product = $this->builder->build($this->makeQuote([$item]))['StatusCart']['Products'][0];

        $this->assertSame('247.50', $product['price']);
        $this->assertSame('24.75', $product['discount']);
    }

    /**
     * @return void
     */
    public function testBuildTakesThePriceInTheCartCurrencyNotTheBaseItemPrice(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $item = $this->getMockBuilder(QuoteItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getData')->willReturnMap([
            ['price', null, 22.23],
            ['qty', null, 2.0],
            ['row_total', null, 2000.7],
            ['discount_amount', null, 100.0],
        ]);
        $this->productKeyResolver->method('resolveFromQuoteItem')->with($item)->willReturn('506');

        $product = $this->builder->build($this->makeQuote([$item], null, 'UAH'))['StatusCart']['Products'][0];

        $this->assertSame('1000.35', $product['price']);
        $this->assertSame('50.00', $product['discount']);
        $this->assertSame('UAH', $product['price_currency_code']);
    }

    /**
     * @return void
     */
    public function testBuildReturnsEmptyProductsArrayForEmptyCart(): void
    {
        $quote = $this->makeQuote([]);

        $payload = $this->builder->build($quote);

        $this->assertSame([], $payload['StatusCart']['Products']);
    }

    /**
     * @return void
     */
    public function testBuildReportsAnEmptyCartWhenToldTheOrderEmptiedItEvenIfTheQuoteStillHoldsItems(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $quote = $this->makeQuote([$this->makeItem('456', 49.5, 2.0, 9.0)]);

        $payload = $this->builder->build($quote, [], null, true);

        $this->assertSame([], $payload['StatusCart']['Products']);
        $this->assertSame('StatusCart', $payload['GeneralInfo']['eventName']);
    }

    /**
     * @return void
     */
    public function testBuildGeneratesANewGuidOnEveryCall(): void
    {
        $quote = $this->makeQuote([]);

        $first  = $this->builder->build($quote)['StatusCart']['GUID'];
        $second = $this->builder->build($quote)['StatusCart']['GUID'];

        $this->assertNotSame($first, $second);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $first
        );
    }

    /**
     * @return void
     */
    public function testBuildKeepsTheGuidWithTheQuote(): void
    {
        $quote = $this->makeQuote([], 77);
        $saved = [];
        $this->cartGuidRegistry->expects($this->once())->method('save')
            ->willReturnCallback(static function (int $quoteId, string $guid) use (&$saved): void {
                $saved = [$quoteId, $guid];
            });

        $guid = $this->builder->build($quote)['StatusCart']['GUID'];

        $this->assertSame([77, $guid], $saved);
    }

    /**
     * @return void
     */
    public function testBuildKeepsOnlyTheLatestGuidOfAQuote(): void
    {
        $quote = $this->makeQuote([], 77);
        $saved = [];
        $this->cartGuidRegistry->method('save')
            ->willReturnCallback(static function (int $quoteId, string $guid) use (&$saved): void {
                $saved[$quoteId] = $guid;
            });

        $first  = $this->builder->build($quote)['StatusCart']['GUID'];
        $second = $this->builder->build($quote)['StatusCart']['GUID'];

        $this->assertNotSame($first, $second);
        $this->assertSame([77 => $second], $saved);
    }

    /**
     * @return void
     */
    public function testBuildDoesNotKeepAGuidForAQuoteWithoutAnId(): void
    {
        $this->cartGuidRegistry->expects($this->never())->method('save');

        $payload = $this->builder->build($this->makeQuote([]));

        $this->assertNotSame('', $payload['StatusCart']['GUID']);
    }

    /**
     * @return void
     */
    public function testBuildStillSendsTheGuidWhenKeepingItFails(): void
    {
        $quote = $this->makeQuote([], 77);
        $this->cartGuidRegistry->method('save')->willThrowException(new \RuntimeException('db gone'));

        $payload = $this->builder->build($quote);

        $this->assertNotSame('', $payload['StatusCart']['GUID']);
    }

    /**
     * @param int $productId
     * @param float $qty
     * @param float $rowTotal
     * @param float $discount
     * @param string $type
     * @param list<QuoteItem&MockObject> $children
     * @return QuoteItem&MockObject
     */
    private function makeBundleItem(
        int $productId,
        float $qty,
        float $rowTotal,
        float $discount,
        string $type = 'simple',
        array $children = []
    ): QuoteItem&MockObject {
        $item = $this->getMockBuilder(QuoteItem::class)->disableOriginalConstructor()->getMock();
        $item->method('getProductType')->willReturn($type);
        $item->method('getName')->willReturn('Item ' . $productId);
        $item->method('getChildren')->willReturn($children);
        $item->method('getData')->willReturnMap([
            ['product_id', null, $productId],
            ['qty', null, $qty],
            ['row_total', null, $rowTotal],
            ['discount_amount', null, $discount],
            ['quote_id', null, 7],
        ]);
        return $item;
    }

    /**
     * @return void
     */
    public function testBuildReportsABundleAsItsComponentsPricedNetOfDiscounts(): void
    {
        $this->config->method('getSiteId')->willReturn('4E75283');
        $bundle = $this->makeBundleItem(255, 1.0, 450.0, 0.0, 'bundle', [
            $this->makeBundleItem(253, 1.0, 300.0, 0.0),
            $this->makeBundleItem(254, 1.0, 150.0, 22.5),
        ]);

        $payload = $this->builder->build($this->makeQuote([$bundle]));

        $this->assertSame([
            ['productKey' => '253', 'price' => '300.00', 'discount' => '0.00', 'quantity' => 1, 'price_currency_code' => 'USD'],
            ['productKey' => '254', 'price' => '127.50', 'discount' => '0.00', 'quantity' => 1, 'price_currency_code' => 'USD'],
        ], $payload['StatusCart']['Products']);
    }
}
