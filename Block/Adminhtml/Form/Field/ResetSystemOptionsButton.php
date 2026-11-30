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
 * Button that resets the System Options section to its defaults.
 */
class ResetSystemOptionsButton extends BaseField
{
    /**
     * @return string
     */
    public function getResetUrl(): string
    {
        return $this->getUrl('yespo/setup/resetSystemOptions');
    }

    /**
     * @param AbstractElement $element
     * @return string
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        $this->setTemplate('Yespo_Cdp::system/reset_system_options_button.phtml');
        return $this->_toHtml();
    }
}
