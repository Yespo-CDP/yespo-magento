<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Class CustomerPhoneAttributes
 * @package Yespo\Cdp\Model\Config\Source
 */
class CustomerPhoneAttributes implements OptionSourceInterface
{
    /** @var array<int, array{value: string, label: string}>|null */
    private ?array $options = null;

    /**
     * @param EavConfig $eavConfig
     */
    public function __construct(
        private readonly EavConfig $eavConfig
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
            ['value' => '', 'label' => (string) __('-- Use Billing Address Telephone --')],
        ];

        try {
            $entityType = $this->eavConfig->getEntityType('customer');
            /** @var \Magento\Eav\Model\Entity\Attribute[] $attributes */
            $attributes = $entityType->getAttributeCollection()->getItems();
            foreach ($attributes as $attribute) {
                $backendType = (string) $attribute->getBackendType();
                if (!in_array($backendType, ['varchar', 'int', 'text'], true)) {
                    continue;
                }
                $code  = (string) $attribute->getAttributeCode();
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
}
