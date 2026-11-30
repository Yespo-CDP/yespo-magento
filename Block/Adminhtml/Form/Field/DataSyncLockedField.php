<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field as BaseField;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Yespo\Cdp\Model\Config;

/**
 * Config field locked once Data sync has started.
 */
class DataSyncLockedField extends BaseField
{
    /**
     * @param Context $context
     * @param Config $yespoConfig
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $yespoConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @param AbstractElement $element
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        if ($this->yespoConfig->isDataSyncEnabledRaw() || $this->yespoConfig->wasDataSyncEverStartedRaw()) {
            $element->setData('disabled', true);
            $element->setData('readonly', true);
            $element->setData('is_disable_inheritance', true);
        }
        return parent::_getElementHtml($element);
    }
}
