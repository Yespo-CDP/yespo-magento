<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Source;

use Yespo\Cdp\Model\Contact\CustomFieldRegistry;
use Magento\Config\Model\Config\CommentInterface;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Yespo contact custom fields available for the contact fields mapping.
 */
class CustomFields implements OptionSourceInterface, CommentInterface
{
    /**
     * @param CustomFieldRegistry $registry
     */
    public function __construct(
        private readonly CustomFieldRegistry $registry
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->registry->getFields() as $field) {
            $options[] = [
                'value' => (string) $field['id'],
                'label' => sprintf('%s (%d)', $field['name'], $field['id']),
            ];
        }

        return $options;
    }

    /**
     * @param string $elementValue
     * @return string
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getCommentText($elementValue): string
    {
        return (string) __(
            'List loaded from Yespo (contact additional fields defined in your account). Enable the integration '
            . 'and save credentials, then click Refresh Options above to load available fields.'
        );
    }
}
