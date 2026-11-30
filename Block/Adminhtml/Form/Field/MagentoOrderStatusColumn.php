<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config\Source\MagentoOrderStatus as OrderStatusSource;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Magento order status select column for the order status mapping grid.
 */
class MagentoOrderStatusColumn extends Select
{
    /**
     * @param Context $context
     * @param OrderStatusSource $orderStatusSource
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly OrderStatusSource $orderStatusSource,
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
            foreach ($this->orderStatusSource->toOptionArray() as $option) {
                $this->addOption($option['value'], $option['label']);
            }
        }

        $name = (string) $this->getData('name');
        $id   = (string) $this->getData('id');

        $this->setData('name', '');
        $this->setData('id', $id . '_locked');
        $this->setData('extra_params', 'disabled="disabled"');
        $select = parent::_toHtml();

        return $select . '<input type="hidden" id="' . $id . '" name="' . $name
            . '" value="<%- magento_status %>"/>';
    }
}
