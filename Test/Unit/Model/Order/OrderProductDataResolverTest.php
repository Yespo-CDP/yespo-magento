<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Order;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Model\Order\OrderProductDataResolver;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OrderProductDataResolverTest extends TestCase
{
    private ProductCollectionFactory&MockObject $productCollectionFactory;
    private CategoryCollectionFactory&MockObject $categoryCollectionFactory;
    private ResourceConnection&MockObject $resourceConnection;
    private AdapterInterface&MockObject $connection;
    private StoreManagerInterface&MockObject $storeManager;
    private OrderProductDataResolver $resolver;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->productCollectionFactory  = $this->createMock(ProductCollectionFactory::class);
        $this->categoryCollectionFactory = $this->createMock(CategoryCollectionFactory::class);
        $this->resourceConnection        = $this->createMock(ResourceConnection::class);
        $this->connection                = $this->createMock(AdapterInterface::class);
        $this->storeManager              = $this->createMock(StoreManagerInterface::class);

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);

        $this->productCollectionFactory->method('create')->willReturn($this->makeProductCollection([]));

        $store = $this->getMockBuilder(Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getBaseUrl')->willReturnCallback(
            static fn (string $type): string => $type === UrlInterface::URL_TYPE_MEDIA
                ? 'https://shop.example.com/media/'
                : 'https://shop.example.com/'
        );
        $this->storeManager->method('getStore')->willReturn($store);

        $this->resolver = new OrderProductDataResolver(
            $this->productCollectionFactory,
            $this->categoryCollectionFactory,
            $this->resourceConnection,
            $this->storeManager,
            $this->createMock(Logger::class)
        );
    }

    /**
     * @param list<Category&MockObject> $categories
     * @return CategoryCollection&MockObject
     */
    private function makeCategoryCollection(array $categories): CategoryCollection&MockObject
    {
        $collection = $this->createMock(CategoryCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($categories));
        return $collection;
    }

    /**
     * @param list<Product&MockObject> $products
     * @return ProductCollection&MockObject
     */
    private function makeProductCollection(array $products): ProductCollection&MockObject
    {
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('setStoreId')->willReturnSelf();
        $collection->method('addIdFilter')->willReturnSelf();
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addUrlRewrite')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($products));
        return $collection;
    }

    /**
     * @param int $id
     * @param string $name
     * @param int $level
     * @return Category&MockObject
     */
    private function makeCategory(int $id, string $name, int $level): Category&MockObject
    {
        $category = $this->getMockBuilder(Category::class)->disableOriginalConstructor()->getMock();
        $category->method('getId')->willReturn($id);
        $category->method('getName')->willReturn($name);
        $category->method('getLevel')->willReturn($level);
        return $category;
    }

    /**
     * @param int $id
     * @param string $requestPath
     * @param string $image
     * @param string $shortDescription
     * @return Product&MockObject
     */
    private function makeProduct(
        int $id,
        string $requestPath,
        string $image,
        string $shortDescription = ''
    ): Product&MockObject {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->getMock();
        $product->method('getId')->willReturn($id);
        $product->method('getData')->willReturnCallback(
            static fn (string $key): string => match ($key) {
                'image'             => $image,
                'request_path'      => $requestPath,
                'short_description' => $shortDescription,
                default            => '',
            }
        );
        return $product;
    }

    /**
     * @return void
     */
    public function testCategoryReturnsTheFallbackWhenNothingIsPrimed(): void
    {
        $this->assertSame(OrderProductDataResolver::FALLBACK_CATEGORY, $this->resolver->category(789));
    }

    /**
     * @return void
     */
    public function testCategoryReturnsTheDeepestAssignedCategoryName(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['product_id' => '789', 'category_id' => '10'],
            ['product_id' => '789', 'category_id' => '25'],
        ]);
        $this->categoryCollectionFactory->method('create')->willReturn($this->makeCategoryCollection([
            $this->makeCategory(10, 'Watches', 2),
            $this->makeCategory(25, 'Smart Watches', 4),
        ]));

        $this->resolver->prime([789], 1);

        $this->assertSame('Smart Watches', $this->resolver->category(789));
    }

    /**
     * @return void
     */
    public function testCategoryFallsBackToTheFallbackProductWhenTheChildHasNone(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['product_id' => '4000', 'category_id' => '10'],
        ]);
        $this->categoryCollectionFactory->method('create')->willReturn($this->makeCategoryCollection([
            $this->makeCategory(10, 'Watches', 2),
        ]));

        $this->resolver->prime([5001, 4000], 1);

        $this->assertSame('Watches', $this->resolver->category(5001, 4000));
        $this->assertSame(OrderProductDataResolver::FALLBACK_CATEGORY, $this->resolver->category(5001));
    }

    /**
     * @return void
     */
    public function testUrlAndImageUrlAreBuiltFromTheStoreBaseUrls(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->productCollectionFactory = $this->createMock(ProductCollectionFactory::class);
        $this->productCollectionFactory->method('create')->willReturn($this->makeProductCollection([
            $this->makeProduct(789, 'smart-watch.html', '/s/w/smart_watch.jpg'),
        ]));
        $resolver = new OrderProductDataResolver(
            $this->productCollectionFactory,
            $this->categoryCollectionFactory,
            $this->resourceConnection,
            $this->storeManager,
            $this->createMock(Logger::class)
        );

        $resolver->prime([789], 1);

        $this->assertSame('https://shop.example.com/smart-watch.html', $resolver->url(789));
        $this->assertSame('https://shop.example.com/media/catalog/product/s/w/smart_watch.jpg', $resolver->imageUrl(789));
    }

    /**
     * @return void
     */
    public function testShortDescriptionIsReducedToPlainTextAndDirectivesAreDropped(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->productCollectionFactory = $this->createMock(ProductCollectionFactory::class);
        $this->productCollectionFactory->method('create')->willReturn($this->makeProductCollection([
            $this->makeProduct(
                789,
                'smart-watch.html',
                '/s/w/smart_watch.jpg',
                '<p>Content</p><img src="{{media url=&quot;x.jpg&quot;}}" alt="" />'
            ),
            $this->makeProduct(790, 'plain.html', '/p/l/plain.jpg'),
        ]));
        $resolver = new OrderProductDataResolver(
            $this->productCollectionFactory,
            $this->categoryCollectionFactory,
            $this->resourceConnection,
            $this->storeManager,
            $this->createMock(Logger::class)
        );

        $resolver->prime([789, 790], 1);

        $this->assertSame('Content', $resolver->shortDescription(789));
        $this->assertNull($resolver->shortDescription(790));
    }

    /**
     * @return void
     */
    public function testPrimeOnlyQueriesIdsItHasNotSeenBefore(): void
    {
        $this->connection->expects($this->once())->method('fetchAll')->willReturn([]);
        $this->categoryCollectionFactory->method('create')->willReturn($this->makeCategoryCollection([]));

        $this->resolver->prime([789], 1);
        $this->resolver->prime([789], 1);
    }

    /**
     * @return void
     */
    public function testResetMakesTheNextPrimeQueryTheProductsAgain(): void
    {
        $this->connection->expects($this->exactly(2))->method('fetchAll')->willReturn([]);
        $this->categoryCollectionFactory->method('create')->willReturn($this->makeCategoryCollection([]));

        $this->resolver->prime([789], 1);
        $this->resolver->reset();
        $this->resolver->prime([789], 1);
    }

    /**
     * @return void
     */
    public function testKeepsProductDataPerStoreView(): void
    {
        $productCollectionFactory = $this->createMock(ProductCollectionFactory::class);
        $productCollectionFactory->expects($this->exactly(2))->method('create')->willReturnOnConsecutiveCalls(
            $this->makeProductCollection([$this->makeProduct(10, 'watch.html', '', 'Smart watch')]),
            $this->makeProductCollection([$this->makeProduct(10, 'godynnyk.html', '', 'Розумний годинник')])
        );
        $resolver = new OrderProductDataResolver(
            $productCollectionFactory,
            $this->categoryCollectionFactory,
            $this->resourceConnection,
            $this->storeManager,
            $this->createMock(Logger::class)
        );

        $resolver->prime([10], 1);
        $this->assertSame('https://shop.example.com/watch.html', $resolver->url(10));

        $resolver->prime([10], 2);
        $this->assertSame('https://shop.example.com/godynnyk.html', $resolver->url(10));
        $this->assertSame('Розумний годинник', $resolver->shortDescription(10));

        $resolver->prime([10], 1);
        $this->assertSame('https://shop.example.com/watch.html', $resolver->url(10));
        $this->assertSame('Smart watch', $resolver->shortDescription(10));
    }

    /**
     * @return void
     */
    public function testLoadsCategoryNamesForTheOrdersStoreView(): void
    {
        $this->connection->method('fetchAll')->willReturn([['product_id' => '10', 'category_id' => '5']]);
        $collection = $this->makeCategoryCollection([$this->makeCategory(5, 'Годинники', 3)]);
        $collection->expects($this->once())->method('setStoreId')->with(2);
        $this->categoryCollectionFactory->method('create')->willReturn($collection);

        $this->resolver->prime([10], 2);

        $this->assertSame('Годинники', $this->resolver->category(10));
    }
}
