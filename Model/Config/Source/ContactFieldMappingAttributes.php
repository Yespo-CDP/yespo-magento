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
 * Customer attributes available for contact field mapping.
 */
class ContactFieldMappingAttributes implements OptionSourceInterface
{
    private const EXCLUDED_CODES = [
        'password_hash',
        'rp_token',
        'rp_token_created_at',
        'confirmation',
        'failures_num',
        'first_failure',
        'lock_expires',
        'disable_auto_group_change',
        'default_billing',
        'default_shipping',
        'store_id',
        'website_id',
        'created_in',
    ];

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

        $this->options = [];

        try {
            $entityType = $this->eavConfig->getEntityType('customer');
            /** @var \Magento\Eav\Model\Entity\Attribute[] $attributes */
            $attributes = $entityType->getAttributeCollection()->getItems();
            foreach ($attributes as $attribute) {
                $code = (string) $attribute->getAttributeCode();
                if (in_array($code, self::EXCLUDED_CODES, true)) {
                    continue;
                }
                $label           = (string) ($attribute->getData('frontend_label') ?: $code);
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
