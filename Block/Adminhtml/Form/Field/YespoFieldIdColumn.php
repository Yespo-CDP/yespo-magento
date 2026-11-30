<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Block\Adminhtml\Form\Field;

use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Config\Source\CustomFields;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Yespo custom field select column for the contact fields mapping grid.
 */
class YespoFieldIdColumn extends Select
{
    /**
     * @param Context $context
     * @param CustomFields $fieldsSource
     * @param Config $config
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly CustomFields $fieldsSource,
        private readonly Config $config,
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
            $knownIds = [];
            foreach ($this->fieldsSource->toOptionArray() as $option) {
                $this->addOption($option['value'], $option['label']);
                $knownIds[(string) $option['value']] = true;
            }
            foreach ($this->config->getContactFieldsMapping() as $fieldId) {
                $key = (string) $fieldId;
                if (!isset($knownIds[$key])) {
                    $this->addOption(
                        $key,
                        (string) __('Field #%1 (not in current Yespo list - click Refresh Options above)', $key)
                    );
                    $knownIds[$key] = true;
                }
            }
        }
        return parent::_toHtml();
    }
}
