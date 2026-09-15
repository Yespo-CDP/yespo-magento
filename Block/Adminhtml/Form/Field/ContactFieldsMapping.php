<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

/**
 * Class ContactFieldsMapping
 * @package Yespo\Cdp\Block\Adminhtml\Form\Field
 */
class ContactFieldsMapping extends AbstractFieldArray
{
    private ?CustomerAttributeColumn $customerAttributeRenderer = null;
    private ?YespoFieldIdColumn $yespoFieldIdRenderer = null;

    /**
     * ContactFieldsMapping constructor.
     * @param Context $context
     * @param Config $config
     * @param array $data
     * @param SecureHtmlRenderer|null $secureRenderer
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null
    ) {
        parent::__construct($context, $data, $secureRenderer);
    }

    /**
     * @param AbstractElement $element
     * @return string
     * @throws LocalizedException
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        if ($this->config->isDataSyncEnabled()) {
            $element->setData('disabled', true);
        }
        return parent::_getElementHtml($element);
    }

    /**
     * @return void
     * @throws LocalizedException
     */
    protected function _prepareToRender(): void
    {
        $this->addColumn('attribute_code', [
            'label'    => __('Customer Attribute'),
            'renderer' => $this->getCustomerAttributeRenderer(),
        ]);
        $this->addColumn('esputnik_field_id', [
            'label'    => __('Yespo Field ID'),
            'renderer' => $this->getYespoFieldIdRenderer(),
            'style'    => 'width:220px',
        ]);
        $this->_addAfter       = false;
        $this->_addButtonLabel = (string) __('Add Mapping');
    }

    /**
     * @param DataObject $row
     * @return void
     * @throws LocalizedException
     */
    protected function _prepareArrayRow(DataObject $row): void
    {
        $attributeRenderer = $this->getCustomerAttributeRenderer();
        $fieldIdRenderer    = $this->getYespoFieldIdRenderer();

        $attributeKey = 'option_' . $attributeRenderer->calcOptionHash($row->getData('attribute_code'));
        $fieldIdKey   = 'option_' . $fieldIdRenderer->calcOptionHash($row->getData('esputnik_field_id'));

        $row->setData('option_extra_attrs', [
            $attributeKey => 'selected="selected"',
            $fieldIdKey   => 'selected="selected"',
        ]);
    }

    /**
     * @return CustomerAttributeColumn
     * @throws LocalizedException
     */
    private function getCustomerAttributeRenderer(): CustomerAttributeColumn
    {
        if ($this->customerAttributeRenderer === null) {
            /** @var CustomerAttributeColumn $block */
            $block = $this->getLayout()->createBlock(
                CustomerAttributeColumn::class,
                '',
                ['data' => ['is_render_to_js_template' => true]]
            );
            $this->customerAttributeRenderer = $block;
        }
        return $this->customerAttributeRenderer;
    }

    /**
     * @return YespoFieldIdColumn
     * @throws LocalizedException
     */
    private function getYespoFieldIdRenderer(): YespoFieldIdColumn
    {
        if ($this->yespoFieldIdRenderer === null) {
            /** @var YespoFieldIdColumn $block */
            $block = $this->getLayout()->createBlock(
                YespoFieldIdColumn::class,
                '',
                ['data' => ['is_render_to_js_template' => true]]
            );
            $this->yespoFieldIdRenderer = $block;
        }
        return $this->yespoFieldIdRenderer;
    }
}
