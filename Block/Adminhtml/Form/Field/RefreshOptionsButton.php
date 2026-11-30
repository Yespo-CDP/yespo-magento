<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Magento\Config\Block\System\Config\Form\Field as BaseField;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Button that reloads the Yespo groups and fields.
 */
class RefreshOptionsButton extends BaseField
{
    /**
     * @return string
     */
    public function getRefreshOptionsUrl(): string
    {
        return $this->getUrl('yespo/setup/refreshOptionsCache');
    }

    /**
     * @param AbstractElement $element
     * @return string
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        $this->setTemplate('Yespo_Cdp::system/refresh_options_button.phtml');
        return $this->_toHtml();
    }
}
