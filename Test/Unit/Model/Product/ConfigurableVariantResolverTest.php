<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Product;

use Yespo\Cdp\Model\Product\ConfigurableVariantResolver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute as EavAttribute;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status as StockStatus;
use Magento\CatalogInventory\Model\ResourceModel\Stock\StatusFactory as StockStatusFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable\Attribute as ConfigurableAttribute;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yespo\Cdp\Test\Unit\Helper\MagicMethodsDouble;

class ConfigurableVariantResolverTest extends TestCase
{
    private ConfigurableVariantResolver $resolver;
    private StockStatus&MockObject $stockStatus;
    private ?RecordingChildCollection $lastCollection = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->stockStatus = $this->createMock(StockStatus::class);
        $stockStatusFactory = $this->createMock(StockStatusFactory::class);
        $stockStatusFactory->method('create')->willReturn($this->stockStatus);
        $this->resolver = new ConfigurableVariantResolver($stockStatusFactory);
    }

    /**
     * @return void
     */
    public function testResolveReturnsNonConfigurableProductUnchanged(): void
    {
        $simple = $this->makeProduct(10, 'simple');

        $this->assertSame($simple, $this->resolver->resolve($simple, ['93' => '52']));
    }

    /**
     * @return void
     */
    public function testResolveSkipsASoldOutVariantForTheDefault(): void
    {
        $soldOut   = $this->makeChild(11, false, ['color' => '50', 'size' => '60'], 5.0);
        $available = $this->makeChild(12, true, ['color' => '51', 'size' => '60'], 50.0);
        $parent    = $this->makeConfigurable([$soldOut, $available]);

        $this->assertSame($available, $this->resolver->resolve($parent));
    }

    /**
     * @return void
     */
    public function testDefaultVariantIsTheCheapestSalableOne(): void
    {
        $expensive = $this->makeChild(11, true, ['color' => '50', 'size' => '60'], 1650.15);
        $cheap     = $this->makeChild(12, true, ['color' => '51', 'size' => '60'], 27.45);
        $mid       = $this->makeChild(13, true, ['color' => '52', 'size' => '60'], 276.3);

        $this->assertSame($cheap, $this->resolver->getDefaultVariant($this->makeConfigurable([$expensive, $cheap, $mid])));
    }

    /**
     * @return void
     */
    public function testDefaultVariantKeepsTheFirstOneOnAPriceTie(): void
    {
        $first  = $this->makeChild(11, true, ['color' => '50', 'size' => '60'], 27.45);
        $second = $this->makeChild(12, true, ['color' => '51', 'size' => '60'], 27.45);

        $this->assertSame($first, $this->resolver->getDefaultVariant($this->makeConfigurable([$first, $second])));
    }

    /**
     * @return void
     */
    public function testResolveReturnsVariantMatchingEveryChosenAttribute(): void
    {
        $first  = $this->makeChild(11, true, ['color' => '50', 'size' => '60']);
        $chosen = $this->makeChild(12, false, ['color' => '51', 'size' => '61']);
        $parent = $this->makeConfigurable([$first, $chosen]);

        $this->assertSame($chosen, $this->resolver->resolve($parent, ['93' => '51', '94' => 61]));
    }

    /**
     * @return void
     */
    public function testResolveFallsBackToDefaultVariantWhenChoiceIsIncomplete(): void
    {
        $first  = $this->makeChild(11, true, ['color' => '50', 'size' => '60']);
        $second = $this->makeChild(12, true, ['color' => '51', 'size' => '61']);
        $parent = $this->makeConfigurable([$first, $second]);

        $this->assertSame($first, $this->resolver->resolve($parent, ['93' => '51']));
    }

    /**
     * @return void
     */
    public function testGetDefaultVariantIsTheFirstChildWhenNoneIsSalable(): void
    {
        $first  = $this->makeChild(11, false, ['color' => '50', 'size' => '60']);
        $second = $this->makeChild(12, false, ['color' => '51', 'size' => '61']);

        $this->assertSame($first, $this->resolver->getDefaultVariant($this->makeConfigurable([$first, $second])));
    }

    /**
     * @return void
     */
    public function testGetVariantsKeepsSoldOutChildrenAndTheirStock(): void
    {
        $soldOut   = $this->makeChild(11, false, ['color' => '50', 'size' => '60']);
        $available = $this->makeChild(12, true, ['color' => '51', 'size' => '60']);

        $variants = $this->resolver->getVariants($this->makeConfigurable([$soldOut, $available]));

        $this->assertSame([$soldOut, $available], $variants);
        $this->assertFalse($variants[0]->isSalable());
    }

    /**
     * @return void
     */
    public function testGetVariantsJoinsTheStockWithoutFilteringByIt(): void
    {
        $this->stockStatus->expects($this->once())
            ->method('addStockDataToCollection')
            ->with($this->isInstanceOf(RecordingChildCollection::class), false);

        $this->resolver->getVariants($this->makeConfigurable([$this->makeChild(11, false, [])]));

        $this->assertTrue($this->lastCollection?->hasFlag('has_stock_status_filter'));
    }

    /**
     * @return void
     */
    public function testGetVariantsLoadsOnlyEnabledChildrenWithTheSuperAttributes(): void
    {
        $this->resolver->getVariants($this->makeConfigurable([]));

        $collection = $this->lastCollection;
        $this->assertNotNull($collection);
        $this->assertSame([['status', ['eq' => 1]]], $collection->filters);
        $this->assertContains('color', $collection->selected);
        $this->assertContains('size', $collection->selected);
        $this->assertContains('price', $collection->selected);
    }

    /**
     * @return void
     */
    public function testGetVariantsLoadsTheChildrenOnlyOncePerProduct(): void
    {
        $parent = $this->makeConfigurable([$this->makeChild(11, true, [])]);

        $this->resolver->getVariants($parent);
        $this->resolver->getVariants($parent);
        $this->resolver->resolve($parent);

        $this->assertSame(1, $this->lastCollection?->loads);
    }

    /**
     * @return void
     */
    public function testGetVariantsOfANonConfigurableProductIsEmpty(): void
    {
        $this->assertSame([], $this->resolver->getVariants($this->makeProduct(10, 'simple')));
    }

    /**
     * @return void
     */
    public function testResolveReturnsParentWhenConfigurableHasNoChildren(): void
    {
        $parent = $this->makeConfigurable([]);

        $this->assertSame($parent, $this->resolver->resolve($parent));
    }

    /**
     * @return void
     */
    public function testGetSuperAttributesMapsAttributeIdToCode(): void
    {
        $this->assertSame(
            ['93' => 'color', '94' => 'size'],
            $this->resolver->getSuperAttributes($this->makeConfigurable([]))
        );
    }

    /**
     * @param array<int, Product&MockObject> $children
     * @return Product&MockObject
     */
    private function makeConfigurable(array $children): Product&MockObject
    {
        $collection = new RecordingChildCollection($children);
        $this->lastCollection = $collection;
        $typeInstance = $this->createMock(Configurable::class);
        $typeInstance->method('getUsedProductCollection')->willReturn($collection);
        $typeInstance->method('getConfigurableAttributes')->willReturn([
            $this->makeSuperAttribute(93, 'color'),
            $this->makeSuperAttribute(94, 'size'),
        ]);

        $product = $this->makeProduct(1, Configurable::TYPE_CODE);
        $product->method('getTypeInstance')->willReturn($typeInstance);
        return $product;
    }

    /**
     * @param int $id
     * @param string $code
     * @return ConfigurableAttribute&MockObject
     */
    private function makeSuperAttribute(int $id, string $code): ConfigurableAttribute&MockObject
    {
        $eavAttribute = $this->createMock(EavAttribute::class);
        $eavAttribute->method('getId')->willReturn($id);
        $eavAttribute->method('getAttributeCode')->willReturn($code);

        $attribute = $this->getMockBuilder(MagicMethodsDouble::of(ConfigurableAttribute::class, ['getProductAttribute']))
            ->disableOriginalConstructor()
            ->onlyMethods(['getProductAttribute'])
            ->getMock();
        $attribute->method('getProductAttribute')->willReturn($eavAttribute);
        return $attribute;
    }

    /**
     * @param int $id
     * @param bool $salable
     * @param array<string, string> $data
     * @param float $price
     * @return Product&MockObject
     */
    private function makeChild(int $id, bool $salable, array $data, float $price = 0.0): Product&MockObject
    {
        $child = $this->makeProduct($id, 'simple');
        $child->method('isSalable')->willReturn($salable);
        $child->method('getFinalPrice')->willReturn($price);
        $child->method('getData')->willReturnCallback(static fn ($key = '') => $data[$key] ?? null);
        return $child;
    }

    /**
     * @param int $id
     * @param string $typeId
     * @return Product&MockObject
     */
    private function makeProduct(int $id, string $typeId): Product&MockObject
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn($typeId);
        return $product;
    }
}
