<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\Config\Source;

use Yespo\Cdp\Model\Config\Source\CustomerPhoneAttributes;
use Magento\Eav\Model\Attribute as EavAttribute;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Collection as AttributeCollection;
use Magento\Eav\Model\Entity\Type as EntityType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CustomerPhoneAttributesTest extends TestCase
{
    private EavConfig&MockObject $eavConfig;
    private CustomerPhoneAttributes $source;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->eavConfig = $this->createMock(EavConfig::class);
        $this->source     = new CustomerPhoneAttributes($this->eavConfig, ['dob', 'password_hash']);
    }

    /**
     * @param string $backendType
     * @param string $code
     * @param string $label
     * @param string $input
     * @return EavAttribute&MockObject
     */
    private function makeAttribute(
        string $backendType,
        string $code,
        string $label = '',
        string $input = 'text'
    ): EavAttribute&MockObject {
        $attribute = $this->createMock(EavAttribute::class);
        $attribute->method('getBackendType')->willReturn($backendType);
        $attribute->method('getFrontendInput')->willReturn($input);
        $attribute->method('getAttributeCode')->willReturn($code);
        $attribute->method('getData')->with('frontend_label')->willReturn($label);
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
    public function testToOptionArrayAlwaysIncludesLeadingDefaultOption(): void
    {
        $this->mockAttributes([]);

        $options = $this->source->toOptionArray();

        $this->assertSame(
            ['value' => '', 'label' => '-- Use Default Address Phone Number --'],
            $options[0]
        );
    }

    /**
     * @return void
     */
    public function testToOptionArrayIncludesVarcharIntAndTextBackendTypes(): void
    {
        $this->mockAttributes([
            $this->makeAttribute('varchar', 'mobile_phone', 'Mobile Phone'),
            $this->makeAttribute('int', 'phone_pref', 'Phone Preference'),
            $this->makeAttribute('text', 'phone_note', 'Phone Note'),
        ]);

        $options = $this->source->toOptionArray();

        $this->assertCount(4, $options);
        $this->assertSame(['value' => 'mobile_phone', 'label' => 'Mobile Phone (mobile_phone)'], $options[1]);
        $this->assertSame(['value' => 'phone_pref', 'label' => 'Phone Preference (phone_pref)'], $options[2]);
        $this->assertSame(['value' => 'phone_note', 'label' => 'Phone Note (phone_note)'], $options[3]);
    }

    /**
     * @return void
     */
    public function testToOptionArrayExcludesAttributesOutsideAllowedBackendTypes(): void
    {
        $this->mockAttributes([
            $this->makeAttribute('datetime', 'created_at', 'Created At'),
            $this->makeAttribute('decimal', 'score', 'Score'),
        ]);

        $options = $this->source->toOptionArray();

        $this->assertCount(1, $options);
    }

    /**
     * @return void
     */
    public function testToOptionArrayIncludesStaticTextAttributes(): void
    {
        $this->mockAttributes([$this->makeAttribute('static', 'phone_static', 'Phone (static)')]);

        $options = $this->source->toOptionArray();

        $this->assertCount(2, $options);
        $this->assertSame(
            ['value' => 'phone_static', 'label' => 'Phone (static) (phone_static)'],
            $options[1]
        );
    }

    /**
     * @return void
     */
    public function testToOptionArrayExcludesConfiguredStaticCodes(): void
    {
        $this->mockAttributes([
            $this->makeAttribute('static', 'password_hash', 'Password Hash'),
            $this->makeAttribute('static', 'dob', 'Date of Birth', 'date'),
            $this->makeAttribute('static', 'taxvat', 'Tax/VAT Number'),
        ]);

        $options = $this->source->toOptionArray();

        $this->assertCount(2, $options);
        $this->assertSame('taxvat', $options[1]['value']);
    }

    /**
     * @return void
     */
    public function testToOptionArrayExcludesStaticAttributesWithNonTextInput(): void
    {
        $this->mockAttributes([$this->makeAttribute('static', 'flag_col', 'Flag', 'boolean')]);

        $this->assertCount(1, $this->source->toOptionArray());
    }

    /**
     * @return void
     */
    public function testToOptionArrayLabelFallsBackToAttributeCodeWhenFrontendLabelEmpty(): void
    {
        $this->mockAttributes([$this->makeAttribute('varchar', 'custom_phone', '')]);

        $options = $this->source->toOptionArray();

        $this->assertSame(['value' => 'custom_phone', 'label' => 'custom_phone (custom_phone)'], $options[1]);
    }

    /**
     * @return void
     */
    public function testToOptionArrayFallsBackToDefaultOptionOnlyWhenEavThrows(): void
    {
        $this->eavConfig->method('getEntityType')->willThrowException(new \RuntimeException('eav unavailable'));

        $options = $this->source->toOptionArray();

        $this->assertSame(
            [['value' => '', 'label' => '-- Use Default Address Phone Number --']],
            $options
        );
    }
}
