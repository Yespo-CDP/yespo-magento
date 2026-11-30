<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\OrderStatusMapping;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\DataObject;

/**
 * Test double for the order status mapping block.
 */
class TestableOrderStatusMapping extends OrderStatusMapping
{
    public string $stubHtml = '<div><table id="the-grid">rows</table></div>';

    /**
     * @return string
     */
    protected function _toHtml(): string
    {
        return $this->stubHtml;
    }

    /**
     * @param AbstractElement $element
     * @return string
     */
    public function renderElement(AbstractElement $element): string
    {
        return $this->_getElementHtml($element);
    }

    /**
     * @return void
     */
    public function prepareToRender(): void
    {
        $this->_prepareToRender();
    }

    /**
     * @param DataObject $row
     * @return void
     */
    public function prepareArrayRow(DataObject $row): void
    {
        $this->_prepareArrayRow($row);
    }
}
