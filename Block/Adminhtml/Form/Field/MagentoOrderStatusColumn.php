<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config\Source\MagentoOrderStatus as OrderStatusSource;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Class MagentoOrderStatusColumn
 * @package Yespo\Cdp\Block\Adminhtml\Form\Field
 */
class MagentoOrderStatusColumn extends Select
{
    /**
     * MagentoOrderStatusColumn constructor.
     * @param Context $context
     * @param OrderStatusSource $orderStatusSource
     * @param array $data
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
        return parent::_toHtml();
    }
}
