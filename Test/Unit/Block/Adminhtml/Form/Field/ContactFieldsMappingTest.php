<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\CustomerAttributeColumn;
use Yespo\Cdp\Block\Adminhtml\Form\Field\YespoFieldIdColumn;
use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\View\LayoutInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ContactFieldsMappingTest extends TestCase
{
    private Config&MockObject $config;
    private LayoutInterface&MockObject $layout;
    private TestableContactFieldsMapping $block;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(
            function (string $type) {
                /** @var class-string<object> $type */
                return $this->createMock($type);
            }
        );
        ObjectManager::setInstance($objectManager);

        $attributeRenderer = $this->createMock(CustomerAttributeColumn::class);
        $attributeRenderer->method('calcOptionHash')->willReturnCallback(static fn (string $value): string => 'a-' . $value);
        $fieldIdRenderer = $this->createMock(YespoFieldIdColumn::class);
        $fieldIdRenderer->method('calcOptionHash')->willReturnCallback(static fn (string $value): string => 'f-' . $value);

        $this->layout = $this->createMock(LayoutInterface::class);
        $this->layout->method('createBlock')->willReturnCallback(
            static fn (string $type) => $type === CustomerAttributeColumn::class ? $attributeRenderer : $fieldIdRenderer
        );

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getLayout')->willReturn($this->layout);

        $this->config = $this->createMock(Config::class);
        $this->block  = new TestableContactFieldsMapping(
            $context,
            $this->config,
            [],
            $this->createMock(SecureHtmlRenderer::class)
        );
    }

    /**
     * @return void
     */
    public function testMappingIsLockedWhileDataSyncIsEnabled(): void
    {
        $this->config->method('isDataSyncEnabledRaw')->willReturn(true);
        $element = $this->getMockBuilder(AbstractElement::class)->disableOriginalConstructor()->getMock();
        $element->expects($this->once())->method('setData')->with('disabled', true);

        $this->assertSame($this->block->stubHtml, $this->block->renderElement($element));
    }

    /**
     * @return void
     */
    public function testMappingIsEditableWhileDataSyncIsOff(): void
    {
        $this->config->method('isDataSyncEnabledRaw')->willReturn(false);
        $element = $this->getMockBuilder(AbstractElement::class)->disableOriginalConstructor()->getMock();
        $element->expects($this->never())->method('setData');

        $this->assertSame($this->block->stubHtml, $this->block->renderElement($element));
    }

    /**
     * @return void
     */
    public function testGridHasAnAttributeAndAYespoFieldColumnWithOneRendererEach(): void
    {
        $this->layout->expects($this->exactly(2))->method('createBlock');

        $this->block->prepareToRender();
        $this->block->prepareToRender();

        $columns = $this->block->getColumns();
        $this->assertSame(['attribute_code', 'esputnik_field_id'], array_keys($columns));
        $this->assertInstanceOf(CustomerAttributeColumn::class, $columns['attribute_code']['renderer']);
        $this->assertInstanceOf(YespoFieldIdColumn::class, $columns['esputnik_field_id']['renderer']);
        $this->assertSame('Add Mapping', $this->block->addButtonLabel());
    }

    /**
     * @return void
     */
    public function testSavedRowPreselectsItsAttributeAndField(): void
    {
        $row = new DataObject(['attribute_code' => 'dob', 'esputnik_field_id' => '7']);

        $this->block->prepareArrayRow($row);

        $this->assertSame(
            ['option_a-dob' => 'selected="selected"', 'option_f-7' => 'selected="selected"'],
            $row->getData('option_extra_attrs')
        );
    }
}
