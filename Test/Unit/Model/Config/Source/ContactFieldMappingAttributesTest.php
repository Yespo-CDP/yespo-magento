<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config\Source\ContactFieldMappingAttributes;
use Magento\Eav\Model\Attribute as EavAttribute;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Collection as AttributeCollection;
use Magento\Eav\Model\Entity\Type as EntityType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ContactFieldMappingAttributesTest extends TestCase
{
    private EavConfig&MockObject $eavConfig;
    private ContactFieldMappingAttributes $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->eavConfig = $this->createMock(EavConfig::class);
        $this->source     = new ContactFieldMappingAttributes($this->eavConfig);
    }

    /**
     * @param string $code
     * @param string $label
     * @param string $backendType
     * @return EavAttribute&MockObject
     */
    private function makeAttribute(string $code, string $label = '', string $backendType = 'varchar'): EavAttribute&MockObject
    {
        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getAttributeCode')->willReturn($code);
        $attribute->method('getData')->with('frontend_label')->willReturn($label);
        $attribute->method('getBackendType')->willReturn($backendType);
        return $attribute;
    }

    /**
     * @param list<EavAttribute&MockObject> $attributes
     * @return void
     */
    private function mockAttributes(array $attributes): void
    {
        $collection = $this->createMock(AttributeCollection::class);
        $collection->method('getItems')->willReturn($attributes);
        $entityType = $this->createMock(EntityType::class);
        $entityType->method('getAttributeCollection')->willReturn($collection);
        $this->eavConfig->method('getEntityType')->with('customer')->willReturn($entityType);
    }

    /**
     * @return void
     */
    public function testToOptionArrayExcludesAttributesInExcludedCodesList(): void
    {
        $this->mockAttributes([
            $this->makeAttribute('password_hash'),
            $this->makeAttribute('rp_token'),
            $this->makeAttribute('confirmation'),
            $this->makeAttribute('default_billing'),
            $this->makeAttribute('website_id'),
            $this->makeAttribute('firstname', 'First Name'),
        ]);

        $options = $this->source->toOptionArray();

        $this->assertCount(1, $options);
        $this->assertSame('firstname', $options[0]['value']);
    }

    /**
     * @return void
     */
    public function testToOptionArrayIncludesStaticBackendTypeAttributeUnlikePhoneAttributes(): void
    {
        $this->mockAttributes([$this->makeAttribute('dob', 'Date of Birth', 'static')]);

        $options = $this->source->toOptionArray();

        $this->assertSame(
            [['value' => 'dob', 'label' => 'Date of Birth (dob)']],
            $options
        );
    }

    /**
     * @return void
     */
    public function testToOptionArrayLabelFallsBackToAttributeCodeWhenFrontendLabelEmpty(): void
    {
        $this->mockAttributes([$this->makeAttribute('custom_field', '')]);

        $options = $this->source->toOptionArray();

        $this->assertSame(
            [['value' => 'custom_field', 'label' => 'custom_field (custom_field)']],
            $options
        );
    }

    /**
     * @return void
     */
    public function testToOptionArrayReturnsEmptyArrayWhenEavThrows(): void
    {
        $this->eavConfig->method('getEntityType')->willThrowException(new \RuntimeException('eav unavailable'));

        $this->assertSame([], $this->source->toOptionArray());
    }
}
