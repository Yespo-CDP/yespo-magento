<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config\Source\YespoOrderStatus;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Class YespoOrderStatusColumn
 * @package Yespo\Cdp\Block\Adminhtml\Form\Field
 */
class YespoOrderStatusColumn extends Select
{
    /**
     * YespoOrderStatusColumn constructor.
     * @param Context $context
     * @param YespoOrderStatus $yespoOrderStatusSource
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly YespoOrderStatus $yespoOrderStatusSource,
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
            foreach ($this->yespoOrderStatusSource->toOptionArray() as $option) {
                $this->addOption($option['value'], (string) $option['label']);
            }
        }
        return parent::_toHtml();
    }
}
