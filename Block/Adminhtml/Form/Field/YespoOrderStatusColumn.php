<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config\Source\YespoOrderStatus;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Yespo order status select column for the order status mapping grid.
 */
class YespoOrderStatusColumn extends Select
{
    /**
     * @param Context $context
     * @param YespoOrderStatus $yespoOrderStatusSource
     * @param array<string, mixed> $data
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
            $this->addOption('', (string) __('Select status'));
            foreach ($this->yespoOrderStatusSource->toOptionArray() as $option) {
                $this->addOption($option['value'], (string) $option['label']);
            }
        }

        $name = (string) $this->getData('name');
        $id   = (string) $this->getData('id');

        $editable = parent::_toHtml();

        $this->setData('name', '');
        $this->setData('id', $id . '_locked');
        $this->setData('extra_params', 'disabled="disabled"');
        $locked = parent::_toHtml();
        $this->setData('extra_params', '');

        $arrow = '<span class="yespo-status-arrow<% if (!yespo_status) { %> yespo-status-arrow--hidden<% } %>"'
            . ' aria-hidden="true">&#8594;</span>';

        return '<div class="yespo-status-cell">' . $arrow . '<% if (yespo_locked) { %>' . $locked
            . '<input type="hidden" id="' . $id . '" name="' . $name . '" value="<%- yespo_status %>"/>'
            . '<% } else { %>' . $editable . '<% } %></div>';
    }
}
