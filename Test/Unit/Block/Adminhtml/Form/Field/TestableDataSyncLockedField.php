<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Block\Adminhtml\Form\Field\DataSyncLockedField;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Test double that exposes the protected renderer.
 */
class TestableDataSyncLockedField extends DataSyncLockedField
{
    /**
     * @param AbstractElement $element
     * @return string
     */
    public function renderElement(AbstractElement $element): string
    {
        return $this->_getElementHtml($element);
    }
}
