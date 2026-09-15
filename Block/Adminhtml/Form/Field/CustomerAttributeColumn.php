<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config\Source\ContactFieldMappingAttributes;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Class CustomerAttributeColumn
 * @package Yespo\Cdp\Block\Adminhtml\Form\Field
 */
class CustomerAttributeColumn extends Select
{
    /**
     * CustomerAttributeColumn constructor.
     * @param Context $context
     * @param ContactFieldMappingAttributes $attributeSource
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly ContactFieldMappingAttributes $attributeSource,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @param string $value
     * @return $this
     */
    public function setInputName(string $value): static
    {
        return $this->setData('name', $value);
    }

    /**
     * @param string $value
     * @return $this
     */
    public function setInputId(string $value): static
    {
        return $this->setData('id', $value);
    }

    /**
     * @return string
     */
    public function _toHtml(): string
    {
        if (!$this->getOptions()) {
            foreach ($this->attributeSource->toOptionArray() as $option) {
                $this->addOption($option['value'], $option['label']);
            }
        }
        return parent::_toHtml();
    }
}
