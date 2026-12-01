<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\CustomerAttributeColumn;
use Yespo\Cdp\Block\Adminhtml\Form\Field\MagentoOrderStatusColumn;
use Yespo\Cdp\Block\Adminhtml\Form\Field\YespoFieldIdColumn;
use Yespo\Cdp\Block\Adminhtml\Form\Field\YespoOrderStatusColumn;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Source\ContactFieldMappingAttributes;
use Yespo\Cdp\Model\Config\Source\CustomFields;
use Yespo\Cdp\Model\Config\Source\MagentoOrderStatus;
use Yespo\Cdp\Model\Config\Source\YespoOrderStatus;
use Magento\Framework\Escaper;
use Magento\Framework\View\Element\Context;
use PHPUnit\Framework\TestCase;

/**
 * The select columns of the mapping grids.
 */
class SelectColumnsTest extends TestCase
{
    /**
     * @return Context
     */
    private function makeContext(): Context
    {
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);

        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getEscaper')->willReturn($escaper);
        return $context;
    }

    /**
     * @param list<array{value: string, label: string}> $options
     * @param array<string, int> $mapping
     * @return YespoFieldIdColumn
     */
    private function makeFieldIdColumn(array $options, array $mapping): YespoFieldIdColumn
    {
        $source = $this->createMock(CustomFields::class);
        $source->method('toOptionArray')->willReturn($options);
        $config = $this->createMock(Config::class);
        $config->method('getContactFieldsMapping')->willReturn($mapping);

        return new YespoFieldIdColumn($this->makeContext(), $source, $config);
    }

    /**
     * @param YespoFieldIdColumn|CustomerAttributeColumn|MagentoOrderStatusColumn|YespoOrderStatusColumn $column
     * @return array<int|string, string>
     */
    private function optionsOf(object $column): array
    {
        $options = [];
        foreach ($column->getOptions() as $option) {
            $options[(string) $option['value']] = (string) $option['label'];
        }
        return $options;
    }

    /**
     * @return void
     */
    public function testFieldIdColumnListsTheYespoFields(): void
    {
        $column = $this->makeFieldIdColumn([['value' => '7', 'label' => 'Birthday (7)']], ['dob' => 7]);
        $column->setInputName('groups[x][esputnik_field_id]');

        $html = $column->_toHtml();

        $this->assertSame(['7' => 'Birthday (7)'], $this->optionsOf($column));
        $this->assertStringContainsString('name="groups[x][esputnik_field_id]"', $html);
        $this->assertStringContainsString('Birthday (7)', $html);
    }

    /**
     * @return void
     */
    public function testFieldIdColumnKeepsAMappedFieldThatIsNotInTheYespoList(): void
    {
        $column = $this->makeFieldIdColumn([['value' => '7', 'label' => 'Birthday (7)']], ['dob' => 7, 'gender' => 99]);

        $column->_toHtml();

        $options = $this->optionsOf($column);
        $this->assertSame([7, 99], array_keys($options));
        $this->assertStringContainsString('Field #99 (not in current Yespo list', (string) ($options[99] ?? ''));
    }

    /**
     * @return void
     */
    public function testFieldIdColumnBuildsItsOptionsOnlyOnce(): void
    {
        $column = $this->makeFieldIdColumn([['value' => '7', 'label' => 'Birthday (7)']], []);

        $column->_toHtml();
        $column->_toHtml();

        $this->assertCount(1, $column->getOptions());
    }

    /**
     * @return void
     */
    public function testCustomerAttributeColumnListsTheMappableAttributes(): void
    {
        $source = $this->createMock(ContactFieldMappingAttributes::class);
        $source->method('toOptionArray')->willReturn([
            ['value' => 'dob', 'label' => 'Date of Birth (dob)'],
            ['value' => 'gender', 'label' => 'Gender (gender)'],
        ]);
        $column = new CustomerAttributeColumn($this->makeContext(), $source);
        $column->setInputId('attr');

        $html = $column->_toHtml();

        $this->assertSame(['dob' => 'Date of Birth (dob)', 'gender' => 'Gender (gender)'], $this->optionsOf($column));
        $this->assertStringContainsString('id="attr"', $html);
    }

    /**
     * @return void
     */
    public function testOrderStatusColumnsAreReadOnlyForMagentoAndOfferSelectForYespo(): void
    {
        $yespoSource = $this->createMock(YespoOrderStatus::class);
        $yespoSource->method('toOptionArray')->willReturn([['value' => 'IN_PROGRESS', 'label' => __('In progress')]]);

        $magentoSource = $this->createMock(MagentoOrderStatus::class);
        $magentoSource->method('toOptionArray')->willReturn([['value' => 'processing', 'label' => 'Processing']]);
        $magentoColumn = new MagentoOrderStatusColumn($this->makeContext(), $magentoSource);
        $magentoColumn->setInputName('n');
        $magentoColumn->setInputId('i');
        $yespoColumn = new YespoOrderStatusColumn($this->makeContext(), $yespoSource);
        $magentoHtml = $magentoColumn->_toHtml();
        $yespoColumn->_toHtml();

        $this->assertStringContainsString('type="hidden"', $magentoHtml);
        $this->assertStringContainsString('<select', $magentoHtml);
        $this->assertStringContainsString('disabled="disabled"', $magentoHtml);
        $this->assertSame(['processing' => 'Processing'], $this->optionsOf($magentoColumn));
        $this->assertSame(['' => 'Select status', 'IN_PROGRESS' => 'In progress'], $this->optionsOf($yespoColumn));
    }

    /**
     * @return void
     */
    public function testYespoColumnShowsAnArrowAndOffersOnlyTheSourceStatuses(): void
    {
        $yespoSource = $this->createMock(YespoOrderStatus::class);
        $yespoSource->method('toOptionArray')->willReturn([['value' => 'IN_PROGRESS', 'label' => __('In progress')]]);
        $column = new YespoOrderStatusColumn($this->makeContext(), $yespoSource);

        $html = $column->_toHtml();

        $this->assertStringContainsString('yespo-status-arrow', $html);
        $this->assertStringContainsString('<% if (!yespo_status) { %> yespo-status-arrow--hidden<% } %>', $html);
        $this->assertSame(['' => 'Select status', 'IN_PROGRESS' => 'In progress'], $this->optionsOf($column));
    }

    /**
     * An escaped placeholder is never substituted by the row template: all rows would post under one name.
     *
     * @return void
     */
    public function testRowInputNamesKeepTheTemplatePlaceholder(): void
    {
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturn('escaped');
        $context = $this->getMockBuilder(Context::class)->disableOriginalConstructor()->getMock();
        $context->method('getEscaper')->willReturn($escaper);

        $columns = [
            new MagentoOrderStatusColumn($context, $this->createMock(MagentoOrderStatus::class)),
            new YespoOrderStatusColumn($context, $this->createMock(YespoOrderStatus::class)),
        ];
        foreach ($columns as $column) {
            $column->setInputName('value[<%- _id %>][status]');
            $column->setInputId('<%- _id %>_status');

            $html = $column->_toHtml();

            $this->assertMatchesRegularExpression(
                '#<input type="hidden" id="<%- _id %>_status" name="value\[<%- _id %>\]\[status\]"#',
                $html
            );
        }
    }
}
