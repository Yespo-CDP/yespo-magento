<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Customer attributes that can serve as the contact phone number.
 *
 * EAV text attributes and plain-text static attributes, except the excluded ones.
 */
class CustomerPhoneAttributes implements OptionSourceInterface
{
    /** @var array<int, array{value: string, label: string}>|null */
    private ?array $options = null;

    /**
     * @param EavConfig $eavConfig
     * @param string[] $excludedStaticCodes
     */
    public function __construct(
        private readonly EavConfig $eavConfig,
        private readonly array $excludedStaticCodes = []
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        if ($this->options !== null) {
            return $this->options;
        }

        $this->options = [
            ['value' => '', 'label' => (string) __('-- Use Default Address Phone Number --')],
        ];

        try {
            $entityType = $this->eavConfig->getEntityType('customer');
            /** @var \Magento\Eav\Model\Entity\Attribute[] $attributes */
            $attributes = $entityType->getAttributeCollection()->getItems();
            foreach ($attributes as $attribute) {
                $code = (string) $attribute->getAttributeCode();
                if (!$this->isOffered($attribute, $code)) {
                    continue;
                }
                $label = (string) ($attribute->getData('frontend_label') ?: $code);
                $this->options[] = [
                    'value' => $code,
                    'label' => sprintf('%s (%s)', $label, $code),
                ];
            }
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
        }

        return $this->options;
    }

    /**
     * @param \Magento\Eav\Model\Entity\Attribute $attribute
     * @param string $code
     * @return bool
     */
    private function isOffered(\Magento\Eav\Model\Entity\Attribute $attribute, string $code): bool
    {
        $backendType = (string) $attribute->getBackendType();
        if (in_array($backendType, ['varchar', 'int', 'text'], true)) {
            return true;
        }

        return $backendType === 'static'
            && (string) $attribute->getFrontendInput() === 'text'
            && !in_array($code, $this->excludedStaticCodes, true);
    }
}
